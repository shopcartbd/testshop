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
 * payment methods are allowed and when the offer expires.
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
$nagadNumber = (string)($wallet['nagad_number'] ?? '');
$bkashNumber = (string)($wallet['bkash_number'] ?? '');
$walletNumbers = ['nagad' => $nagadNumber, 'bkash' => $bkashNumber];
$walletNames = ['nagad' => 'Nagad', 'bkash' => 'বিকাশ'];
$bd = LocationService::publicData();
$districtParents = [];
foreach ($bd['divisions'] as $d) {
    foreach ($d['districts'] as $x) { $districtParents[$x['id']] = $d['id']; }
}
$selDivision = (string)($old['division_id'] ?? '');
$selDistrict = (string)($old['district_id'] ?? '');
$selArea = (string)($old['area_id'] ?? '');
$currency = (string)Config::get('app.currency');

/* -------------------------------------------------------------- expired offer */
if ($lp['expired']) {
    $home = LandingRepository::homeFor($lp);
    $lpMeta = [
        'title' => 'অফারটি শেষ · ' . $brandName,
        'description' => 'এই অফারটির সময় শেষ হয়েছে।',
        'image' => $lp['cover'],
        'refresh' => $home,
        'refresh_after' => 6,
    ];
    $lpPage = $lp;
    Response::noCache();
    require APP_ROOT . '/includes/lp-header.php';
    echo '<section class="lp-expired"><div class="lp-wrap"><div class="lp-expired-card">';
    echo '<span class="lp-expired-ico">' . icon('clock', 26) . '</span>';
    echo '<h1>এই অফারটির সময় শেষ হয়েছে</h1>';
    echo '<p>“' . Helpers::e($lp['title']) . '” অফারটি আর চালু নেই। চিন্তার কিছু নেই — দোকানে এখনো নতুন অফার ও পণ্য রয়েছে।</p>';
    echo '<div class="lp-thanks-actions" style="margin-top:14px"><a class="lp-btn-primary" href="' . Helpers::e($home) . '">' . icon('arrow-right', 16) . 'দোকানে যান</a>';
    if ($lp['phone'] !== '') {
        echo '<a class="lp-btn-ghost" href="tel:' . Helpers::e(preg_replace('/\s+/', '', $lp['phone'])) . '">' . icon('phone', 15) . Helpers::e($lp['phone']) . '</a>';
    }
    echo '</div>';
    echo '<p class="lp-expired-note">কয়েক সেকেন্ডের মধ্যে আপনাকে দোকানে নিয়ে যাওয়া হবে…</p>';
    echo '</div></div></section>';
    require APP_ROOT . '/includes/lp-footer.php';
    return;
}

