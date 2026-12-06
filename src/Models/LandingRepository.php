<?php
declare(strict_types=1);
namespace AllStore\Models;

use AllStore\Core\AppException;
use AllStore\Core\Auth;
use AllStore\Core\Config;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;
use AllStore\Services\LocationService;
use AllStore\Services\ManualPayService;
use AllStore\Services\NotificationService;
use AllStore\Services\OrderGuard;

/**
 * Product landing pages ("one link = one order page").
 *
 * Stored in the settings table as one JSON document per page plus a small index
 * of ids: the production database user is least-privilege and may not create
 * tables, and this keeps the pages out of the CMS pages list.
 *
 * Keys: lp:<id> → the page document, lp_index → ordered list of ids.
 */
final class LandingRepository
{
    private const PREFIX = 'lp:';
    private const INDEX = 'lp_index';

    public const MAX_IMAGES = 6;
    public const MAX_OPTIONS = 12;

    /** @return array<int,array> newest first */
    public static function all(): array
    {
        $ids = self::index();
        if ($ids === []) { return []; }
        $rows = Database::all(
            'SELECT key, value FROM settings WHERE key IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_map(static fn (string $id): string => self::PREFIX . $id, $ids)
        );
        $byKey = [];
        foreach ($rows as $row) { $byKey[(string)$row['key']] = (string)$row['value']; }
        $pages = [];
        foreach ($ids as $id) {
            $raw = $byKey[self::PREFIX . $id] ?? '';
            if ($raw === '') { continue; }
            $page = json_decode($raw, true);
            if (is_array($page) && !empty($page['id'])) { $pages[] = self::normalise($page); }
        }
        return $pages;
    }

