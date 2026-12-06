<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\AppException;
use AllStore\Core\Config;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Security;
use AllStore\Core\Session;
use AllStore\Models\LandingRepository;
use AllStore\Services\LocationService;
use AllStore\Services\ManualPayService;
use AllStore\Services\OrderGuard;

/**
 * A single-product landing page: one offer, one form, guest checkout.
 *
 * Everything the page shows comes from the landing document (Admin → Landing
 * pages): images, price, sizes with their price deltas, delivery charge, which
 * payment methods are allowed and when the offer expires. The interface copy is
 * English; the merchant's own text (title, features, FAQ) is shown as typed.
 */
$slug = (string)($_GET['slug'] ?? '');
$lp = LandingRepository::findBySlug($slug);
if ($lp === null || (int)$lp['is_active'] !== 1) {
    http_response_code(404);
    require APP_ROOT . '/pages/404.php';
    return;
}

$brandName = (string)Config::get('app.name', 'AllStore');
$wallet = ManualPayService::all();
$walletNumbers = ['nagad' => (string)($wallet['nagad_number'] ?? ''), 'bkash' => (string)($wallet['bkash_number'] ?? '')];
$walletNames = ['nagad' => 'Nagad', 'bkash' => 'bKash'];
$walletTypes = ['nagad' => (string)($wallet['nagad_type'] ?? 'Personal'), 'bkash' => (string)($wallet['bkash_type'] ?? 'Personal')];
$bd = LocationService::publicData();
$selDivision = (string)($old['division_id'] ?? '');
$selDistrict = (string)($old['district_id'] ?? '');
$selArea = (string)($old['area_id'] ?? '');
$currency = (string)Config::get('app.currency');

/* -------------------------------------------------------------- expired offer */
if ($lp['expired']) {
    $home = LandingRepository::homeFor($lp);
    $lpMeta = [
        'title' => 'This offer has ended · ' . $brandName,
        'description' => 'The offer is no longer available.',
        'image' => $lp['cover'],
        'refresh' => $home,
        'refresh_after' => 6,
    ];
    $lpPage = $lp;
    Response::noCache();
    require APP_ROOT . '/includes/lp-header.php';
    echo '<section class="lp-expired"><div class="lp-wrap"><div class="lp-expired-card">';
    echo '<span class="lp-expired-ico">' . icon('clock', 26) . '</span>';
    echo '<h1>This offer has ended</h1>';
    echo '<p>“' . Helpers::e($lp['title']) . '” is no longer available. Plenty of other offers are still live in the shop.</p>';
    echo '<div class="lp-thanks-actions" style="margin-top:14px"><a class="lp-btn-primary" href="' . Helpers::e($home) . '">' . icon('arrow-right', 16) . 'Go to the shop</a>';
    if ($lp['phone'] !== '') {
        echo '<a class="lp-btn-ghost" href="tel:' . Helpers::e(preg_replace('/\s+/', '', $lp['phone'])) . '">' . icon('phone', 15) . Helpers::e($lp['phone']) . '</a>';
    }
    echo '</div>';
    echo '<p class="lp-expired-note">Taking you to the shop in a few seconds…</p>';
    echo '</div></div></section>';
    require APP_ROOT . '/includes/lp-footer.php';
    return;
}

/* ------------------------------------------------------------- place an order */
$errors = [];
$old = ['name' => '', 'phone' => '', 'address' => '', 'quantity' => 1, 'option' => '', 'note' => '', 'trx_id' => '', 'payment_method' => ''];
$paymentDefault = $lp['payment_methods'][0] ?? 'cod';

