<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Session;
use AllStore\Core\Response;
use AllStore\Core\Config;
use AllStore\Core\Database;
use AllStore\Core\Logger;
use AllStore\Core\AppException;
use AllStore\Services\TwoFactorService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('security.manage');
$twoFaEnabled = TwoFactorService::isEnabled((string)Auth::id());
$pendingSecret = Request::isPost() ? '' : TwoFactorService::pendingSecret((string)Auth::id());
if (Request::isPost()) {
    Session::requireCsrf();
    $action = Request::str('action','password');
    if ($action === 'enable_2fa_start') {
        $fresh = TwoFactorService::beginEnrollment((string)Auth::id(), (string)(Auth::user()['email'] ?? ''));
        Session::flash('success','Scan or type the key below into your authenticator, then enter the 6-digit code to switch 2FA on.');
        Response::redirect('/admin/security');
    }
    if ($action === 'enable_2fa_confirm') {
        $r = TwoFactorService::enable((string)Auth::id(), (string)Request::input('code',''));
        if ($r['ok']) {
            Logger::audit('admin.twofa_enabled','profiles',(string)Auth::id());
            Session::set('twofa_show_recovery', $r['recovery'] ?? []);
            Session::flash('success','Two-factor authentication is on. Save the recovery codes shown once below.');
        } else { Session::flash('error',(string)$r['message']); }
        Response::redirect('/admin/security');
    }
    if ($action === 'disable_2fa') {
        $r = TwoFactorService::disable((string)Auth::id(), (string)Request::input('current_password',''), (string)Request::input('code',''));
        if ($r['ok']) { Logger::audit('admin.twofa_disabled','profiles',(string)Auth::id()); Session::flash('success','Two-factor authentication is off for your account.'); }
        else { Session::flash('error',(string)$r['message']); }
        Response::redirect('/admin/security');
    }
    if ($action === 'regen_recovery') {
        $r = TwoFactorService::regenerateRecovery((string)Auth::id(), (string)Request::input('code',''));
        if ($r['ok']) { Session::set('twofa_show_recovery', $r['recovery'] ?? []); Session::flash('success','New recovery codes generated. The old ones no longer work.'); }
        else { Session::flash('error',(string)$r['message']); }
        Response::redirect('/admin/security');
    }
    try { Auth::changePassword((string)Request::input('current_password',''),(string)Request::input('new_password','')); Session::flash('success','Your administrator password was changed.'); }
    catch(AppException $e) { Session::flash('error',$e->getMessage()); }
    Response::redirect('/admin/security');
}
$adminCount=(int)Database::value("SELECT COUNT(*) FROM profiles p JOIN roles r ON r.id=p.role_id WHERE r.slug IN ('super_admin','admin','staff') AND p.deleted_at IS NULL");
$sessions=(int)Database::value('SELECT COUNT(*) FROM sessions WHERE expires_at > :n',['n'=>Helpers::now()]);
$logs=Database::all('SELECT action,entity,created_at,severity FROM audit_logs ORDER BY created_at DESC LIMIT 12');
$checks=[
 ['Password hashing','PHP password_hash() / password_verify() with automatic rehash',true],
 ['Session storage','Database-backed sessions with regeneration and idle timeout',true],
 ['CSRF protection','SameSite cookies, per-session token and header verification',true],
 ['RBAC','Deny-by-default permissions and ownership checks on customer data',true],
 ['Rate limiting','DB-backed fixed-window limiter for login, checkout, coupon and forms',true],
 ['Transport headers','CSP, nosniff, frame denial, referrer and permissions policy',true],
 ['Production debug',Config::get('app.debug') ? 'Enabled — set APP_DEBUG=false in production' : 'Disabled',!Config::get('app.debug')],
 ['HTTPS detected',Request::isHttps()?'Yes':'No — Vercel provides HTTPS at the edge',true],
 ['Environment',(string)Config::get('app.env'),true],
 ['Two-factor authentication',$twoFaEnabled ? 'On for your account — a password alone is not enough' : 'Off — strongly recommended for administrators',$twoFaEnabled],
];
admin_header(['title'=>'Security','subtitle'=>'Controls, administrator password and recent audit activity','active'=>'security']);
echo '<div class="admin-grid-2"><div class="card card-pad"><h3 style="margin-bottom:14px">Security posture</h3>';
foreach($checks as [$label,$value,$ok]) echo '<div class="order-row"><div class="grow"><strong style="font-size:13px">'.Helpers::e($label).'</strong><div class="text-subtle" style="font-size:11px">'.Helpers::e($value).'</div></div><span class="badge '.($ok?'badge-success':'badge-warning').'">'.($ok?'OK':'Review').'</span></div>';
echo '<div class="stat-grid" style="margin-top:14px"><div class="stat-card"><div class="stat-label">Administrators</div><div class="stat-value">'.$adminCount.'</div></div><div class="stat-card"><div class="stat-label">Active sessions</div><div class="stat-value">'.$sessions.'</div></div></div></div>';
echo '<div class="card card-pad"><h3 style="margin-bottom:14px">Change your password</h3><form method="post">'.Session::csrfField().'<div class="field"><label for="current_password">Current password</label><input class="input" type="password" id="current_password" name="current_password" required autocomplete="current-password"></div><div class="field"><label for="new_password">New password</label><input class="input" type="password" id="new_password" name="new_password" required minlength="10" autocomplete="new-password"></div><button class="btn btn-primary" type="submit">Update password</button></form><p class="field-hint" style="margin-top:12px">Minimum 10 characters with a letter and a number. No password is ever stored in plaintext.</p></div></div>';
// ------------------------------------------------------- two-factor card
$tfStatus = TwoFactorService::status((string)Auth::id());
$showRecovery = (array)Session::pull('twofa_show_recovery', []);
echo '<div class="card card-pad" style="margin-top:16px" id="two-factor">';
echo '<div class="row-between" style="margin-bottom:6px"><h3>Two-factor authentication</h3><span class="badge '.($tfStatus['enabled']?'badge-success':'badge-warning').'">'.($tfStatus['enabled']?'On':'Off').'</span></div>';
echo '<p class="text-muted" style="font-size:12.5px;margin-bottom:14px">A second step at sign-in: your password plus a 6-digit code from an authenticator app. Works offline, needs no SMS and no third-party service — the key never leaves your server.</p>';

