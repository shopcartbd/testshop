<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Helpers;

/**
 * Manual mobile-wallet payments (bKash / Nagad "send money").
 *
 * There is no API call here on purpose: the shopper sends the money from their
 * own wallet to the number the store publishes, then types the TrxID at
 * checkout. The order is created with payment_status = pending until an
 * administrator checks the TrxID and approves it — a shopper can therefore
 * never mark their own order paid.
 *
 * Everything (numbers, which wallets are on, whether cash-on-delivery needs the
 * delivery charge up front) lives in the existing settings table, so no new
 * database table or SQL migration is required.
 */
final class ManualPayService
{
    public const WALLETS = [
        'bkash' => ['label' => 'bKash', 'colour' => '#e2136e'],
        'nagad' => ['label' => 'Nagad', 'colour' => '#ee7623'],
    ];

    /** Setting keys */
    private const K = [
        'bkash_on' => 'manual_pay_bkash_on',
        'bkash_number' => 'manual_pay_bkash_number',
        'bkash_type' => 'manual_pay_bkash_type',
        'nagad_on' => 'manual_pay_nagad_on',
        'nagad_number' => 'manual_pay_nagad_number',
        'nagad_type' => 'manual_pay_nagad_type',
        'cod_advance' => 'manual_pay_cod_advance',
        'note' => 'manual_pay_note',
    ];

    public const ACCOUNT_TYPES = ['Personal', 'Agent', 'Merchant'];
    public const COD_ADVANCE_CHOICES = [
        'none' => 'Nothing — customer pays the full amount on delivery',
        'delivery' => 'Delivery charge only — the customer pays it now, rest on delivery',
    ];

    public static function all(): array
    {
        $out = [];
        foreach (self::K as $key => $setting) {
            $out[$key] = trim((string)Helpers::setting($setting, ''));
        }
        $out['bkash_on'] = $out['bkash_on'] === '1';
        $out['nagad_on'] = $out['nagad_on'] === '1';
        $out['cod_advance'] = in_array($out['cod_advance'], array_keys(self::COD_ADVANCE_CHOICES), true)
            ? $out['cod_advance'] : 'none';
        if (!in_array($out['bkash_type'], self::ACCOUNT_TYPES, true)) { $out['bkash_type'] = 'Personal'; }
        if (!in_array($out['nagad_type'], self::ACCOUNT_TYPES, true)) { $out['nagad_type'] = 'Personal'; }
        return $out;
    }

    /** Save from the admin form. Returns the stored config. */
    public static function save(array $in): array
    {
        $clean = static function (string $key) use ($in): string {
            $raw = trim((string)($in[$key] ?? ''));
            return mb_substr(preg_replace('/[^\d\+\-\s]/', '', $raw) ?: '', 0, 24);
        };
        $type = static function (string $key) use ($in): string {
            $raw = trim((string)($in[$key] ?? 'Personal'));
            return in_array($raw, self::ACCOUNT_TYPES, true) ? $raw : 'Personal';
        };
        $advance = trim((string)($in['cod_advance'] ?? 'none'));
        if (!array_key_exists($advance, self::COD_ADVANCE_CHOICES)) { $advance = 'none'; }
        $note = mb_substr(trim((string)($in['manual_note'] ?? '')), 0, 400);

        Helpers::setSetting(self::K['bkash_on'], !empty($in['bkash_on']) ? '1' : '0', 'payments');
        Helpers::setSetting(self::K['bkash_number'], $clean('bkash_number'), 'payments');
        Helpers::setSetting(self::K['bkash_type'], $type('bkash_type'), 'payments');
        Helpers::setSetting(self::K['nagad_on'], !empty($in['nagad_on']) ? '1' : '0', 'payments');
        Helpers::setSetting(self::K['nagad_number'], $clean('nagad_number'), 'payments');
        Helpers::setSetting(self::K['nagad_type'], $type('nagad_type'), 'payments');
        Helpers::setSetting(self::K['cod_advance'], $advance, 'payments');
        Helpers::setSetting(self::K['note'], $note, 'payments');
        return self::all();
    }

