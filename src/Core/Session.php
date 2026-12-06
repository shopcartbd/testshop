<?php
declare(strict_types=1);
namespace AllStore\Core;

/**
 * Database-backed sessions. Native PHP sessions are file-based and therefore
 * unreliable on Vercel's read-only, ephemeral serverless filesystem. Only a
 * random opaque token is stored in the browser; its SHA-256 hash is stored in
 * the database, so a database leak cannot be replayed as a session cookie.
 */
final class Session
{
    private const COOKIE = 'as_session';
    private static array $data = [];
    private static string $token = '';
    private static string $id = '';
    private static string $csrf = '';
    private static bool $started = false;
    private static bool $dirty = false;
    /** False while the visitor still has no row in `sessions` (lazy creation). */
    private static bool $persisted = false;

    public static function start(): void
    {
        if (self::$started) { return; }
        self::$started = true;
        $raw = (string)($_COOKIE[self::COOKIE] ?? '');
        $row = null;
        if (preg_match('/^[a-f0-9]{64}$/', $raw)) {
            $hash = hash('sha256', $raw);
            // Anonymous sessions are read on every page view and only change when
            // something is stored in them, which forgets this entry. Signed-in
            // sessions are never memoised: a logout must take effect immediately.
            $row = Cache::get(self::cacheKey($hash), $cached);
            if (!$cached) {
                try {
                    $row = Database::first('SELECT * FROM sessions WHERE id=:id AND expires_at > :now', ['id'=>$hash,'now'=>Helpers::now()]);
                } catch (\Throwable $e) { Logger::log('error','session.read_failed'); }
                if (is_array($row)) {
                    // Signed-in sessions are always read fresh so a logout is instant.
                    if (empty($row['user_id'])) { Cache::set(self::cacheKey($hash), $row, 20); }
                } else {
                    // "This visitor has no session row yet" is remembered too: the
                    // vast majority of page views come from browsers that only
                    // ever browse, and each of those would otherwise cost a query.
                    Cache::set(self::cacheKey($hash), false, 300);
                }
            }
        }
        if ($row) {
            self::$token = $raw;
            self::$id = (string)$row['id'];
            self::$data = (array)Helpers::decode((string)$row['data'], []);
            self::$csrf = (string)$row['csrf_token'];
            self::$data['user_id'] = $row['user_id'] ?? null;
            self::$persisted = true;
        } else {
            // A visitor who has not signed in or filled a cart does not need a
            // database row: the identifier and the CSRF token are derived from
            // the cookie, so browsing costs no writes at all. The row is created
            // the moment something is actually stored (login, cart, flashes).
            self::$token = preg_match('/^[a-f0-9]{64}$/', $raw) === 1 ? $raw : Helpers::token(32);
            self::$id = hash('sha256', self::$token);
            self::$csrf = self::derivedCsrf(self::$token);
            self::$data = ['user_id' => null, 'checkout_idem' => null];
            self::$persisted = false;
            self::setCookie(self::$token);
            self::$dirty = false;
        }
        register_shutdown_function([self::class, 'save']);
    }

    /**
     * CSRF token for a session that has no database row yet. Both the page that
     * renders a form and the request that submits it derive the same value from
     * the cookie, so no storage is required. Once the row exists the stored
     * token replaces this one.
     */
    private static function cacheKey(string $sessionHash): string
    {
        return 'sess:' . $sessionHash;
    }

    private static function derivedCsrf(string $token): string
    {
        return substr(hash_hmac('sha256', 'csrf|' . $token, Config::secretKey()), 0, 48);
    }

    /** Create the database row on demand (first real write of the session). */
    private static function ensureRow(): void
    {
        if (self::$persisted) { return; }
        try {
            Database::insert('sessions', [
                'id'=>self::$id, 'user_id'=>self::$data['user_id'] ?? null, 'data'=>Helpers::json(self::$data),
                'csrf_token'=>self::$csrf, 'ip_address'=>Request::ip(), 'user_agent'=>Request::ua(),
                'created_at'=>Helpers::now(), 'last_activity'=>Helpers::now(),
                'expires_at'=>Helpers::fromOffset((int)Config::get('security.session_idle')),
            ]);
            self::$persisted = true;
        } catch (\Throwable $e) { Logger::exception($e); throw new AppException('Session storage unavailable.', 500); }
    }