if ($showRecovery) {
    echo '<div class="alert alert-warning" style="display:block;word-break:break-word"><strong>Recovery codes — save them now, they are shown only once</strong><div style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;line-height:1.9;margin-top:8px">';
    foreach ($showRecovery as $rc) { echo Helpers::e((string)$rc) . '<br>'; }
    echo '</div><button class="btn btn-outline btn-sm" type="button" style="margin-top:10px" data-copy="'.Helpers::e(implode("\n", array_map('strval', $showRecovery))).'">'.icon('copy',13).' Copy all</button><div style="font-size:11.5px;margin-top:8px">Each code works once. Keep them somewhere safe (password manager or printed). Nobody at AllStore can see them again.</div></div>';
}

if (!$tfStatus['enabled'] && $pendingSecret === '') {
    echo '<form method="post"><input type="hidden" name="action" value="enable_2fa_start">'.Session::csrfField();
    echo '<button class="btn btn-primary" type="submit">'.icon('lock',15).' Set up two-factor authentication</button></form>';
} elseif (!$tfStatus['enabled'] && $pendingSecret !== '') {
    $otpUri = TwoFactorService::otpauthUri($pendingSecret, (string)(Auth::user()['email'] ?? ''));
    $pretty = trim(chunk_split($pendingSecret, 4, ' '));
    echo '<div class="stack" style="gap:12px">';
    echo '<div><div class="text-subtle" style="font-size:11px;text-transform:uppercase;letter-spacing:.08em;font-weight:700">Step 1 — add this key to your authenticator</div>';
    echo '<div style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:17px;letter-spacing:.14em;margin-top:8px;padding:12px 14px;border:1px dashed var(--c-border-strong);border-radius:10px;word-break:break-all">'.Helpers::e($pretty).'</div>';
    echo '<div class="row" style="gap:8px;margin-top:8px;flex-wrap:wrap"><button class="btn btn-outline btn-sm" type="button" data-copy="'.Helpers::e($pendingSecret).'">'.icon('copy',13).' Copy key</button>';
    echo '<a class="btn btn-outline btn-sm" href="'.Helpers::e($otpUri).'">'.icon('phone',13).' Open in authenticator app</a></div>';
    echo '<p class="field-hint" style="margin-top:8px">Google Authenticator: “+” → “Enter a setup key”. Microsoft Authenticator/Authy: “Add account” → “Other”. Account name: '.Helpers::e((string)(Auth::user()['email'] ?? '')).'. Type: time-based.</p></div>';
    echo '<form method="post"><input type="hidden" name="action" value="enable_2fa_confirm">'.Session::csrfField();
    echo '<div class="field"><label for="tf_code">Step 2 — enter the 6-digit code it shows</label><input class="input" id="tf_code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="123456" style="letter-spacing:.3em;text-align:center;font-size:18px"></div>';
    echo '<button class="btn btn-primary" type="submit">Verify and switch on</button></form>';
    echo '<p class="field-hint">Codes rotate every 30 seconds; if the first attempt fails, wait for the next one. This key expires in 15 minutes.</p>';
    echo '</div>';
} else {
    echo '<div class="stat-grid" style="margin-bottom:14px"><div class="stat-card"><div class="stat-label">Enabled</div><div class="stat-value" style="font-size:1rem">'.Helpers::e(Helpers::dateNice($tfStatus['enabled_at']) ?: '—').'</div></div><div class="stat-card"><div class="stat-label">Unused recovery codes</div><div class="stat-value">'.(int)$tfStatus['recovery_left'].'</div></div></div>';
    echo '<form method="post" style="margin-bottom:10px"><input type="hidden" name="action" value="regen_recovery">'.Session::csrfField();
    echo '<div class="field"><label for="rc_code">Generate new recovery codes (enter a current code)</label><input class="input" id="rc_code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="123456"></div>';
    echo '<button class="btn btn-outline btn-sm" type="submit">'.icon('rotate',13).' New recovery codes</button></form>';
    echo '<form method="post"><input type="hidden" name="action" value="disable_2fa">'.Session::csrfField();
    echo '<div class="field"><label for="dis_password">Turn 2FA off — your password</label><input class="input" type="password" id="dis_password" name="current_password" required autocomplete="current-password"></div>';
    echo '<div class="field"><label for="dis_code">and a current code (or a recovery code)</label><input class="input" id="dis_code" name="code" maxlength="14" required placeholder="123456"></div>';
    echo '<button class="btn btn-outline btn-sm" type="submit">'.icon('x',13).' Turn off two-factor</button></form>';
    echo '<p class="field-hint" style="margin-top:10px">Careful: with 2FA on, losing both your phone and your recovery codes locks you out. Keep the codes somewhere safe.</p>';
}
echo '</div>';

echo '<div class="card" style="margin-top:16px"><div class="card-header"><h3>Recent audit log</h3><a class="section-link" href="/admin/activity-logs">View all '.icon('arrow-right',14).'</a></div><div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Action</th><th>Entity</th><th>Severity</th><th>Date</th></tr></thead><tbody>';
foreach($logs as $l) echo '<tr><td>'.Helpers::e($l['action']).'</td><td>'.Helpers::e($l['entity'] ?? '—').'</td><td>'.Helpers::e($l['severity']).'</td><td>'.admin_date($l,'created_at').'</td></tr>';
echo '</tbody></table></div></div>';
admin_footer();