    /** Wallets the shopper can actually use right now (enabled + a number set). */
    public static function wallets(): array
    {
        $config = self::all();
        $out = [];
        foreach (self::WALLETS as $key => $meta) {
            if (!$config[$key . '_on']) { continue; }
            $number = (string)$config[$key . '_number'];
            if (strlen(preg_replace('/\D/', '', $number) ?: '') < 6) { continue; }
            $out[$key] = $meta + [
                'number' => $number,
                'type' => (string)$config[$key . '_type'],
            ];
        }
        return $out;
    }

    public static function codEnabled(): bool
    {
        return Helpers::setting('cod_enabled', '1') === '1';
    }

    public static function codAdvance(): string
    {
        return (string)self::all()['cod_advance'];
    }

    /**
     * Checkout choices, in display order. Each one carries the amount the
     * shopper pays now, so the summary and the stored payment always agree.
     */
    public static function checkoutMethods(int $totalCents, int $shippingCents): array
    {
        $wallets = self::wallets();
        $methods = [];
        $advance = self::codAdvance();
        if (self::codEnabled()) {
            // "Delivery charge only" needs a wallet to send it to. The amount is
            // refreshed in the browser as soon as the shopper picks their area.
            if ($advance === 'delivery' && $wallets !== []) {
                $methods[] = [
                    'id' => 'cod_advance',
                    'label' => 'Pay the delivery charge now',
                    'tagline' => 'Cash on delivery — the rest is paid when the parcel arrives',
                    'pay_now_cents' => $shippingCents,
                    'due_later_cents' => max(0, $totalCents - $shippingCents),
                    'needs_trx' => true,
                    'kind' => 'advance',
                ];
            } else {
                $methods[] = [
                    'id' => 'cod',
                    'label' => 'Cash on delivery',
                    'tagline' => 'Pay the full amount when the parcel reaches you',
                    'pay_now_cents' => 0,
                    'due_later_cents' => $totalCents,
                    'needs_trx' => false,
                    'kind' => 'cod',
                ];
            }
        }
        foreach ($wallets as $key => $wallet) {
            $methods[] = [
                'id' => $key,
                'label' => 'Full payment with ' . $wallet['label'],
                'tagline' => 'Send the full amount now, then enter the TrxID',
                'pay_now_cents' => $totalCents,
                'due_later_cents' => 0,
                'needs_trx' => true,
                'kind' => 'full',
                'wallet' => $wallet,
            ];
        }
        return $methods;
    }

    /** A TrxID from bKash/Nagad: letters, digits, 6–40 characters. */
    public static function cleanTrx(string $value): string
    {
        $trx = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value) ?: '');
        return mb_substr($trx, 0, 40);
    }

    public static function trxValid(string $trx): bool
    {
        return preg_match('/^[A-Z0-9]{6,40}$/', $trx) === 1;
    }

    /** Bangladesh mobile number, digits only, 11–15 digits. */
    public static function phoneValid(string $phone): bool
    {
        $digits = preg_replace('/\D/', '', $phone) ?: '';
        return strlen($digits) >= 11 && strlen($digits) <= 15;
    }

    public static function walletLabel(string $method): string
    {
        return self::WALLETS[$method]['label'] ?? ucfirst($method);
    }

    /** Human label for an order's payment method, used in admin and account pages. */
    public static function methodLabel(string $method): string
    {
        return match ($method) {
            'cod' => 'Cash on delivery',
            'cod_advance' => 'Cash on delivery · delivery charge paid online',
            'bkash' => 'bKash (manual, TrxID)',
            'nagad' => 'Nagad (manual, TrxID)',
            default => ucwords(str_replace('_', ' ', $method)),
        };
    }
}
