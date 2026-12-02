<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Config;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;
use AllStore\Core\Security;

/**
 * Time-based one-time passwords (RFC 6238) for administrator accounts.
 *
 * Deliberately dependency-free: no SMS gateway, no third-party API, no composer
 * package. The shared secret is generated here, shown once, and stored encrypted
 * with a key derived from APP_KEY, so a database leak alone does not let anyone
 * mint valid codes. Works with Google Authenticator, Microsoft Authenticator,
 * Authy, 1Password, Bitwarden and any other TOTP client.
 */
final class TwoFactorService
{
    private const DIGITS = 6;
    private const PERIOD = 30;
    private const SECRET_BYTES = 20;           // 160-bit secret, RFC 4226 recommendation
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_COUNT = 10;
    private const PENDING_TTL = 900;           // 15 minutes to finish setup

    /* ------------------------------------------------------------- storage */

    private static function userKey(string $userId): string
    {
        return 'twofa.user.' . self::fingerprint($userId);
    }

    private static function pendingKey(string $userId): string
    {
        return 'twofa.pending.' . self::fingerprint($userId);
    }

    /** Ids never appear in setting keys in clear text. */
    private static function fingerprint(string $userId): string
    {
        return substr(hash_hmac('sha256', $userId, (string)Config::secretKey()), 0, 24);
    }

