<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Models\CmsRepository;
require_once APP_ROOT . '/includes/components.php';
$sale = CmsRepository::flashSale();
$products = $sale ? CmsRepository::flashProducts(24) : [];
$endsAt = (string)($sale['ends_at'] ?? '');
$endsTs = $endsAt !== '' ? strtotime($endsAt) : false;
$endsLabel = $endsTs ? date('D, j M · g:i A', $endsTs) : '';
$page = [
    'title' => ($sale ? (string)$sale['name'] : 'Flash sale') . ' · AllStore',
    'description' => 'Limited-time prices on selected products.',
    'body_class' => 'page-flash',
    'extra_css' => ['/assets/css/flash.css?v=20261126b'],
    'extra_js' => ['/assets/js/flash.js?v=20261125a'],
];
require APP_ROOT . '/includes/header.php';
echo breadcrumbs([['name'=>'Flash sale']]);
echo '<section class="section" style="padding-top:var(--sp-4)"><div class="container">';

if (!$sale || $products === []) {
    echo '<div class="flash-empty-state">';
    echo '<span class="flash-empty-icon">' . icon('sparkles', 30) . '</span>';
    echo '<h1>No flash sale running right now</h1>';
    echo '<p>The next drop lands soon. Until then everything on sale is already marked down in the shop — deals, clearance and bundle prices included.</p>';
    echo '<div class="row wrap" style="gap:10px;justify-content:center;margin-top:18px">';
    echo '<a class="btn btn-primary" href="/shop">' . icon('grid', 16) . ' Browse the shop</a>';
    echo '<a class="btn btn-outline" href="/deals">' . icon('tag', 16) . ' See all deals</a>';
    echo '</div></div>';
    echo '</div></section>';
    require APP_ROOT . '/includes/footer.php';
    return;
}

$count = count($products);
$bestOff = 0;
$almostGone = 0;
foreach ($products as $p) {
    $regular = (int)($p['price_cents'] ?? 0);
    $now = (int)($p['sale_price_cents'] ?? $regular);
    // same base the product card uses, so the headline matches the badge
    $off = Helpers::percentOff($now, max($regular, (int)($p['compare_cents'] ?? 0)));
    if ($off > $bestOff) { $bestOff = $off; }
    if ((int)($p['stock'] ?? 0) <= 8) { $almostGone++; }
}
$timerBoxes = '<div class="cd-box"><strong data-cd>00</strong><span>Days</span></div>'
    . '<div class="cd-box"><strong data-cd>00</strong><span>Hrs</span></div>'
    . '<div class="cd-box"><strong data-cd>00</strong><span>Min</span></div>'
    . '<div class="cd-box"><strong data-cd>00</strong><span>Sec</span></div>';

/* ---------------------------------------------------------------- hero */
echo '<div class="flash-hero">';
echo '<div class="flash-hero-main">';
echo '<span class="flash-eyebrow">' . icon('sparkles', 13) . 'Limited-time drop</span>';
echo '<h1 class="flash-hero-title">' . Helpers::e((string)$sale['name']) . '</h1>';
echo '<p class="flash-hero-sub">' . $count . ' product' . ($count === 1 ? '' : 's') . ' at flash prices'
    . ($endsLabel !== '' ? ' — ends ' . Helpers::e($endsLabel) : '') . '. When the timer stops, the prices go back up.</p>';
echo '<div class="flash-stats">';
echo '<div class="flash-stat"><strong>' . $count . '</strong><span>Live deals</span></div>';
if ($bestOff > 0) { echo '<div class="flash-stat"><strong>' . $bestOff . '%</strong><span>Biggest saving</span></div>'; }
if ($almostGone > 0) { echo '<div class="flash-stat is-hot"><strong>' . $almostGone . '</strong><span>Almost gone</span></div>'; }
echo '</div></div>';
echo '<div class="flash-hero-timer">';
if ($endsAt !== '') {
    echo '<span class="countdown-label">Ends in</span>';
    echo '<div class="countdown" data-countdown="' . Helpers::e($endsAt) . '">' . $timerBoxes . '</div>';
    echo '<a class="flash-hero-cta" href="#flash-grid">' . icon('cart', 15) . ' Shop the deals</a>';
} else {
    echo '<span class="countdown-label">Open now</span>';
    echo '<a class="flash-hero-cta" href="#flash-grid">' . icon('cart', 15) . ' Shop the deals</a>';
}
echo '</div></div>';

/* --------------------------------------------- sticky mini countdown */
if ($endsAt !== '') {
    echo '<div class="flash-sticky">';
    echo '<span class="flash-sticky-label">' . icon('sparkles', 13) . '<span class="label-long">Flash sale ends in</span><span class="label-short">Ends in</span></span>';
    echo '<div class="countdown is-mini" data-countdown="' . Helpers::e($endsAt) . '">' . $timerBoxes . '</div>';
    echo '<a class="btn btn-primary btn-sm" href="#flash-grid">Shop deals</a>';
    echo '</div>';
}

/* ---------------------------------------------------------------- grid */
echo '<div class="flash-block" id="flash-grid">';
echo '<div class="flash-block-head"><div><h2>All flash deals</h2><p>Tap a product to see it, or add it straight from here.</p></div>';
echo '<span class="flash-block-count">' . $count . ' live</span></div>';
echo product_grid($products, '4');
echo '</div>';

/* ---------------------------------------------------------------- trust */
echo '<div class="flash-trust">';
echo '<div class="flash-trust-item">' . icon('shield', 18) . '<div><strong>' . Helpers::e(manual_pay_trust_label()) . '</strong><span>Order now, pay when the parcel arrives</span></div></div>';
echo '<div class="flash-trust-item">' . icon('truck', 18) . '<div><strong>Nationwide delivery</strong><span>Cash-free doorstep handover</span></div></div>';
echo '<div class="flash-trust-item">' . icon('rotate', 18) . '<div><strong>Easy returns</strong><span>Same policy as every other order</span></div></div>';
echo '</div>';

echo '<div class="flash-foot-row"><a class="btn btn-outline" href="/deals">' . icon('tag', 15) . ' More deals</a><a class="btn btn-primary" href="/shop">' . icon('grid', 15) . ' Browse all products</a></div>';
echo '</div></section>';
require APP_ROOT . '/includes/footer.php';
