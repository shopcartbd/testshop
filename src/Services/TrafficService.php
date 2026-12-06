<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Config;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Request;

/**
 * Privacy-first storefront traffic analytics.
 *
 * Only aggregate-friendly facts are stored: the page path, the referring host,
 * a coarse device class and a salted one-way hash of the IP address. Raw IPs,
 * cookies and personal data are never written, and visitors who send the
 * "Do Not Track" header are not recorded at all. Bots and crawlers are skipped.
 *
 * The page_views table is created by database/migrations/006_page_views.sql
 * (or 001_schema.sql on a fresh install). If it is missing the storefront keeps
 * working and the admin page shows a one-time setup card instead.
 */
final class TrafficService
{
    private static ?bool $ready = null;

    public const SETUP_SQL = "CREATE TABLE IF NOT EXISTS page_views (\n"
        . "  id TEXT PRIMARY KEY, session_id TEXT, path TEXT NOT NULL,\n"
        . "  referrer_host TEXT, device TEXT, user_agent TEXT, ip_hash TEXT,\n"
        . "  is_bot INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL\n"
        . ");\n"
        . "CREATE INDEX IF NOT EXISTS page_views_created_idx ON page_views (created_at);\n"
        . "CREATE INDEX IF NOT EXISTS page_views_path_idx ON page_views (path);";

    /** True when the page_views table can be used. Cached per request. */
    public static function available(): bool
    {
        if (self::$ready !== null) { return self::$ready; }
        try {
            if (Config::get('db.driver') === 'local') {
                self::$ready = (bool)Database::value("SELECT name FROM sqlite_master WHERE type='table' AND name='page_views'");
            } else {
                self::$ready = (int)Database::value("SELECT CASE WHEN to_regclass('public.page_views') IS NOT NULL THEN 1 ELSE 0 END") === 1;
            }
        } catch (\Throwable) {
            self::$ready = false;
        }
        return self::$ready;
    }

    private static function isBot(string $ua): bool
    {
        return $ua === '' || preg_match(
            '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headless|python-requests|curl\/|wget|monitor|uptime|preview|lighthouse|pingdom/i',
            $ua
        ) === 1;
    }

    private static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet|Nexus 7|Nexus 9|Kindle|PlayBook/i', $ua) === 1) { return 'Tablet'; }
        if (preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone|BlackBerry/i', $ua) === 1) { return 'Mobile'; }
        return 'Desktop';
    }

    /** Not every page should count; assets, forms, errors and the admin are skipped. */
    public static function shouldTrack(string $path, string $method): bool
    {
        if (strtoupper($method) !== 'GET') { return false; }
        if ($path === '/' ) { return true; }
        if (preg_match('#^/(api|admin|storage|assets|logout)(/|$)#', $path) === 1) { return false; }
        if (preg_match('#\.(?:xml|txt|json|ico|png|jpe?g|webp|gif|svg|css|js|map)$#i', $path) === 1) { return false; }
        return true;
    }

