<?php
declare(strict_types=1);
namespace AllStore\Core;

final class Security
{
    public static function sendHeaders(): void
    {
        if (headers_sent()) { return; }
        $prod = Config::get('app.env') === 'production';
        header_remove('X-Powered-By');
        // The edge (vercel.json) already sends some of these. Duplicate values
        // ("DENY, DENY") confuse audits, so only add what is missing.
        $sent = [];
        foreach (headers_list() as $line) {
            $name = strtolower(trim(explode(':', $line, 2)[0] ?? ''));
            if ($name !== '') { $sent[$name] = true; }
        }
        $emit = static function (string $header) use ($sent): void {
            $name = strtolower(trim(explode(':', $header, 2)[0] ?? ''));
            if (isset($sent[$name])) { return; }
            header($header);
        };
        // vercel.json already sets these five for every route (including static
        // assets). Adding them again here produced "DENY, DENY" on the wire, so
        // the app layer only fills them in when the edge is not in front of it.
        // On Vercel the edge (vercel.json) plus the container's Caddy already set
        // every one of these. Emitting them again produced doubled values
        // ("same-origin, same-origin") on the wire, which breaks strict audits,
        // so the app layer only supplies them when it is the outermost server
        // (local php -S, a plain VPS, any non-Vercel host).
        $edgeHeaders = getenv('VERCEL') === '1';
        if (!$edgeHeaders) {
            $emit('X-Content-Type-Options: nosniff');
            $emit('Referrer-Policy: strict-origin-when-cross-origin');
            $emit('X-Frame-Options: DENY');
            $emit('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(self), usb=()');
            $emit('Cross-Origin-Opener-Policy: same-origin');
            $emit('Cross-Origin-Resource-Policy: same-site');
            $emit('X-Permitted-Cross-Domain-Policies: none');
            $emit('X-DNS-Prefetch-Control: off');
        }
        // Admin and account screens must never be indexed or cached by a proxy.
        if (preg_match('#^/(?:admin|account)(?:/|$)#', Request::path()) === 1) {
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            $emit('Cache-Control: private, no-store, max-age=0');
        } else {
            // Shop pages change the moment an owner edits a price or saves a
            // product, and a phone that keeps yesterday's HTML shows "৳0.00" or
            // "Out of stock" for a product that is fine. Revalidate every time.
            $emit('Cache-Control: private, no-cache, must-revalidate, max-age=0');
            $emit('Pragma: no-cache');
        }
        if ($prod && Request::isHttps() && !$edgeHeaders) {
            $emit('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
        // No unsafe-eval, no wildcard sources, no third-party scripts.
        // style-src allows inline styles only for dynamic widths/progress bars;
        // all JavaScript is loaded from same-origin files (no inline scripts).
        $csp = implode('; ', [
            "default-src 'self'", "base-uri 'self'", "object-src 'none'",
            "frame-ancestors 'none'", "form-action 'self'",
            "img-src 'self' blob: data: https:", "font-src 'self' data:",
            "style-src 'self' 'unsafe-inline'", "script-src 'self'",
            "connect-src 'self'", "worker-src 'none'", "manifest-src 'self'",
        ]);
        // Force HTTPS for subresources only when the request itself arrived over
        // TLS — adding it on plain HTTP would break local development.
        if (Request::isHttps()) { $csp .= "; upgrade-insecure-requests"; }
        header('Content-Security-Policy: ' . $csp);
        // Product and category pages are the ones people tap all the time and are
        // the slowest to appear on a 2G/3G phone. Handing the browser a rules file
        // lets it fetch those pages ahead of the tap, so the product opens instead
        // of showing the previous page for another five seconds. The rules live in
        // a .json file because inline scripts are forbidden by the CSP above.
        if (!preg_match('#^/(?:admin|account|api)#', Request::path())) {
            header('Speculation-Rules: "/speculation-rules"');
        }
    }

    public static function e(mixed $v): string { return Helpers::e($v); }

    /** Plain text only. Rich HTML from users/admins is intentionally NOT rendered. */
    public static function plain(string $s, int $max = 20000): string
    {
        $s = str_replace(["\0", "\r"], '', $s);
        return mb_substr(trim($s), 0, $max);
    }

    public static function equals(string $a, string $b): bool { return hash_equals($a, $b); }

    /**
     * Server-side fixed-window limiter backed by the database (works across lambdas).
     *
     * $failOpen is for cost/abuse guards only (the public traffic guard): when the
     * limiter's own table is missing — a fresh deploy whose schema has not been
     * migrated yet — closing every request with 429 turns a setup mistake into a
     * total outage. Sensitive callers (login, tickets, uploads) keep the default
     * fail-closed behaviour.
     */
    /**
     * File-backed fixed-window counter. Returns null when the local store is
     * unusable so the caller can fall back to the database. The lock makes the
     * read-modify-write atomic across PHP workers.
     */
    private static function localCounter(string $bucket, int $max, int $windowSeconds): ?bool
    {
        if (!Cache::enabled()) { return null; }
        $dir = Cache::dir() . '/rl';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return null; }
        $file = $dir . '/' . hash('sha256', $bucket) . '.json';
        $fh = @fopen($file, 'c+');
        if (!is_resource($fh)) { return null; }
        try {
            if (!flock($fh, LOCK_EX)) { return null; }
            $raw = stream_get_contents($fh);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $now = time();
            $start = is_array($state) ? (int)($state['start'] ?? 0) : 0;
            $hits = is_array($state) ? (int)($state['hits'] ?? 0) : 0;
            if ($start <= 0 || $now - $start >= $windowSeconds) { $start = $now; $hits = 0; }
            $hits++;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)json_encode(['start'=>$start,'hits'=>$hits,'t'=>$now]));
            fflush($fh);
            return $hits <= $max;
        } catch (\Throwable $e) {
            return null;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Forget a bucket's counter (used after a successful sign-in so the next
     * attempt starts from zero instead of creeping toward a lockout).
     */
    public static function clearRateLimit(string $bucket): void
    {
        $bucket = substr(preg_replace('/[^a-zA-Z0-9:._\-]/', '', $bucket), 0, 180);
        if (Cache::enabled()) {
            $file = Cache::dir() . '/rl/' . hash('sha256', $bucket) . '.json';
            if (is_file($file)) { @unlink($file); }
        }
        try { Database::delete('rate_limits', 'bucket=:b', ['b' => $bucket]); }
        catch (\Throwable $e) { /* the file counter is already gone; nothing else to do */ }
    }

