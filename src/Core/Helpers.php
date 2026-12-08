<?php
declare(strict_types=1);
namespace AllStore\Core;

final class Helpers
{
    /** Whole settings table, loaded once per request (was one query per key). */
    private static ?array $settingsCache = null;

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
    public static function token(int $bytes = 32): string { return bin2hex(random_bytes($bytes)); }
    public static function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
    public static function fromOffset(int $seconds): string { return gmdate('Y-m-d\TH:i:s\Z', time() + $seconds); }
    public static function slugify(string $s): string
    {
        $s = strtolower(trim($s));
        $s = preg_replace('/[^a-z0-9\s\-_]+/', '', $s) ?? '';
        $s = preg_replace('/[\s_]+/', '-', $s) ?? '';
        return trim(preg_replace('/-+/', '-', $s) ?? '', '-') ?: 'item-' . substr(hash('sha256', $s), 0, 8);
    }
    public static function currencySymbol(): string
    {
        return match (strtoupper((string)Config::get('app.currency'))) {
            'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'BDT' => '৳', 'THB' => '฿', 'INR' => '₹', default => '$',
        };
    }
    public static function money(int $cents, bool $symbol = true): string
    {
        $v = number_format($cents / 100, 2, '.', ',');
        return ($symbol ? self::currencySymbol() : '') . $v;
    }
    public static function url(string $path = '/'): string
    {
        if ($path === '' ) { $path = '/'; }
        if (str_starts_with($path, 'http') || str_starts_with($path, '//')) { return $path; }
        return '/' . ltrim($path, '/');
    }
    /**
     * Local asset URL with a version stamp taken from the file itself.
     * Hand-written "?v=2026…" strings once left phones running an old stylesheet
     * and an old size chooser after both had been fixed, so nothing is stamped by
     * hand any more: change the file and every browser fetches it again.
     */
    public static function asset(string $path): string
    {
        $path = '/assets/' . ltrim($path, '/');
        $file = APP_ROOT . $path;
        return self::url($path) . '?v=' . (is_file($file) ? (string)filemtime($file) : '1');
    }
    public static function e(mixed $v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function json(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
    public static function decode(?string $s, mixed $default = []): mixed
    {
        if ($s === null || $s === '') { return $default; }
        try { $d = json_decode($s, true, 512, JSON_THROW_ON_ERROR); return is_array($d) || is_scalar($d) ? $d : $default; }
        catch (\Throwable) { return $default; }
    }
    public static function truncate(string $s, int $n = 120): string
    {
        $s = trim(strip_tags($s));
        return mb_strlen($s) <= $n ? $s : mb_substr($s, 0, $n - 1) . '…';
    }
    public static function percentOff(int $price, int $compare): int
    {
        return ($compare > $price && $compare > 0) ? (int)round((($compare - $price) / $compare) * 100) : 0;
    }
    public static function orderNumber(): string
    {
        return 'AS-' . gmdate('Ymd') . '-' . strtoupper(substr(self::token(5), 0, 8));
    }
    public static function ticketNumber(): string { return 'TKT-' . gmdate('Ymd') . '-' . strtoupper(substr(self::token(4), 0, 6)); }
    public static function setting(string $key, string $default = ''): string
    {
        if (self::$settingsCache === null) {
            self::$settingsCache = [];
            try {
                foreach (Database::all('SELECT key, value FROM settings') as $row) {
                    self::$settingsCache[(string)$row['key']] = (string)($row['value'] ?? '');
                }
            } catch (\Throwable) {
                self::$settingsCache = [];
            }
        }
        $v = self::$settingsCache[$key] ?? null;
        return ($v === null || $v === '') ? $default : (string)$v;
    }
    public static function setSetting(string $key, string $value, string $group = 'general'): void
    {
        Database::exec("INSERT INTO settings(key,value,group_name,updated_at) VALUES(:k,:v,:g,:t) ON CONFLICT(key) DO UPDATE SET value=:v2, group_name=:g2, updated_at=:t2",
            ['k'=>$key,'v'=>$value,'g'=>$group,'t'=>self::now(),'v2'=>$value,'g2'=>$group,'t2'=>self::now()]);
        if (self::$settingsCache !== null) { self::$settingsCache[$key] = $value; }
    }

    /** Allow only internal media paths or syntactically safe HTTPS URLs. */
    public static function safeMediaUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') { return ''; }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $path = (string)parse_url($url, PHP_URL_PATH);
            return preg_match('#^/(assets|storage/uploads)/[A-Za-z0-9/_\.\-]+$#', $path) ? $url : '';
        }
        if (preg_match('#^supabase-private:[A-Za-z0-9/_\.\-]{1,300}$#', $url)) { return $url; }
        if (!preg_match('#^https://[A-Za-z0-9\.\-]+/[^\s<>]*$#i', $url)) { return ''; }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '' || preg_match('/(^|\.)(localhost|local|internal|test)$/i', $host)) { return ''; }
        return $url;
    }

    /**
     * Listing banner for a category: a banner shipped with the release wins
     * only while the catalogue still points at the generic promo image, so an
     * admin-uploaded banner is never overridden.
     */
    public static function categoryBanner(string $slug, string $banner): string
    {
        $slug = preg_replace('/[^a-z0-9\-]/', '', strtolower($slug)) ?? '';
        if ($slug === '') { return $banner; }
        $current = trim($banner);
        $isGeneric = $current === '' || str_contains($current, 'promo-wide');
        if (!$isGeneric) { return $current; }
        $rel = '/assets/img/category-' . $slug . '.jpg';
        return is_file(APP_ROOT . $rel) ? $rel : $current;
    }

    /**
     * True when the URL is a Cloudinary delivery URL that supports on-the-fly
     * transformations (f_auto/q_auto/w_*). Anything else is served as-is.
     */
    public static function isCloudinary(?string $url): bool
    {
        $url = (string)$url;
        if (!str_contains($url, '/image/upload/')) { return false; }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        return $host !== '' && (str_ends_with($host, 'cloudinary.com') || str_ends_with($host, 'res.cloudinary.com'));
    }

    /**
     * Insert a Cloudinary transformation segment into a delivery URL.
     * Non-Cloudinary (local / seed) images are returned unchanged so callers can
     * use one code path for both.
     */
    public static function imageUrl(string $url, array $transform = []): string
    {
        if (!self::isCloudinary($url)) { return $url; }
        $parts = [];
        $format = (string)($transform['f'] ?? 'auto');
        $quality = (string)($transform['q'] ?? 'auto');
        if ($format !== '') { $parts[] = 'f_' . preg_replace('/[^a-z0-9_]/', '', strtolower($format)); }
        if ($quality !== '') { $parts[] = 'q_' . preg_replace('/[^a-z0-9_]/', '', strtolower($quality)); }
        if (!empty($transform['w'])) { $parts[] = 'w_' . (int)$transform['w']; }
        if (!empty($transform['h'])) { $parts[] = 'h_' . (int)$transform['h']; }
        if (!empty($transform['ar'])) { $parts[] = 'ar_' . preg_replace('/[^0-9:_]/', '', (string)$transform['ar']); }
        $crop = (string)($transform['c'] ?? 'limit');
        if (!empty($transform['w']) && $crop !== '') { $parts[] = 'c_' . preg_replace('/[^a-z_]/', '', $crop); }
        if (empty($transform['w']) && $crop !== '' && !empty($transform['h'])) { $parts[] = 'c_' . preg_replace('/[^a-z_]/', '', $crop); }
        $segment = implode(',', array_filter($parts));
        if ($segment === '') { return $url; }
        return str_replace('/image/upload/', '/image/upload/' . $segment . '/', $url);
    }

    /**
     * Responsive width descriptors for a Cloudinary image ("url 400w, …").
     * Returns '' for local images — a single src is used instead of fake
     * descriptors that would point at non-existent files.
     */
    public static function imageSrcSet(string $url, array $widths = [400, 640, 960, 1280]): string
    {
        if (!self::isCloudinary($url)) { return ''; }
        $out = [];
        foreach ($widths as $w) {
            $w = (int)$w;
            if ($w <= 0) { continue; }
            $out[] = self::imageUrl($url, ['w' => $w]) . ' ' . $w . 'w';
        }
        return implode(', ', $out);
    }

    /**
     * Full set of <img> attributes for a product/banner image:
     * src, srcset (Cloudinary only), sizes, loading and decoding hints.
     * Always escaped — safe to echo directly inside an <img> tag.
     */
    public static function imgAttrs(string $url, string $sizes = '(max-width: 720px) 100vw, 320px', array $widths = [400, 640, 960, 1280], bool $eager = false): string
    {
        $url = self::safeMediaUrl($url) ?: $url;
        $attrs = 'src="' . self::e(self::imageUrl($url)) . '"';
        $srcset = self::imageSrcSet($url, $widths);
        if ($srcset !== '') {
            $attrs .= ' srcset="' . self::e($srcset) . '"';
            if ($sizes !== '') { $attrs .= ' sizes="' . self::e($sizes) . '"'; }
        }
        $attrs .= $eager ? ' loading="eager" fetchpriority="high"' : ' loading="lazy"';
        $attrs .= ' decoding="async"';
        return $attrs;
    }

    /** Snapshot details stored with an order/cart item: options, bundle and delivery file. */
    public static function orderItemDetails(array $options, ?string $skipVariant = null): array
    {
        $skipValue = $skipVariant !== null ? trim($skipVariant) : null;
        $display = []; $download = ''; $bundle = []; $kind = '';
        foreach ($options as $key => $value) {
            $key = (string)$key;
            if (str_starts_with($key, '__')) {
                if ($key === '__download_url') { $download = self::safeMediaUrl(self::optionText($value)); }
                elseif ($key === '__bundle_items') { $bundle = self::bundleItems($value); }
                elseif ($key === '__product_kind') { $kind = self::optionText($value); }
                continue;
            }
            if (is_array($value) && (array_key_exists('label', $value) || array_key_exists('value', $value))) {
                $label = mb_substr(trim((string)($value['label'] ?? self::optionLabel($key))), 0, 120);
                $text = self::optionText($value['value'] ?? '');
            } else {
                $label = self::optionLabel($key);
                $text = self::optionText($value);
            }
            if ($skipValue !== null && $skipValue !== '' && mb_strtolower($text) === mb_strtolower($skipValue)) { continue; }
            if ($text !== '') { $display[] = ['label'=>$label !== '' ? $label : 'Option','value'=>$text]; }
        }
        return [
            'options'=>$display, 'download_url'=>$download, 'bundle_items'=>$bundle,
            'product_kind'=>$kind !== '' ? $kind : null,
        ];
    }

    public static function orderStockVariantId(array $item): string
    {
        $raw = $item['options'] ?? null;
        if (is_string($raw)) { $raw = (array)self::decode($raw, []); }
        $options = is_array($raw) ? $raw : [];
        $base = trim((string)($options['__base_variant_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $base)) { return $base; }
        $variant = (string)($item['variant_id'] ?? '');
        return str_starts_with($variant, 'custom-') ? '' : $variant;
    }

    public static function canShowDigitalDownloads(array $order): bool
    {
        $status = (string)($order['status'] ?? '');
        $payment = (string)($order['payment_status'] ?? '');
        if (in_array($status, ['cancelled','refunded','returned'], true)) { return false; }
        return in_array($payment, ['paid','authorized','partially_refunded'], true)
            || in_array($status, ['confirmed','processing','packed','shipped','delivered'], true);
    }

    private static function optionText(mixed $value): string
    {
        if (is_bool($value)) { return $value ? 'Yes' : 'No'; }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $v) { $t = self::optionText($v); if ($t !== '') { $parts[] = $t; } }
            return mb_substr(implode(', ', $parts), 0, 300);
        }
        if (!is_scalar($value)) { return ''; }
        return mb_substr(trim((string)$value), 0, 300);
    }

    private static function optionLabel(string $key): string
    {
        $key = preg_replace('/[^A-Za-z0-9_\- ]+/', '', $key) ?? '';
        return mb_substr(ucwords(trim(str_replace(['_','-'], ' ', $key))), 0, 120) ?: 'Option';
    }

    private static function bundleItems(mixed $raw): array
    {
        if (is_string($raw)) { $raw = self::decode($raw, []); }
        if (!is_array($raw)) { return []; }
        $out = [];
        foreach (array_slice($raw, 0, 50) as $row) {
            if (!is_array($row)) { $row = ['name'=>(string)$row]; }
            $name = mb_substr(trim((string)($row['name'] ?? '')), 0, 160);
            if ($name === '') { continue; }
            $out[] = [
                'name'=>$name,
                'sku'=>mb_substr(trim((string)($row['sku'] ?? '')), 0, 64),
                'qty'=>max(1, min(999, (int)($row['qty'] ?? 1))),
            ];
        }
        return $out;
    }

    public static function timeAgo(string $iso): string
    {
        $t = strtotime($iso) ?: time();
        $d = time() - $t;
        if ($d < 60) { return 'just now'; }
        if ($d < 3600) { return floor($d/60) . ' min ago'; }
        if ($d < 86400) { return floor($d/3600) . ' hr ago'; }
        if ($d < 2592000) { return floor($d/86400) . ' days ago'; }
        return gmdate('M j, Y', $t);
    }
    public static function dateNice(?string $iso): string
    {
        if (!$iso) { return '—'; }
        $t = strtotime($iso);
        return $t ? gmdate('M j, Y', $t) : '—';
    }
}
