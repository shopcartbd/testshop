<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Core\Auth;
use AllStore\Core\Session;
use AllStore\Core\Config;
use AllStore\Models\CatalogRepository;
use AllStore\Models\CustomerRepository;
use AllStore\Services\ShippingService;
use AllStore\Services\DeliveryZoneService;
require_once APP_ROOT . '/includes/components.php';
$slug = (string)($_GET['slug'] ?? '');
$p = CatalogRepository::findBySlug($slug);
if (!$p) { http_response_code(404); require __DIR__ . '/404.php'; return; }
$userKey = Auth::id() ?: Session::id();
CatalogRepository::recordView((string)$p['id'], $userKey);
$images = CatalogRepository::images((string)$p['id']);
if ($images === []) { $images = [['url'=>$p['image_url'] ?: '/assets/img/products/headphones.jpg','alt'=>$p['name']]]; }
$variants = CatalogRepository::variantsForDisplay((string)$p['id']);
$variantLabel = $variants !== [] ? CatalogRepository::variantGroupLabel($variants) : '';
$variantIsSize = $variantLabel === 'Size';
// A product with sizes is only as available as its sizes: show the sum of the
// size stock instead of the product-level figure, so the page never says
// "In stock (127)" above a row of sold-out sizes.
$variantStockTotal = $variants !== [] ? CatalogRepository::variantStockTotal((string)$p['id']) : null;
$effStock = $variantStockTotal !== null ? $variantStockTotal : (int)$p['stock'];
// Sizes created before stock was entered all sit at 0 while the product itself has
// stock: that is an untracked-size product, not a sold-out one. Without this the
// page announced "Out of stock" the moment a shopper picked any size.
if ($effStock <= 0 && $variants !== [] && (int)$p['stock'] > 0) { $effStock = (int)$p['stock']; }
// This shop does not count stock: no number is shown, no size can look sold out,
// and the add-to-cart buttons always work.
$stockUntracked = !CatalogRepository::stockTracked((int)$p['stock']);
$attrs = CatalogRepository::productAttributes((string)$p['id']);
$meta = CatalogRepository::productMeta((string)$p['id']);
$reviews = CatalogRepository::reviews((string)$p['id'], 12);
$ratingSummary = CatalogRepository::ratingSummary((string)$p['id']);
$related = CatalogRepository::related((string)$p['id'], (string)($p['category_id'] ?? ''), 8);
$recent = CatalogRepository::recentProducts($userKey, 6);
$wishIds = Auth::id() ? array_column(CustomerRepository::wishlistItems((string)Auth::id()), 'product_id') : [];
$chain = $p['category_id'] ? CatalogRepository::breadcrumbs((string)$p['category_id']) : [];
$crumbs = [['name'=>'Shop','url'=>'/shop']];
foreach ($chain as $c) { $crumbs[] = ['name'=>$c['name'],'url'=>'/category/'.$c['slug']]; }
$crumbs[] = ['name'=>$p['name']];
// A live flash sale is the price the shopper pays here too. Before this the PDP
// advertised the regular price while the flash card advertised the deal, and the
// cart charged the higher of the two.
$flash = \AllStore\Services\FlashPricing::forProduct((string)$p['id']);
$flashCents = 0;
$flashEnds = '';
if ($flash !== null) {
    $candidate = (int)($flash['sale_price_cents'] ?? 0);
    if ($candidate > 0 && $candidate < (int)$p['price_cents']) {
        $flashCents = $candidate;
        $flashEnds = (string)($flash['flash_ends_at'] ?? '');
        $p['sale_price_cents'] = $candidate;
    }
}
$listCents = (int)$p['price_cents'];
$payCents = $flashCents > 0 ? $flashCents : $listCents;
// Never advertise a zero price when the product does have one: a half-filled
// product used to be able to render "৳0.00" next to a struck-out real price.
if ($payCents <= 0) { $payCents = $flashCents > 0 ? $flashCents : max($listCents, (int)$p['compare_cents']); }
// Last resort: a product saved before its price was filled in still has sizes
// carrying the real figure — never render ৳0.00 for a product that can be bought.
if ($payCents <= 0 && $variants !== []) {
    $vPrices = [];
    foreach ($variants as $vv) { if ((int)$vv['price_cents'] > 0) { $vPrices[] = (int)$vv['price_cents']; } }
    if ($vPrices !== []) { $payCents = min($vPrices); }
}
$basePriceCents = $payCents > 0 ? $payCents : max($listCents, (int)$p['compare_cents']);
// On a flash item the regular price becomes the crossed-out "was" price.
$wasCents = $flashCents > 0 ? max((int)$p['compare_cents'], $listCents) : (int)$p['compare_cents'];
$off = Helpers::percentOff($payCents, $wasCents);
$rates = ShippingService::rates((string)(Session::get('checkout_country') ?: Helpers::setting('default_country','US')), (int)$p['weight_grams'], $payCents);
$delivery = DeliveryZoneService::publicSummary();
$page = [
    'title'=>($p['seo_title'] ?: $p['name']) . ' · AllStore',
    'description'=>$p['seo_description'] ?: Helpers::truncate((string)$p['short_description'], 160),
    'og_image'=>$p['image_url'] ?: '/assets/img/hero-marketplace.jpg',
    'body_class'=>'page-product',
    'extra_css'=>array_merge(['/assets/css/product.css', '/assets/css/pdp-v4.css'],
        $flashCents > 0 ? ['/assets/css/flash.css'] : []),
];
require APP_ROOT . '/includes/header.php';
?>
<div class="container"><?= breadcrumbs($crumbs) ?></div>
<section class="section" style="padding-top:var(--sp-4)" itemscope itemtype="https://schema.org/Product">
<meta itemprop="sku" content="<?= Helpers::e($p['sku']) ?>">
<div class="container"><div class="pdp-shell"><div class="pdp-layout">
  <div class="pdp-gallery-wrap">
    <div class="gallery">
      <div class="gallery-main" data-pdp-main><span class="pdp-img-count" data-pdp-counter>1 / <?= count($images) ?></span><img <?= Helpers::imgAttrs($images[0]['url'], '(max-width: 900px) 100vw, 620px', [480, 720, 960, 1280], true) ?> alt="<?= Helpers::e($images[0]['alt'] ?? $p['name']) ?>" itemprop="image" id="pdpMainImage"></div>
      <div class="gallery-thumbs" data-pdp-thumbs role="group" aria-label="Product images">
        <?php foreach ($images as $i=>$im): ?><button type="button" data-pdp-thumb="<?= Helpers::e($im['url']) ?>" data-pdp-srcset="<?= Helpers::e(Helpers::imageSrcSet($im['url'], [480, 720, 960, 1280])) ?>" data-pdp-sizes="(max-width: 900px) 100vw, 620px" data-pdp-alt="<?= Helpers::e($im['alt'] ?? $p['name']) ?>" class="<?= $i===0?'active':'' ?>" aria-label="View image <?= $i+1 ?>" aria-pressed="<?= $i===0?'true':'false' ?>"><?php // Thumbnails are 64–88 px on screen: one small CDN file each, never the
        // four-width srcset the main image uses. Twenty photos on a 13 KB/s phone
        // connection otherwise turn into forty large requests. ?>
          <img src="<?= Helpers::e(Helpers::imageUrl($im['url'], ['w'=>160, 'h'=>160, 'c'=>'fill'])) ?>" width="88" height="88" alt="" loading="lazy" decoding="async" fetchpriority="low"></button><?php endforeach; ?>
      </div>
    </div>
    <?php if (!empty($p['video_url'])): ?><div style="margin-top:var(--sp-4)"><video controls style="width:100%;border-radius:var(--radius)" src="<?= Helpers::e($p['video_url']) ?>"></video></div><?php endif; ?>
  </div>
  <div class="pdp-summary">
    <div class="pdp-head">
      <div class="pdp-kicker"><span class="pdp-brand-chip"><?= Helpers::e($p['brand_name'] ?? 'AllStore') ?></span><?php if (!empty($p['category_name'])): ?><a class="pdp-cat-chip" href="<?= Helpers::url('/category/'.$p['category_slug']) ?>"><?= Helpers::e($p['category_name']) ?></a><?php endif; ?><?php if (!empty($p['is_verified'])): ?><span class="pdp-verified"><?= icon('check',12) ?>Verified</span><?php endif; ?></div>
      <h1 itemprop="name"><?= Helpers::e($p['name']) ?></h1>
      <div class="pdp-social">
        <?php if ((int)$p['rating_count'] > 0): ?><a class="pdp-rate" href="#reviews"><?= stars((float)$p['rating_avg']) ?><strong><?= number_format((float)$p['rating_avg'],1) ?></strong><span>(<?= (int)$p['rating_count'] ?>)</span></a><?php else: ?><span class="pdp-rate is-empty"><?= icon('star',13) ?> No reviews yet</span><?php endif; ?>
        <?php if ((int)$p['sold_count'] > 0): ?><span class="pdp-social-dot" aria-hidden="true"></span><span class="pdp-sold"><?= (int)$p['sold_count'] ?> sold</span><?php endif; ?>
        <?php if (trim((string)($p['sku'] ?? '')) !== ''): ?><span class="pdp-social-dot" aria-hidden="true"></span><span class="pdp-sku-line">SKU <strong data-pdp-sku><?= Helpers::e($p['sku']) ?></strong></span><?php endif; ?>
      </div>
    </div>
    <div class="pdp-buybox">
    <?php if ($flashCents > 0): ?>
    <div class="pdp-flash" data-pdp-flash-wrap>
      <div class="pdp-flash-top">
        <span class="pdp-flash-tag"><?= icon('sparkles',13) ?> Flash sale</span>
        <strong class="pdp-flash-name"><?= Helpers::e((string)($flash['flash_sale_name'] ?? 'Limited-time deal')) ?></strong>
      </div>
      <?php if ($flashEnds !== ''): ?>
      <div class="pdp-flash-timer countdown-wrap">
        <span class="countdown-label">Price goes back up in</span>
        <div class="countdown is-mini" data-countdown="<?= Helpers::e($flashEnds) ?>">
          <div class="cd-box"><strong data-cd>00</strong><span>Days</span></div>
          <div class="cd-box"><strong data-cd>00</strong><span>Hrs</span></div>
          <div class="cd-box"><strong data-cd>00</strong><span>Min</span></div>
          <div class="cd-box"><strong data-cd>00</strong><span>Sec</span></div>
        </div>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="pdp-price" itemprop="offers" itemscope itemtype="https://schema.org/Offer">
      <meta itemprop="priceCurrency" content="<?= Helpers::e((string)Config::get('app.currency')) ?>">
      <div class="pdp-price-main">
        <span class="now<?= $flashCents > 0 ? ' is-flash' : '' ?>" data-pdp-price data-pdp-base="<?= $basePriceCents ?>" itemprop="price" content="<?= number_format($payCents/100,2,'.','') ?>"<?= $flashCents > 0 ? ' data-pdp-flash="' . $flashCents . '"' : '' ?>><?= Helpers::money($payCents) ?></span>
        <?php if ($off > 0): ?><span class="was" data-pdp-compare><?= Helpers::money($wasCents) ?></span><span class="pdp-off">-<?= $off ?>%</span><?php endif; ?>
      </div>
      <?php if ($off > 0): ?><div class="pdp-save-line<?= $flashCents > 0 ? ' is-flash' : '' ?>"><?= icon('tag',13) ?> You save <?= Helpers::money($wasCents - $payCents) ?> (<?= $off ?>% off)<?= $flashCents > 0 ? ' — flash price' : '' ?></div><?php endif; ?>
      <link itemprop="availability" href="<?= $effStock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock' ?>">
    </div>
    <?php if (trim((string)($p['short_description'] ?? '')) !== ''): ?><p class="pdp-short"><?= Helpers::e($p['short_description']) ?></p><?php endif; ?>
    <div class="pdp-stock-row <?= $effStock > 0 ? 'is-in' : 'is-out' ?>">
      <span class="pdp-stock-dot" aria-hidden="true"></span>
      <strong data-pdp-stock><?= (int)$p['is_digital'] === 1 ? 'Digital delivery — unlimited availability' : ($stockUntracked ? 'In stock — ready for delivery' : ($effStock > 0 ? 'In stock'.($variantStockTotal !== null ? ' · '.$effStock.' pcs across '.count($variants).($variantIsSize ? ' sizes' : ' options') : ' · '.$effStock.' pcs') : 'Out of stock')) ?></strong>
    </div>
    <?php if ($variants !== []): ?>
    <div class="pdp-block pdp-options" data-option-group="variant" data-option-label="<?= Helpers::e($variantLabel) ?>" data-option-required="1">
      <div class="pdp-option-head">
        <h4><?= Helpers::e($variantLabel) ?> <span class="pdp-required" aria-hidden="true">*</span></h4>
        <span class="pdp-option-pick" data-option-summary>Select<?= $variantIsSize ? ' a size' : ' an option' ?></span>
      </div>
      <div class="variant-options" role="radiogroup" aria-label="<?= Helpers::e($variantLabel) ?>" data-option-chips>
        <?php
        // Sizes filled in while the product was still a draft can carry price 0 and
        // stock 0. They then showed "৳0.00" and "Out of stock" the moment a shopper
        // picked a size, which is what made the page look broken. Fall back to the
        // product's own price, and to its stock when no size tracks stock at all.
        $sizesUntracked = $variantStockTotal !== null && $variantStockTotal === 0 && (int)$p['stock'] > 0;
        foreach ($variants as $v):
            $vStock = (int)$v['stock'];
            if ($vStock <= 0 && $sizesUntracked) { $vStock = (int)$p['stock']; }
            $vPrice = (int)$v['price_cents'] > 0 ? (int)$v['price_cents'] : $basePriceCents;
        ?>
        <button type="button" class="variant-option<?= $vStock <= 0 ? ' is-sold-out' : '' ?>" role="radio" aria-checked="false" tabindex="0"
          data-option data-option-chip="variant" data-option-value="<?= Helpers::e($v['id']) ?>" data-option-name="<?= Helpers::e($v['name']) ?>"
          data-variant-id="<?= Helpers::e($v['id']) ?>"
          data-price="<?= $vPrice ?>" data-option-compare="<?= (int)$v['compare_cents'] ?>" data-sku="<?= Helpers::e($v['sku']) ?>"
          <?= $stockUntracked ? '' : 'data-stock="'.$vStock.'"' ?> data-image="<?= Helpers::e($v['image_url'] ?: '') ?>"
          <?= (!$stockUntracked && $vStock <= 0) ? 'aria-disabled="true" title="'.Helpers::e($v['name']).' is out of stock"' : '' ?>><?= Helpers::e($v['name']) ?><?php if (!$stockUntracked && $vStock <= 0): ?><span class="sr-only"> (out of stock)</span><?php endif; ?></button>
        <?php endforeach; ?>
      </div>
      <input type="hidden" data-pdp-variant value="">
      <span class="field-hint pdp-option-hint" data-option-hint>Choose <?= $variantIsSize ? 'your size' : 'an option' ?> before adding to cart.</span>
    </div>
    <?php else: ?><input type="hidden" data-pdp-variant value=""><?php endif; ?>
    <?php if (!empty($meta['custom_options'])): ?>
    <div class="pdp-block pdp-custom"><h4><?= $meta['kind'] === 'custom' ? 'Customise your order' : 'Order details' ?></h4>
      <?php foreach ($meta['custom_options'] as $option):
        $fieldId = 'custom_' . $option['slug'];
        $label = Helpers::e($option['label']) . (!empty($option['required']) ? ' *' : '');
      ?>
      <div class="field" style="margin-bottom:12px">
        <label for="<?= Helpers::e($fieldId) ?>"><?= $label ?></label>
        <?php if ($option['type'] === 'select'): ?>
          <select class="select" id="<?= Helpers::e($fieldId) ?>" name="custom_option[<?= Helpers::e($option['slug']) ?>]" data-custom-option data-label="<?= Helpers::e($option['label']) ?>" data-required="<?= !empty($option['required']) ? '1' : '0' ?>">
            <option value="">Choose an option</option>
            <?php foreach ($option['choices'] as $choice): ?><option value="<?= Helpers::e($choice) ?>"><?= Helpers::e($choice) ?></option><?php endforeach; ?>
          </select>
        <?php elseif ($option['type'] === 'textarea'): ?>
          <textarea class="textarea" id="<?= Helpers::e($fieldId) ?>" name="custom_option[<?= Helpers::e($option['slug']) ?>]" maxlength="300" style="min-height:72px" data-custom-option data-label="<?= Helpers::e($option['label']) ?>" data-required="<?= !empty($option['required']) ? '1' : '0' ?>"></textarea>
        <?php else: ?>
          <input class="input" id="<?= Helpers::e($fieldId) ?>" name="custom_option[<?= Helpers::e($option['slug']) ?>]" maxlength="300" data-custom-option data-label="<?= Helpers::e($option['label']) ?>" data-required="<?= !empty($option['required']) ? '1' : '0' ?>">
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="pdp-qty-row">
      <span class="pdp-qty-label">Quantity</span>
      <div class="qty-control"><button type="button" data-cart-step="-1" aria-label="Decrease quantity"><?= icon('minus',16) ?></button><input type="number" value="1" min="1" max="99" data-pdp-qty aria-label="Quantity"><button type="button" data-cart-step="1" aria-label="Increase quantity"><?= icon('plus',16) ?></button></div>
    </div>
    <div class="pdp-actions">
      <button type="button" class="btn btn-primary btn-lg" data-add-to-cart="<?= Helpers::e($p['id']) ?>" <?= ($effStock <= 0 && !$stockUntracked) ? 'disabled' : '' ?>><?= icon('cart',18) ?> Add to cart</button>
      <button type="button" class="btn btn-outline btn-lg pdp-wish" data-wishlist="<?= Helpers::e($p['id']) ?>" aria-label="Save to wishlist"><?= icon('heart',18) ?></button>
    </div>
    <button type="button" class="btn btn-dark btn-lg pdp-buynow" data-add-to-cart="<?= Helpers::e($p['id']) ?>" data-buy-now="1" <?= ($effStock <= 0 && !$stockUntracked) ? 'disabled' : '' ?>>Buy now</button>
    <ul class="pdp-trust">
      <?php if ($delivery['enabled']):
        // Real, per-area charges and the same 1–3 / 3–6 day windows checkout
        // promises, so nobody has to guess when the parcel arrives.
        $zoneShort = ['dhaka_city' => 'Dhaka', 'dhaka_sub_area' => 'Dhaka sub-area', 'outside_dhaka' => 'Outside Dhaka'];
        $symbol = Helpers::currencySymbol();
        $shortMoney = static function (int $cents) use ($symbol): string {
            $amount = rtrim(rtrim(number_format($cents / 100, 2, '.', ''), '0'), '.');
            return $symbol . $amount;
        };
      ?>
      <li class="pdp-ship">
        <?= icon('truck',18) ?>
        <span class="pdp-ship-body">
          <strong>Delivery estimate</strong>
          <span class="pdp-ship-zones">
            <?php foreach (($delivery['zones'] ?? []) as $zone): $charge = (int)($zone['charge_cents'] ?? 0); ?>
            <span class="pdp-ship-zone"><em><?= Helpers::e($zoneShort[$zone['key']] ?? $zone['label']) ?></em><span><?= Helpers::e($charge > 0 ? $shortMoney($charge) : 'Free') ?> · <?= (int)$zone['eta_min'] ?>–<?= (int)$zone['eta_max'] ?> days</span></span>
            <?php endforeach; ?>
          </span>
          <?php if ((int)$delivery['free_over_cents'] > 0): ?><span class="pdp-ship-note">Free delivery over <?= Helpers::e($delivery['free_over_label']) ?></span><?php endif; ?>
        </span>
      </li>
      <?php endif; ?>
      <?php if ((int)$p['return_eligible'] === 1 && (int)$p['return_days'] > 0): ?>
      <li><?= icon('rotate',18) ?><span><strong>Returns</strong><?= (int)$p['return_days'] ?>-day easy return</span></li>
      <?php endif; ?>
      <li><?= icon('shield',18) ?><span><strong>Safe payment</strong><?= Helpers::e(manual_pay_trust_label()) ?></span></li>
    </ul>
    </div>
  </div>
