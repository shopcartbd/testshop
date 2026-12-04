<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Config;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Session;
use AllStore\Core\Response;
use AllStore\Core\Logger;
use AllStore\Core\AppException;
use AllStore\Services\PaymentGatewayService;
use AllStore\Services\ManualPayService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('settings.manage');

if (Request::isPost()) {
    Session::requireCsrf();
    try {
        $manualSaved = ManualPayService::save(Request::all());
        $saved = PaymentGatewayService::save(Request::all());
        Logger::audit('admin.manual_payments.saved', 'settings', 'manual_pay_', $manualSaved);
        Logger::audit('admin.payment_gateway.saved', 'settings', PaymentGatewayService::KEY_PREFIX . 'provider', [
            'provider' => $saved['provider'], 'online_enabled' => $saved['online_enabled'],
        ]);
        $live = PaymentGatewayService::activeProvider();
        $walletNames = [];
        foreach (ManualPayService::wallets() as $key => $wallet) { $walletNames[] = $wallet['label']; }
        $parts = [];
        if ($walletNames !== []) { $parts[] = implode(' + ', $walletNames) . ' shown at checkout'; }
        if ($live !== '') { $parts[] = PaymentGatewayService::label($live) . ' online gateway live'; }
        Session::flash('success', 'Payment settings saved. ' . ($parts !== [] ? implode(' · ', $parts) . '.' : 'Cash on Delivery is the only live option right now.'));
    } catch (AppException $e) {
        Session::flash('error', $e->getMessage());
    } catch (\Throwable $e) {
        Logger::exception($e);
        Session::flash('error', 'Payment settings could not be saved.');
    }
    Response::redirect('/admin/payment-gateway');
}

$config = PaymentGatewayService::all();
$status = PaymentGatewayService::status();
$csrf = Session::csrfField();
$liveProvider = PaymentGatewayService::activeProvider();
$baseUrl = rtrim((string)Config::get('app.url'), '/');

admin_header(['title' => 'Payment settings', 'subtitle' => 'Cash on delivery and online payments', 'active' => 'payment-gateway']);

$walletSummary = [];
foreach (ManualPayService::wallets() as $key => $wallet) { $walletSummary[] = '<strong>' . Helpers::e($wallet['label']) . '</strong>'; }
echo '<div class="alert alert-info" style="margin-bottom:16px">' . icon('info', 16) . ' Checkout right now: '
    . (ManualPayService::codEnabled() ? '<strong>Cash on Delivery</strong>' : '<span>Cash on Delivery off</span>')
    . ($walletSummary !== [] ? ' + ' . implode(' + ', $walletSummary) . ' (TrxID, approved by you)' : '')
    . ($liveProvider !== '' ? ' + <strong>' . Helpers::e(PaymentGatewayService::label($liveProvider)) . '</strong> online gateway' : '')
    . '. Secrets are stored masked and are never shown again.</div>';

echo '<form method="post">' . $csrf . '<input type="hidden" name="action" value="save">';

// ---------------- The three checkout options ----------------
$manual = ManualPayService::all();
$codOn = ManualPayService::codEnabled();
$activeWallets = ManualPayService::wallets();
$walletNames = [];
foreach ($activeWallets as $w) { $walletNames[] = (string)$w['label']; }
$walletText = $walletNames !== [] ? implode(' + ', $walletNames) : 'no wallet switched on';

echo '<div class="card card-pad" style="margin-bottom:16px">';
echo '<div class="row-between wrap" style="margin-bottom:6px"><h3>The three options at checkout</h3><span class="badge badge-neutral">' . (($codOn ? 1 : 0) + (($codOn && $activeWallets !== []) ? 1 : 0) + ($activeWallets !== [] ? 1 : 0)) . ' of 3 live</span></div>';
echo '<p class="field-hint" style="margin-bottom:14px">Every shopper sees these in this order. Switch Cash on Delivery off and the two cash options disappear; switch a wallet on with a number and both wallet options appear.</p>';

$optionRows = [
    ['1', 'Cash on delivery', 'Pay the full amount when the parcel arrives.', $codOn, '/admin/payment-gateway', 'Controlled below.'],
    ['2', 'Delivery charge only', 'Sends just the delivery charge by bKash/Nagad, the rest is paid at the door.', $codOn && $activeWallets !== [], '#manual-wallets', !$codOn ? 'Needs Cash on Delivery switched on.' : ($activeWallets !== [] ? 'Uses ' . $walletText . '.' : 'Needs a wallet number below.')],
    ['3', 'Full payment', 'Pays the whole order with bKash/Nagad before dispatch.', $activeWallets !== [], '#manual-wallets', $activeWallets !== [] ? 'Uses ' . $walletText . '.' : 'Needs a wallet number below.'],
];
echo '<div class="pay-option-table">';
foreach ($optionRows as [$num, $title, $desc, $live, $href, $note]) {
    echo '<div class="pay-option-row"><span class="pay-option-num">' . $num . '</span>'
        . '<div class="pay-option-text"><strong>' . Helpers::e($title) . '</strong><small>' . Helpers::e($desc) . '</small></div>'
        . '<span class="badge ' . ($live ? 'badge-brand' : 'badge-neutral') . '">' . ($live ? 'Live' : 'Off') . '</span>'
        . '<small class="pay-option-note">' . Helpers::e($note) . '</small></div>';
}
echo '</div>';

