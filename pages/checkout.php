<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Core\Auth;
use AllStore\Core\Session;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\AppException;
use AllStore\Core\Logger;
use AllStore\Services\CartService;
use AllStore\Services\CheckoutService;
use AllStore\Services\ShippingService;
use AllStore\Services\PaymentService;
use AllStore\Services\LocationService;
use AllStore\Services\DeliveryZoneService;
use AllStore\Services\ManualPayService;
use AllStore\Models\CustomerRepository;
require_once APP_ROOT . '/includes/components.php';

LocationService::ensureDefaults();
if (Request::isPost()) {
    Session::requireCsrf();
    try {
        $result = CheckoutService::create(Request::all());
        $number = (string)$result['order']['order_number'];
        if (!Auth::check()) { Session::set('guest_order_number', $number); }
        Session::forget('checkout_old');
        if (!empty($result['payment_url'])) { Response::redirect($result['payment_url']); }
        Response::redirect('/order-confirmation/' . rawurlencode($number));
    } catch (AppException $e) {
        Session::set('checkout_old', Request::all());
        Session::flash('error', $e->getMessage());
        foreach ($e->errors() as $field=>$msg) { Session::flash('error', $msg); }
        Response::redirect('/checkout');
    } catch (\Throwable $e) {
        Session::set('checkout_old', Request::all());
        Logger::exception($e);
        Session::flash('error', 'We could not complete your order. Please try again.');
        Response::redirect('/checkout');
    }
}

$old = (array)Session::pull('checkout_old', []);
$input = static fn(string $k, string $d = ''): string => Helpers::e(Request::str($k, (string)($old[$k] ?? $d)));
$oldVal = static fn(string $k, string $d = ''): string => Helpers::e((string)($old[$k] ?? $d));
$totals = CartService::totals();
if ($totals['items'] === []) { Response::redirect('/cart'); }
$idem = CheckoutService::idempotencyKey();
$u = Auth::user();
$addresses = Auth::id() ? CustomerRepository::addresses((string)Auth::id()) : [];
$default = $addresses[0] ?? null;
$sessionCountry = strtoupper((string)(Session::get('checkout_country') ?? ''));
$addressCountry = strtoupper((string)($default['country'] ?? ''));
$country = strtoupper((string)($old['country'] ?? ($sessionCountry !== '' && $sessionCountry !== 'US' ? $sessionCountry : ($addressCountry !== '' && $addressCountry !== 'US' ? $addressCountry : LocationService::defaultCountry()))));
$resolved = LocationService::resolve($country, (string)($old['division_id'] ?? ''), (string)($old['district_id'] ?? ''), (string)($old['area_id'] ?? ''));
$location = $resolved['location'];
$location['digital_only'] = !CartService::needsShipping();
$totals = CartService::totals(null, $country, $location);
$needsShipping = (bool)($totals['requires_shipping'] ?? true);
$location['digital_only'] = !$needsShipping;
$weight = array_sum(array_map(static fn($i) => $i['weight_grams'] * $i['quantity'], $totals['items']));
$rates = ShippingService::rates($country, $weight, max(0, $totals['subtotal_cents'] - $totals['discount_cents']), $location);
$zoneRate = $rates[0] ?? [];
$zoneLabel = (string)($zoneRate['zone_label'] ?? '');
$zoneCost = $zoneLabel === 'Select delivery area' ? '' : (string)($zoneRate['cost_label'] ?? Helpers::money(0));
$selectArea = (string)($zoneRate['method'] ?? '') === 'select_area';
// Payment options for this basket: manual bKash/Nagad transfers (each one
// switchable in the admin panel) plus any live online gateway. Every option
// knows exactly how much the shopper pays now and how much stays due later.
$payMethods = ManualPayService::checkoutMethods((int)$totals['total_cents'], (int)$totals['shipping_cents']);
foreach (PaymentService::methods() as $m) {
    if (in_array((string)$m['id'], ['cod', 'cod_advance', 'bkash', 'nagad'], true)) { continue; }
    $payMethods[] = [
        'id' => (string)$m['id'],
        'label' => (string)$m['name'],
        'tagline' => (string)($m['description'] ?? ''),
        'pay_now_cents' => (int)$totals['total_cents'],
        'due_later_cents' => 0,
        'needs_trx' => false,
        'kind' => 'online',
    ];
}
$payChosen = (string)($old['payment_method'] ?? '');
$payAvailable = array_column($payMethods, 'id');
if (!in_array($payChosen, $payAvailable, true)) { $payChosen = (string)($payMethods[0]['id'] ?? ''); }
$arrivalNote = (string)($zoneRate['estimate'] ?? '');
$zoneResolved = $zoneLabel !== '' && $zoneLabel !== 'Select delivery area' && $arrivalNote !== '';
$payNote = (string)ManualPayService::all()['note'];
$walletNumbers = [];
foreach (ManualPayService::wallets() as $wk => $wv) { $walletNumbers[$wk] = $wv; }
$bd = LocationService::publicData();
$simpleBd = DeliveryZoneService::simpleCheckoutEnabled() && $country === 'BD';
$page = [
    'title'=>'Checkout · AllStore',
    'description'=>'Checkout',
    'noindex'=>true,
    'body_class'=>'page-checkout',
    'extra_css'=>['/assets/css/checkout.css?v=20261125c'],
];
require APP_ROOT . '/includes/header.php';
echo breadcrumbs([['name'=>'Cart','url'=>'/cart'],['name'=>'Checkout']]);
echo '<section class="section" style="padding-top:0"><div class="container">';
$itemCount = 0;
foreach ($totals['items'] as $line) { $itemCount += (int)$line['quantity']; }
$heroChips = ['<span>'.icon('lock',14).'Secure checkout</span>'];
if (ManualPayService::codEnabled()) { $heroChips[] = '<span>'.icon('banknote',14).'Cash on delivery</span>'; }
if ($walletNumbers !== []) {
    $names = array_map(static fn($w) => (string)$w['label'], $walletNumbers);
    $heroChips[] = '<span>'.icon('shield',14).Helpers::e(implode(' & ', $names)).' TrxID</span>';
}
if ($zoneResolved) { $heroChips[] = '<span>'.icon('truck',14).Helpers::e($arrivalNote).'</span>'; }
echo '<div class="checkout-hero"><div><h1>Checkout</h1><p>'.$itemCount.' '.($itemCount === 1 ? 'item' : 'items').' · '.Helpers::money((int)$totals['total_cents']).' total · two short steps left</p></div><div class="checkout-trust">'.implode('', $heroChips).'</div></div>';
echo '<form method="post" action="/checkout" id="checkoutForm" data-currency="'.Helpers::e(Helpers::currencySymbol()).'">'.Session::csrfField().'<input type="hidden" name="idem" value="'.Helpers::e($idem).'">';
echo '<div class="checkout-layout"><div>';