    public static function rateLimit(string $bucket, int $max, int $windowSeconds, bool $failOpen = false): bool
    {
        $bucket = substr(preg_replace('/[^a-zA-Z0-9:._\-]/', '', $bucket), 0, 180);
        // Counters live in a local file: a remote database write per request
        // would cost a full round trip on every single page view. The database
        // path stays as the fallback (read-only filesystem, or a future
        // multi-instance deployment).
        $local = self::localCounter($bucket, $max, $windowSeconds);
        if ($local !== null) {
            if (!$local) { Logger::log('warning', 'rate.limit.exceeded', ['bucket'=>$bucket]); }
            return $local;
        }
        $now = time();
        $windowStart = gmdate('c', $now);
        $cutoff = gmdate('c', $now - $windowSeconds);
        $stamp = Helpers::now();
        try {
            // Atomic read-modify-write in one round trip. Both PostgreSQL and
            // SQLite support INSERT ... ON CONFLICT ... RETURNING.
            $row = Database::first("INSERT INTO rate_limits(bucket,hits,window_start,updated_at)
                VALUES(:b,1,:w,:t)
                ON CONFLICT(bucket) DO UPDATE SET
                  hits = CASE WHEN rate_limits.window_start <= :cutoff THEN 1 ELSE rate_limits.hits + 1 END,
                  window_start = CASE WHEN rate_limits.window_start <= :cutoff THEN :w2 ELSE rate_limits.window_start END,
                  updated_at = :t2
                RETURNING hits",
                ['b'=>$bucket,'w'=>$windowStart,'t'=>$stamp,'cutoff'=>$cutoff,'w2'=>$windowStart,'t2'=>$stamp]);
            $hits = (int)($row['hits'] ?? 1);
            if ($hits > $max) { Logger::log('warning', 'rate.limit.exceeded', ['bucket'=>$bucket]); return false; }
            return true;
        } catch (\Throwable $e) {
            Logger::log('error', 'rate.limit.backend_failure', ['bucket'=>$bucket, 'fail_open'=>$failOpen]);
            // Cost guards keep serving; security limits still fail closed.
            return $failOpen;
        }
    }

