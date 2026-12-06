<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\AppException;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Security;
use AllStore\Core\Session;
use AllStore\Models\LandingRepository;
use AllStore\Services\ManualPayService;

/**
 * A single-product landing page that anyone can open from a shared link and
 * order from in one step: no menu to get lost in, no cart, no account.
 */
$slug = (string)($_GET['slug'] ?? '');
$lp = LandingRepository::findBySlug($slug);
if ($lp === null || (int)$lp['is_active'] !== 1) {
    http_response_code(404);
    require APP_ROOT . '/pages/404.php';
    return;
}

$wallet = ManualPayService::all();
$nagadNumber = (string)($wallet['nagad_number'] ?? '');
$nagadOn = !empty($wallet['nagad_on']);
$errors = [];
$old = ['name' => '', 'phone' => '', 'address' => '', 'quantity' => 1, 'option' => '', 'note' => '', 'trx_id' => ''];
$placed = null;

if (Request::isPost()) {
    Session::requireCsrf();
    if (!Security::rateLimit('landing_order:' . Request::ip(), 12, 600, true)) {
        $errors['form'] = 'একটু পরেই আবার চেষ্টা করুন।';
    } else {
        $old = [
            'name' => trim((string)Request::input('name', '')),
            'phone' => trim((string)Request::input('phone', '')),
            'address' => trim((string)Request::input('address', '')),
            'quantity' => (int)Request::input('quantity', 1),
            'option' => trim((string)Request::input('option', '')),
            'note' => trim((string)Request::input('note', '')),
            'trx_id' => trim((string)Request::input('trx_id', '')),
        ];
        try {
            $placed = LandingRepository::placeOrder($lp, $old);
        } catch (AppException $e) {
            $errors = $e->errors() ?: ['form' => $e->getMessage()];
            if ($errors === []) { $errors['form'] = $e->getMessage(); }
        }
    }
}

$title = $lp['title'];
$images = $lp['images'];
$price = (int)$lp['price_cents'];
$compare = (int)$lp['compare_cents'];
$saving = $compare > $price ? $compare - $price : 0;

$page = [
    'title' => $title . ' · ' . (string)\AllStore\Core\Config::get('app.name'),
    'description' => $lp['subheadline'] !== '' ? $lp['subheadline'] : mb_substr($lp['description'], 0, 155),
    'body_class' => 'page-landing',
    'no_newsletter' => true,
    'extra_css' => ['/assets/css/landing.css?v=' . (string)@filemtime(APP_ROOT . '/assets/css/landing.css')],
    'extra_js' => ['/assets/js/landing.js?v=' . (string)@filemtime(APP_ROOT . '/assets/js/landing.js')],
];
require APP_ROOT . '/includes/header.php';

$productJson = Helpers::json([
    '@context' => 'https://schema.org',
    '@type' => 'Product',
    'name' => $title,
    'image' => $images !== [] ? array_map(static fn (string $u): string => Helpers::imageUrl($u), array_slice($images, 0, 4)) : [''],
    'description' => mb_substr($lp['description'], 0, 400),
    'offers' => [
        '@type' => 'Offer',
        'price' => number_format($price / 100, 2, '.', ''),
        'priceCurrency' => (string)\AllStore\Core\Config::get('app.currency'),
        'availability' => 'https://schema.org/InStock',
    ],
]);
echo '<script type="application/ld+json">' . $productJson . '</script>';

