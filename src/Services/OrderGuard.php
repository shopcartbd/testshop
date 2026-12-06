<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\AppException;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;

/**
 * Order abuse guard.
 *
 * One shopper, one order. A single phone number may place only a couple of
 * orders inside a window (fewer still when the same product is repeated), and a
 * single IP address cannot hammer the shop either. The same rules apply to the
 * storefront checkout and to the landing pages, so a link handed to customers
 * cannot be used to flood the dashboard with fake orders.
 *
 * Limits live in the settings table (Admin → Order limits) so the merchant can
 * loosen or tighten them without a deploy.
 */
final class OrderGuard
{
    /** Setting key => default */
    public const KEYS = [
        'phone_hours' => ['order_limit_phone_hours', '24'],
        'phone_max' => ['order_limit_phone_max', '2'],
        'same_product_max' => ['order_limit_same_product_max', '1'],
        'ip_hour_max' => ['order_limit_ip_max', '5'],
        'min_seconds' => ['order_form_min_seconds', '3'],
    ];

    private static ?array $limits = null;

    /** @return array{phone_hours:int,phone_max:int,same_product_max:int,ip_hour_max:int,min_seconds:int} */
    public static function limits(): array
    {
        if (self::$limits !== null) { return self::$limits; }
        $out = [];
        foreach (self::KEYS as $name => [$key, $default]) {
            try {
                $value = (int)Helpers::setting($key, $default);
            } catch (\Throwable $e) {
                $value = (int)$default;
            }
            $out[$name] = $value > 0 ? $value : (int)$default;
        }
        // 0 is a legitimate value for "no limit" on the count fields.
        foreach (['phone_hours', 'phone_max', 'same_product_max', 'ip_hour_max'] as $name) {
            try {
                $raw = Helpers::setting(self::KEYS[$name][0], self::KEYS[$name][1]);
            } catch (\Throwable $e) {
                $raw = self::KEYS[$name][1];
            }
            if ($raw !== '' && is_numeric($raw)) { $out[$name] = max(0, (int)$raw); }
        }
        $out['min_seconds'] = max(0, $out['min_seconds']);
        return self::$limits = $out;
    }

    public static function save(array $in): void
    {
        Helpers::setSetting(self::KEYS['phone_hours'][0], (string)max(1, (int)($in['phone_hours'] ?? 24)), 'orders');
        Helpers::setSetting(self::KEYS['phone_max'][0], (string)max(1, (int)($in['phone_max'] ?? 2)), 'orders');
        Helpers::setSetting(self::KEYS['same_product_max'][0], (string)max(0, (int)($in['same_product_max'] ?? 1)), 'orders');
        Helpers::setSetting(self::KEYS['ip_hour_max'][0], (string)max(0, (int)($in['ip_hour_max'] ?? 5)), 'orders');
        Helpers::setSetting(self::KEYS['min_seconds'][0], (string)max(0, (int)($in['min_seconds'] ?? 3)), 'orders');
        self::$limits = null;
    }