if ($simpleBd) {
    require APP_ROOT . '/pages/checkout-simple-bd.php';
} else {
    echo '<div class="checkout-step"><div class="step-head"><span class="step-num">1</span><h3>Customer</h3></div><div class="form-grid">';
    $nameV = Helpers::e((string)($u['full_name'] ?? $default['full_name'] ?? ($old['full_name'] ?? Request::str('full_name'))));
    $emailV = Helpers::e((string)($u['email'] ?? ($old['email'] ?? Request::str('email'))));
    $phoneV = Helpers::e((string)($u['phone'] ?? $default['phone'] ?? ($old['phone'] ?? Request::str('phone'))));
    echo '<div class="field"><label for="full_name">Full name *</label><input class="input" id="full_name" name="full_name" autocomplete="name" required maxlength="120" value="'.$nameV.'"></div>';
    echo '<div class="field"><label for="email">Email *</label><input class="input" type="email" id="email" name="email" autocomplete="email" required maxlength="254" value="'.$emailV.'"></div>';
    echo '<div class="field span-2"><label for="phone">Phone *</label><input class="input" type="tel" inputmode="tel" id="phone" name="phone" autocomplete="tel" required maxlength="30" value="'.$phoneV.'"></div></div></div>';

    echo '<div class="checkout-step"><div class="step-head"><span class="step-num">2</span><h3>'.($needsShipping?'Delivery address':'Billing address').'</h3></div><div class="form-grid">';
    foreach ([
      ['line1','Street address'.($needsShipping?' *':''),'text',($default['line1'] ?? ''),180,'address-line1',($needsShipping?' required':'')],
      ['line2','Apartment, suite','text',($default['line2'] ?? ''),180,'address-line2',''],
      ['city','City / Upazila'.($needsShipping?' *':''),'text',($default['city'] ?? ''),80,'address-level2',($needsShipping?' required':'')],
      ['region','Division / District','text',($default['region'] ?? ''),80,'address-level1',''],
      ['postal_code','Postal code','text',($default['postal_code'] ?? ''),20,'postal-code',''],
    ] as [$n,$l,$t,$v,$max,$auto,$required]) {
        echo '<div class="field"><label for="'.$n.'">'.$l.'</label><input class="input" type="'.$t.'" id="'.$n.'" name="'.$n.'" autocomplete="'.$auto.'" maxlength="'.$max.'" value="'.$input($n,(string)$v).'"'.$required.'></div>';
    }
    echo '<div class="field"><label for="country">Country *</label><select class="select" id="country" name="country" autocomplete="country">';
    foreach (['BD'=>'Bangladesh','US'=>'United States','CA'=>'Canada','GB'=>'United Kingdom','DE'=>'Germany','FR'=>'France','AU'=>'Australia','TH'=>'Thailand','IN'=>'India','SG'=>'Singapore'] as $code=>$label) {
        echo '<option value="'.$code.'" '.($country===$code?'selected':'').'>'.Helpers::e($label).'</option>';
    }
    echo '</select></div>';
    if (Auth::id() && $needsShipping) {
        echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="save_address" value="1"><span>Save address</span></label></div>';
    }
    echo '</div></div>';

    echo '<div id="bdLocationFields" class="checkout-step bd-location-card"'.($country==='BD'?'':' hidden').'><div class="step-head"><span class="step-num">2</span><h3>Delivery area</h3></div>';
    echo '<div id="checkoutDeliveryZone" class="delivery-zone-note"'.($zoneLabel!==''?'':' hidden').'>'.Helpers::e($zoneLabel !== '' ? ($zoneCost !== '' ? $zoneLabel.' · '.$zoneCost : $zoneLabel) : '').'</div>';
    echo '<div class="form-grid">';
    echo '<div class="field"><label for="division_id">Division *</label><select class="select" id="division_id" name="division_id" data-selected="'.$oldVal('division_id').'"><option value="">Select division</option>';
    foreach ($bd['divisions'] as $d) { echo '<option value="'.Helpers::e($d['id']).'">'.Helpers::e(($d['en'] ?? '') !== '' ? $d['en'] : $d['name']).'</option>'; }
    echo '</select></div>';
    echo '<div class="field"><label for="district_id">District *</label><select class="select" id="district_id" name="district_id" data-selected="'.$oldVal('district_id').'"><option value="">Select district</option></select></div>';
    echo '<div class="field"><label for="area_id">Upazila / Thana *</label><select class="select" id="area_id" name="area_id" data-selected="'.$oldVal('area_id').'"><option value="">Select thana</option></select></div>';
    echo '</div></div>';
}