if ($placed !== null) {
    echo '<section class="lp-section lp-thanks"><div class="container-narrow">';
    echo '<div class="lp-thanks-card">';
    echo '<span class="lp-thanks-badge">' . icon('check', 22) . '</span>';
    echo '<h1>ধন্যবাদ, ' . Helpers::e($old['name'] !== '' ? $old['name'] : 'আপনি') . '!</h1>';
    echo '<p class="lp-muted">আপনার অর্ডারটি পেয়েছি। আমরা শীঘ্রই ফোনে কনফার্ম করব।</p>';
    echo '<div class="lp-thanks-grid">';
    echo '<div><span>অর্ডার নম্বর</span><strong>' . Helpers::e($placed['number']) . '</strong></div>';
    echo '<div><span>মোট</span><strong>' . Helpers::e(Helpers::money((int)$placed['total_cents'])) . '</strong></div>';
    echo '</div>';
    if ($nagadOn && $nagadNumber !== '') {
        echo '<div class="lp-paybox"><strong>পেমেন্ট (Nagad)</strong>';
        echo '<p>নিচের নম্বরে <b>' . Helpers::e(Helpers::money((int)$placed['total_cents'])) . '</b> সেন্ড মানি করুন, তারপর অর্ডার নম্বরটি উল্লেখ করুন।</p>';
        echo '<div class="lp-paynumber" data-copy="' . Helpers::e($nagadNumber) . '">' . Helpers::e($nagadNumber) . '<span>কপি</span></div></div>';
    }
    echo '<div class="lp-thanks-actions"><a class="btn btn-primary" href="/">দোকানে ফিরে যান</a>';
    echo '<a class="btn btn-outline" href="' . Helpers::e($lp['public_url']) . '">আরেকটি অর্ডার</a></div>';
    echo '</div></div></section>';
    require APP_ROOT . '/includes/footer.php';
    return;
}
?>