echo '<div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--c-border)">';
echo '<label class="checkbox"><input type="checkbox" name="cod_enabled" value="1" ' . ($codOn ? 'checked' : '') . '><span>Offer Cash on Delivery (options 1 and 2)</span></label>';
echo '<p class="field-hint" style="margin-top:8px">Cash orders need no online payment — nothing is marked unpaid. Confirm them from <a href="/admin/orders">Orders</a> and mark “Cash received” after the courier hands over the cash.</p></div></div>';

// ---------------- Manual mobile wallets ----------------
echo '<div class="card card-pad" id="manual-wallets" style="margin-bottom:16px"><div class="row-between wrap" style="margin-bottom:4px"><h3>bKash &amp; Nagad — Send Money</h3>';
echo '<span class="badge ' . ($activeWallets !== [] ? 'badge-brand' : 'badge-neutral') . '">' . ($activeWallets !== [] ? count($activeWallets) . ' at checkout' : 'Off') . '</span></div>';
echo '<p class="field-hint" style="margin-bottom:14px">The customer sends the money to your number, types the TrxID at checkout, and the order stays <strong>unconfirmed</strong> until you approve the TrxID in <a href="/admin/orders">Orders</a>. A TrxID never confirms an order by itself.</p>';

foreach (ManualPayService::WALLETS as $key => $meta) {
    $on = (bool)$manual[$key . '_on'];
    $number = (string)$manual[$key . '_number'];
    $ready = $on && strlen(preg_replace('/\D/', '', $number) ?: '') >= 6;
    echo '<div style="border:1px solid var(--c-border);border-radius:12px;padding:14px;margin-bottom:12px">';
    echo '<div class="row-between wrap" style="margin-bottom:10px"><strong>' . Helpers::e($meta['label']) . '</strong>';
    echo '<span class="badge ' . ($ready ? 'badge-brand' : 'badge-neutral') . '">' . ($ready ? 'At checkout' : ($on ? 'Add a number' : 'Off')) . '</span></div>';
    echo '<label class="checkbox" style="margin-bottom:12px"><input type="checkbox" name="' . Helpers::e($key) . '_on" value="1" ' . ($on ? 'checked' : '') . '><span>Accept ' . Helpers::e($meta['label']) . ' at checkout</span></label>';
    echo '<div class="form-grid"><div class="field"><label for="' . Helpers::e($key) . '_number">Number that receives the money</label>';
    echo '<input class="input" type="tel" id="' . Helpers::e($key) . '_number" name="' . Helpers::e($key) . '_number" value="' . Helpers::e($number) . '" placeholder="01XXXXXXXXX" maxlength="24" autocomplete="off"></div>';
    echo '<div class="field"><label for="' . Helpers::e($key) . '_type">Account type</label><select class="select" id="' . Helpers::e($key) . '_type" name="' . Helpers::e($key) . '_type">';
    foreach (ManualPayService::ACCOUNT_TYPES as $type) {
        echo '<option value="' . Helpers::e($type) . '" ' . ($manual[$key . '_type'] === $type ? 'selected' : '') . '>' . Helpers::e($type) . '</option>';
    }
    echo '</select></div></div></div>';
}

echo '<div class="field"><label for="manual_note">Note shown on the payment step (optional)</label>';
echo '<textarea class="textarea" id="manual_note" name="manual_note" rows="2" maxlength="400" placeholder="e.g. Send money 10am–9pm. Verification usually takes under 30 minutes.">' . Helpers::e((string)$manual['note']) . '</textarea></div></div>';

// ---------------- Online gateway ----------------
echo '<div class="card card-pad" style="margin-bottom:16px"><div class="row-between wrap" style="margin-bottom:10px"><h3>Online payment gateway</h3><span class="badge ' . ($liveProvider !== '' ? 'badge-brand' : 'badge-neutral') . '">' . ($liveProvider !== '' ? 'Live' : 'Not configured') . '</span></div>';
echo '<label class="checkbox" style="margin-bottom:12px"><input type="checkbox" name="online_enabled" value="1" data-gateway-toggle ' . ($config['online_enabled'] ? 'checked' : '') . '><span>Enable an online gateway at checkout</span></label>';
echo '<div class="form-grid"><div class="field"><label for="provider">Gateway</label><select class="select" id="provider" name="provider" data-gateway-provider>';
echo '<option value="" ' . ($config['provider'] === '' ? 'selected' : '') . '>None — Cash on Delivery only</option>';
foreach (PaymentGatewayService::PROVIDERS as $key => $meta) {
    echo '<option value="' . Helpers::e($key) . '" ' . ($config['provider'] === $key ? 'selected' : '') . '>' . Helpers::e($meta['label']) . '</option>';
}
echo '</select></div><div class="field"><label>Mode</label><label class="checkbox" style="min-height:42px"><input type="checkbox" name="sandbox" value="1" ' . ($config['sandbox'] ? 'checked' : '') . '><span>Sandbox / test mode</span></label></div></div>';