</div></div></div>
<div class="container pdp-tabs-wrap" style="margin-top:var(--sp-10)">
  <?php
  // A product without a description must not open on a blank card.
  $hasDescription = trim((string)$p['full_description']) !== ''
      || $meta['kind'] !== 'physical'
      || $meta['service_details'] !== ''
      || !empty($meta['bundle_items']);
  ?>
  <div class="pdp-tabs" role="tablist">
    <?php if ($hasDescription): ?><button type="button" class="active" data-tab="description" role="tab">Description</button><?php endif; ?>
    <button type="button" class="<?= $hasDescription ? '' : 'active' ?>" data-tab="specs" role="tab">Specifications</button>
    <button type="button" data-tab="reviews" role="tab">Reviews (<?= (int)$ratingSummary['count'] ?>)</button>
    <button type="button" data-tab="qa" role="tab">Questions</button>
  </div>
  <div class="tab-panel<?= $hasDescription ? ' active' : '' ?>" data-tab-panel="description"<?= $hasDescription ? '' : ' hidden' ?>><div class="prose" style="max-width:80ch"><p itemprop="description"><?= nl2br(Helpers::e((string)$p['full_description'])) ?></p>
    <?php if ($meta['kind'] !== 'physical'): ?><p><strong>Product type:</strong> <?= Helpers::e(ucwords(str_replace('_',' ', $meta['kind']))) ?>.</p><?php endif; ?>
    <?php if ($meta['service_details'] !== ''): ?><p><?= nl2br(Helpers::e($meta['service_details'])) ?></p><?php endif; ?>
    <?php if ($meta['kind'] === 'digital' || $meta['kind'] === 'service' || $meta['kind'] === 'subscription'): ?><p>Digital fulfilment is shown in your order after the store confirms payment. No courier is required.</p><?php endif; ?>
    <?php if (!empty($meta['bundle_items'])): ?><h3>Included in this bundle</h3><ul><?php foreach ($meta['bundle_items'] as $bundle): ?><li><?= Helpers::e($bundle['name']) ?><?= $bundle['sku'] !== '' ? ' ('.Helpers::e($bundle['sku']).')' : '' ?> × <?= (int)$bundle['qty'] ?></li><?php endforeach; ?></ul><?php endif; ?>
  </div></div>
  <div class="tab-panel<?= $hasDescription ? '' : ' active' ?>" data-tab-panel="specs"><table class="spec-table">
    <tr><th>Brand</th><td><?= Helpers::e($p['brand_name'] ?? '—') ?></td></tr>
    <?php if (trim((string)($p['sku'] ?? '')) !== ''): ?><tr><th>SKU</th><td><?= Helpers::e($p['sku']) ?></td></tr><?php endif; ?>
    <?php if ($p['barcode']): ?><tr><th>Barcode</th><td><?= Helpers::e($p['barcode']) ?></td></tr><?php endif; ?>
    <tr><th>Category</th><td><?= Helpers::e($p['category_name'] ?? '—') ?></td></tr>
    <tr><th>Weight</th><td><?= (int)$p['weight_grams'] ?> g</td></tr>
    <?php if ($p['dimensions']): ?><tr><th>Dimensions</th><td><?= Helpers::e($p['dimensions']) ?></td></tr><?php endif; ?>
    <?php if ($p['warranty']): ?><tr><th>Warranty</th><td><?= Helpers::e($p['warranty']) ?></td></tr><?php endif; ?>
    <?php foreach ($attrs as $a): ?><tr><th><?= Helpers::e($a['attribute_name']) ?></th><td><?= Helpers::e($a['value_label']) ?><?= $a['unit'] ? ' '.Helpers::e($a['unit']) : '' ?></td></tr><?php endforeach; ?>
  </table></div>
  <div class="tab-panel" data-tab-panel="reviews" id="reviews">
    <?php
    $rc = (int)$ratingSummary['count'];
    $ravg = $rc > 0 ? array_sum(array_map(fn($k, $v) => $k * $v, array_keys($ratingSummary['distribution']), $ratingSummary['distribution'])) / max(1, $rc) : 0.0;
    // Products can carry a rating the shop entered itself (rating_count without any
    // written review). Show that number, but say plainly that nobody has written
    // one yet, instead of a score next to an empty list.
    $shopRated = $rc === 0 && (int)$p['rating_count'] > 0;
    $shownAvg = $shopRated ? (float)$p['rating_avg'] : $ravg;
    ?>
    <div class="rating-summary" style="margin-bottom:var(--sp-6)">
      <?php if ($rc > 0 || $shopRated): ?>
      <div class="rating-score">
        <div class="rating-big"><?= number_format($shownAvg, 1) ?></div>
        <?= stars($shownAvg, 16) ?>
        <div class="rating-count"><?= $rc > 0 ? $rc . ' review' . ($rc === 1 ? '' : 's') : 'Shop rating · no written reviews yet' ?></div>
      </div>
      <?php endif; ?>
      <?php if ($rc > 0): ?>
      <div class="rating-bars"><?php for ($i=5;$i>=1;$i--): $n=$ratingSummary['distribution'][$i]; $pct=$rc>0?round($n/$rc*100):0; ?>
        <div class="rating-bar"><span class="rating-bar-label"><?= $i ?> star</span><span class="track"><span class="fill" style="width:<?= $pct ?>%"></span></span><span class="rating-bar-num"><?= $n ?></span></div><?php endfor; ?></div>
      <?php else: ?>
      <p class="text-muted" style="margin:0;flex:1;min-width:200px">No written reviews yet. Customers can add one after their order is delivered — the shop checks every review before it appears.</p>
      <?php endif; ?>
    </div>
    <?php if ($reviews === []): ?><p class="text-muted">No published reviews yet. Be the first to share your experience.</p><?php endif; ?>
    <?php foreach ($reviews as $r): ?>
    <div class="review-item">
      <div class="review-head">
        <div class="review-who">
          <span class="review-avatar" aria-hidden="true"><?= Helpers::e(mb_strtoupper(mb_substr(trim((string)$r['full_name']) !== '' ? (string)$r['full_name'] : 'A', 0, 1))) ?></span>
          <div>
            <strong><?= Helpers::e((string)$r['full_name']) ?></strong>
            <div class="review-stars"><?= stars((float)$r['rating'], 14) ?><span class="review-score"><?= number_format((float)$r['rating'], 1) ?></span><?php if ((int)$r['is_verified']): ?><span class="badge badge-success review-verified"><?= icon('check',11) ?> Verified purchase</span><?php endif; ?></div>
          </div>
        </div>
        <small class="text-subtle"><?= Helpers::dateNice($r['created_at']) ?></small>
      </div>
      <?php if ($r['title']): ?><h5 class="review-title"><?= Helpers::e($r['title']) ?></h5><?php endif; ?>
      <p class="review-body"><?= nl2br(Helpers::e($r['body'])) ?></p>
      <?php if ($r['admin_reply']): ?><div class="review-reply"><?= icon('message',15) ?><span><strong>Store reply:</strong> <?= Helpers::e($r['admin_reply']) ?></span></div><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if (Auth::check()):
      $eligible = CustomerRepository::eligibleReviews((string)Auth::id());
      $canReview = in_array($p['id'], array_column($eligible,'product_id'), true);
      if ($canReview): ?>
      <form class="review-form" data-ajax-form="<?= Helpers::e(Helpers::url('/api/reviews/create')) ?>" method="post">
        <?= Session::csrfField() ?><input type="hidden" name="product_id" value="<?= Helpers::e($p['id']) ?>">
        <h4>Write a review</h4>
        <div class="field"><label>Your rating</label><?= star_input('rating', 5, 'pdp-star') ?></div>
        <div class="field"><label for="rtitle">Title <span class="text-subtle" style="font-weight:400">(optional)</span></label><input class="input" id="rtitle" name="title" maxlength="120" placeholder="Sums it up in a few words"></div>
        <div class="field"><label for="rbody">Your review</label><textarea class="textarea" id="rbody" name="body" minlength="10" maxlength="2000" required placeholder="What did you like or dislike? At least 10 characters."></textarea></div>
        <div class="row" style="gap:10px;align-items:center;flex-wrap:wrap">
          <button class="btn btn-primary" type="submit"><?= icon('star',15) ?> Submit review</button>
          <span class="field-hint" style="margin:0">Reviews are checked by the shop before they appear.</span>
        </div>
      </form>
      <?php else: ?><p class="text-muted" style="font-size:12px;margin-top:16px">You can review this product after it has been delivered to you.</p><?php endif; ?>
    <?php else: ?><p style="margin-top:16px"><a class="btn btn-outline btn-sm" href="/login?next=<?= rawurlencode('/product/'.$p['slug']) ?>">Sign in to write a review</a></p><?php endif; ?>
  </div>
  <div class="tab-panel" data-tab-panel="qa"><p class="text-muted">Have a question about this product? <a class="text-brand" href="/contact">Contact our support team</a> and we will add the answer here.</p></div>