echo '<div class="checkout-step"><div class="step-head"><span class="step-num">3</span><h3 id="checkoutShippingTitle">'.($needsShipping?'Delivery':'Digital delivery').'</h3></div><div id="checkoutShippingMethods">';
if (!$needsShipping) {
    echo '<div class="delivery-empty">Digital delivery — no courier needed</div><input type="hidden" name="shipping_method" value="digital">';
} elseif ($selectArea) {
    echo '<div class="delivery-empty">'.Helpers::e((string)($zoneRate['estimate'] ?? 'Select area')).'</div><input type="hidden" name="shipping_method" value="select_area">';
} else {
    foreach ($rates as $i=>$r) {
        echo '<label class="method-option"><input type="radio" name="shipping_method" value="'.Helpers::e($r['method']).'" '.($i===0?'checked':'').'><span><strong>'.Helpers::e($r['name']).' — '.Helpers::e((string)($r['cost_label'] ?? Helpers::money((int)$r['cost_cents']))).'</strong></span></label>';
    }
}
echo '</div></div>';
$directPay = count($payMethods) === 1
    && in_array((string)($payMethods[0]['kind'] ?? ''), ['full', 'advance'], true)
    && count((array)($payMethods[0]['wallets'] ?? [])) === 1;
$payStepSub = 'Three ways to pay';
if ($directPay) { $payStepSub = (string)(((array)($payMethods[0]['wallets'] ?? []))[(string)array_key_first((array)$payMethods[0]['wallets'])]['label'] ?? 'Mobile wallet') . ' only · instant confirmation'; }
echo '<div class="checkout-step pay-step"><div class="step-head"><span class="step-num">4</span><h3>Payment</h3><span class="step-sub">' . Helpers::e($payStepSub) . '</span></div>';
if ($payMethods === []) {
    echo '<div class="pay-empty">'.icon('info',18).'<div><strong>No payment option is open right now.</strong><p>Message us and we will take your order directly.</p></div></div>';
} else {
    if ($directPay) {
        $dMethod = $payMethods[0];
        $dWallets = (array)$dMethod['wallets'];
        $dKey = (string)array_key_first($dWallets);
        $dWallet = (array)$dWallets[$dKey];
        $dNow = (int)$dMethod['pay_now_cents'];
        $dLater = (int)$dMethod['due_later_cents'];
        echo '<div class="pay-direct" data-pay-card="' . Helpers::e((string)$dMethod['id']) . '" data-kind="' . Helpers::e((string)$dMethod['kind']) . '">';
        echo '<input type="radio" class="pay-radio pay-radio-hidden" name="payment_method" value="' . Helpers::e((string)$dMethod['id']) . '" checked>';
        echo '<input type="hidden" name="wallet" value="' . Helpers::e($dKey) . '" data-wallet-input>';
        echo '<div class="pay-direct-head">' . wallet_logo($dKey, 'is-lg') . '<div class="pay-direct-text"><h4>Pay with ' . Helpers::e((string)$dWallet['label']) . '</h4><p>'
            . ((string)$dMethod['kind'] === 'advance'
                ? 'Send the delivery charge now, then pay <span data-pay-due="' . $dLater . '">' . Helpers::money($dLater) . '</span> to the rider when the parcel arrives.'
                : 'Send the full total to our ' . Helpers::e((string)$dWallet['label']) . ' number, then type the TrxID below. We check every transfer by hand before the parcel leaves.')
            . '</p></div></div>';
        checkout_wallet_numbers([$dKey => $dWallet], $dNow);
        checkout_trx_fields($oldVal, (string)$dWallet['label']);
        echo '</div>';
    } else {
    echo '<div class="pay-list">';
    foreach ($payMethods as $m) {
        $id = (string)$m['id'];
        $kind = (string)$m['kind'];
        $open = $id === $payChosen;
        $payNow = (int)$m['pay_now_cents'];
        $later = (int)$m['due_later_cents'];
        $cardWallets = (array)($m['wallets'] ?? []);
        $firstWallet = (string)(array_key_first($cardWallets) ?? '');
        echo '<div class="pay-card'.($open ? ' is-open' : '').'" data-pay-card="'.Helpers::e($id).'" data-kind="'.$kind.'">';
        echo '<input class="pay-radio" type="radio" id="pay_'.Helpers::e($id).'" name="payment_method" value="'.Helpers::e($id).'" '.($open ? 'checked' : '').'>';
        echo '<label class="pay-card-main" for="pay_'.Helpers::e($id).'"><span class="pay-card-text"><strong>'.Helpers::e((string)$m['label']).'</strong><small>'.Helpers::e((string)$m['tagline']).'</small></span>';
        if ($kind === 'online') {
            echo '<div class="pay-line">'.icon('credit-card',16).'<span>You will be taken to the secure payment page to finish.</span></div>';
        } elseif ($kind === 'cod') {
            echo '<span class="pay-amount is-later"><em>On delivery</em><span data-pay-due="'.$later.'">'.Helpers::money($later).'</span></span>';
        } else {
            echo '<span class="pay-amount"><em>Pay now</em><span data-pay-now="'.$payNow.'">'.Helpers::money($payNow).'</span></span>';
        }
        echo '<span class="pay-tick" aria-hidden="true"></span></label>';
        echo '<div class="pay-details">';
        if ($kind === 'cod') {
            echo '<div class="pay-line">'.icon('banknote',16).'<span>Nothing to pay now — hand <span data-pay-due="'.$later.'">'.Helpers::money($later).'</span> to the delivery rider.</span></div>';
            echo '<div class="pay-line" data-pay-arrival-wrap'.($zoneResolved ? '' : ' hidden').'>'.icon('truck',16).'<span data-pay-arrival>'.Helpers::e($arrivalNote).'</span></div>';
        } else {
            $isAdvance = $kind === 'advance';
            echo '<div class="pay-line">'.icon($isAdvance ? 'banknote' : 'shield',16).'<span>Send <strong><span data-pay-now="'.$payNow.'">'.Helpers::money($payNow).'</span></strong>'
                . ($isAdvance ? ' — the delivery charge. The rest, <span data-pay-due="'.$later.'">'.Helpers::money($later).'</span>, is paid when the parcel arrives.' : ' — the full order total.')
                . '</span></div>';
            // Wallet choice: bKash / Nagad, only the ones switched on in admin.
            if (count($cardWallets) > 1) {
                echo '<div class="pay-wallets" role="group" aria-label="Choose a wallet">';
                foreach ($cardWallets as $wk => $wv) {
                    echo '<button type="button" class="pay-wallet wallet-'.Helpers::e((string)$wk).($wk === $firstWallet ? ' is-on' : '').'" data-wallet-pick="'.Helpers::e((string)$wk).'">'.Helpers::e((string)$wv['label']).'</button>';
                }
                echo '</div>';
            }
            echo '<input type="hidden" name="wallet" value="'.Helpers::e($firstWallet).'" data-wallet-input>';
            foreach ($cardWallets as $wk => $wv) {
                echo '<div class="pay-wallet-panel" data-wallet-panel="'.Helpers::e((string)$wk).'"'.($wk === $firstWallet ? '' : ' hidden').'>';
                checkout_wallet_numbers([$wk => $wv], $payNow);
                echo '</div>';
            }
            checkout_trx_fields($oldVal, count($cardWallets) > 1 ? 'bKash or Nagad' : (string)($cardWallets[$firstWallet]['label'] ?? 'bKash'));
        }
        echo '</div></div>';
    }
    echo '</div>';
    }
    if ($payNote !== '') { echo '<p class="pay-store-note">'.icon('info',15).'<span>'.Helpers::e($payNote).'</span></p>'; }
}
echo '</div>';
echo '</div><aside class="cart-summary card card-pad checkout-summary"><h3>Your order</h3>';
foreach ($totals['items'] as $it) {
    $img = Helpers::safeMediaUrl((string)($it['image_url'] ?? ''));
    if ($img === '') { $img = '/assets/img/products/headphones.jpg'; }
    $details = Helpers::orderItemDetails((array)($it['options'] ?? []), (string)($it['variant_name'] ?? ''));
    echo '<div class="checkout-item"><img src="'.Helpers::e($img).'" alt=""><div><div class="cell-strong">'.Helpers::e($it['name']).'</div><div class="text-subtle">Qty '.$it['quantity'].(!empty($it['variant_name'])?' · '.Helpers::e($it['variant_name']):'').'</div>';
    foreach ($details['options'] as $option) { echo '<div class="text-subtle">'.Helpers::e($option['label']).': '.Helpers::e($option['value']).'</div>'; }
    echo '</div><strong>'.Helpers::money($it['line_total_cents']).'</strong></div>';
}
echo '<div style="margin-top:var(--sp-4)"><div class="summary-line"><span>Subtotal</span><strong data-checkout-total="subtotal">'.Helpers::money($totals['subtotal_cents']).'</strong></div>';
echo '<div class="summary-line"><span>Discount</span><strong data-checkout-total="discount">'.((int)$totals['discount_cents'] > 0 ? '−' : '').Helpers::money($totals['discount_cents']).'</strong></div>';
$deliveryPending = (string)($totals['shipping']['method'] ?? '') === 'select_area';
echo '<div class="summary-line"><span>Delivery</span><strong data-checkout-total="shipping"'.($deliveryPending ? ' data-delivery-pending="1"' : '').'>'.($deliveryPending ? 'Select area' : Helpers::money($totals['shipping_cents'])).'</strong></div>';
echo '<div class="summary-line"><span>Tax</span><strong data-checkout-total="tax">'.Helpers::money($totals['tax_cents']).'</strong></div>';
echo '<div class="summary-line total"><span>Total</span><strong data-checkout-total="total">'.Helpers::money($totals['total_cents']).'</strong></div>';
$firstPay = $payMethods[0] ?? ['pay_now_cents'=>0,'due_later_cents'=>(int)$totals['total_cents']];
$chosenPay = ['pay_now_cents'=>0,'due_later_cents'=>(int)$totals['total_cents']];
foreach ($payMethods as $pm) { if ((string)$pm['id'] === $payChosen) { $chosenPay = $pm; } }
echo '<div class="summary-pay"><div><span>Pay now</span><strong data-summary-now>'.Helpers::money((int)$chosenPay['pay_now_cents']).'</strong></div><div><span>Due on delivery</span><strong data-summary-due>'.Helpers::money((int)$chosenPay['due_later_cents']).'</strong></div></div>';
echo '<p class="field-hint checkout-delivery-hint" data-delivery-hint'.($deliveryPending ? '' : ' hidden').'>'.($deliveryPending ? 'Delivery charge is added after you choose division, district and thana — the total above is before delivery.' : '').'</p></div>';
echo '<button class="btn btn-primary btn-block btn-lg" type="submit" style="margin-top:var(--sp-4)">Place order '.icon('lock',16).'</button>';
echo '</aside></div></form></div></section>';
echo '<script src="/assets/js/bd-locations.js" defer></script><script src="/assets/js/checkout.js?v=20261125b" defer></script>';
require APP_ROOT . '/includes/footer.php';