if (Request::isPost()) {
    Session::requireCsrf();
    Response::noCache();
    $old = [
        'name' => trim((string)Request::input('name', '')),
        'phone' => trim((string)Request::input('phone', '')),
        'address' => trim((string)Request::input('address', '')),
        'quantity' => (int)Request::input('quantity', 1),
        'option' => trim((string)Request::input('option', '')),
        'note' => trim((string)Request::input('note', '')),
        'trx_id' => trim((string)Request::input('trx_id', '')),
        'division_id' => (string)Request::input('division_id', ''),
        'district_id' => (string)Request::input('district_id', ''),
        'area_id' => (string)Request::input('area_id', ''),
        'payment_method' => (string)Request::input('payment_method', $paymentDefault),
    ];
    if (!Security::rateLimit('landing_order:' . Request::ip(), 10, 600, true)) {
        Session::forget('lp_order_ok');
        $errors['form'] = 'Too many attempts. Please wait a moment and try again.';
    } else {
        try {
            OrderGuard::assertHuman($_POST);
            $placed = LandingRepository::placeOrder($lp, $old);
            Session::set('lp_order_ok', Helpers::json($placed + ['name' => $old['name'], 'slug' => $lp['slug']]));
            Response::redirect($lp['public_url'] . '?done=1');
        } catch (AppException $e) {
            Session::forget('lp_order_ok');   // never show a stale "thank you" on a failed submit
            $errors = $e->errors() ?: [];
            if ($errors === []) { $errors['form'] = $e->getMessage(); }
            // Hard blocks (repeat orders, throttling) always show the full
            // explanation at the top, not only a short note under one field.
            if ($e->getCode() === 429 && !isset($errors['form'])) { $errors['form'] = $e->getMessage(); }
            if (($errors['form'] ?? '') === '') { $errors['form'] = 'We could not place the order. Please try again.'; }
        }
    }
}

/* ------------------------------------------------------------ thank-you state */
$placedRaw = ((string)($_GET['done'] ?? '') === '1') ? Session::pull('lp_order_ok') : null;
$placed = null;
if (is_string($placedRaw) && $placedRaw !== '') {
    $decoded = json_decode($placedRaw, true);
    if (is_array($decoded) && isset($decoded['number'])) { $placed = $decoded; }
}

$stock = LandingRepository::stockFor($lp);
$price = (int)$lp['price_cents'];
$compare = (int)$lp['compare_cents'];
$saving = $compare > $price ? $compare - $price : 0;
$images = $lp['images'];

// "50" typed in the badge means "50% OFF", and a real compare-price discount
// always wins so the badge and the price never contradict each other.
$badgeText = trim((string)$lp['badge']);
if ((int)$lp['discount_percent'] > 0) {
    $badgeText = (int)$lp['discount_percent'] . '% OFF';
} elseif ($badgeText !== '' && preg_match('/^\D{0,3}\d{1,3}\D{0,3}$/u', $badgeText) === 1) {
    $badgeText = (int)preg_replace('/\D+/', '', $badgeText) . '% OFF';
}
$money = static fn (int $cents): string => Helpers::money($cents);
$jsonld = [
    '@context' => 'https://schema.org',
    '@type' => 'Product',
    'name' => $lp['title'],
    'description' => mb_substr($lp['subheadline'] !== '' ? $lp['subheadline'] : $lp['description'], 0, 300),
    'image' => $images !== [] ? array_map(static fn (string $u): string => Helpers::imageUrl($u), array_slice($images, 0, 3)) : [],
    'brand' => ['@type' => 'Brand', 'name' => $brandName],
    'offers' => [
        '@type' => 'Offer',
        'price' => number_format($price / 100, 2, '.', ''),
        'priceCurrency' => $currency,
        'availability' => ($stock === null || $stock > 0) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
        'url' => LandingRepository::shareUrl($lp),
    ],
];
$lpPage = $lp;
$lpMeta = [
    'title' => ($lp['headline'] !== '' ? $lp['headline'] : $lp['title']) . ' · ' . $brandName,
    'description' => $lp['subheadline'] !== '' ? $lp['subheadline'] : mb_substr($lp['description'], 0, 150),
    'image' => $lp['cover'],
    'jsonld' => $jsonld,
];
require APP_ROOT . '/includes/lp-header.php';

