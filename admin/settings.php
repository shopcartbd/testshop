<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Session;
use AllStore\Core\Response;
use AllStore\Core\Logger;
use AllStore\Core\AppException;
use AllStore\Services\MailService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('settings.manage');
$fields=[
 'store_tagline'=>['Store tagline','text','A considered marketplace for everyday goods.'],
 'announcement_text'=>['Announcement text','text',''],
 'announcement_enabled'=>['Show announcement','bool','1'],
 'footer_about'=>['Footer description','textarea','A modern marketplace for considered everyday goods.'],
 'newsletter_heading'=>['Newsletter heading','text','Stay in the loop'],
 'newsletter_text'=>['Newsletter text','text','New arrivals, editorial picks and member-only offers. No noise.'],
 'contact_email'=>['Contact email','email','hello@example.com'],
 'contact_phone'=>['Contact phone','text',''],
 'store_address'=>['Store address','textarea',''],
 'whatsapp_number'=>['WhatsApp number (digits with country code, e.g. 8801XXXXXXXXX)','text',''],
 'default_country'=>['Default country (2 letters, e.g. BD)','text','BD'],
 'default_shipping_cents'=>['Fallback shipping cost (cents)','number','799'],
 'free_shipping_threshold_cents'=>['Free shipping threshold (cents)','number','7500'],
 'cod_enabled'=>['Enable Cash on Delivery','bool','1'],
 'social_instagram'=>['Instagram URL','url','#'],
 'social_x'=>['X URL','url','#'],
 'social_facebook'=>['Facebook URL','url','#'],
];
if (Request::isPost()) {
    Session::requireCsrf();
    if (Request::str('action','') === 'test_email') {
        try {
            $to = trim(Request::str('test_email','',254));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { throw new AppException('Enter a valid email address for the test.',422); }
            $res = MailService::sendTest($to);
            if ($res['ok']) {
                Logger::audit('admin.settings.test_email','settings');
                Session::flash('success','Test email sent to ' . $to . ' via ' . MailService::providerLabel() . '. If it does not arrive, check the spam folder and the provider dashboard.');
            } else {
                Session::flash('error','Test email could not be sent: ' . $res['reason']);
            }
        } catch (AppException $e) { Session::flash('error',$e->getMessage()); }
          catch (\Throwable $e) { Logger::exception($e); Session::flash('error','The test email could not be sent.'); }
        Response::redirect('/admin/settings');
    }
    try {
        foreach($fields as $key=>[$label,$type,$default]) {
            $v=trim((string)Request::input($key,Helpers::setting($key,$default)));
            if($type==='bool') $v=Request::bool($key)?'1':'0';
            if($type==='email' && $v!=='' && !filter_var($v,FILTER_VALIDATE_EMAIL)) throw new AppException('Enter a valid contact email.',422);
            if($type==='url' && $v!=='' && $v!=='#' && !preg_match('#^https://[a-z0-9.\-]+#i',$v)) throw new AppException('Social links must be HTTPS URLs or #.',422);
            if($type==='number' && (!is_numeric($v) || (int)$v<0)) throw new AppException($label.' must be a non-negative number.',422);
            if($key==='whatsapp_number') { $v=preg_replace('/[^0-9]/','',$v); if($v!=='' && !preg_match('/^[0-9]{8,15}$/',$v)) throw new AppException('WhatsApp number must be 8-15 digits with country code, no plus sign needed.',422); }
            if($key==='checkout_default_country') $v=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$v) ?: 'BD',0,2));
            if($key==='default_country') {
                $v=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$v) ?: 'BD',0,2));
                Helpers::setSetting('default_country',$v,'general');
                Helpers::setSetting('checkout_default_country',$v,'checkout');
                continue;
            }
            Helpers::setSetting($key,$v,'general');
        }
        Logger::audit('admin.settings.updated','settings'); Session::flash('success','Store settings saved.');
    } catch(AppException $e) { Session::flash('error',$e->getMessage()); }
      catch(\Throwable $e) { Logger::exception($e); Session::flash('error','Settings could not be saved.'); }
    Response::redirect('/admin/settings');
}
admin_header(['title'=>'Settings','subtitle'=>'Storefront identity, contact details and checkout defaults','active'=>'settings']);
echo '<div class="card card-pad" style="margin-bottom:16px"><div class="row-between wrap"><strong>Delivery &amp; checkout</strong><a class="btn btn-outline btn-sm" href="/admin/delivery-charges">Manage '.icon('banknote',14).'</a></div></div>';
echo '<div class="card card-pad"><h3 style="margin-bottom:16px">General settings</h3><form method="post">'.Session::csrfField().'<div class="form-grid">';
foreach($fields as $key=>[$label,$type,$default]) {
    $v=($key==='default_country') ? Helpers::setting('checkout_default_country', Helpers::setting('default_country',$default)) : Helpers::setting($key,$default);
    echo '<div class="field'.($type==='textarea'?' span-2':'').'"><label for="s_'.Helpers::e($key).'">'.Helpers::e($label).'</label>';
    if($type==='bool') echo '<label class="checkbox"><input type="checkbox" id="s_'.Helpers::e($key).'" name="'.Helpers::e($key).'" value="1" '.($v==='1'?'checked':'').'><span>Enabled</span></label>';
    elseif($type==='textarea') echo '<textarea class="textarea" id="s_'.Helpers::e($key).'" name="'.Helpers::e($key).'" maxlength="1000">'.Helpers::e($v).'</textarea>';
    else { $t=$type==='number'?'number':($type==='email'?'email':($type==='url'?'url':'text')); echo '<input class="input" type="'.$t.'" id="s_'.Helpers::e($key).'" name="'.Helpers::e($key).'" value="'.Helpers::e($v).'"'.($t==='number'?' step="1" min="0"':'').'>'; }
    echo '</div>';
}
echo '</div><button class="btn btn-primary btn-lg" type="submit" style="margin-top:18px">'.icon('check',16).'Save settings</button></form></div>';
$mail = MailService::status();
echo '<div class="card card-pad" style="margin-top:16px"><div class="row-between wrap" style="margin-bottom:12px"><h3 style="margin:0">Email delivery</h3>'
    . '<span class="badge ' . ($mail['configured'] ? 'badge-success' : 'badge-warning') . '">' . ($mail['configured'] ? 'Ready' : 'Not configured') . '</span></div>'
    . '<p class="text-muted" style="font-size:13px;margin-bottom:14px">Password-reset links and order receipts are sent by the server over an HTTPS API — no SMTP port needed. Provider and keys live in the hosting environment variables, never in this page.</p>'
    . '<div class="table-wrap"><table class="table"><tbody>'
    . '<tr><th style="width:200px">Provider</th><td>' . Helpers::e($mail['provider']) . '</td></tr>'
    . '<tr><th>From address</th><td>' . ($mail['from'] !== '' ? Helpers::e($mail['from']) : '<span class="text-muted">not set</span>') . '</td></tr>'
    . '<tr><th>Still missing</th><td>' . ($mail['missing'] ? '<code>' . implode(', ', array_map(static fn(string $v): string => '<code>' . Helpers::e($v) . '</code>', $mail['missing'])) . '</code>' : '<span class="text-muted">nothing</span>') . '</td></tr>'
    . '</tbody></table></div>'
    . '<form method="post" style="margin-top:16px">' . Session::csrfField() . '<input type="hidden" name="action" value="test_email">'
    . '<div class="field" style="max-width:360px"><label for="test_email">Send a test email to</label><input class="input" type="email" id="test_email" name="test_email" required maxlength="254" value="' . Helpers::e((string)(Auth::user()['email'] ?? '')) . '"></div>'
    . '<button class="btn btn-outline btn-sm" type="submit">' . icon('mail',15) . 'Send test email</button>'
    . ($mail['configured'] ? '' : '<p class="field-hint" style="margin-top:8px">Add <code>MAIL_PROVIDER</code>, <code>MAIL_API_KEY</code> and <code>MAIL_FROM_ADDRESS</code> in the hosting environment, then reload this page.</p>')
    . '</form></div>';
admin_footer();
