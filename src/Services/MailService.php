<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Config;
use AllStore\Core\Http;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Security;

/**
 * Transactional email over HTTPS APIs (no SMTP extension needed on Vercel).
 *
 * Supported providers: brevo (default recommendation), resend, sendgrid, mailgun,
 * plus a "generic" JSON POST fallback. The provider is chosen with MAIL_
 * PROVIDER; when it is omitted the provider is inferred from MAIL_PROVIDER_URL.
 * With nothing configured, send() reports a clear "not configured" result and
 * NEVER fakes a successful delivery.
 */
final class MailService
{
    private const KNOWN = ['brevo', 'resend', 'sendgrid', 'mailgun', 'gmail', 'generic'];

    /** Active provider slug, or '' when email delivery is not configured. */
    public static function provider(): string
    {
        $explicit = strtolower(trim((string)Config::get('mail.provider')));
        if ($explicit !== '') {
            return in_array($explicit, self::KNOWN, true) ? $explicit : 'generic';
        }
        $url = strtolower(trim((string)Config::get('mail.url')));
        if ($url === '') { return ''; }
        if (str_contains($url, 'script.google.com') || str_contains($url, 'script.googleusercontent.com')) { return 'gmail'; }
        foreach (['brevo', 'resend', 'sendgrid', 'mailgun'] as $slug) {
            if (str_contains($url, $slug)) { return $slug; }
        }
        return 'generic';
    }

    public static function providerLabel(): string
    {
        return match (self::provider()) {
            'brevo' => 'Brevo',
            'resend' => 'Resend',
            'sendgrid' => 'SendGrid',
            'mailgun' => 'Mailgun',
            'gmail' => 'Gmail bridge (Apps Script)',
            'generic' => 'Custom JSON provider',
            default => 'Not configured',
        };
    }

    public static function fromAddress(): string { return trim((string)Config::get('mail.from')); }

    public static function fromName(): string { return trim((string)Config::get('mail.name')) ?: 'AllStore'; }

    public static function configured(): bool
    {
        return self::fromAddress() !== ''
            && (string)Config::get('mail.key') !== ''
            && self::provider() !== ''
            && self::endpoint() !== '';
    }

    /** Endpoint for the active provider, honouring an explicit override. */
    private static function endpoint(): string
    {
        $override = trim((string)Config::get('mail.url'));
        if (self::provider() === 'generic') { return $override; }
        $default = match (self::provider()) {
            'brevo' => 'https://api.brevo.com/v3/smtp/email',
            'gmail' => '',
            'resend' => 'https://api.resend.com/emails',
            'sendgrid' => 'https://api.sendgrid.com/v3/mail/send',
            'mailgun' => 'https://api.mailgun.net/v3/{domain}/messages',
            default => '',
        };
        if (self::provider() === 'gmail') { return $override; }
        if ($override !== '') {
            if (self::provider() === 'mailgun') {
                $domain = trim((string)\AllStore\Core\Env::get('MAIL_DOMAIN', '') ?: '');
                if ($domain === '' && preg_match('#mailgun\.net/v3/([^/?]+)#i', $override, $m) === 1) { $domain = $m[1]; }
                return str_replace('{domain}', rawurlencode($domain), $override);
            }
            return $override;
        }
        if (self::provider() === 'mailgun') {
            $domain = trim((string)\AllStore\Core\Env::get('MAIL_DOMAIN', '') ?: '');
            return $domain === '' ? '' : str_replace('{domain}', rawurlencode($domain), $default);
        }
        return $default;
    }

    /** Human readable status for admin screens: never includes the API key. */
    public static function status(): array
    {
        return [
            'configured' => self::configured(),
            'provider' => self::providerLabel(),
            'from' => self::fromAddress(),
            'missing' => array_values(array_filter([
                self::provider() === '' ? 'MAIL_PROVIDER' : null,
                (string)Config::get('mail.key') === '' ? 'MAIL_API_KEY' : null,
                self::fromAddress() === '' ? 'MAIL_FROM_ADDRESS' : null,
                self::provider() !== '' && self::endpoint() === ''
                    ? (self::provider() === 'mailgun' ? 'MAIL_DOMAIN' : 'MAIL_PROVIDER_URL') : null,
            ])),
        ];
    }

    /** Plain text -> simple, escaping-safe HTML part. */
    public static function htmlBody(string $text): string
    {
        $safe = Helpers::e($text);
        $safe = preg_replace('/\n{2,}/', '</p><p style="margin:0 0 12px">', $safe) ?? $safe;
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#1a1a1a">'
            . '<p style="margin:0 0 12px">' . nl2br($safe) . '</p>'
            . '<p style="margin:18px 0 0;font-size:12px;color:#666">' . Helpers::e(self::fromName()) . '</p></div>';
    }