    /** @return string[] */
    private static function index(): array
    {
        $raw = (string)Database::value('SELECT value FROM settings WHERE key=:k', ['k' => self::INDEX]);
        $ids = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($ids)) { return []; }
        return array_values(array_filter($ids, static fn ($id) => is_string($id) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $id) === 1));
    }

    private static function writeIndex(array $ids): void
    {
        Helpers::setSetting(self::INDEX, Helpers::json(array_values(array_unique($ids))), 'landing');
    }

    public static function find(string $id): ?array
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $id) !== 1) { return null; }
        $raw = (string)Database::value('SELECT value FROM settings WHERE key=:k', ['k' => self::PREFIX . $id]);
        if ($raw === '') { return null; }
        $page = json_decode($raw, true);
        return is_array($page) && !empty($page['id']) ? self::normalise($page) : null;
    }

    public static function findBySlug(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if (preg_match('/^[a-z0-9\-]{1,80}$/', $slug) !== 1) { return null; }
        foreach (self::all() as $page) {
            if ((string)$page['slug'] === $slug) { return $page; }
        }
        return null;
    }

    public static function slugTaken(string $slug, string $exceptId = ''): bool
    {
        foreach (self::all() as $page) {
            if ((string)$page['slug'] === $slug && (string)$page['id'] !== $exceptId) { return true; }
        }
        return false;
    }

    /** Create or update a landing page. Returns the stored document. */
    public static function save(array $in, string $id = ''): array
    {
        $existing = $id !== '' ? self::find($id) : null;
        if ($id !== '' && $existing === null) { throw new AppException('That landing page no longer exists.', 404); }

        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') { throw new AppException('Enter a product name.', 422, ['title' => 'Required']); }

        $slug = strtolower(trim((string)($in['slug'] ?? '')));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '' && $existing !== null) { $slug = (string)$existing['slug']; }
        if ($slug === '') { $slug = self::slugFromTitle($title); }
        if ($slug === '' || preg_match('/^item-[0-9a-f]{6,}$/', $slug) === 1) { $slug = 'offer-' . substr(bin2hex(random_bytes(3)), 0, 6); }
        $slug = mb_substr($slug, 0, 80);
        if (self::slugTaken($slug, $existing['id'] ?? '')) {
            throw new AppException('That link name is taken, choose another.', 409, ['slug' => 'Already used']);
        }

        $price = max(0, (int)($in['price_cents'] ?? 0));
        $compare = max(0, (int)($in['compare_cents'] ?? 0));
        // A "was" price below the selling price is a data-entry slip, not an offer.
        if ($compare > 0 && $compare <= $price) { $compare = 0; }

        $cod = !empty($in['cod_enabled']);
        $codAdvance = !empty($in['cod_advance_enabled']);
        $nagad = !empty($in['nagad_enabled']);
        // bKash rides on the shop-wide manual-payment switch: if the merchant has
        // bKash off in settings, a page never advertises it.
        $bkash = !empty($in['bkash_enabled']) && (string)Helpers::setting('manual_pay_bkash_on', '0') === '1';
        if (!$cod && !$codAdvance && !$nagad && !$bkash) { throw new AppException('Keep at least one payment option on: cash on delivery, Nagad or bKash.', 422, ['payments' => 'At least one']); }

        $freeDelivery = !empty($in['free_delivery']);
        $inside = max(0, (int)($in['delivery_inside_cents'] ?? 0));
        $outside = max(0, (int)($in['delivery_outside_cents'] ?? 0));

        // Expiry: an explicit date wins, otherwise "N days from now".
        $expires = trim((string)($in['expires_at'] ?? ''));
        $durationDays = max(0, (int)($in['duration_days'] ?? 0));
        if ($expires !== '') {
            $ts = strtotime($expires);
            $expires = $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';
        } elseif ($durationDays > 0) {
            $expires = gmdate('Y-m-d\TH:i:s\Z', time() + $durationDays * 86400);
        } elseif ($existing !== null && (string)$existing['expires_at'] !== '' && empty($in['clear_expiry'])) {
            $expires = (string)$existing['expires_at'];
        }

        $page = [
            'id' => $existing['id'] ?? Helpers::uuid(),
            'slug' => $slug,
            'title' => mb_substr($title, 0, 160),
            'badge' => mb_substr(trim((string)($in['badge'] ?? '')), 0, 40),
            'headline' => mb_substr(trim((string)($in['headline'] ?? '')), 0, 160),
            'subheadline' => mb_substr(trim((string)($in['subheadline'] ?? '')), 0, 260),
            'description' => mb_substr(trim((string)($in['description'] ?? '')), 0, 5000),
            'price_cents' => $price,
            'compare_cents' => $compare,
            'product_id' => preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', (string)($in['product_id'] ?? '')) === 1 ? (string)$in['product_id'] : '',
            'gallery' => self::cleanList($in['gallery'] ?? [], self::MAX_IMAGES, 500),
            'features' => self::cleanList($in['features'] ?? [], 10, 140),
            'faq' => self::cleanFaq($in['faq'] ?? []),
            'options' => self::cleanOptions($in['options'] ?? []),
            'options_label' => mb_substr(trim((string)($in['options_label'] ?? '')) ?: 'Select size', 0, 60),
            'cod_enabled' => $cod ? 1 : 0,
            'cod_advance_enabled' => $codAdvance ? 1 : 0,
            'nagad_enabled' => $nagad ? 1 : 0,
            'bkash_enabled' => $bkash ? 1 : 0,
            'free_delivery' => $freeDelivery ? 1 : 0,
            'delivery_inside_cents' => $inside,
            'delivery_outside_cents' => $outside,
            'expires_at' => $expires,
            'duration_days' => $durationDays,
            'delivery_note' => mb_substr(trim((string)($in['delivery_note'] ?? '')), 0, 120),
            'cta_label' => mb_substr(trim((string)($in['cta_label'] ?? '')) ?: 'Order now', 0, 40),
            'phone' => mb_substr(preg_replace('/[^\d\+\-\s]/', '', (string)($in['phone'] ?? '')) ?: '', 0, 24),
            'whatsapp' => mb_substr(preg_replace('/[^\d]/', '', (string)($in['whatsapp'] ?? '')) ?: '', 0, 20),
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'orders' => (int)($existing['orders'] ?? 0),
            'created_at' => $existing['created_at'] ?? Helpers::now(),
            'updated_at' => Helpers::now(),
        ];

        Helpers::setSetting(self::PREFIX . $page['id'], Helpers::json($page), 'landing');
        $ids = self::index();
        array_unshift($ids, $page['id']);
        self::writeIndex($ids);
        Logger::audit($existing ? 'landing.update' : 'landing.create', 'landing_pages', $page['id'], ['slug' => $slug]);
        return self::normalise($page);
    }

    public static function delete(string $id): void
    {
        if (self::find($id) === null) { return; }
        try {
            Database::delete('settings', 'key=:k', ['k' => self::PREFIX . $id]);
        } catch (\Throwable $e) {
            // The production database user may not hold DELETE on settings. A
            // tombstone hides the page from every listing without that grant.
            try { Helpers::setSetting(self::PREFIX . $id, '{"__deleted":1}', 'landing'); } catch (\Throwable $e2) { Logger::log('error', 'landing.delete_failed'); }
        }
        self::writeIndex(array_values(array_filter(self::index(), static fn ($x) => $x !== $id)));
        Logger::audit('landing.delete', 'landing_pages', $id);
    }

    public static function duplicate(string $id): ?array
    {
        $page = self::find($id);
        if ($page === null) { return null; }
        $copy = $page;
        unset($copy['id']);
        $copy['title'] = $page['title'] . ' (copy)';
        $copy['slug'] = $page['slug'] . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        $copy['is_active'] = 0;
        $copy['orders'] = 0;
        return self::save($copy);
    }

    /**
     * A readable slug for Bengali titles. Helpers::slugify() drops non-Latin
     * text, which left links like "offer-6abc01"; this transliterates first so a
     * shared link can read "lp/panjabi-offer".
     */
    public static function slugFromTitle(string $title): string
    {
        $latin = Helpers::slugify($title);
        if ($latin !== '' && preg_match('/^item-[0-9a-f]{6,}$/', $latin) !== 1) { return $latin; }

        $map = [
            'অ'=>'o','আ'=>'a','ই'=>'i','ঈ'=>'i','উ'=>'u','ঊ'=>'u','ঋ'=>'ri','এ'=>'e','ঐ'=>'oi','ও'=>'o','ঔ'=>'ou',
            'ক'=>'k','খ'=>'kh','গ'=>'g','ঘ'=>'gh','ঙ'=>'ng','চ'=>'ch','ছ'=>'chh','জ'=>'j','ঝ'=>'jh','ঞ'=>'n',
            'ট'=>'t','ঠ'=>'th','ড'=>'d','ঢ'=>'dh','ণ'=>'n','ত'=>'t','থ'=>'th','দ'=>'d','ধ'=>'dh','ন'=>'n',
            'প'=>'p','ফ'=>'f','ব'=>'b','ভ'=>'bh','ম'=>'m','য'=>'j','র'=>'r','ল'=>'l','শ'=>'sh','ষ'=>'sh','স'=>'s','হ'=>'h',
            'ড়'=>'r','ঢ়'=>'rh','য়'=>'y','ৎ'=>'t','ং'=>'ng','ঃ'=>'h','ঁ'=>'','্'=>'',
            'া'=>'a','ি'=>'i','ী'=>'i','ু'=>'u','ূ'=>'u','ৃ'=>'ri','ে'=>'e','ৈ'=>'oi','ো'=>'o','ৌ'=>'ou',
            '০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9',
        ];
        $converted = strtr($title, $map);
        $converted = preg_replace('/[^A-Za-z0-9\s\-]+/u', ' ', $converted) ?? '';
        $converted = Helpers::slugify(trim($converted));
        if ($converted === '' || preg_match('/^item-[0-9a-f]{6,}$/', $converted) === 1) {
            $converted = 'offer-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        return mb_substr($converted, 0, 80);
    }

    /** @param mixed $value @return string[] */
    private static function cleanList(mixed $value, int $max, int $len): array
    {
        if (is_string($value)) { $value = preg_split('/\r\n|\r|\n/', $value) ?: []; }
        if (!is_array($value)) { return []; }
        $out = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item === '') { continue; }
            $out[] = mb_substr($item, 0, $len);
            if (count($out) >= $max) { break; }
        }
        return $out;
    }

    /** FAQ textarea accepts "Question | Answer" lines. */
    private static function cleanFaq(mixed $value): array
    {
        $lines = is_string($value) ? (preg_split('/\r\n|\r|\n/', $value) ?: []) : (array)$value;
        $out = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line === '') { continue; }
            $parts = array_map('trim', explode('|', $line, 2));
            if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') { continue; }
            $out[] = ['q' => mb_substr($parts[0], 0, 160), 'a' => mb_substr($parts[1], 0, 500)];
            if (count($out) >= 10) { break; }
        }
        return $out;
    }

    /**
     * Options accept the three shapes a merchant actually types:
     *   "M, L, XL"      → three plain sizes
     *   "M\nL\nXL"      → one per line
     *   "XL|+50"        → a size that costs 50৳ more (or "-20" for less)
     *
     * @return array<int,array{label:string,delta_cents:int}>
     */
    public static function cleanOptions(mixed $value): array
    {
        $raw = is_string($value) ? preg_split('/\r\n|\r|\n/', $value) : (array)$value;
        $out = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $label = trim((string)($entry['label'] ?? ''));
                $delta = (int)($entry['delta_cents'] ?? 0);
                $pieces = [[$label, $delta]];
            } else {
                $pieces = [];
                foreach (explode(',', (string)$entry) as $piece) {
                    $piece = trim($piece);
                    if ($piece === '') { continue; }
                    $delta = 0;
                    if (str_contains($piece, '|')) {
                        [$label, $amount] = array_map('trim', explode('|', $piece, 2));
                        $delta = (int)round(((float)preg_replace('/[^0-9.\-]/', '', $amount)) * 100);
                        $pieces[] = [$label, $delta];
                    } else {
                        $pieces[] = [$piece, 0];
                    }
                }
            }
            foreach ($pieces as [$label, $delta]) {
                $label = mb_substr(trim((string)$label), 0, 40);
                if ($label === '' || isset($seen[$label])) { continue; }
                $seen[$label] = true;
                $out[] = ['label' => $label, 'delta_cents' => (int)$delta];
                if (count($out) >= self::MAX_OPTIONS) { return $out; }
            }
        }
        return $out;
    }

    /** Fill defaults so templates never have to guard every key. */
    public static function normalise(array $page): array
    {
        $defaults = [
            'id' => '', 'slug' => '', 'title' => '', 'badge' => '', 'headline' => '', 'subheadline' => '',
            'description' => '', 'price_cents' => 0, 'compare_cents' => 0, 'product_id' => '',
            'gallery' => [], 'features' => [], 'faq' => [], 'options' => [], 'options_label' => 'Select size',
            'cod_enabled' => 1, 'cod_advance_enabled' => 1, 'nagad_enabled' => 1, 'bkash_enabled' => 0, 'free_delivery' => 0,
            'delivery_inside_cents' => 6000, 'delivery_outside_cents' => 12000,
            'expires_at' => '', 'duration_days' => 0,
            'delivery_note' => '', 'cta_label' => 'Order now',
            'phone' => '', 'whatsapp' => '', 'is_active' => 1, 'orders' => 0,
            'created_at' => '', 'updated_at' => '',
        ];
        $page = array_merge($defaults, $page);
        foreach (['gallery', 'features', 'faq', 'options'] as $list) {
            if (!is_array($page[$list])) { $page[$list] = []; }
        }
        // Legacy documents stored options as plain strings; upgrade them in place.
        $page['options'] = self::cleanOptions($page['options']);
        $page['images'] = array_values(array_filter(array_map('strval', $page['gallery'])));
        $page['cover'] = $page['images'][0] ?? '';
        $page['discount_percent'] = ($page['compare_cents'] > $page['price_cents'] && $page['compare_cents'] > 0)
            ? (int)round((($page['compare_cents'] - $page['price_cents']) / $page['compare_cents']) * 100)
            : 0;
        $page['public_url'] = '/lp/' . $page['slug'];
        $page['expired'] = self::isExpired($page);
        $page['expires_ts'] = $page['expires_at'] !== '' ? (int)strtotime((string)$page['expires_at']) : 0;
        $page['has_timer'] = $page['expires_ts'] > time();
        $page['min_delta'] = 0;
        $page['max_delta'] = 0;
        foreach ($page['options'] as $o) {
            $page['min_delta'] = min($page['min_delta'], (int)$o['delta_cents']);
            $page['max_delta'] = max($page['max_delta'], (int)$o['delta_cents']);
        }
        $page['price_min_cents'] = max(0, (int)$page['price_cents'] + (int)$page['min_delta']);
        $page['price_max_cents'] = max(0, (int)$page['price_cents'] + (int)$page['max_delta']);
        $page['payment_methods'] = array_values(array_filter([
            (int)$page['cod_enabled'] === 1 ? 'cod' : null,
            ((int)($page['cod_advance_enabled'] ?? 0) === 1
                && (int)($page['free_delivery'] ?? 0) !== 1
                && max((int)$page['delivery_inside_cents'], (int)$page['delivery_outside_cents']) > 0) ? 'cod_advance' : null,
            (int)$page['nagad_enabled'] === 1 ? 'nagad' : null,
            ((int)($page['bkash_enabled'] ?? 0) === 1 && (string)Helpers::setting('manual_pay_bkash_on', '0') === '1') ? 'bkash' : null,
        ]));
        return $page;
    }

    public static function isExpired(array $page): bool
    {
        $expires = (string)($page['expires_at'] ?? '');
        if ($expires === '') { return false; }
        $ts = strtotime($expires);
        return $ts !== false && $ts < time();
    }

    /** Where an expired link should send the shopper. */
    public static function homeFor(array $page): string
    {
        if ((string)($page['product_id'] ?? '') !== '') {
            $slug = (string)Database::value('SELECT slug FROM products WHERE id=:i AND deleted_at IS NULL', ['i' => $page['product_id']]);
            if ($slug !== '') { return '/product/' . $slug; }
        }
        return '/';
    }

    /** Absolute link to hand to a customer. */
    public static function shareUrl(array $page): string
    {
        $base = rtrim((string)Config::get('app.url'), '/');
        if ($base === '' || preg_match('#//(localhost|127\.0\.0\.1|\[::1\])#i', $base) === 1) {
            $host = (string)($_SERVER['HTTP_HOST'] ?? '');
            if ($host !== '' && preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host) === 1) {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $base = $scheme . '://' . $host;
            }
        }
        return $base . $page['public_url'];
    }

    /** Live stock for the linked product, or null when the page is free-standing. */
    public static function stockFor(array $page): ?int
    {
        if ((string)$page['product_id'] === '') { return null; }
        try {
            $stock = Database::value('SELECT stock FROM products WHERE id=:i AND deleted_at IS NULL', ['i' => $page['product_id']]);
        } catch (\Throwable $e) {
            return null;
        }
        return $stock === null ? 0 : (int)$stock;
    }

    /**
     * Place an order from a landing page: guest checkout, one product line, the
     * delivery charge and wallet/COD choice the merchant set for this page.
     *
     * @return array{number:string,total_cents:int,order_id:string,payment:string,delivery_cents:int}
     */
    public static function placeOrder(array $page, array $in): array
    {
        if ((int)$page['is_active'] !== 1) { throw new AppException('This offer is closed.', 410); }
        if (self::isExpired($page)) { throw new AppException('This offer has expired.', 410); }
        if ((int)$page['price_cents'] <= 0) { throw new AppException('This offer has no price yet.', 409); }

        $name = trim((string)($in['name'] ?? ''));
        $phoneRaw = preg_replace('/[^\d\+\-]/', '', (string)($in['phone'] ?? '')) ?? '';
        $phone = OrderGuard::normalisePhone($phoneRaw);
        $address = trim((string)($in['address'] ?? ''));
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
        $qty = max(1, min(10, (int)($in['quantity'] ?? 1)));
        $optionLabel = mb_substr(trim((string)($in['option'] ?? '')), 0, 40);
        $trx = mb_substr(preg_replace('/[^\w]/', '', (string)($in['trx_id'] ?? '')) ?? '', 0, 40);
        $area = (string)($in['area'] ?? '');
        $payMethod = strtolower(trim((string)($in['payment_method'] ?? '')));
        $id = static function (string $key) use ($in): string {
            $v = trim((string)($in[$key] ?? ''));
            return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $v) === 1 ? $v : '';
        };
        $resolved = LocationService::resolve('BD', $id('division_id'), $id('district_id'), $id('area_id'));
        $loc = (array)($resolved['location'] ?? []);
        $hasLocation = (string)($loc['area_id'] ?? '') !== '';

        // Dhaka division is the "inside Dhaka" band (city thanas plus the
        // Savar/Keraniganj/Gazipur belt); every other division is outside.
        $zone = 'outside';
        $divisionIds = [(string)($loc['division_id'] ?? ''), (string)($loc['division'] ?? ''), (string)($loc['division_en'] ?? '')];
        foreach ($divisionIds as $d) {
            if (in_array($d, ['BD30', 'ঢাকা', 'Dhaka'], true) || str_starts_with($d, 'Dhaka')) { $zone = 'inside'; break; }
        }
        $area = $zone;

        $errors = [];
        if (mb_strlen($name) < 2) { $errors['name'] = 'Enter your name'; }
        if (preg_match('/^01[3-9]\d{8}$/', $phone) !== 1) { $errors['phone'] = 'Enter a valid 11-digit mobile number (e.g. 017…)'; }
        if (mb_strlen($address) < 8) { $errors['address'] = 'Enter the full address (house/road, area)'; }
        if (!$hasLocation) { $errors['area_id'] = 'Select division, district and thana/upazila'; }

        // Option must be one the merchant offers — the delta is taken from the
        // stored page, never from the request.
        $delta = 0;
        if ($page['options'] !== []) {
            $match = null;
            foreach ($page['options'] as $o) {
                if ($o['label'] === $optionLabel) { $match = $o; break; }
            }
            if ($match === null) { $errors['option'] = 'Choose a size/option'; }
            else { $delta = (int)$match['delta_cents']; }
        } else {
            $optionLabel = '';
        }

        if (!in_array($payMethod, $page['payment_methods'], true)) {
            $payMethod = $page['payment_methods'][0] ?? 'cod';
            if ($payMethod === '') { throw new AppException('This page has no payment option.', 409); }
        }
        $isWallet = in_array($payMethod, ['nagad', 'bkash'], true);
        $isAdvance = $payMethod === 'cod_advance';
        if (($isWallet || $isAdvance) && $trx !== '' && preg_match('/^[A-Za-z0-9]{6,40}$/', $trx) !== 1) {
            $errors['trx_id'] = 'Transaction ID looks wrong (6–40 letters/digits)';
        }

        if ($errors !== []) { throw new AppException('Some details need attention.', 422, $errors); }

        $unit = (int)$page['price_cents'] + $delta;
        if ($unit < 0) { $unit = 0; }
        $subtotal = $unit * $qty;
        $delivery = 0;
        if ((int)$page['free_delivery'] !== 1) {
            $delivery = $area === 'outside' ? (int)$page['delivery_outside_cents'] : (int)$page['delivery_inside_cents'];
        }
        $total = $subtotal + $delivery;
        // "Delivery charge only" needs a charge to collect; with free delivery it
        // is simply a cash-on-delivery order.
        if ($payMethod === 'cod_advance' && $delivery <= 0) { $payMethod = 'cod'; }
        $isAdvance = $payMethod === 'cod_advance';
        $isWallet = in_array($payMethod, ['nagad', 'bkash'], true);

        // One order per shopper per product, one phone cannot flood the shop.
        $productIds = (string)$page['product_id'] !== '' ? [(string)$page['product_id']] : [];
        OrderGuard::assertAllowed($phone, $productIds, 'landing:' . $page['slug']);

        $product = null;
        if ((string)$page['product_id'] !== '') {
            $product = Database::first("SELECT id, name, sku, stock, low_stock_threshold FROM products WHERE id=:i AND deleted_at IS NULL", ['i' => $page['product_id']]);
            if ($product === null) { throw new AppException('This product is no longer available.', 409); }
            if ((int)$product['stock'] < $qty) {
                throw new AppException((int)$product['stock'] > 0 ? 'Only ' . (int)$product['stock'] . ' left.' : 'This product is out of stock.', 409, ['form' => 'stock']);
            }
        }

        $orderId = Helpers::uuid();
        $orderNumber = Helpers::orderNumber();
        $now = Helpers::now();
        $lineName = $page['title'] . ($optionLabel !== '' ? ' — ' . $optionLabel : '');
        $image = (string)($page['cover'] !== '' ? $page['cover'] : '');
        $sku = (string)($product['sku'] ?? ('LP-' . strtoupper(substr($page['slug'], 0, 12))));
        $email = 'landing-' . substr(preg_replace('/\D/', '', $phone), -11) . '@orders.local';
        $currency = (string)Config::get('app.currency');
        $wallet = ManualPayService::all();
        // The admin order screen, courier sheets and invoices all read the address
        // as JSON with these keys — a plain string left it blank in the admin.
        $addressJson = Helpers::json([
            'full_name' => $name, 'line1' => $address, 'line2' => '',
            'city' => (string)($loc['area'] ?? ''), 'region' => trim((string)($loc['division'] ?? '') . ' / ' . (string)($loc['district'] ?? '')),
            'postal_code' => '', 'country' => 'BD', 'phone' => $phone,
            'division' => (string)($loc['division'] ?? ''), 'division_en' => (string)($loc['division_en'] ?? ''),
            'district' => (string)($loc['district'] ?? ''), 'district_en' => (string)($loc['district_en'] ?? ''),
            'area' => (string)($loc['area'] ?? ''), 'area_en' => (string)($loc['area_en'] ?? ''),
            'area_type' => (string)($loc['area_type'] ?? ''),
            'division_id' => (string)($loc['division_id'] ?? ''), 'district_id' => (string)($loc['district_id'] ?? ''),
            'area_id' => (string)($loc['area_id'] ?? ''), 'zone' => $zone,
        ]);
        $areaText = trim(implode(', ', array_filter([
            (string)($loc['area'] ?? ''), (string)($loc['district'] ?? ''), (string)($loc['division'] ?? ''),
        ])));

        Database::tx(static function () use ($page, $orderId, $orderNumber, $now, $unit, $subtotal, $delivery, $total,
            $qty, $lineName, $image, $sku, $product, $optionLabel, $area, $payMethod, $trx, $name, $phone, $address,
            $note, $email, $currency, $wallet, $addressJson, $areaText, $zone, $loc): void {
            // Nagad/bKash pay the full amount up front, "cod_advance" pays only
            // the delivery charge, plain COD pays nothing until the door.
            $isWallet = in_array($payMethod, ['nagad', 'bkash'], true);
            $isAdvance = $payMethod === 'cod_advance';
            $paidNow = $isAdvance ? $delivery : ($isWallet ? $total : 0);
            if ($product) {
                $affected = Database::exec(
                    "UPDATE products SET stock = stock - :q, sold_count = COALESCE(sold_count,0) + :q2, updated_at=:t
                     WHERE id=:i AND status='active' AND deleted_at IS NULL AND stock >= :q3",
                    ['q' => $qty, 'q2' => $qty, 'q3' => $qty, 't' => Helpers::now(), 'i' => $product['id']]
                );
                if ($affected !== 1) { throw new AppException('This product just went out of stock.', 409); }
                $newStock = (int)Database::value('SELECT stock FROM products WHERE id=:i', ['i' => $product['id']]);
                Database::insert('stock_movements', [
                    'id' => Helpers::uuid(), 'product_id' => $product['id'], 'variant_id' => '',
                    'movement_type' => 'order', 'quantity_change' => -$qty, 'quantity_after' => $newStock,
                    'reference_type' => 'order', 'reference_id' => $orderId,
                    'note' => 'Landing page order ' . $orderNumber, 'created_by' => Auth::id(), 'created_at' => Helpers::now(),
                ]);
                $fresh = Database::first('SELECT name, low_stock_threshold FROM products WHERE id=:i', ['i' => $product['id']]);
                if ($fresh && $newStock <= (int)$fresh['low_stock_threshold']) {
                    NotificationService::lowStock((string)$fresh['name'], (string)$product['id']);
                }
            }

            Database::insert('orders', [
                'id' => $orderId, 'order_number' => $orderNumber, 'user_id' => Auth::id(),
                'guest_email' => Auth::id() === null ? $email : null,
                'status' => 'pending', 'payment_status' => 'pending',
                'payment_method' => $payMethod, 'shipping_method' => 'standard',
                'subtotal_cents' => $subtotal, 'discount_cents' => 0, 'shipping_cents' => $delivery,
                'tax_cents' => 0, 'total_cents' => $total, 'coupon_id' => null, 'coupon_code' => null,
                'currency' => $currency, 'customer_email' => $email,
                'customer_phone' => $phone, 'customer_name' => $name,
                'shipping_address' => $addressJson, 'billing_address' => $addressJson,
                'customer_note' => trim(($note !== '' ? $note . ' · ' : '') . 'Landing page: ' . $page['slug']),
                'idempotency_key' => null, 'ip_address' => Request::ip(), 'user_agent' => Request::ua(),
                'placed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            Database::insert('order_items', [
                'id' => Helpers::uuid(), 'order_id' => $orderId,
                'product_id' => (string)($product['id'] ?? ('landing:' . $page['id'])), 'variant_id' => '',
                'name' => mb_substr($lineName, 0, 200), 'sku' => $sku, 'image_url' => $image,
                'options' => Helpers::json([
                    '__landing_id' => $page['id'], '__landing_slug' => $page['slug'],
                    'Option' => $optionLabel,
                    'Area' => $areaText !== '' ? $areaText : ($zone === 'outside' ? 'Outside Dhaka' : 'Inside Dhaka'),
                ]),
                'unit_price_cents' => $unit, 'quantity' => $qty, 'discount_cents' => 0, 'tax_cents' => 0,
                'total_cents' => $subtotal, 'created_at' => $now,
            ]);

            Database::insert('order_status_history', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'from_status' => null,
                'to_status' => 'pending', 'note' => 'Landing page order', 'changed_by' => Auth::id(), 'created_at' => $now,
            ]);

            Database::insert('payments', [
                'id' => Helpers::uuid(), 'order_id' => $orderId,
                'provider' => $isWallet ? $payMethod : ($isAdvance ? 'cod_advance' : 'cod'),
                'method' => $payMethod, 'status' => 'pending', 'amount_cents' => $paidNow, 'currency' => $currency,
                'transaction_ref' => (($isWallet || $isAdvance) && $trx !== '') ? $trx : null,
                'payload' => Helpers::json([
                    'kind' => $isAdvance ? 'advance' : ($isWallet ? 'full' : 'cod'),
                    'wallet' => $isWallet ? $payMethod : '',
                    'sender_number' => ($isWallet || $isAdvance) ? $phone : '',
                    'expected_total_cents' => $total,
                    'due_later_cents' => $isAdvance ? max(0, $total - $delivery) : 0,
                    'receive_number' => $isWallet ? (string)($wallet[$payMethod . '_number'] ?? '') : '',
                    'zone' => $zone,
                    'source' => 'landing', 'submitted_at' => $now,
                ]),
                'created_at' => $now, 'updated_at' => $now,
            ]);

            Database::insert('shipments', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'status' => 'pending',
                'estimated_delivery' => gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            Database::insert('invoices', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'invoice_number' => 'INV-' . $orderNumber, 'created_at' => $now,
            ]);
            Database::insert('notifications', [
                'id' => Helpers::uuid(), 'user_id' => null, 'admin_only' => 1, 'type' => 'new_order',
                'title' => 'New landing order ' . $orderNumber,
                'body' => $name . ' · ' . $phone . ' · ' . Helpers::money($total) . ' · ' . ($payMethod === 'cod' ? 'ক্যাশ অন ডেলিভারি' : 'Nagad'),
                'data' => Helpers::json(['landing' => $page['slug']]), 'created_at' => $now,
            ]);
        });

        $page['orders'] = (int)$page['orders'] + 1;
        Helpers::setSetting(self::PREFIX . $page['id'], Helpers::json($page), 'landing');
        Logger::audit('landing.order', 'orders', $orderId, ['number' => $orderNumber, 'total_cents' => $total, 'method' => $payMethod]);

        return ['number' => $orderNumber, 'total_cents' => $total, 'order_id' => $orderId,
            'payment' => $payMethod, 'delivery_cents' => $delivery, 'subtotal_cents' => $subtotal,
            'due_later_cents' => $isAdvance ? max(0, $total - $delivery) : ($isWallet ? 0 : $total),
            'paid_now_cents' => $isAdvance ? $delivery : ($isWallet ? $total : 0),
            'zone' => $zone, 'area' => $areaText];
    }
}