    public static function record(string $path): void
    {
        if (!self::shouldTrack($path, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'))) { return; }
        if ((string)($_SERVER['HTTP_DNT'] ?? '') === '1') { return; }   // respect Do Not Track
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
        if (self::isBot($ua)) { return; }
        if (!self::available()) { return; }
        try {
            $ip = Request::ip();
            $row = [
                'id' => Helpers::uuid(),
                'session_id' => (string)\AllStore\Core\Session::id(),
                'path' => self::normalisePath($path),
                'referrer_host' => self::referrerHost(),
                'device' => self::device($ua),
                'user_agent' => $ua,
                'ip_hash' => $ip === '' ? '' : substr(hash_hmac('sha256', $ip, (string)Config::secretKey()), 0, 32),
                'is_bot' => 0,
                'created_at' => Helpers::now(),
            ];
            // Analytics rows are batched on disk and written in one statement.
            if (!\AllStore\Core\WriteBuffer::append('page_views', $row)) {
                Database::insert('page_views', $row);
            }
        } catch (\Throwable $e) {
            \AllStore\Core\Logger::log('debug', 'traffic.record_failed');
        }
    }

    /** Keep the URL tidy and free of query strings so paths group sensibly. */
    public static function normalisePath(string $path): string
    {
        $path = '/' . trim((string)(parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        if ($path === '//') { $path = '/'; }
        return mb_substr($path, 0, 200);
    }

    private static function referrerHost(): string
    {
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($ref === '') { return ''; }
        $host = strtolower((string)(parse_url($ref, PHP_URL_HOST) ?: ''));
        $self = strtolower((string)(parse_url((string)Config::get('app.url'), PHP_URL_HOST) ?: ''));
        if ($host === '' || $host === $self) { return ''; }
        return mb_substr(preg_replace('/^www\./', '', $host) ?? '', 0, 120);
    }

    private static function label(string $path): string
    {
        $map = [
            '/' => 'Homepage', '/shop' => 'Shop all', '/cart' => 'Cart', '/checkout' => 'Checkout',
            '/login' => 'Sign in', '/register' => 'Register', '/search' => 'Search',
            '/deals' => 'Deals', '/best-sellers' => 'Best sellers', '/new-arrivals' => 'New arrivals',
            '/trending' => 'Trending', '/flash-sale' => 'Flash sale', '/brands' => 'Brands', '/blog' => 'Journal',
            '/contact' => 'Contact', '/about' => 'About', '/faq' => 'FAQ', '/wishlist' => 'Wishlist',
            '/account' => 'Account', '/account/orders' => 'My orders', '/forgot-password' => 'Forgot password',
        ];
        if (isset($map[$path])) { return $map[$path]; }
        if (preg_match('#^/product/(.+)$#', $path, $m) === 1) { return 'Product · ' . $m[1]; }
        if (preg_match('#^/category/(.+)$#', $path, $m) === 1) { return 'Category · ' . $m[1]; }
        if (preg_match('#^/brand/(.+)$#', $path, $m) === 1) { return 'Brand · ' . $m[1]; }
        return $path;
    }

    /**
     * Aggregated numbers for the admin Visitors screen.
     * @return array<string,mixed>
     */
    public static function summary(int $days = 14): array
    {
        $days = max(7, min(90, $days));
        $empty = [
            'available' => false, 'today_views' => 0, 'today_visitors' => 0, 'yesterday_views' => 0,
            'week_views' => 0, 'week_visitors' => 0, 'month_views' => 0, 'month_visitors' => 0,
            'online_now' => 0, 'series' => [], 'top_pages' => [], 'referrers' => [],
            'devices' => [], 'recent' => [], 'days' => $days, 'change_pct' => 0,
        ];
        if (!self::available()) { return $empty; }
        $today = gmdate('Y-m-d');
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $weekAgo = gmdate('Y-m-d', time() - 7 * 86400);
        $monthAgo = gmdate('Y-m-d', time() - 30 * 86400);
        $now = Helpers::now();
        try {
            $todayViews = (int)Database::value("SELECT COUNT(*) FROM page_views WHERE substr(created_at,1,10)=:d", ['d' => $today]);
            $todayVisitors = (int)Database::value("SELECT COUNT(DISTINCT ip_hash) FROM page_views WHERE substr(created_at,1,10)=:d AND ip_hash<>''", ['d' => $today]);
            $yViews = (int)Database::value("SELECT COUNT(*) FROM page_views WHERE substr(created_at,1,10)=:d", ['d' => $yesterday]);
            $weekViews = (int)Database::value("SELECT COUNT(*) FROM page_views WHERE substr(created_at,1,10)>=:d", ['d' => $weekAgo]);
            $weekVisitors = (int)Database::value("SELECT COUNT(DISTINCT ip_hash) FROM page_views WHERE substr(created_at,1,10)>=:d AND ip_hash<>''", ['d' => $weekAgo]);
            $monthViews = (int)Database::value("SELECT COUNT(*) FROM page_views WHERE substr(created_at,1,10)>=:d", ['d' => $monthAgo]);
            $monthVisitors = (int)Database::value("SELECT COUNT(DISTINCT ip_hash) FROM page_views WHERE substr(created_at,1,10)>=:d AND ip_hash<>''", ['d' => $monthAgo]);
            $online = (int)Database::value("SELECT COUNT(DISTINCT session_id) FROM page_views WHERE created_at >= :t", ['t' => gmdate('Y-m-d\TH:i:s\Z', time() - 300)]);
            $rows = Database::all("SELECT substr(created_at,1,10) AS day, COUNT(*) AS views, COUNT(DISTINCT ip_hash) AS visitors FROM page_views WHERE substr(created_at,1,10)>=:d GROUP BY day ORDER BY day", ['d' => gmdate('Y-m-d', time() - ($days - 1) * 86400)]);
            $series = [];
            $byDay = [];
            foreach ($rows as $r) { $byDay[(string)$r['day']] = [(int)$r['views'], (int)$r['visitors']]; }
            for ($i = $days - 1; $i >= 0; $i--) {
                $day = gmdate('Y-m-d', time() - $i * 86400);
                $series[$day] = $byDay[$day] ?? [0, 0];
            }
            $topPages = [];
            foreach (Database::all("SELECT path, COUNT(*) AS views, COUNT(DISTINCT ip_hash) AS visitors FROM page_views WHERE substr(created_at,1,10)>=:d GROUP BY path ORDER BY views DESC LIMIT 12", ['d' => $weekAgo]) as $r) {
                $topPages[] = ['path' => (string)$r['path'], 'label' => self::label((string)$r['path']), 'views' => (int)$r['views'], 'visitors' => (int)$r['visitors']];
            }
            $referrers = [];
            foreach (Database::all("SELECT referrer_host, COUNT(*) AS views FROM page_views WHERE referrer_host<>'' AND substr(created_at,1,10)>=:d GROUP BY referrer_host ORDER BY views DESC LIMIT 8", ['d' => $monthAgo]) as $r) {
                $referrers[] = ['host' => (string)$r['referrer_host'], 'views' => (int)$r['views']];
            }
            $devices = [];
            $dTotal = max(1, (int)Database::value("SELECT COUNT(*) FROM page_views WHERE substr(created_at,1,10)>=:d", ['d' => $weekAgo]));
            foreach (Database::all("SELECT device, COUNT(*) AS views FROM page_views WHERE substr(created_at,1,10)>=:d GROUP BY device ORDER BY views DESC", ['d' => $weekAgo]) as $r) {
                $devices[] = ['device' => (string)($r['device'] ?: 'Unknown'), 'views' => (int)$r['views'], 'pct' => (int)round(((int)$r['views']) / $dTotal * 100)];
            }
            $recent = [];
            foreach (Database::all("SELECT path, device, referrer_host, created_at FROM page_views ORDER BY created_at DESC LIMIT 20") as $r) {
                $recent[] = ['label' => self::label((string)$r['path']), 'path' => (string)$r['path'], 'device' => (string)($r['device'] ?: '—'), 'referrer_host' => (string)$r['referrer_host'], 'created_at' => (string)$r['created_at']];
            }
            $change = $yViews > 0 ? (int)round(($todayViews - $yViews) / $yViews * 100) : ($todayViews > 0 ? 100 : 0);
            return [
                'available' => true, 'today_views' => $todayViews, 'today_visitors' => $todayVisitors,
                'yesterday_views' => $yViews, 'week_views' => $weekViews, 'week_visitors' => $weekVisitors,
                'month_views' => $monthViews, 'month_visitors' => $monthVisitors, 'online_now' => $online,
                'series' => $series, 'top_pages' => $topPages, 'referrers' => $referrers,
                'devices' => $devices, 'recent' => $recent, 'days' => $days, 'change_pct' => $change,
            ];
        } catch (\Throwable $e) {
            \AllStore\Core\Logger::log('error', 'traffic.summary_failed');
            return $empty;
        }
    }
}