    /** Bangladesh numbers, stored as 11 digits starting with 0. */
    public static function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (str_starts_with($digits, '880')) { $digits = '0' . substr($digits, 3); }
        elseif (str_starts_with($digits, '88') && strlen($digits) === 13) { $digits = '0' . substr($digits, 2); }
        return $digits;
    }

    /**
     * Called by both checkout flows. Throws a friendly Bengali AppException when
     * the shopper is over the limit — the message names what to do next, not
     * what went wrong internally.
     *
     * @param string[] $productIds
     */
    public static function assertAllowed(string $phone, array $productIds, string $source = 'checkout'): void
    {
        $limits = self::limits();
        $digits = self::normalisePhone($phone);
        if (strlen($digits) < 8) { return; }

        $tail = substr($digits, -8);           // matches +880…, 0…, spaces, dashes
        $windowStart = gmdate('Y-m-d\TH:i:s\Z', time() - max(1, $limits['phone_hours']) * 3600);

        try {
            $recent = Database::all(
                "SELECT order_number, created_at, customer_phone, status FROM orders
                 WHERE created_at >= :since AND status NOT IN ('cancelled','refunded')
                   AND (customer_phone LIKE :tail OR guest_email LIKE :emailTail)
                 ORDER BY created_at DESC LIMIT 40",
                ['since' => $windowStart, 'tail' => '%' . $tail, 'emailTail' => '%' . $tail . '@%']
            );
        } catch (\Throwable $e) {
            return; // never block a real shopper because the guard itself broke
        }

        $same = [];
        foreach ($recent as $row) {
            if (self::normalisePhone((string)$row['customer_phone']) === $digits) { $same[] = $row; }
        }
        if ($same === []) { return; }

        $count = count($same);
        if ($count >= $limits['phone_max']) {
            throw new AppException(
                'This mobile number has already placed an order (' . $count . '). Our team will call you shortly. '
                . 'Call or WhatsApp us if you need more orders.',
                429,
                ['phone' => 'This number already has an order']
            );
        }

        if ($limits['same_product_max'] > 0 && $productIds !== []) {
            $recentIds = array_column($same, 'order_number');
            $place = implode(',', array_fill(0, count($recentIds), '?'));
            try {
                $rows = Database::all(
                    "SELECT oi.product_id, o.order_number FROM order_items oi
                     JOIN orders o ON o.id = oi.order_id
                     WHERE o.order_number IN ($place) AND oi.product_id IN ("
                    . implode(',', array_fill(0, count($productIds), '?')) . ')',
                    array_merge($recentIds, $productIds)
                );
            } catch (\Throwable $e) {
                $rows = [];
            }
            $perProduct = [];
            foreach ($rows as $r) { $perProduct[(string)$r['product_id']] = ($perProduct[(string)$r['product_id']] ?? 0) + 1; }
            foreach ($productIds as $pid) {
                if (($perProduct[$pid] ?? 0) >= $limits['same_product_max']) {
                    throw new AppException(
                        'You have already ordered this product in the last 24 hours. '
                        . 'Call our team if you need to place another order.',
                        429,
                        ['phone' => 'This product already has an order from you']
                    );
                }
            }
        }

        if ($limits['ip_hour_max'] > 0) {
            try {
                $ipCount = (int)Database::value(
                    "SELECT COUNT(*) FROM orders WHERE ip_address = :ip AND created_at >= :since
                     AND status NOT IN ('cancelled','refunded')",
                    ['ip' => Request::ip(), 'since' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)]
                );
            } catch (\Throwable $e) {
                $ipCount = 0;
            }
            if ($ipCount >= $limits['ip_hour_max']) {
                throw new AppException(
                    'Many orders came from this device. Try again a little later, or call us directly.',
                    429,
                    ['form' => 'temporarily-limited']
                );
            }
        }

        Logger::log('info', 'order.guard_repeat_allowed', ['phone_tail' => substr($digits, -4), 'source' => $source, 'recent' => $count]);
    }

    /**
     * Bot filter for the landing form: a hidden field a human never fills, plus a
     * minimum time on the form. Both silent failures on purpose — a bot learns
     * nothing from a generic message.
     */
    public static function assertHuman(array $in): void
    {
        if (trim((string)($in['website'] ?? '')) !== '') {
            throw new AppException('The order could not be placed. Please try again.', 422, ['form' => 'rejected']);
        }
        $limits = self::limits();
        $started = (int)($in['form_started'] ?? 0);
        if ($limits['min_seconds'] > 0 && $started > 0) {
            $elapsed = time() - $started;
            if ($elapsed < $limits['min_seconds'] || $elapsed > 86400) {
                throw new AppException('Please take a moment to fill the form, then submit again.', 422, ['form' => 'too-fast']);
            }
        }
    }
}