    private static function setCookie(string $value): void
    {
        if (headers_sent()) { return; }
        setcookie(self::COOKIE, $value, [
            'expires' => 0, 'path' => '/', 'domain' => '',
            'secure' => Request::isHttps(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $value;
    }

    public static function save(): void
    {
        if (!self::$started || !self::$dirty || self::$id === '') { return; }
        try {
            if (!self::$persisted) { self::ensureRow(); self::$dirty = false; Cache::forget(self::cacheKey(self::$id)); return; }
            Database::exec('UPDATE sessions SET data=:d, user_id=:u, expires_at=:e, last_activity=:l WHERE id=:id', [
                'd'=>Helpers::json(self::$data), 'u'=>self::$data['user_id'] ?? null,
                'e'=>Helpers::fromOffset((int)Config::get('security.session_idle')),
                'l'=>Helpers::now(), 'id'=>self::$id,
            ]);
        } catch (\Throwable $e) { Logger::log('error','session.save_failed'); }
        Cache::forget(self::cacheKey(self::$id));
        self::$dirty = false;
    }

    public static function get(string $key, mixed $default = null): mixed { return self::$data[$key] ?? $default; }
    /**
     * Only a real change marks the session dirty. Reading flashes (which pulls
     * and clears them) happens on every page, and treating that as a write made
     * every page view into a session UPDATE — a full database round trip that
     * changed nothing.
     */
    public static function set(string $key, mixed $value): void
    {
        if (!array_key_exists($key, self::$data) || self::$data[$key] !== $value) {
            self::$data[$key] = $value;
            self::$dirty = true;
        }
    }
    public static function forget(string $key): void
    {
        if (array_key_exists($key, self::$data)) {
            unset(self::$data[$key]);
            self::$dirty = true;
        }
    }
    public static function pull(string $key, mixed $default = null): mixed
    {
        $v = self::get($key, $default); self::forget($key); return $v;
    }
    public static function flash(string $type, string $message): void
    {
        $f = (array)self::get('_flash', []);
        $f[] = ['type'=>$type,'message'=>$message];
        self::set('_flash', $f);
    }
    public static function flashes(): array { return (array)self::pull('_flash', []); }
    public static function id(): string { return self::$id; }
    public static function csrfToken(): string { return self::$csrf; }
    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . Helpers::e(self::$csrf) . '">';
    }
    public static function verifyCsrf(?string $token = null): bool
    {
        $token ??= Request::csrf();
        return $token !== '' && self::$csrf !== '' && Security::equals(self::$csrf, $token);
    }
    public static function requireCsrf(): void
    {
        if (!self::verifyCsrf()) {
            Logger::log('warning', 'csrf.rejected', ['path'=>Request::path()]);
            throw new AppException('Your session expired. Please refresh the page and try again.', 419);
        }
    }
    /** Rotate the session identifier after login / privilege change. */
    public static function regenerate(): void
    {
        $old = self::$id;
        $wasPersisted = self::$persisted;
        $data = self::$data;
        self::$token = Helpers::token(32);
        self::$id = hash('sha256', self::$token);
        self::$csrf = $wasPersisted ? Helpers::token(24) : self::derivedCsrf(self::$token);
        if (!$wasPersisted) {
            // Nothing to rotate in the database yet: keep the new identity in the
            // cookie and let the next write create the row.
            self::setCookie(self::$token);
            self::$dirty = true;
            return;
        }
        try {
            Database::insert('sessions', [
                'id'=>self::$id, 'user_id'=>$data['user_id'] ?? null, 'data'=>Helpers::json($data),
                'csrf_token'=>self::$csrf, 'ip_address'=>Request::ip(), 'user_agent'=>Request::ua(),
                'created_at'=>Helpers::now(), 'last_activity'=>Helpers::now(),
                'expires_at'=>Helpers::fromOffset((int)Config::get('security.session_idle')),
            ]);
            Database::delete('sessions', 'id=:id', ['id'=>$old]);
            Cache::forget(self::cacheKey($old));
        } catch (\Throwable $e) { Logger::exception($e); throw new AppException('Session storage unavailable.', 500); }
        self::setCookie(self::$token);
        self::$dirty = true;
    }
    public static function destroy(): void
    {
        if (self::$persisted) {
            try { Database::delete('sessions', 'id=:id', ['id'=>self::$id]); } catch (\Throwable) {}
        }
        Cache::forget(self::cacheKey(self::$id));
        self::$persisted = false;
        self::$data = []; self::$dirty = false;
        self::setCookie('');
        if (isset($_COOKIE[self::COOKIE])) { unset($_COOKIE[self::COOKIE]); }
    }
    public static function prune(): void
    {
        // A DELETE on every request adds a cross-region DB round trip. Run
        // housekeeping on a small random sample of requests instead.
        try {
            if (random_int(1, 200) !== 1) { return; }
            Database::delete('sessions', 'expires_at < :now', ['now'=>Helpers::now()]);
        } catch (\Throwable) {}
    }
}