/* ------------------------------------------------------------- place an order */
$errors = [];
$old = ['name' => '', 'phone' => '', 'address' => '', 'quantity' => 1, 'option' => '', 'note' => '', 'trx_id' => '', 'area' => 'inside'];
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
        'area' => (string)Request::input('area', ''),
        'division_id' => (string)Request::input('division_id', ''),
        'district_id' => (string)Request::input('district_id', ''),
        'area_id' => (string)Request::input('area_id', ''),
        'payment_method' => (string)Request::input('payment_method', $paymentDefault),
    ];
    if (!Security::rateLimit('landing_order:' . Request::ip(), 10, 600, true)) {
        Session::forget('lp_order_ok');
        $errors['form'] = 'একটু পরেই আবার চেষ্টা করুন।';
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
            if (($errors['form'] ?? '') === '' ) { $errors['form'] = 'অর্ডারটি নেওয়া যায়নি, আবার চেষ্টা করুন।'; }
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

/** 123 -> ১২৩ (shoppers read Bengali digits, so prices and counts match the copy) */
$bn = static function (string|int $n): string {
    static $map = ['0'=>'০','1'=>'১','2'=>'২','3'=>'৩','4'=>'৪','5'=>'৫','6'=>'৬','7'=>'৭','8'=>'৮','9'=>'৯'];
    return strtr((string)$n, $map);   // array form: byte-wise strtr would corrupt the multi-byte digits
};

// A merchant who types "50" in the badge means "৫০% ছাড়", not a bare number.
$badgeText = trim((string)$lp['badge']);
if ($badgeText !== '' && preg_match('/^\D{0,3}\d{1,3}\D{0,3}$/u', $badgeText) === 1) {
    $badgeText = $bn((int)preg_replace('/\D+/', '', $badgeText)) . '% ছাড়';
}
if ($badgeText === '' && $lp['discount_percent'] > 0) { $badgeText = $bn($lp['discount_percent']) . '% ছাড়'; }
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
    echo '<section class="lp-thanks"><div class="lp-wrap"><div class="lp-thanks-card">';
    echo '<span class="lp-thanks-ico">' . icon('check', 28) . '</span>';
    echo '<h1>ধন্যবাদ' . ($placed['name'] !== '' ? ', ' . Helpers::e((string)$placed['name']) : '') . '!</h1>';
    echo '<p class="lp-thanks-lead">আপনার অর্ডারটি পেয়েছি। আমরা শীঘ্রই ফোন করে কনফার্ম করব।</p>';
    $paidNow = (int)($placed['paid_now_cents'] ?? 0);
    $dueLater = (int)($placed['due_later_cents'] ?? 0);
    echo '<div class="lp-thanks-grid">';
    echo '<div><span>অর্ডার নম্বর</span><strong>' . Helpers::e((string)$placed['number']) . '</strong></div>';
    echo '<div><span>মোট</span><strong>' . Helpers::e(Helpers::money((int)$placed['total_cents'])) . '</strong></div>';
    echo '</div>';
    if (isset($walletNumbers[$paidWith])) {
        $wNumber = $walletNumbers[$paidWith];
        echo '<div class="lp-paybox"><h2>পেমেন্ট (' . Helpers::e($walletNames[$paidWith]) . ')</h2>';
        echo '<p>নিচের নম্বরে <b>' . Helpers::e(Helpers::money((int)$placed['total_cents'])) . '</b> সেন্ড মানি করে অর্ডার নম্বরটি রেফারেন্সে লিখুন। টাকা পাঠানোর পর TrxID ফোনে জানালেও চলবে।</p>';
        if ($wNumber !== '') {
            echo '<button type="button" class="lp-copy" data-copy="' . Helpers::e($wNumber) . '">' . Helpers::e($wNumber) . '<span data-copy-label>কপি</span></button>';
        }
        echo '</div>';
    } else {
        echo '<div class="lp-paybox"><h2>ক্যাশ অন ডেলিভারি</h2>';
        echo '<p>পণ্য হাতে পেয়ে টাকা পরিশোধ করবেন। ডেলিভারিম্যান আসার আগে আমরা ফোনে কনফার্ম করব।</p></div>';
    }
    if ($dueLater > 0) {
        echo '<p class="lp-thanks-due">' . ($paidNow > 0 ? 'এখন পাঠাতে হবে ' . Helpers::e(Helpers::money($paidNow)) . ' · ' : '')
            . 'পণ্য হাতে পেয়ে বাকি ' . Helpers::e(Helpers::money($dueLater)) . ' টাকা দিবেন।</p>';
    }
    echo '<div class="lp-thanks-actions">';
    echo '<a class="lp-btn-primary" href="/track?number=' . Helpers::e(rawurlencode((string)$placed['number'])) . '">' . icon('package', 16) . 'অর্ডার ট্র্যাক করুন</a>';
    echo '<a class="lp-btn-ghost" href="/">দোকানে যান</a>';
    echo '<a class="lp-btn-ghost" href="' . Helpers::e($lp['public_url']) . '">আরেকটি অর্ডার</a>';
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
          <?php if ($lp['discount_percent'] > 0): ?>
            <span class="lp-flag"><?= $bn($lp['discount_percent']) ?>% ছাড়</span>
          <?php elseif ($badgeText !== ''): ?>
            <span class="lp-flag lp-flag-off"><?= Helpers::e($badgeText) ?></span>
          <?php endif; ?>
          <img data-lp-main <?= Helpers::imgAttrs($images[0], '(max-width: 1000px) 100vw, 560px', [480, 720, 960, 1200], true) ?> alt="<?= Helpers::e($lp['title']) ?>">
        </div>
        <?php if (count($images) > 1): ?>
          <div class="lp-thumbs">
            <?php foreach ($images as $i => $img): ?>
              <button type="button" class="lp-thumb" data-lp-thumb data-full="<?= Helpers::e(Helpers::imageUrl($img)) ?>" aria-current="<?= $i === 0 ? 'true' : 'false' ?>" aria-label="ছবি <?= $i + 1 ?>">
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
        <span class="lp-price"><?= Helpers::e(Helpers::money($lp['price_min_cents'])) ?><?php if ($lp['price_max_cents'] > $lp['price_min_cents']): ?><small>থেকে শুরু</small><?php endif; ?></span>
        <?php if ($compare > $price): ?><s class="lp-was"><?= Helpers::e(Helpers::money($compare)) ?></s><?php endif; ?>
        <?php if ($saving > 0): ?><span class="lp-save"><?= Helpers::e(Helpers::money($saving)) ?> সেভ</span><?php endif; ?>
      </div>
      <?php if ($stock !== null && $stock > 0 && $stock <= 10): ?>
        <p class="lp-stock"><?= icon('package', 13) ?> স্টকে মাত্র <?= (int)$stock ?>টি বাকি</p>
      <?php elseif ($stock !== null && $stock <= 0): ?>
        <div class="lp-alert" style="margin-top:10px"><?= icon('package', 16) ?><span>এই মুহূর্তে স্টক শেষ। শীঘ্রই আবার পাওয়া যাবে — প্রয়োজনে আমাদের ফোন করুন।</span></div>
      <?php endif; ?>

      <?php if ($lp['has_timer']): ?>
        <div class="lp-count" data-lp-countdown data-ends="<?= (int)$lp['expires_ts'] ?>">
          <?= icon('clock', 14) ?>
          <span><strong>অফার শেষ হচ্ছে</strong></span>
          <span class="lp-count-nums">
            <span data-cd-d>0</span>দিন <span data-cd-h>00</span>:<span data-cd-m>00</span>:<span data-cd-s>00</span>
          </span>
        </div>
      <?php endif; ?>

      <form class="lp-form" id="lpForm" method="post" action="<?= Helpers::e($lp['public_url']) ?>"
            data-base="<?= $price ?>" data-inside="<?= (int)$lp['delivery_inside_cents'] ?>"
            data-outside="<?= (int)$lp['delivery_outside_cents'] ?>" data-free="<?= (int)$lp['free_delivery'] ?>" novalidate>
        <?= Session::csrfField() ?>
        <input type="hidden" name="form_started" value="">
        <div class="lp-hidden" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

        <h2 class="lp-form-title">অর্ডার করতে নিচের তথ্য দিন</h2>
        <p class="lp-form-sub">লগইন লাগবে না — মোবাইল নম্বর দিলেই অর্ডার হয়ে যাবে।</p>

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
                  <span><?= Helpers::e($opt['label']) ?><?php if ((int)$opt['delta_cents'] !== 0): ?><em><?= (int)$opt['delta_cents'] > 0 ? '+' : '−' ?><?= Helpers::e(Helpers::money(abs((int)$opt['delta_cents']))) ?></em><?php endif; ?></span>
                </label>
              <?php endforeach; ?>
            </div>
            <?php if (!empty($errors['option'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['option']) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="lp-field">
          <div class="lp-row2">
            <div>
              <label for="lpName">আপনার নাম <span class="req">*</span></label>
              <input class="lp-input" id="lpName" name="name" value="<?= Helpers::e($old['name']) ?>" placeholder="পুরো নাম" autocomplete="name" required>
              <?php if (!empty($errors['name'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['name']) ?></p><?php endif; ?>
            </div>
            <div>
              <label for="lpPhone">মোবাইল নম্বর <span class="req">*</span></label>
              <input class="lp-input" id="lpPhone" name="phone" value="<?= Helpers::e($old['phone']) ?>" inputmode="tel" placeholder="01XXXXXXXXX" autocomplete="tel" required>
              <?php if (!empty($errors['phone'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['phone']) ?></p><?php endif; ?>
            </div>
          </div>
        </div>

        <div class="lp-field">
          <label for="lpAddress">সম্পূর্ণ ঠিকানা <span class="req">*</span></label>
          <textarea class="lp-textarea" id="lpAddress" name="address" rows="2" placeholder="বাসা/রোড, থানা, জেলা" autocomplete="street-address" required><?= Helpers::e($old['address']) ?></textarea>
          <?php if (!empty($errors['address'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['address']) ?></p><?php endif; ?>
        </div>

        <div class="lp-field">
          <div class="lp-row2">
            <div>
              <span class="lp-label">পরিমাণ</span>
              <div class="lp-qty" data-lp-qty>
                <button type="button" data-step="-1" aria-label="কমান">−</button>
                <input type="number" name="quantity" value="<?= (int)($old['quantity'] ?: 1) ?>" min="1" max="10" inputmode="numeric" aria-label="পরিমাণ">
                <button type="button" data-step="1" aria-label="বাড়ান">+</button>
              </div>
            </div>
          </div>
        </div>

        <div class="lp-field" data-lp-loc
             data-inside="<?= (int)$lp['delivery_inside_cents'] ?>"
             data-outside="<?= (int)$lp['delivery_outside_cents'] ?>"
             data-free="<?= (int)$lp['free_delivery'] ?>"
             data-dhaka="<?= Helpers::e((string)($districtParents['BD3026'] ?? 'BD30')) ?>">
          <span class="lp-label">ডেলিভারি এলাকা <span class="req">*</span></span>
          <div class="lp-loc">
            <div>
              <label for="lpDivision" class="lp-sublabel">বিভাগ</label>
              <select class="lp-select" id="lpDivision" name="division_id" data-selected="<?= Helpers::e($selDivision) ?>" required>
                <option value="">বিভাগ বেছে নিন</option>
                <?php foreach ($bd['divisions'] as $d): ?>
                  <option value="<?= Helpers::e($d['id']) ?>" <?= $selDivision === $d['id'] ? 'selected' : '' ?>><?= Helpers::e($d['name']) ?><?= $d['id'] === 'BD30' ? ' · ভিতরে' : '' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="lpDistrict" class="lp-sublabel">জেলা</label>
              <select class="lp-select" id="lpDistrict" name="district_id" data-selected="<?= Helpers::e($selDistrict) ?>" required>
                <option value="">আগে বিভাগ বেছে নিন</option>
                <?php foreach ($bd['divisions'] as $d): foreach ($d['districts'] as $x): ?>
                  <option value="<?= Helpers::e($x['id']) ?>" data-division="<?= Helpers::e($d['id']) ?>" <?= $selDistrict === $x['id'] ? 'selected' : '' ?>><?= Helpers::e($x['name']) ?></option>
                <?php endforeach; endforeach; ?>
              </select>
            </div>
            <div>
              <label for="lpThana" class="lp-sublabel">থানা / উপজেলা</label>
              <select class="lp-select" id="lpThana" name="area_id" data-selected="<?= Helpers::e($selArea) ?>" required>
                <option value="">আগে জেলা বেছে নিন</option>
              </select>
            </div>
          </div>
          <p class="lp-zone" data-lp-zone hidden></p>
          <?php if (!empty($errors['area_id'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['area_id']) ?></p><?php endif; ?>
          <?php if (!empty($errors['area'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['area']) ?></p><?php endif; ?>
        </div>

        <div class="lp-field">
          <span class="lp-label">পেমেন্ট পদ্ধতি</span>
          <div class="lp-pay">
            <?php if ((int)$lp['cod_enabled'] === 1): ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="cod" <?= ($old['payment_method'] ?? $paymentDefault) === 'cod' ? 'checked' : '' ?>>
                <span><strong>ক্যাশ অন ডেলিভারি</strong><small>পণ্য হাতে পেয়ে টাকা দিন</small></span>
              </label>
            <?php endif; ?>
            <?php if (in_array('cod_advance', $lp['payment_methods'], true)): ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="cod_advance" <?= ($old['payment_method'] ?? '') === 'cod_advance' ? 'checked' : '' ?>>
                <span><strong>শুধু ডেলিভারি চার্জ অ্যাডভান্স</strong><small>এখন শুধু ডেলিভারি চার্জ পাঠান, বাকি টাকা পণ্য হাতে পেয়ে</small></span>
              </label>
            <?php endif; ?>
            <?php foreach ($lp['payment_methods'] as $method): ?>
              <?php if ($method === 'cod' || $method === 'cod_advance') { continue; } ?>
              <label class="lp-pay-option">
                <input type="radio" name="payment_method" value="<?= Helpers::e($method) ?>" <?= ($old['payment_method'] ?? '') === $method ? 'checked' : '' ?>>
                <span><strong><?= Helpers::e($walletNames[$method]) ?> — পুরো পেমেন্ট</strong><small>পুরো টাকা এখনই সেন্ড মানি করুন</small></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?php if (in_array('cod_advance', $lp['payment_methods'], true)): ?>
            <div class="lp-pay-hint lp-hidden" data-lp-advance>
              <?= icon('wallet', 13) ?>
              <span>এখন শুধু <b data-lp-advance-amount><?= Helpers::e(Helpers::money((int)$lp['delivery_inside_cents'])) ?></b> ডেলিভারি চার্জ পাঠাবেন (Nagad/বিকাশ যেকোনোটা), বাকিটা পণ্য হাতে পেয়ে।</span>
            </div>
          <?php endif; ?>
          <?php foreach ($lp['payment_methods'] as $method): ?>
            <?php if ($method === 'cod' || $method === 'cod_advance') { continue; } ?>
            <div class="lp-pay-hint lp-hidden" data-lp-wallet="<?= Helpers::e($method) ?>">
              <?= icon('phone', 13) ?>
              <span><?= Helpers::e($walletNames[$method]) ?>-এ নিচের নম্বরে <b data-lp-total><?= Helpers::e(Helpers::money($price)) ?></b> সেন্ড মানি করুন (Personal), তারপর TrxID লিখুন — না পারলে পরে ফোনেও জানাতে পারবেন।</span>
              <?php if (($walletNumbers[$method] ?? '') !== ''): ?>
                <button type="button" class="lp-copy lp-copy-sm" data-copy="<?= Helpers::e($walletNumbers[$method]) ?>"><?= Helpers::e($walletNumbers[$method]) ?><span data-copy-label>কপি</span></button>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <div class="lp-field lp-hidden" data-lp-trx style="margin:10px 0 0">
            <label for="lpTrx">TrxID (ঐচ্ছিক)</label>
            <input class="lp-input" id="lpTrx" name="trx_id" value="<?= Helpers::e($old['trx_id']) ?>" placeholder="যেমন 8N7A2K9Q1" maxlength="40">
            <?php if (!empty($errors['trx_id'])): ?><p class="lp-err"><?= Helpers::e((string)$errors['trx_id']) ?></p><?php endif; ?>
          </div>
        </div>

        <div class="lp-field">
          <label for="lpNote">নোট (ঐচ্ছিক)</label>
          <input class="lp-input" id="lpNote" name="note" value="<?= Helpers::e($old['note']) ?>" placeholder="ডেলিভারি সম্পর্কিত নির্দেশনা" maxlength="200">
        </div>

        <div class="lp-summary">
          <div class="lp-summary-row"><span>প্রতি পিস</span><span data-lp-unit><?= Helpers::e(Helpers::money($price)) ?></span></div>
          <div class="lp-summary-row"><span>সাবটোটাল</span><span data-lp-subtotal><?= Helpers::e(Helpers::money($price)) ?></span></div>
          <div class="lp-summary-row"><span>ডেলিভারি চার্জ</span><span data-lp-delivery><?= (int)$lp['free_delivery'] === 1 ? 'ফ্রি' : Helpers::e(Helpers::money((int)$lp['delivery_inside_cents'])) ?></span></div>
          <div class="lp-summary-row total"><span>সর্বমোট</span><span data-lp-total><?= Helpers::e(Helpers::money($price + ((int)$lp['free_delivery'] === 1 ? 0 : (int)$lp['delivery_inside_cents']))) ?></span></div>
        </div>

        <?php if ($stock !== null && $stock <= 0): ?>
          <button class="lp-submit" type="button" disabled>স্টক শেষ</button>
        <?php else: ?>
          <button class="lp-submit" type="submit"><?= icon('cart', 18) ?><span data-submit-label><?= Helpers::e($lp['cta_label']) ?></span></button>
        <?php endif; ?>
        <p class="lp-form-foot"><?= icon('shield', 13) ?> অর্ডার কনফার্ম করতে আমরা ফোন করি। লগইন লাগে না।</p>
      </form>
    </div>
  </div>
</section>

<section class="lp-trust">
  <div class="lp-wrap lp-trust-grid">
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('truck', 17) ?></span><div><strong>সারাদেশে ডেলিভারি</strong><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : 'ঢাকায় ১–২ দিন, বাইরে ২–৪ দিন') ?></span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('banknote', 17) ?></span><div><strong>ক্যাশ অন ডেলিভারি</strong><span>পণ্য হাতে পেয়ে টাকা</span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('rotate', 17) ?></span><div><strong>সহজ রিটার্ন</strong><span>পণ্যে সমস্যা হলে ফেরত</span></div></div>
    <div class="lp-trust-item"><span class="lp-trust-ico"><?= icon('phone', 17) ?></span><div><strong>ফোনে সাপোর্ট</strong><span><?= Helpers::e($lp['phone'] !== '' ? $lp['phone'] : 'অর্ডার সংক্রান্ত যেকোনো প্রশ্নে') ?></span></div></div>
  </div>
</section>

<?php if ($lp['features'] !== []): ?>
<section class="lp-section">
  <div class="lp-wrap">
    <div class="lp-section-head">
      <h2>কেন এই অফার</h2>
      <p>যা যা পাচ্ছেন — এক নজরে</p>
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
        <h3>পণ্য সম্পর্কে বিস্তারিত</h3>
        <?php foreach (preg_split('/\n\s*\n/', $lp['description']) ?: [] as $para): ?>
          <p><?= nl2br(Helpers::e(trim($para))) ?></p>
        <?php endforeach; ?>
      </article>
    <?php endif; ?>
    <aside class="lp-side-card">
      <h3>অর্ডারের তথ্য</h3>
      <ul class="lp-side-list">
        <li><?= icon('truck', 15) ?><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : 'ঢাকায় ১–২ দিন, ঢাকার বাইরে ২–৪ দিন') ?></span></li>
        <li><?= icon('banknote', 15) ?><span>ডেলিভারি চার্জ: ঢাকায় <?= Helpers::e(Helpers::money((int)$lp['delivery_inside_cents'])) ?>, বাইরে <?= Helpers::e(Helpers::money((int)$lp['delivery_outside_cents'])) ?><?= (int)$lp['free_delivery'] === 1 ? ' (এখন ফ্রি!)' : '' ?></span></li>
        <li><?= icon('credit-card', 15) ?><span>পেমেন্ট: <?= (int)$lp['cod_enabled'] === 1 ? 'ক্যাশ অন ডেলিভারি' : '' ?><?= (int)$lp['cod_enabled'] === 1 && in_array('cod_advance', $lp['payment_methods'], true) ? ' · শুধু ডেলিভারি চার্জ' : '' ?><?= ((int)$lp['cod_enabled'] === 1 && (int)$lp['nagad_enabled'] === 1) ? ' · ' : '' ?><?= in_array('nagad', $lp['payment_methods'], true) ? 'Nagad' : '' ?><?= in_array('bkash', $lp['payment_methods'], true) ? (in_array('nagad', $lp['payment_methods'], true) ? '/বিকাশ' : 'বিকাশ') : '' ?><?= (in_array('nagad', $lp['payment_methods'], true) || in_array('bkash', $lp['payment_methods'], true)) ? ' ফুল পেমেন্ট' : '' ?></span></li>
        <li><?= icon('rotate', 15) ?><span>পণ্য ভুল বা ক্ষতিগ্রস্ত হলে রিটার্ন/এক্সচেঞ্জ</span></li>
      </ul>
      <p class="lp-side-note">অর্ডার করার পর আমাদের টিম ফোন করে কনফার্ম করবে — তারপরই কুরিয়ারে যাবে।</p>
    </aside>
  </div>
</section>
<?php endif; ?>

<section class="lp-section">
  <div class="lp-wrap">
    <div class="lp-section-head"><h2>যেভাবে অর্ডার করবেন</h2><p>তিন ধাপেই কাজ শেষ</p></div>
    <div class="lp-steps">
      <div class="lp-step"><b>১</b><strong>ফর্ম পূরণ করুন</strong><span>নাম, মোবাইল, ঠিকানা ও সাইজ দিন — লগইন লাগবে না।</span></div>
      <div class="lp-step"><b>২</b><strong>কনফার্মেশন কল</strong><span>আমরা ফোনে অর্ডার যাচাই করব। Nagad হলে TrxID মিলিয়ে নেব।</span></div>
      <div class="lp-step"><b>৩</b><strong>পণ্য হাতে নিন</strong><span>কুরিয়ার পৌঁছে দিলে পণ্য দেখে টাকা পরিশোধ করুন।</span></div>
    </div>
  </div>
</section>

<?php if ($lp['faq'] !== []): ?>
<section class="lp-section">
  <div class="lp-wrap lp-wrap-narrow">
    <div class="lp-section-head"><h2>সাধারণ প্রশ্ন</h2></div>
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
        <h2>আজই অর্ডার করুন</h2>
        <p><?= Helpers::e($lp['title']) ?> — <?= Helpers::e(Helpers::money($lp['price_min_cents'])) ?> থেকে</p>
      </div>
      <button type="button" class="lp-submit" data-lp-scroll><?= icon('cart', 17) ?><span><?= Helpers::e($lp['cta_label']) ?></span></button>
    </div>
  </div>
</section>

<div class="lp-sticky">
  <div class="lp-wrap lp-sticky-inner">
    <div class="lp-sticky-price">
      <strong data-lp-sticky-total><?= Helpers::e(Helpers::money($lp['price_min_cents'])) ?></strong>
      <span><?= Helpers::e($lp['title']) ?></span>
    </div>
    <button type="button" class="lp-submit" data-lp-scroll><?= Helpers::e($lp['cta_label']) ?></button>
  </div>
</div>

<?php require APP_ROOT . '/includes/lp-footer.php'; ?>