    /**
     * Always-on traffic guard for public clients.
     *
     * Why: this app runs as a container on a free tier where every moment an
     * instance is awake is billed as provisioned memory. A crawler or scraper
     * hitting a few hundred URLs keeps that instance awake all day. The limits
     * here are deliberately generous for humans (a full visit is ~25 requests)
     * and are skipped entirely for loopback/private clients so local tests and
     * health probes are never affected.
     *
     * Returns without touching the response when the client is inside its
     * budget; otherwise emits a tiny 429 and ends the request before any page
     * is rendered (no session write, no template, no queries beyond the
     * limiter itself).
     */
    public static function throttleTraffic(): void
    {
        if (PHP_SAPI === 'cli' || !Config::get('security.traffic_limit')) { return; }
        $ip = Request::ip();
        if (Request::isPrivateIp($ip)) { return; }
        $path = Request::path();
        if (str_starts_with($path, '/api/')) { return; } // API routes carry their own limits
        $isAdmin = preg_match('#^/(?:admin|account)(?:/|$)#', $path) === 1;
        $max = $isAdmin
            ? (int)Config::get('security.traffic_admin_max')
            : (int)Config::get('security.traffic_max');
        $window = (int)Config::get('security.traffic_window');
        $bucket = ($isAdmin ? 'traffic.admin:' : 'traffic.site:') . $ip;
        if (self::rateLimit($bucket, $max, $window, true)) { return; }
        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: ' . $window);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo "Too many requests. Please wait a few minutes and try again.\n";
        exit;
    }

    /** Validate an uploaded file. Returns [safeRelativeName, mime] or throws. */
    /**
     * @param array<string,string> $extraTypes extra mime => extension pairs a
     *        caller can accept when it converts the file itself (Cloudinary
     *        converts HEIC/HEIF phone photos to JPEG on delivery).
     */
    public static function validateUpload(array $file, bool $allowPdf = false, array $extraTypes = []): array
    {
        if (!isset($file['error']) || is_array($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new AppException('The file could not be uploaded.', 400);
        }
        $max = 5 * 1024 * 1024;
        if (($file['size'] ?? 0) < 1 || ($file['size'] ?? 0) > $max) {
            throw new AppException('File must be between 1 byte and 5 MB.', 400);
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) { throw new AppException('Invalid upload source.', 400); }
        $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
        if ($allowPdf) { $allowed['application/pdf'] = 'pdf'; }
        foreach ($extraTypes as $type => $ext) {
            if (preg_match('#^image/[a-z0-9.\-]+$#', (string)$type) && preg_match('#^[a-z0-9]{2,5}$#', (string)$ext)) {
                $allowed[(string)$type] = (string)$ext;
            }
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmp);
        if (!isset($allowed[$mime])) { throw new AppException('Only JPEG, PNG, WebP or GIF images are allowed. On iPhone, set Camera → Formats → Most Compatible, or pick a photo from the gallery.', 400); }
        if ($mime !== 'application/pdf' && !in_array($mime, ['image/heic','image/heif'], true)) {
            $info = @getimagesize($tmp);
            if ($info === false) { throw new AppException('The file is not a valid image.', 400); }
        }
        $ext = $allowed[$mime];
        $name = gmdate('Y/m/') . Helpers::token(16) . '.' . $ext;
        return [$name, $mime];
    }

    public static function redact(string $msg): string
    {
        $msg = preg_replace('/(password|passwd|pwd|secret|token|api[_-]?key|authorization|bearer)\s*[:=]\s*[^\s,;"\']+/i', '$1=[REDACTED]', $msg) ?? $msg;
        $msg = preg_replace('/eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]+/', '[REDACTED_JWT]', $msg) ?? $msg;
        return mb_substr($msg, 0, 2000);
    }
}