if ($placed !== null) {
    $paidWith = (string)($placed['payment'] ?? 'cod');
    $paidNow = (int)($placed['paid_now_cents'] ?? 0);
    $dueLater = (int)($placed['due_later_cents'] ?? 0);
    $isWallet = isset($walletNumbers[$paidWith]);
    echo '<section class="lp-thanks"><div class="lp-wrap"><div class="lp-thanks-card">';
    echo '<span class="lp-thanks-ico">' . icon('check', 28) . '</span>';
    echo '<h1>Thank you' . ($placed['name'] !== '' ? ', ' . Helpers::e((string)$placed['name']) : '') . '!</h1>';
    echo '<p class="lp-thanks-lead">Your order is in. We will call you shortly to confirm before it ships.</p>';
    echo '<div class="lp-thanks-grid">';
    echo '<div><span>Order number</span><strong>' . Helpers::e((string)$placed['number']) . '</strong></div>';
    echo '<div><span>Total</span><strong>' . Helpers::e($money((int)$placed['total_cents'])) . '</strong></div>';
    echo '</div>';
    if ($isWallet && $walletNumbers[$paidWith] !== '') {
        $amountNow = $paidWith === 'cod_advance' ? (int)($placed['delivery_cents'] ?? 0) : (int)$placed['total_cents'];
        echo '<div class="lp-paybox"><h2>Pay with ' . Helpers::e($walletNames[$paidWith]) . '</h2>';
        echo '<p>Send <b>' . Helpers::e($money($amountNow)) . '</b> to the number below (' . Helpers::e($walletTypes[$paidWith]) . ') and put the order number in the reference.</p>';
        echo '<button type="button" class="lp-copy" data-copy="' . Helpers::e($walletNumbers[$paidWith]) . '">' . Helpers::e($walletNumbers[$paidWith]) . '<span data-copy-label>Copy</span></button>';
        echo '</div>';
    } elseif ($paidWith === 'cod_advance' && ($walletNumbers['nagad'] ?? '') !== '') {
        echo '<div class="lp-paybox"><h2>Send the delivery charge</h2>';
        echo '<p>Send <b>' . Helpers::e($money($paidNow > 0 ? $paidNow : (int)($placed['delivery_cents'] ?? 0))) . '</b> to this Nagad number and put your order number in the reference. We ship as soon as it arrives.</p>';
        echo '<button type="button" class="lp-copy" data-copy="' . Helpers::e($walletNumbers['nagad']) . '">' . Helpers::e($walletNumbers['nagad']) . '<span data-copy-label>Copy</span></button>';
        echo '</div>';
    } else {
        echo '<div class="lp-paybox"><h2>Cash on delivery</h2>';
        echo '<p>You pay when the parcel reaches your door. We call first to confirm the order.</p></div>';
    }
    if ($dueLater > 0) {
        echo '<p class="lp-thanks-due">' . ($paidNow > 0 ? 'Pay now: ' . Helpers::e($money($paidNow)) . ' · ' : '')
            . 'Pay on delivery: ' . Helpers::e($money($dueLater)) . '</p>';
    }
    echo '<div class="lp-thanks-actions">';
    echo '<a class="lp-btn-primary" href="/track?number=' . Helpers::e(rawurlencode((string)$placed['number'])) . '">' . icon('package', 16) . 'Track this order</a>';
    echo '<a class="lp-btn-ghost" href="/">Go to the shop</a>';
    echo '<a class="lp-btn-ghost" href="' . Helpers::e($lp['public_url']) . '">Order again</a>';
    echo '</div></div></div></section>';
    require APP_ROOT . '/includes/lp-footer.php';
    return;
}
?>