<section class="lp-hero">
  <div class="container lp-hero-grid">
    <div class="lp-gallery" data-lp-gallery>
      <?php if ($images !== []): ?>
        <div class="lp-shot">
          <img data-lp-main <?= Helpers::imgAttrs($images[0], '(max-width: 900px) 100vw, 560px', [480, 720, 960, 1200], true) ?> alt="<?= Helpers::e($title) ?>">
          <?php if ($lp['discount_percent'] > 0): ?><span class="lp-ribbon"><?= (int)$lp['discount_percent'] ?>% ছাড়</span><?php endif; ?>
          <?php if ($lp['badge'] !== ''): ?><span class="lp-badge"><?= Helpers::e($lp['badge']) ?></span><?php endif; ?>
        </div>
        <?php if (count($images) > 1): ?>
          <div class="lp-thumbs">
            <?php foreach ($images as $i => $img): ?>
              <button type="button" class="lp-thumb<?= $i === 0 ? ' is-active' : '' ?>" data-lp-thumb data-full="<?= Helpers::e(Helpers::imageUrl($img)) ?>" aria-label="ছবি <?= $i + 1 ?>">
                <img <?= Helpers::imgAttrs($img, '96px', [200, 320]) ?> alt="">
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="lp-shot lp-shot-empty"><span><?= icon('image', 40) ?></span></div>
      <?php endif; ?>
    </div>

    <div class="lp-buybox">
      <?php if ($lp['badge'] !== ''): ?><span class="lp-eyebrow"><?= Helpers::e($lp['badge']) ?></span><?php endif; ?>
      <h1 class="lp-title"><?= Helpers::e($lp['headline'] !== '' ? $lp['headline'] : $title) ?></h1>
      <?php if ($lp['subheadline'] !== ''): ?><p class="lp-sub"><?= Helpers::e($lp['subheadline']) ?></p><?php endif; ?>

      <div class="lp-price-row">
        <span class="lp-price"><?= Helpers::e(Helpers::money($price)) ?></span>
        <?php if ($compare > $price): ?><s class="lp-compare"><?= Helpers::e(Helpers::money($compare)) ?></s><?php endif; ?>
        <?php if ($saving > 0): ?><span class="lp-saving">সেভ <?= Helpers::e(Helpers::money($saving)) ?></span><?php endif; ?>
      </div>

      <?php if ($lp['features'] !== []): ?>
        <ul class="lp-features">
          <?php foreach (array_slice($lp['features'], 0, 6) as $f): ?>
            <li><?= icon('check', 16) ?><span><?= Helpers::e($f) ?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <form class="lp-form" method="post" id="lpOrderForm" novalidate>
        <?= Session::csrfField() ?>
        <input type="hidden" name="slug" value="<?= Helpers::e($lp['slug']) ?>">
        <div class="lp-form-head"><strong>অর্ডার করতে ফর্মটি পূরণ করুন</strong><span>ক্যাশ অন ডেলিভারি / Nagad</span></div>

        <?php if (!empty($errors['form'])): ?><p class="lp-error"><?= Helpers::e($errors['form']) ?></p><?php endif; ?>

        <?php if ($lp['options'] !== []): ?>
          <label class="lp-label"><?= Helpers::e($lp['options_label'] !== '' ? $lp['options_label'] : 'অপশন') ?></label>
          <div class="lp-chips">
            <?php foreach ($lp['options'] as $i => $opt): ?>
              <label class="lp-chip">
                <input type="radio" name="option" value="<?= Helpers::e($opt) ?>" <?= $i === 0 ? 'checked' : '' ?>>
                <span><?= Helpers::e($opt) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?php if (!empty($errors['option'])): ?><p class="lp-error"><?= Helpers::e($errors['option']) ?></p><?php endif; ?>
        <?php endif; ?>

        <div class="lp-row">
          <div class="lp-field">
            <label class="lp-label" for="lpName">আপনার নাম</label>
            <input class="input" id="lpName" name="name" value="<?= Helpers::e($old['name']) ?>" required autocomplete="name">
            <?php if (!empty($errors['name'])): ?><p class="lp-error"><?= Helpers::e($errors['name']) ?></p><?php endif; ?>
          </div>
          <div class="lp-field">
            <label class="lp-label" for="lpPhone">মোবাইল নম্বর</label>
            <input class="input" id="lpPhone" name="phone" value="<?= Helpers::e($old['phone']) ?>" inputmode="tel" placeholder="01XXXXXXXXX" required autocomplete="tel">
            <?php if (!empty($errors['phone'])): ?><p class="lp-error"><?= Helpers::e($errors['phone']) ?></p><?php endif; ?>
          </div>
        </div>

        <div class="lp-field">
          <label class="lp-label" for="lpAddress">সম্পূর্ণ ঠিকানা</label>
          <textarea class="input" id="lpAddress" name="address" rows="2" required placeholder="বাসা/রোড, থানা, জেলা"><?= Helpers::e($old['address']) ?></textarea>
          <?php if (!empty($errors['address'])): ?><p class="lp-error"><?= Helpers::e($errors['address']) ?></p><?php endif; ?>
        </div>

        <div class="lp-row">
          <div class="lp-field">
            <label class="lp-label">পরিমাণ</label>
            <div class="lp-qty" data-lp-qty>
              <button type="button" data-step="-1" aria-label="কমান">−</button>
              <input class="input" type="number" name="quantity" value="<?= (int)$old['quantity'] ?: 1 ?>" min="1" max="10" inputmode="numeric">
              <button type="button" data-step="1" aria-label="বাড়ান">+</button>
            </div>
          </div>
          <div class="lp-field">
            <label class="lp-label" for="lpTrx">Nagad TrxID (ঐচ্ছিক)</label>
            <input class="input" id="lpTrx" name="trx_id" value="<?= Helpers::e($old['trx_id']) ?>" placeholder="পেমেন্ট করলে দিন">
          </div>
        </div>

        <div class="lp-field">
          <label class="lp-label" for="lpNote">নোট (ঐচ্ছিক)</label>
          <input class="input" id="lpNote" name="note" value="<?= Helpers::e($old['note']) ?>" placeholder="ডেলিভারি সম্পর্কিত নির্দেশনা">
        </div>

        <button class="btn btn-primary lp-submit" type="submit"><?= Helpers::e($lp['cta_label']) ?> · <span data-lp-total><?= Helpers::e(Helpers::money($price)) ?></span></button>
        <p class="lp-fineprint"><?= icon('shield', 14) ?> অর্ডার কনফার্ম করতে আমরা ফোন করব। কোনো অগ্রিম পেমেন্ট বাধ্যতামূলক নয়।</p>
      </form>

      <div class="lp-trust">
        <div><strong>দ্রুত ডেলিভারি</strong><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : 'ঢাকায় ১–২ দিন, বাইরে ২–৪ দিন') ?></span></div>
        <div><strong>সহজ রিটার্ন</strong><span>পণ্য ভুল হলে ফেরত</span></div>
        <?php if ($lp['phone'] !== ''): ?><div><strong>ফোনে অর্ডার</strong><a href="tel:<?= Helpers::e(preg_replace('/\s+/', '', $lp['phone'])) ?>"><?= Helpers::e($lp['phone']) ?></a></div><?php endif; ?>
      </div>
    </div>
  </div>
