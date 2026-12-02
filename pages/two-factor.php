<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Session;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Services\TwoFactorService;

Response::noCache();
if (Auth::check()) { Response::redirect(Auth::isAdmin() ? '/admin' : '/account'); }
$pending = Auth::pendingTwoFactor();
if ($pending === null) {
    Session::flash('info', 'Please sign in again.');
    Response::redirect('/login');
}

$error = '';
$next = (string)Session::get('twofa_pending_next', '');
if (!str_starts_with($next, '/') || str_starts_with($next, '//')) { $next = ''; }

if (Request::isPost()) {
    Session::requireCsrf();
    if (Request::str('action', '') === 'cancel') {
        Auth::clearTwoFactor();
        Response::redirect($pending['admin'] ? '/admin/login' : '/login');
    }
    $code = (string)Request::input('code', '');
    if (!TwoFactorService::throttle((string)$pending['user_id'])) {
        $error = 'Too many attempts. Please wait a few minutes and sign in again.';
    } elseif (TwoFactorService::verifyLogin((string)$pending['user_id'], $code)) {
        $wasAdmin = (bool)($pending['admin'] ?? false);
        if (Auth::completeTwoFactor()) {
            Response::redirect($next !== '' ? $next : Auth::twoFactorNext($wasAdmin));
        }
        $error = 'Your session expired. Please sign in again.';
    } else {
        \AllStore\Core\Logger::log('warning', 'auth.twofa_failed', ['admin' => (bool)($pending['admin'] ?? false)]);
        $error = 'That code is not valid. Codes change every 30 seconds — try the current one.';
    }
}

$page = ['title' => 'Two-step verification · AllStore', 'description' => 'Confirm your sign-in with an authenticator code.', 'noindex' => true, 'body_class' => 'page-auth'];
require APP_ROOT . '/includes/header.php';
echo '<section class="section"><div class="container"><div class="auth-wrap" style="grid-template-columns:minmax(0,1fr)"><div class="auth-panel" style="max-width:520px;margin-inline:auto">';
echo '<span class="eyebrow">Two-step verification</span>';
echo '<h1 style="margin-top:8px">Enter your code</h1>';
echo '<p class="text-muted" style="font-size:13px;margin-bottom:var(--sp-5)">Open your authenticator app (Google Authenticator, Microsoft Authenticator, Authy, 1Password…) and enter the 6-digit code for this store. You can also use one of your saved recovery codes.</p>';
if ($error !== '') { echo alert_box('error', $error); }
echo '<form method="post">' . Session::csrfField();
echo '<div class="field"><label for="code">6-digit code or recovery code</label><input class="input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="14" placeholder="123456" style="letter-spacing:.35em;font-size:19px;text-align:center"></div>';
echo '<button class="btn btn-primary btn-block btn-lg" type="submit">Verify &amp; sign in ' . icon('arrow-right', 16) . '</button></form>';
echo '<form method="post" style="margin-top:10px">' . Session::csrfField() . '<input type="hidden" name="action" value="cancel"><button class="btn btn-ghost btn-block" type="submit">Cancel and go back</button></form>';
echo '<p class="field-hint" style="margin-top:var(--sp-4)">Lost your phone? Use a recovery code — each one works only once.</p>';
echo '</div></div></div></section>';
require APP_ROOT . '/includes/footer.php';