    /**
     * Sends a plain-text message. Returns ['ok'=>bool, 'reason'=>string].
     */
    public static function send(string $to, string $subject, string $text, ?string $html = null): array
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return ['ok' => false, 'reason' => 'Invalid recipient']; }
        if (!self::configured()) {
            Logger::log('info', 'mail.skipped_not_configured', ['subject' => mb_substr($subject, 0, 60)]);
            return ['ok' => false, 'reason' => 'Email delivery is not configured (MAIL_PROVIDER / MAIL_API_KEY / MAIL_FROM_ADDRESS).'];
        }
        $html ??= self::htmlBody($text);
        [$headers, $body] = self::buildRequest($to, $subject, $text, $html);
        // Google Apps Script web apps answer with a 302 to the JSON result, so the
        // bridge provider follows redirects and still inspects the body.
        [$status, $raw, $err] = self::provider() === 'gmail'
            ? self::postFollowing(self::endpoint(), $headers, $body)
            : Http::request('POST', self::endpoint(), $headers, $body);
        $bodyOk = !preg_match('/"ok"\s*:\s*false/i', $raw);
        if ($status >= 200 && $status < 300 && $bodyOk) { return ['ok' => true, 'reason' => '']; }
        if (self::provider() === 'gmail' && $status >= 300 && $status < 400) { $status = 502; }
        Logger::log('error', 'mail.provider_failed', [
            'provider' => self::provider(),
            'status' => $status,
            'detail' => mb_substr(Security::redact($raw . ' ' . $err), 0, 200),
        ]);
        return ['ok' => false, 'reason' => 'The email provider rejected the message (HTTP ' . $status . ').'];
    }

    /** Sends a diagnostic message so an administrator can prove delivery works. */
    public static function sendTest(string $to): array
    {
        $text = "This is a test message from " . self::fromName() . ".\n\n"
            . "If you can read this, password-reset links and order receipts will reach your customers.\n\n"
            . "Provider: " . self::providerLabel();
        return self::send($to, 'Email delivery test', $text);
    }

    /** POST that follows redirects; used by the Apps Script bridge. */
    private static function postFollowing(string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) { return [0, '', 'cURL extension unavailable']; }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'AllStore/1.0 (+server-side)',
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$status, $response === false ? '' : (string)$response, $err];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function buildRequest(string $to, string $subject, string $text, string $html): array
    {
        $key = (string)Config::get('mail.key');
        $from = self::fromAddress();
        $name = self::fromName();
        $json = ['Content-Type: application/json', 'Accept: application/json'];

        switch (self::provider()) {
            case 'gmail':
                // Posted to a Google Apps Script web app that sends through the
                // shop's own Gmail account. The shared secret travels in the body
                // because Apps Script cannot read custom auth headers.
                return [$json, Helpers::json([
                    'secret' => $key,
                    'to' => $to,
                    'subject' => $subject,
                    'text' => $text,
                    'html' => $html,
                    'from_name' => $name,
                    'from' => $from,
                ])];
            case 'brevo':
                return [array_merge($json, ['api-key: ' . $key]), Helpers::json([
                    'sender' => ['email' => $from, 'name' => $name],
                    'to' => [['email' => $to]],
                    'subject' => $subject,
                    'textContent' => $text,
                    'htmlContent' => $html,
                ])];
            case 'resend':
                return [array_merge($json, ['Authorization: Bearer ' . $key]), Helpers::json([
                    'from' => $name . ' <' . $from . '>',
                    'to' => [$to],
                    'subject' => $subject,
                    'text' => $text,
                    'html' => $html,
                ])];
            case 'sendgrid':
                return [array_merge($json, ['Authorization: Bearer ' . $key]), Helpers::json([
                    'personalizations' => [['to' => [['email' => $to]]]],
                    'from' => ['email' => $from, 'name' => $name],
                    'subject' => $subject,
                    'content' => [
                        ['type' => 'text/plain', 'value' => $text],
                        ['type' => 'text/html', 'value' => $html],
                    ],
                ])];
            case 'mailgun':
                return [
                    ['Authorization: Basic ' . base64_encode('api:' . $key), 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
                    http_build_query([
                        'from' => $name . ' <' . $from . '>',
                        'to' => $to,
                        'subject' => $subject,
                        'text' => $text,
                        'html' => $html,
                    ]),
                ];
            default:
                return [array_merge($json, ['Authorization: Bearer ' . $key]), Helpers::json([
                    'from' => ['address' => $from, 'name' => $name],
                    'to' => [['address' => $to]],
                    'subject' => $subject,
                    'text' => $text,
                    'html' => $html,
                ])];
        }
    }
}