</section>

<section class="lp-strip">
  <div class="container-narrow lp-strip-grid">
    <div class="lp-strip-item"><span class="lp-strip-ico"><?= icon('truck', 18) ?></span><div><strong>সারাদেশে ডেলিভারি</strong><span><?= Helpers::e($lp['delivery_note'] !== '' ? $lp['delivery_note'] : 'ঢাকায় ১–২ দিন, বাইরে ২–৪ দিন') ?></span></div></div>
    <div class="lp-strip-item"><span class="lp-strip-ico"><?= icon('banknote', 18) ?></span><div><strong>ক্যাশ অন ডেলিভারি</strong><span>পণ্য হাতে পেয়ে টাকা দিন</span></div></div>
    <div class="lp-strip-item"><span class="lp-strip-ico"><?= icon('rotate', 18) ?></span><div><strong>সহজ রিটার্ন</strong><span>পণ্য সমস্যা থাকলে ফেরত</span></div></div>
  </div>
</section>

<?php if ($lp['description'] !== '' || $lp['faq'] !== []): ?>
<section class="lp-section">
  <div class="container-narrow">
    <?php if ($lp['description'] !== ''): ?>
      <article class="lp-prose">
        <h2>পণ্য সম্পর্কে</h2>
        <?php foreach (preg_split('/\n\s*\n/', $lp['description']) ?: [] as $para): ?>
          <p><?= nl2br(Helpers::e(trim($para))) ?></p>
        <?php endforeach; ?>
      </article>
    <?php endif; ?>

    <div class="lp-steps">
      <h2>যেভাবে অর্ডার করবেন</h2>
      <ol>
        <li><b>১</b><div><strong>ফর্ম পূরণ করুন</strong><span>নাম, মোবাইল ও ঠিকানা দিন</span></div></li>
        <li><b>২</b><div><strong>কনফার্মেশন কল</strong><span>আমরা ফোনে অর্ডার যাচাই করব</span></div></li>
        <li><b>৩</b><div><strong>পণ্য হাতে নিন</strong><span>ডেলিভারির সময় টাকা দিন</span></div></li>
      </ol>
    </div>

    <?php if ($lp['faq'] !== []): ?>
      <div class="lp-faq">
        <h2>সাধারণ প্রশ্ন</h2>
        <?php foreach ($lp['faq'] as $item): ?>
          <details class="lp-faq-item">
            <summary><?= Helpers::e($item['q']) ?></summary>
            <p><?= Helpers::e($item['a']) ?></p>
          </details>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<div class="lp-stickybar">
  <div class="container">
    <div><strong><?= Helpers::e(Helpers::money($price)) ?></strong><span><?= Helpers::e($lp['title']) ?></span></div>
    <a class="btn btn-primary" href="#lpOrderForm"><?= Helpers::e($lp['cta_label']) ?></a>
  </div>
</div>

<?php require APP_ROOT . '/includes/footer.php'; ?>