    private static function read(string $key): array
    {
        $raw = (string)Helpers::setting($key, '');
        if ($raw === '') { return []; }
        $json = self::decrypt($raw);
        if ($json === '') { return []; }
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    private static function write(string $key, array $data): void
    {
        Helpers::setSetting($key, self::encrypt((string)json_encode($data)), 'security');
    }

    private static function forget(string $key): void
    {
        try { Database::exec('DELETE FROM settings WHERE key=:k', ['k' => $key]); } catch (\Throwable) {}
    }

    /* ---------------------------------------------------------- encryption */

    private static function key(): string
    {
        return hash_hmac('sha256', 'allstore-2fa-v1', (string)Config::secretKey(), true);
    }

    private static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) { throw new \RuntimeException('Could not protect the 2FA secret.'); }
        return 'v1.' . base64_encode($iv) . '.' . base64_encode($tag) . '.' . base64_encode($ct);
    }

    private static function decrypt(string $cipher): string
    {
        $parts = explode('.', $cipher);
        if (count($parts) !== 4 || $parts[0] !== 'v1') { return ''; }
        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $ct = base64_decode($parts[3], true);
        if ($iv === false || $tag === false || $ct === false) { return ''; }
        $out = openssl_decrypt($ct, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $out === false ? '' : $out;
    }

    /* --------------------------------------------------------------- state */

    public static function isEnabled(string $userId): bool
    {
        $row = self::read(self::userKey($userId));
        return !empty($row['secret']);
    }

    public static function status(string $userId): array
    {
        $row = self::read(self::userKey($userId));
        return [
            'enabled' => !empty($row['secret']),
            'enabled_at' => (string)($row['enabled_at'] ?? ''),
            'recovery_left' => is_array($row['recovery'] ?? null) ? count($row['recovery']) : 0,
        ];
    }

    /* ------------------------------------------------------------ enrolment */

    /**
     * Create (or refresh) a pending secret. Nothing is enforced until the admin
     * proves they can read a code from their authenticator.
     */
    public static function beginEnrollment(string $userId, string $accountEmail): array
    {
        $secret = self::randomSecret();
        self::write(self::pendingKey($userId), [
            'secret' => $secret,
            'created_at' => time(),
            'email' => $accountEmail,
        ]);
        return [
            'secret' => $secret,
            'otpauth' => self::otpauthUri($secret, $accountEmail),
            'secret_pretty' => trim(chunk_split($secret, 4, ' ')),
        ];
    }

    public static function pendingSecret(string $userId): string
    {
        $row = self::read(self::pendingKey($userId));
        if (empty($row['secret'])) { return ''; }
        if ((int)($row['created_at'] ?? 0) + self::PENDING_TTL < time()) {
            self::forget(self::pendingKey($userId));
            return '';
        }
        return (string)$row['secret'];
    }

    /** Confirm the pending secret with a live code, then switch 2FA on. */
    public static function enable(string $userId, string $code): array
    {
        $secret = self::pendingSecret($userId);
        if ($secret === '') { return ['ok' => false, 'message' => 'Your setup expired. Start again.']; }
        if (!self::verifyCode($secret, $code)) { return ['ok' => false, 'message' => 'That code did not match. Check your authenticator and try again.']; }
        $codes = self::newRecoveryCodes();
        self::write(self::userKey($userId), [
            'secret' => $secret,
            'enabled_at' => Helpers::now(),
            'recovery' => $codes['hash'],
        ]);
        self::forget(self::pendingKey($userId));
        Logger::audit('admin.twofa_enabled', 'profiles', $userId);
        return ['ok' => true, 'message' => 'Two-factor authentication is now on.', 'recovery' => $codes['plain']];
    }

    public static function disable(string $userId, string $password, string $code): array
    {
        if (!self::isEnabled($userId)) { return ['ok' => false, 'message' => 'Two-factor authentication is already off.']; }
        $row = self::read(self::userKey($userId));
        $hash = '';
        try { $hash = (string)Database::value('SELECT password_hash FROM profiles WHERE id=:id', ['id' => $userId]); } catch (\Throwable) {}
        if ($hash === '' || !password_verify($password, $hash)) {
            return ['ok' => false, 'message' => 'Your password did not match.'];
        }
        if (!self::verifyCode((string)$row['secret'], $code) && !self::consumeRecovery($row, $code)) {
            return ['ok' => false, 'message' => 'Enter the current 6-digit code (or one unused recovery code).'];
        }
        self::forget(self::userKey($userId));
        self::forget(self::pendingKey($userId));
        Logger::audit('admin.twofa_disabled', 'profiles', $userId);
        return ['ok' => true, 'message' => 'Two-factor authentication has been turned off.'];
    }

    /** Replace the recovery codes (requires a valid code from the app). */
    public static function regenerateRecovery(string $userId, string $code): array
    {
        $row = self::read(self::userKey($userId));
        if (empty($row['secret'])) { return ['ok' => false, 'message' => 'Two-factor authentication is not on.']; }
        if (!self::verifyCode((string)$row['secret'], $code)) { return ['ok' => false, 'message' => 'That code did not match.']; }
        $codes = self::newRecoveryCodes();
        $row['recovery'] = $codes['hash'];
        self::write(self::userKey($userId), $row);
        Logger::audit('admin.twofa_recovery_regenerated', 'profiles', $userId);
        return ['ok' => true, 'message' => 'New recovery codes generated.', 'recovery' => $codes['plain']];
    }

    /* ------------------------------------------------------------ sign in */

    /**
     * Validate a code during sign-in. Accepts a TOTP code or one unused
     * recovery code (which is then burned).
     */
    public static function verifyLogin(string $userId, string $code): bool
    {
        $row = self::read(self::userKey($userId));
        if (empty($row['secret'])) { return true; }   // nothing to check
        $code = preg_replace('/[^0-9A-Za-z\-]/', '', $code) ?? '';
        if (self::verifyCode((string)$row['secret'], $code)) { return true; }
        if (self::consumeRecovery($row, $code)) {
            self::write(self::userKey($userId), $row);
            Logger::log('warning', 'admin.twofa_recovery_used', ['user' => substr(hash('sha256', $userId), 0, 12)]);
            Logger::audit('admin.twofa_recovery_used', 'profiles', $userId);
            return true;
        }
        return false;
    }

    /** One normalisation for both storing and checking recovery codes. */
    private static function normalizeRecovery(string $code): string
    {
        return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $code) ?? '');
    }

    private static function consumeRecovery(array &$row, string $code): bool
    {
        $clean = self::normalizeRecovery($code);
        if (strlen($clean) < 8 || empty($row['recovery']) || !is_array($row['recovery'])) { return false; }
        $hash = hash('sha256', $clean);
        foreach ($row['recovery'] as $i => $stored) {
            if (is_string($stored) && hash_equals($stored, $hash)) {
                unset($row['recovery'][$i]);
                $row['recovery'] = array_values($row['recovery']);
                return true;
            }
        }
        return false;
    }

    /* --------------------------------------------------------------- codes */

    public static function verifyCode(string $secret, string $code, int $drift = 1): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS) { return false; }
        $time = time();
        for ($i = -$drift; $i <= $drift; $i++) {
            if (hash_equals(self::codeAt($secret, intdiv($time, self::PERIOD) + $i), $code)) { return true; }
        }
        return false;
    }

    private static function codeAt(string $secret, int $counter): string
    {
        $key = self::base32Decode($secret);
        if ($key === '') { return ''; }
        $bin = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);
        return str_pad((string)($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function otpauthUri(string $secret, string $account): string
    {
        $issuer = (string)Config::get('app.name', 'AllStore');
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /* ------------------------------------------------------------- helpers */

    private static function randomSecret(): string
    {
        return self::base32Encode(random_bytes(self::SECRET_BYTES));
    }

    private static function newRecoveryCodes(): array
    {
        $plain = [];
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));   // 10 hex chars
            $plain[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
        }
        return ['plain' => $plain, 'hash' => array_map(static fn($c) => hash('sha256', self::normalizeRecovery($c)), $plain)];
    }

    private static function base32Encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $byte) { $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT); }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= self::ALPHABET[bindec($chunk)];
        }
        return $out;
    }

    private static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32) ?? '');
        if ($b32 === '') { return ''; }
        $bits = '';
        foreach (str_split($b32) as $char) {
            $idx = strpos(self::ALPHABET, $char);
            if ($idx === false) { return ''; }
            $bits .= str_pad(decbin($idx), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) { $out .= chr(bindec($byte)); }
        }
        return $out;
    }

    /** Attempt budget for the code form (per IP and per account). */
    public static function throttle(string $userId): bool
    {
        $ipBucket = '2fa:ip:' . Request::ip();
        if (!Security::rateLimit($ipBucket, 10, 600)) { return false; }
        $acctBucket = '2fa:acct:' . substr(hash_hmac('sha256', $userId, (string)Config::secretKey()), 0, 20);
        return Security::rateLimit($acctBucket, 6, 600);
    }
}