</div>
<?php if ($related !== []): ?>
<div class="container" style="margin-top:var(--sp-9)"><?= section_head('You may also like','More from this category','/category/'.($p['category_slug'] ?? ''),'View category') ?><?= product_grid($related,'4',['wishlisted_ids'=>$wishIds]) ?></div>
<?php endif; ?>
<?php if ($recent !== []): ?>
<div class="container" style="margin-top:var(--sp-9);margin-bottom:var(--sp-9)"><?= section_head('Recently viewed','Pick up where you left off') ?><?= product_grid($recent,'4',['wishlisted_ids'=>$wishIds]) ?></div>
<?php endif; ?>
</section>
<div class="pdp-lightbox" id="pdpLightbox" role="dialog" aria-modal="true" aria-label="Product photo" hidden>
  <button type="button" class="pdp-lightbox-close" data-lightbox-close aria-label="Close photo"><?= icon('x',22) ?></button>
  <img <?= Helpers::imgAttrs($images[0]['url'], '92vw', [960, 1280, 1600]) ?> alt="<?= Helpers::e($images[0]['alt'] ?? $p['name']) ?>" data-lightbox-image>
</div>
<div class="pdp-sticky" id="pdpSticky" aria-hidden="true">
  <div class="container pdp-sticky-inner">
    <img class="pdp-sticky-thumb" <?= Helpers::imgAttrs($images[0]['url'], '44px', [88, 132]) ?> alt="" data-sticky-thumb>
    <div class="pdp-sticky-copy">
      <strong class="truncate"><?= Helpers::e($p['name']) ?></strong>
      <span class="pdp-sticky-price"><span class="now"><?= Helpers::money((int)(($p['sale_price_cents'] ?? null) ?: $p['price_cents'])) ?></span><?php if ($off > 0): ?><span class="badge badge-sale">-<?= (int)$off ?>%</span><?php endif; ?></span>
    </div>
    <button type="button" class="btn btn-primary pdp-sticky-btn" data-add-to-cart="<?= Helpers::e($p['id']) ?>" <?= ($effStock <= 0 && !$stockUntracked) ? 'disabled' : '' ?>><?= ($effStock <= 0 && !$stockUntracked) ? 'Out of stock' : 'Add to cart' ?></button>
  </div>
</div>
<script src="<?= Helpers::e(Helpers::asset('js/product-gallery.js')) ?>" defer></script>
<script src="<?= Helpers::e(Helpers::asset('js/pdp-options.js')) ?>" defer></script>
<?php require APP_ROOT . '/includes/footer.php';
