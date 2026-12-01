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
    private const KNOWN = ['brevo', 'resend', 'sendgrid', 'mailgun', 'generic'];

    /** Active provider slug, or '' when email delivery is not configured. */
    public static function provider(): string
    {
        $explicit = strtolower(trim((string)Config::get('mail.provider')));
        if ($explicit !== '') {
            return in_array($explicit, self::KNOWN, true) ? $explicit : 'generic';
        }
        $url = strtolower(trim((string)Config::get('mail.url')));
        if ($url === '') { return ''; }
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
            'resend' => 'https://api.resend.com/emails',
            'sendgrid' => 'https://api.sendgrid.com/v3/mail/send',
            'mailgun' => 'https://api.mailgun.net/v3/{domain}/messages',
            default => '',
        };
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
        [$status, $raw, $err] = Http::request('POST', self::endpoint(), $headers, $body);
        if ($status >= 200 && $status < 300) { return ['ok' => true, 'reason' => '']; }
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

    /** @return array{0: list<string>, 1: string} */
    private static function buildRequest(string $to, string $subject, string $text, string $html): array
    {
        $key = (string)Config::get('mail.key');
        $from = self::fromAddress();
        $name = self::fromName();
        $json = ['Content-Type: application/json', 'Accept: application/json'];

        switch (self::provider()) {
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