<section class="lp-hero">
  <div class="lp-wrap lp-hero-grid">

    <div class="lp-gallery">
      <?php if ($images !== []): ?>
        <div class="lp-shot">
          <?php if ($badgeText !== ''): ?><span class="lp-flag<?= (int)$lp['discount_percent'] > 0 ? '' : ' lp-flag-off' ?>"><?= Helpers::e($badgeText) ?></span><?php endif; ?>
          <button type="button" class="lp-shot-btn" data-lp-zoom="0" aria-label="View photo larger">
            <img data-lp-main <?= Helpers::imgAttrs($images[0], '(max-width: 1000px) 100vw, 620px', [480, 720, 960, 1200], true) ?> alt="<?= Helpers::e($lp['title']) ?>">
            <span class="lp-shot-zoom"><?= icon('search', 15) ?> View larger</span>
          </button>
        </div>
        <?php if (count($images) > 1): ?>
          <div class="lp-thumbs">
            <?php foreach ($images as $i => $img): ?>
              <button type="button" class="lp-thumb" data-lp-thumb data-index="<?= $i ?>" data-full="<?= Helpers::e(Helpers::imageUrl($img)) ?>" aria-current="<?= $i === 0 ? 'true' : 'false' ?>" aria-label="Photo <?= $i + 1 ?>">
                <img <?= Helpers::imgAttrs($img, '80px', [200, 320]) ?> alt="" loading="lazy">
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="lp-shot lp-shot-empty"><?= icon('image', 42) ?></div>
      <?php endif; ?>
    </div>

    <div class="lp-order-card">
      <?php if ($badgeText !== ''): ?><span class="lp-eyebrow"><?= icon('sparkles', 12) ?><?= Helpers::e($badgeText) ?></span><?php endif; ?>
      <h1 class="lp-h1"><?= Helpers::e($lp['headline'] !== '' ? $lp['headline'] : $lp['title']) ?></h1>
      <?php if ($lp['subheadline'] !== ''): ?><p class="lp-sub"><?= Helpers::e($lp['subheadline']) ?></p><?php endif; ?>

      <div class="lp-price-row">
        <span class="lp-price"><?= Helpers::e($money($lp['price_min_cents'])) ?><?php if ($lp['price_max_cents'] > $lp['price_min_cents']): ?><small>onwards</small><?php endif; ?></span>
        <?php if ($compare > $price): ?><s class="lp-was"><?= Helpers::e($money($compare)) ?></s><?php endif; ?>
        <?php if ($saving > 0): ?><span class="lp-save">Save <?= Helpers::e($money($saving)) ?></span><?php endif; ?>
      </div>
      <?php if ($stock !== null && $stock > 0 && $stock <= 10): ?>
        <p class="lp-stock"><?= icon('package', 13) ?> Only <?= (int)$stock ?> left in stock</p>
      <?php elseif ($stock !== null && $stock <= 0): ?>
        <div class="lp-alert" style="margin-top:10px"><?= icon('package', 16) ?><span>Out of stock right now. Call us and we will let you know when it is back.</span></div>
      <?php endif; ?>

      <?php if ($lp['has_timer']): ?>
        <div class="lp-count" data-lp-countdown data-ends="<?= (int)$lp['expires_ts'] ?>">
          <?= icon('clock', 14) ?>
          <span><strong>Offer ends in</strong></span>
          <span class="lp-count-nums">
            <span data-cd-d>0</span>d <span data-cd-h>00</span>:<span data-cd-m>00</span>:<span data-cd-s>00</span>
          </span>
        </div>
      <?php endif; ?>

      <form class="lp-form" id="lpForm" method="post" action="<?= Helpers::e($lp['public_url']) ?>"
            data-base="<?= $price ?>" data-inside="<?= (int)$lp['delivery_inside_cents'] ?>"
            data-outside="<?= (int)$lp['delivery_outside_cents'] ?>" data-free="<?= (int)$lp['free_delivery'] ?>" novalidate>
        <?= Session::csrfField() ?>
        <input type="hidden" name="form_started" value="">
        <div class="lp-hidden" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

        <h2 class="lp-form-title">Order now — no account needed</h2>
        <p class="lp-form-sub">Fill in your details and we call you to confirm.</p>

        <?php if (!empty($errors['form'])): ?>
          <div class="lp-alert"><?= icon('alert', 16) ?><span><?= Helpers::e((string)$errors['form']) ?></span></div>
        <?php endif; ?>

        <?php if ($lp['options'] !== []): ?>
          <div class="lp-field">
            <span class="lp-label"><?= Helpers::e($lp['options_label']) ?> <span class="req">*</span></span>
            <div class="lp-chips">
              <?php foreach ($lp['options'] as $i => $opt): ?>
                <label class="lp-chip">
                  <input type="radio" name="option" value="<?= Helpers::e($opt['label']) ?>" data-delta="<?= (int)$opt['delta_cents'] ?>"
                    <?= (($old['option'] ?? '') === $opt['label']) || (($old['option'] ?? '') === '' && $i === 0) ? 'checked' : '' ?>>
                  <span><?= Helpers::e($opt['label']) ?><?php if ((int)$opt['delta_cents'] !== 0): ?><em><?= (int)$opt['delta_cents'] > 0 ? '+' : '−' ?><?= Helpers::e($money(abs((int)$opt['delta_cents']))) ?></em><?php endif; ?></span>
                </label>
              <?php endforeach; ?>
            </div>
            <?php if (!empty($errors['option'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['option']) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="lp-field">
          <div class="lp-row2">
            <div>
              <label for="lpName">Full name <span class="req">*</span></label>
              <input class="lp-input" id="lpName" name="name" value="<?= Helpers::e($old['name']) ?>" placeholder="Your name" autocomplete="name" required>
              <?php if (!empty($errors['name'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['name']) ?></p><?php endif; ?>
            </div>
            <div>
              <label for="lpPhone">Mobile number <span class="req">*</span></label>
              <input class="lp-input" id="lpPhone" name="phone" value="<?= Helpers::e($old['phone']) ?>" inputmode="tel" placeholder="01XXXXXXXXX" autocomplete="tel" required>
              <?php if (!empty($errors['phone'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['phone']) ?></p><?php endif; ?>
            </div>
          </div>
        </div>

        <div class="lp-field" data-lp-loc
             data-inside="<?= (int)$lp['delivery_inside_cents'] ?>"
             data-outside="<?= (int)$lp['delivery_outside_cents'] ?>"
             data-free="<?= (int)$lp['free_delivery'] ?>">
          <span class="lp-label">Delivery area <span class="req">*</span></span>
          <div class="lp-loc">
            <div>
              <label for="lpDivision" class="lp-sublabel">Division</label>
              <select class="lp-select" id="lpDivision" name="division_id" data-selected="<?= Helpers::e($selDivision) ?>" required>
                <option value="">Select division</option>
                <?php foreach ($bd['divisions'] as $d): ?>
                  <option value="<?= Helpers::e($d['id']) ?>" <?= $selDivision === $d['id'] ? 'selected' : '' ?>><?= Helpers::e(($d['en'] ?? '') !== '' ? $d['en'] : $d['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="lpDistrict" class="lp-sublabel">District</label>
              <select class="lp-select" id="lpDistrict" name="district_id" data-selected="<?= Helpers::e($selDistrict) ?>" required>
                <option value="">Select district</option>
                <?php foreach ($bd['divisions'] as $d): foreach ($d['districts'] as $x): ?>
                  <option value="<?= Helpers::e($x['id']) ?>" data-division="<?= Helpers::e($d['id']) ?>" <?= $selDistrict === $x['id'] ? 'selected' : '' ?>><?= Helpers::e(($x['en'] ?? '') !== '' ? $x['en'] : $x['name']) ?></option>
                <?php endforeach; endforeach; ?>
              </select>
            </div>
            <div>
              <label for="lpThana" class="lp-sublabel">Thana / Upazila</label>
              <select class="lp-select" id="lpThana" name="area_id" data-selected="<?= Helpers::e($selArea) ?>" required>
                <option value="">Select district first</option>
              </select>
            </div>
          </div>
          <p class="lp-zone" data-lp-zone hidden></p>
          <?php if (!empty($errors['area_id'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['area_id']) ?></p><?php endif; ?>
        </div>

        <div class="lp-field">
          <label for="lpAddress">Full address <span class="req">*</span></label>
          <textarea class="lp-textarea" id="lpAddress" name="address" rows="2" placeholder="House, road, landmark" autocomplete="street-address" required><?= Helpers::e($old['address']) ?></textarea>
          <?php if (!empty($errors['address'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['address']) ?></p><?php endif; ?>
        </div>

        <div class="lp-field">
          <div class="lp-row2">
            <div>
              <span class="lp-label">Quantity</span>
              <div class="lp-qty" data-lp-qty>
                <button type="button" data-step="-1" aria-label="Decrease">−</button>
                <input type="number" name="quantity" value="<?= (int)($old['quantity'] ?: 1) ?>" min="1" max="10" inputmode="numeric" aria-label="Quantity">
                <button type="button" data-step="1" aria-label="Increase">+</button>
              </div>
            </div>
            <div>
              <label for="lpNote">Note (optional)</label>
              <input class="lp-input" id="lpNote" name="note" value="<?= Helpers::e($old['note']) ?>" placeholder="Delivery instructions" maxlength="200">
            </div>
          </div>
        </div>

        <div class="lp-pay-module">
          <div class="lp-pay-head">
            <h3>Payment method</h3>
            <span class="lp-pay-secure"><?= icon('shield', 12) ?> Secure checkout</span>
          </div>
          <div class="lp-pay">
            <?php if ((int)$lp['cod_enabled'] === 1): ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="cod" <?= ($old['payment_method'] ?? $paymentDefault) === 'cod' ? 'checked' : '' ?>>
                <span class="lp-pay-body">
                  <span class="lp-pay-title"><strong>Cash on delivery</strong><em class="lp-pay-tag">Pay ৳0 now</em></span>
                  <small>Pay the full amount when the parcel arrives.</small>
                </span>
              </label>
            <?php endif; ?>
            <?php if (in_array('cod_advance', $lp['payment_methods'], true)): ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="cod_advance" <?= ($old['payment_method'] ?? '') === 'cod_advance' ? 'checked' : '' ?>>
                <span class="lp-pay-body">
                  <span class="lp-pay-title"><strong>Delivery charge only</strong><em class="lp-pay-tag" data-lp-advance-tag>Pay <?= Helpers::e($money((int)$lp['delivery_inside_cents'])) ?> now</em></span>
                  <small>Send the delivery charge now, pay the rest at the door.</small>
                </span>
              </label>
            <?php endif; ?>
            <?php foreach ($lp['payment_methods'] as $method): ?>
              <?php if ($method === 'cod' || $method === 'cod_advance') { continue; } ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="<?= Helpers::e($method) ?>" <?= ($old['payment_method'] ?? '') === $method ? 'checked' : '' ?>>
                <span class="lp-pay-body">
                  <span class="lp-pay-title">
                    <strong><span class="lp-wallet-dot <?= Helpers::e($method) ?>"></span><?= Helpers::e($walletNames[$method]) ?> — full payment</strong>
                    <em class="lp-pay-tag" data-lp-full-tag>Pay <?= Helpers::e($money((int)$lp['price_min_cents'])) ?> now</em>
                  </span>
                  <small>Send the full amount now and get the order confirmed.</small>
                </span>
              </label>
            <?php endforeach; ?>
          </div>

          <?php if (in_array('cod_advance', $lp['payment_methods'], true)): ?>
            <?php $advWallet = in_array('nagad', $lp['payment_methods'], true) ? 'nagad' : (in_array('bkash', $lp['payment_methods'], true) ? 'bkash' : 'nagad'); ?>
            <div class="lp-pay-hint lp-hidden" data-lp-advance>
              <div class="lp-hint-head"><?= icon('wallet', 14) ?><strong>Send the delivery charge to this <?= Helpers::e($walletNames[$advWallet]) ?> number</strong></div>
              <div class="lp-wallet-row">
                <?php if ($walletNumbers[$advWallet] !== ''): ?>
                  <button type="button" class="lp-copy" data-copy="<?= Helpers::e($walletNumbers[$advWallet]) ?>"><?= Helpers::e($walletNumbers[$advWallet]) ?><span data-copy-label>Copy</span></button>
                  <span class="lp-wallet-type"><?= Helpers::e($walletNames[$advWallet]) ?> · <?= Helpers::e($walletTypes[$advWallet]) ?></span>
                <?php else: ?>
                  <span class="lp-wallet-missing">Our number is not set yet — place the order and we will call you.</span>
                <?php endif; ?>
              </div>
              <ol class="lp-hint-steps">
                <li>Send <b data-lp-pay-now>—</b> with Send Money, then paste the TrxID below.</li>
                <li>Pay the remaining <b data-lp-due-later>—</b> in cash when the parcel arrives.</li>
              </ol>
            </div>
          <?php endif; ?>

          <?php foreach ($lp['payment_methods'] as $method): ?>
            <?php if ($method === 'cod' || $method === 'cod_advance') { continue; } ?>
            <div class="lp-pay-hint lp-hidden" data-lp-wallet="<?= Helpers::e($method) ?>">
              <div class="lp-hint-head"><?= icon('wallet', 14) ?><strong>Send the full amount to this <?= Helpers::e($walletNames[$method]) ?> number</strong></div>
              <div class="lp-wallet-row">
                <?php if (($walletNumbers[$method] ?? '') !== ''): ?>
                  <button type="button" class="lp-copy" data-copy="<?= Helpers::e($walletNumbers[$method]) ?>"><?= Helpers::e($walletNumbers[$method]) ?><span data-copy-label>Copy</span></button>
                  <span class="lp-wallet-type"><?= Helpers::e($walletNames[$method]) ?> · <?= Helpers::e($walletTypes[$method]) ?></span>
                <?php else: ?>
                  <span class="lp-wallet-missing">Our number is not set yet — place the order and we will call you.</span>
                <?php endif; ?>
              </div>
              <ol class="lp-hint-steps">
                <li>Send <b data-lp-pay-now>—</b> with Send Money, then paste the TrxID below.</li>
                <li>We verify the transfer and call you to confirm.</li>
              </ol>
            </div>
          <?php endforeach; ?>

          <div class="lp-field lp-hidden" data-lp-trx style="margin:10px 0 0">
            <label for="lpTrx">Transaction ID (optional)</label>
            <input class="lp-input" id="lpTrx" name="trx_id" value="<?= Helpers::e($old['trx_id']) ?>" placeholder="e.g. 8N7A2K9Q1" maxlength="40">
            <?php if (!empty($errors['trx_id'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['trx_id']) ?></p><?php endif; ?>
          </div>
        </div>

        <div class="lp-summary">
          <div class="lp-summary-row"><span>Price per unit</span><span data-lp-unit><?= Helpers::e($money($price)) ?></span></div>
          <div class="lp-summary-row"><span>Subtotal</span><span data-lp-subtotal><?= Helpers::e($money($price)) ?></span></div>
          <div class="lp-summary-row"><span>Delivery charge</span><span data-lp-delivery class="lp-muted">Select your area</span></div>
          <div class="lp-summary-row total">
            <span>Total</span>
            <span><span data-lp-total><?= Helpers::e($money($price)) ?></span><em data-lp-total-note class="lp-total-note">+ delivery</em></span>
          </div>
          <?php if (($walletNumbers['nagad'] ?? '') !== ''): ?>
            <div class="lp-summary-pay">
              <span class="lp-wallet-dot nagad"></span>
              <span class="lp-summary-pay-txt">Delivery charge &amp; payment via Nagad <strong><?= Helpers::e($walletNumbers['nagad']) ?></strong></span>
              <button type="button" class="lp-copy-mini" data-copy="<?= Helpers::e($walletNumbers['nagad']) ?>">Copy</button>
            </div>
          <?php endif; ?>
        </div>

        <?php if ($stock !== null && $stock <= 0): ?>
          <button class="lp-submit" type="button" disabled>Out of stock</button>
        <?php else: ?>
          <button class="lp-submit" type="submit"><?= icon('cart', 18) ?><span data-submit-label><?= Helpers::e($lp['cta_label']) ?></span></button>
        <?php endif; ?>
        <p class="lp-form-foot"><?= icon('shield', 13) ?> We call to confirm every order. No account, no login.</p>
      </form>
    </div>
  </div>
</section>

<?php if (count($images) > 0): ?>
<div class="lp-lightbox" data-lp-lightbox hidden role="dialog" aria-modal="true" aria-label="Product photo">
  <button type="button" class="lp-lb-close" data-lb-close aria-label="Close photo"><?= icon('x', 22) ?></button>
  <button type="button" class="lp-lb-nav lp-lb-prev" data-lb-prev aria-label="Previous photo"><?= icon('chevron-left', 26) ?></button>
  <figure class="lp-lb-stage">
    <img <?= Helpers::imgAttrs($images[0], '94vw', [960, 1280, 1600]) ?> alt="<?= Helpers::e($lp['title']) ?>" data-lb-image>
    <figcaption class="lp-lb-count" data-lb-count>1 / <?= count($images) ?></figcaption>
  </figure>
  <button type="button" class="lp-lb-nav lp-lb-next" data-lb-next aria-label="Next photo"><?= icon('chevron-right', 26) ?></button>
</div>
<?php endif; ?>

<section class="lp-trust">
  <div class="lp-wrap lp-trust-grid">
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('truck', 17) ?></span><div><strong>Nationwide delivery</strong><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : '1–2 days in Dhaka, 2–4 days outside') ?></span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('banknote', 17) ?></span><div><strong>Cash on delivery</strong><span>Pay when the parcel arrives</span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('rotate', 17) ?></span><div><strong>Easy returns</strong><span>Swap or return if something is wrong</span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('phone', 17) ?></span><div><strong>Phone support</strong><span><?= Helpers::e($lp['phone'] !== '' ? $lp['phone'] : 'Ask us anything about your order') ?></span></div></div>
  </div>
</section>

<?php if ($lp['features'] !== []): ?>
<section class="lp-section">
  <div class="lp-wrap">
    <div class="lp-section-head">
      <h2>Why buy this</h2>
      <p>Everything you get, at a glance</p>
    </div>
    <div class="lp-benefits">
      <?php foreach ($lp['features'] as $feature): ?>
        <div class="lp-benefit">
          <span class="lp-benefit-ico"><?= icon('check', 17) ?></span>
          <strong><?= Helpers::e($feature) ?></strong>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if ($lp['description'] !== '' || $lp['faq'] !== []): ?>
<section class="lp-section">
  <div class="lp-wrap lp-detail">
    <?php if ($lp['description'] !== ''): ?>
      <article class="lp-prose">
        <h3>Product details</h3>
        <?php foreach (preg_split('/\n\s*\n/', $lp['description']) ?: [] as $para): ?>
          <p><?= nl2br(Helpers::e(trim($para))) ?></p>
        <?php endforeach; ?>
      </article>
    <?php endif; ?>
    <aside class="lp-side-card">
      <h3>Order summary</h3>
      <ul class="lp-side-list">
        <li><?= icon('truck', 15) ?><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : '1–2 days in Dhaka, 2–4 days outside') ?></span></li>
        <li><?= icon('banknote', 15) ?><span>Delivery: inside Dhaka <?= Helpers::e($money((int)$lp['delivery_inside_cents'])) ?>, outside <?= Helpers::e($money((int)$lp['delivery_outside_cents'])) ?><?= (int)$lp['free_delivery'] === 1 ? ' — currently free' : '' ?></span></li>
        <li><?= icon('credit-card', 15) ?><span>Payment: <?= Helpers::e(implode(' · ', array_map(static fn (string $m): string => match ($m) {
            'cod' => 'Cash on delivery',
            'cod_advance' => 'Delivery charge now',
            'nagad' => 'Nagad',
            'bkash' => 'bKash',
            default => ucfirst($m),
        }, $lp['payment_methods']))) ?></span></li>
        <li><?= icon('rotate', 15) ?><span>Return or exchange if the item is wrong or damaged</span></li>
      </ul>
      <p class="lp-side-note">We call to confirm every order before it goes to the courier.</p>
    </aside>
  </div>
</section>
<?php endif; ?>

<section class="lp-section">
  <div class="lp-wrap">
    <div class="lp-section-head"><h2>How to order</h2><p>Three steps, two minutes</p></div>
    <div class="lp-steps">
      <div class="lp-step"><b>1</b><strong>Fill the form</strong><span>Name, mobile, area and size — no login needed.</span></div>
      <div class="lp-step"><b>2</b><strong>Confirmation call</strong><span>We call to verify. For Nagad we check the TrxID.</span></div>
      <div class="lp-step"><b>3</b><strong>Receive the parcel</strong><span>Check the item, then pay the courier.</span></div>
    </div>
  </div>
</section>

<?php if ($lp['faq'] !== []): ?>
<section class="lp-section">
  <div class="lp-wrap lp-wrap-narrow">
    <div class="lp-section-head"><h2>Frequently asked</h2></div>
    <div class="lp-faq">
      <?php foreach ($lp['faq'] as $item): ?>
        <details>
          <summary><?= Helpers::e($item['q']) ?></summary>
          <p><?= Helpers::e($item['a']) ?></p>
        </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="lp-section">
  <div class="lp-wrap">
    <div class="lp-cta-band">
      <div>
        <h2>Order today</h2>
        <p><?= Helpers::e($lp['title']) ?> — from <?= Helpers::e($money($lp['price_min_cents'])) ?></p>
      </div>
      <button type="button" class="lp-submit" data-lp-scroll><?= icon('cart', 17) ?><span><?= Helpers::e($lp['cta_label']) ?></span></button>
    </div>
  </div>
</section>

<div class="lp-sticky" data-lp-sticky>
  <div class="lp-sticky-inner">
    <div class="lp-sticky-price">
      <small><?= Helpers::e($lp['options_label']) ?></small>
      <strong data-lp-sticky-total><?= Helpers::e($money($lp['price_min_cents'])) ?></strong>
    </div>
    <button type="button" class="lp-submit" data-lp-scroll><?= Helpers::e($lp['cta_label']) ?></button>
  </div>
</div>

<?php require APP_ROOT . '/includes/lp-footer.php';