foreach (PaymentGatewayService::PROVIDERS as $key => $meta) {
    $hidden = $config['provider'] === $key ? '' : ' hidden';
    echo '<div class="card card-pad gateway-fields" data-gateway-fields="' . Helpers::e($key) . '"' . ($hidden !== '' ? ' hidden' : '') . ' style="margin-top:14px;background:var(--c-bg-subtle,#f7f8f7)">';
    echo '<div class="row-between wrap" style="margin-bottom:8px"><strong>' . Helpers::e($meta['label']) . '</strong>'
        . ((bool)$meta['live'] ? '<span class="badge badge-brand">Integration ready</span>' : '<span class="badge badge-neutral">Credentials only — integration comes later</span>') . '</div>';
    echo '<p class="field-hint" style="margin-bottom:10px">' . Helpers::e((string)$meta['hint']) . '</p><div class="form-grid">';
    foreach ($meta['fields'] as $field => [$label, $type]) {
        $value = (string)($config['credentials'][$key][$field] ?? '');
        $id = 'cred_' . $key . '_' . $field;
        echo '<div class="field' . ($type === 'textarea' ? ' span-2' : '') . '"><label for="' . Helpers::e($id) . '">' . Helpers::e($label) . '</label>';
        if ($type === 'textarea') {
            echo '<textarea class="textarea" id="' . Helpers::e($id) . '" name="' . Helpers::e($id) . '" rows="3" placeholder="' . Helpers::e($value !== '' ? 'Saved — paste a new value to replace it' : '') . '"></textarea>';
        } else {
            $inputType = $type === 'secret' ? 'password' : 'text';
            $placeholder = $value !== '' ? PaymentGatewayService::mask($value) . ' (saved)' : 'Not set';
            echo '<input class="input" type="' . $inputType . '" id="' . Helpers::e($id) . '" name="' . Helpers::e($id) . '" autocomplete="new-password" placeholder="' . Helpers::e($placeholder) . '">';
        }
        echo '</div>';
        if ($type === 'secret' && $value !== '') {
            echo '<div class="field"><label class="checkbox"><input type="checkbox" name="clear_' . Helpers::e($key . '_' . $field) . '" value="1"><span>Remove saved ' . Helpers::e(strtolower($label)) . '</span></label></div>';
        }
    }
    echo '</div></div>';
}
echo '<p class="field-hint" style="margin-top:12px">Leave a secret empty to keep the stored value. Webhook endpoint for Stripe: <code>' . Helpers::e($baseUrl . '/api/webhook/stripe') . '</code></p></div>';

// ---------------- status ----------------
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 style="margin-bottom:12px">Gateway status</h3><div class="table-wrap"><table class="table"><thead><tr><th>Gateway</th><th>Selected</th><th>Integration</th><th>Missing before it can go live</th></tr></thead><tbody>';
foreach ($status as $row) {
    echo '<tr><td><strong>' . Helpers::e($row['label']) . '</strong></td>'
        . '<td>' . ($row['selected'] ? '<span class="badge badge-brand">Selected</span>' : '—') . '</td>'
        . '<td>' . ($row['live'] ? '<span class="badge badge-brand">Live</span>' : ($row['integration'] ? '<span class="badge badge-neutral">Ready to enable</span>' : '<span class="badge badge-neutral">Not built yet</span>')) . '</td>'
        . '<td>' . ($row['live'] ? '—' : ($row['missing'] !== [] ? Helpers::e(implode(', ', $row['missing'])) : (($row['integration'] && $row['selected']) ? 'Turn “Enable” on to go live' : 'Selection + credentials'))) . '</td></tr>';
}
echo '</tbody></table></div><p class="field-hint" style="margin-top:8px">Gateways marked “Not built yet” keep your credentials safely saved; their checkout integration is not enabled, so they never appear to customers as a payment option.</p></div>';

echo '<div class="row wrap" style="gap:8px"><button class="btn btn-primary btn-lg" type="submit">' . icon('check', 16) . 'Save payment settings</button><a class="btn btn-outline btn-lg" href="/admin/payments">Payment records</a><a class="btn btn-ghost" href="/admin/setup-guide">Setup guide</a></div></form>';

admin_footer();
