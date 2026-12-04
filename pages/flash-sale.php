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
$page = ['title'=>($sale ? (string)$sale['name'] : 'Flash sale') . ' · AllStore','description'=>'Limited-time prices on selected products.','body_class'=>'page-flash'];
require APP_ROOT . '/includes/header.php';
echo breadcrumbs([['name'=>'Flash sale']]);
echo '<section class="section" style="padding-top:var(--sp-5)"><div class="container">';

if (!$sale || $products === []) {
    echo '<div class="flash-shell flash-shell-empty">';
    echo '<div class="flash-empty">';
    echo '<span class="flash-empty-icon">'.icon('sparkles',30).'</span>';
    echo '<h1>No flash sale running right now</h1>';
    echo '<p>The next drop lands soon. Until then everything on sale is already marked down in the shop — deals, clearance and bundle prices included.</p>';
    echo '<div class="row wrap" style="gap:10px;justify-content:center;margin-top:18px">';
    echo '<a class="btn btn-primary" href="/shop">'.icon('grid',16).' Browse the shop</a>';
    echo '<a class="btn btn-outline" href="/deals">'.icon('tag',16).' See all deals</a>';
    echo '</div></div></div>';
    echo '</div></section>';
    require APP_ROOT . '/includes/footer.php';
    return;
}

echo '<div class="flash-shell">';
echo '<div class="section-head"><div><span class="eyebrow" style="color:#a7d8c7">Limited time</span><h1 class="flash-title">'.Helpers::e((string)$sale['name']).'</h1>';
echo '<p>'.count($products).' products at flash prices'.($endsLabel !== '' ? ' — ends '.Helpers::e($endsLabel) : '').'. The timer stops when the stock does.</p></div>';
if ($endsAt !== '') {
    echo '<div class="countdown-wrap"><span class="countdown-label">Ends in</span><div class="countdown" data-countdown="'.Helpers::e($endsAt).'">'
        . '<div class="cd-box"><strong data-cd>00</strong><span>Days</span></div>'
        . '<div class="cd-box"><strong data-cd>00</strong><span>Hrs</span></div>'
        . '<div class="cd-box"><strong data-cd>00</strong><span>Min</span></div>'
        . '<div class="cd-box"><strong data-cd>00</strong><span>Sec</span></div></div></div>';
}
echo '</div>';
echo product_grid($products, '4');
echo '<div class="flash-foot"><span>'.icon('shield',15).' Same warranty and returns as every other order.</span><a class="btn btn-outline btn-sm" href="/deals">More deals '.icon('arrow-right',14).'</a></div>';
echo '</div></div></section>';
require APP_ROOT . '/includes/footer.php';
