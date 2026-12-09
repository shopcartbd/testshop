<?php
declare(strict_types=1);
/** Reusable UI components. All dynamic values are escaped at output time. */
use AllStore\Core\Helpers;
use AllStore\Core\Auth;
use AllStore\Services\CartService;
use AllStore\Services\CustomerRepository;
use AllStore\Models\CatalogRepository;

if (!function_exists('component_bootstrap')) {
    function component_bootstrap(): void { require_once __DIR__ . '/icons.php'; require_once __DIR__ . '/category-logos.php'; }
}
component_bootstrap();

function product_card(array $p, array $opts = []): string
{
    $id = (string)$p['id'];
    $href = Helpers::url('/product/' . $p['slug']);
    $img = (string)($p['image_url'] ?: '/assets/img/products/headphones.jpg');
    $price = (int)($p['sale_price_cents'] ?? $p['price_cents']);
    $compare = (int)($p['compare_cents'] ?? 0);
    // Inside a flash sale the crossed-out price is the regular price, so the
    // saving is obvious even when the product never had a "compare at" price.
    if (isset($p['sale_price_cents'])) { $compare = max($compare, (int)$p['price_cents']); }
    // A product that sits in a live campaign is sold at the flash price on every
    // surface — the shop grid must not advertise a price the cart will not honour.
    $flashRow = \AllStore\Services\FlashPricing::forProduct($id);
    if ($flashRow !== null && (int)$flashRow['sale_price_cents'] > 0 && (int)$flashRow['sale_price_cents'] < $price) {
        $compare = max($compare, (int)$p['price_cents']);
        $price = (int)$flashRow['sale_price_cents'];
    }
    $off = Helpers::percentOff($price, $compare);
    $wishlisted = !empty($opts['wishlisted_ids']) && in_array($id, $opts['wishlisted_ids'], true);
    $isVariable = (string)($p['product_type'] ?? 'simple') === 'variable' || (int)($p['variant_count'] ?? 0) > 0;
    $variantWord = (string)($p['variant_label'] ?? ((int)($p['variant_count'] ?? 0) > 0 ? 'size' : 'options'));
    $soldOut = !$isVariable && isset($p['stock']) && (int)$p['stock'] <= 0;
    $isFlash = !empty($p['flash_sale_id']);

    // Badges stay minimal: the discount now lives in the price row (marketplace
    // style), so only genuinely new products keep a chip on the photo.
    $badges = '';
    if (!$isFlash && !empty($p['is_new_arrival'])) { $badges .= '<span class="badge badge-new">New</span>'; }

    $rating = '';
    if ((int)($p['rating_count'] ?? 0) > 0) {
        $rating = '<div class="product-rating">' . stars((float)$p['rating_avg'])
            . '<span class="mk-rating-num">' . number_format((float)$p['rating_avg'], 1) . '</span>'
            . '<span class="product-reviews">(' . (int)$p['rating_count'] . ')</span></div>';
    } else {
        $rating = '<div class="product-rating is-empty"><span class="product-reviews">New in store</span></div>';
    }

    // Marketplace-style scarcity line for the deals that are nearly gone.
    $stockChip = '';
    if (!$soldOut && isset($p['stock']) && (int)$p['stock'] > 0 && (int)$p['stock'] <= 8) {
        $stockChip = '<span class="product-stock-chip">Only ' . (int)$p['stock'] . ' left</span>';
    }

    $cta = $soldOut
        ? '<button type="button" class="product-cta is-muted" disabled>Out of stock</button>'
        : ($isVariable
            // Sizes cannot be guessed: the card sends the shopper to the product
            // page, where the size is picked before anything is added to the cart.
            ? '<a class="product-cta is-select" href="' . Helpers::e($href) . '" data-variant="' . Helpers::e(mb_strtolower($variantWord)) . '"><span>View details</span>' . icon('chevron-right', 15) . '</a>'
            : '<button type="button" class="product-cta" data-add-to-cart="' . Helpers::e($id) . '" data-qty="1">' . icon('cart', 15) . 'Add to Cart</button>');

    // One trust line above the name: verified chip first, brand otherwise.
    $eyebrow = '';
    if (!empty($p['is_verified'])) {
        $eyebrow = '<span class="mk-verified">' . icon('check', 10) . 'Verified</span>'
            . (!empty($p['brand_name']) ? '<span class="mk-brand">' . Helpers::e($p['brand_name']) . '</span>' : '');
    } elseif (!empty($p['brand_name'])) {
        $eyebrow = '<span class="mk-brand">' . Helpers::e($p['brand_name']) . '</span>';
    }

    $priceTop = '';
    if ($compare > $price) {
        $priceTop = '<span class="mk-deal">'
            . '<span class="off">' . icon('tag', 10) . $off . '%</span>'
            . '<span class="was">' . Helpers::money($compare) . '</span>'
            . '</span>';
    }

    return '<article class="product-card' . ($isFlash ? ' is-flash-deal' : '') . ($soldOut ? ' is-sold-out' : '')
            . ($compare > $price ? ' has-deal' : '') . '" itemscope itemtype="https://schema.org/Product">'
        . '<div class="product-media">'
        . '<a class="product-link" href="' . Helpers::e($href) . '" itemprop="url"><img ' . Helpers::imgAttrs($img, '(max-width: 560px) 46vw, (max-width: 960px) 30vw, 300px') . ' alt="' . Helpers::e($p['name']) . '" itemprop="image"></a>'
        . ($isFlash ? '<span class="mk-flash-ribbon">' . icon('sparkles', 10) . 'Flash</span>' : '')
        . ($badges !== '' ? '<div class="badges">' . $badges . '</div>' : '')
        . '<div class="product-quick">'
        . '<button type="button" class="product-wish' . ($wishlisted ? ' active' : '') . '" data-wishlist="' . Helpers::e($id) . '" aria-label="Add ' . Helpers::e($p['name']) . ' to wishlist">' . icon('heart', 16) . '</button>'
        . '<button type="button" data-quick-view="' . Helpers::e((string)$p['slug']) . '" aria-label="Quick view ' . Helpers::e($p['name']) . '" title="Quick view">' . icon('eye', 16) . '</button>'
        . '</div>'
        . '</div>'
        . '<div class="product-body">'
        . ($eyebrow !== '' ? '<div class="mk-eyebrow">' . $eyebrow . '</div>' : '')
        . '<a class="product-name" href="' . Helpers::e($href) . '" itemprop="name">' . Helpers::e($p['name']) . '</a>'
        . $rating
        . '<div class="product-price">'
        . $priceTop
        . '<span class="now" itemprop="offers" itemscope itemtype="https://schema.org/Offer"><meta itemprop="priceCurrency" content="' . Helpers::e((string)\AllStore\Core\Config::get('app.currency')) . '"><span itemprop="price" content="' . number_format($price/100,2,'.','') . '">' . Helpers::money($price) . '</span></span>'
        . '</div>'
        . $stockChip
        . '<div class="product-add">' . $cta . '</div>'
        . '</div></article>';
}

/**
 * A category tile with its own logo (see includes/category-logos.php).
 *
 * The logo is inline SVG tinted per category, so the ten groups read as ten
 * distinct brands instead of five copies of the same line icon — and the tile
 * stays text-only for a phone on a slow connection.
 */
function category_tile(array $c): string
{
    $slug = (string)($c['slug'] ?? '');
    $name = (string)($c['name'] ?? '');
    $parent = array_key_exists('parent_slug', $c) && $c['parent_slug'] !== null ? (string)$c['parent_slug'] : '';
    $logo = category_logo_svg($slug, $parent, $name);
    $color = category_logo($slug, $parent)[0];
    $style = $color !== '' ? ' style="--cat:' . Helpers::e($color) . '"' : '';
    if ($logo === '') {
        return '<a class="category-tile" href="' . Helpers::url('/category/' . $slug) . '"' . $style . '>'
            . '<span class="cat-icon">' . icon((string)($c['icon'] ?: 'box'), 24) . '</span>'
            . '<span class="cat-name">' . Helpers::e($name) . '</span></a>';
    }
    return '<a class="category-tile has-logo" href="' . Helpers::url('/category/' . $slug) . '"' . $style . '>'
        . '<span class="cat-icon">' . $logo . '</span>'
        . '<span class="cat-name">' . Helpers::e($name) . '</span></a>';
}

function breadcrumbs(array $items): string
{
    $out = '<nav class="breadcrumbs" aria-label="Breadcrumb"><a href="/">Home</a>';
    $last = count($items) - 1;
    foreach ($items as $i => $it) {
        $out .= icon('chevron-right',13);
        if ($i === $last || empty($it['url'])) { $out .= '<span class="current">' . Helpers::e($it['name']) . '</span>'; }
        else { $out .= '<a href="' . Helpers::e(Helpers::url($it['url'])) . '">' . Helpers::e($it['name']) . '</a>'; }
    }
    return $out . '</nav>';
}

/**
 * Five stars with a fractional (half/quarter) fill. Two identical rows are drawn
 * and the gold one is clipped to the rated width, so 4.3 really looks like 4.3
 * instead of four stars and a guess.
 */
function stars(float $avg, int $size = 13): string
{
    $avg = max(0.0, min(5.0, $avg));
    $pct = round($avg / 5 * 100, 2);
    $row = '';
    for ($i = 1; $i <= 5; $i++) { $row .= icon('star', $size); }
    $empty = '<span class="stars-track" aria-hidden="true">' . $row . '</span>';
    $filled = $pct > 0 ? '<span class="stars-fill" style="width:' . $pct . '%" aria-hidden="true">' . $row . '</span>' : '';
    return '<span class="stars' . ($avg <= 0 ? ' is-zero' : '') . '" role="img" aria-label="' . Helpers::e(number_format($avg, 1)) . ' out of 5 stars">'
        . $empty . $filled . '</span>';
}

/**
 * Clickable 1–5 star control for review forms. Built on radio buttons so it
 * works without JavaScript and can be reached with the keyboard.
 */
function star_input(string $name, int $value = 5, string $idPrefix = 'star'): string
{
    $value = max(1, min(5, $value));
    // Rendered 5 → 1 and laid out with row-reverse so the CSS "everything after
    // the checked radio" trick lights up every star up to the chosen one.
    $out = '<div class="star-input" role="radiogroup" aria-label="Your rating" data-star-input>';
    for ($i = 5; $i >= 1; $i--) {
        $id = $idPrefix . '-' . $i;
        $out .= '<input type="radio" id="' . $id . '" name="' . Helpers::e($name) . '" value="' . $i . '"' . ($i === $value ? ' checked' : '') . '>'
            . '<label for="' . $id . '" title="' . $i . ' star' . ($i > 1 ? 's' : '') . '">' . icon('star', 22)
            . '<span class="visually-hidden">' . $i . ' star' . ($i > 1 ? 's' : '') . '</span></label>';
    }
    return $out . '</div>';
}

function pagination(array $result, string $basePath): string
{
    $pages = (int)($result['pages'] ?? 1);
    if ($pages <= 1) { return ''; }
    $page = (int)($result['page'] ?? 1);
    $params = $_GET; unset($params['page']);
    $link = function (int $n) use ($basePath, $params): string {
        $q = http_build_query(array_merge($params, ['page'=>$n]), '', '&', PHP_QUERY_RFC3986);
        return Helpers::e(Helpers::url($basePath) . ($q ? '?' . $q : ''));
    };
    $out = '<nav class="pagination" aria-label="Pagination">';
    $out .= $page > 1 ? '<a href="' . $link($page-1) . '" aria-label="Previous page">' . icon('chevron-left',16) . '</a>' : '<span class="disabled">' . icon('chevron-left',16) . '</span>';
    $start = max(1, min($page - 2, $pages - 4)); $end = min($pages, $start + 4);
    for ($i = $start; $i <= $end; $i++) {
        $out .= $i === $page ? '<span class="current" aria-current="page">' . $i . '</span>' : '<a href="' . $link($i) . '">' . $i . '</a>';
    }
    $out .= $page < $pages ? '<a href="' . $link($page+1) . '" aria-label="Next page">' . icon('chevron-right',16) . '</a>' : '<span class="disabled">' . icon('chevron-right',16) . '</span>';
    return $out . '</nav>';
}

function alert_box(string $type, string $message): string
{
    $i = match ($type) { 'success'=>'check-circle', 'error'=>'alert', 'warning'=>'alert', default=>'info' };
    return '<div class="alert alert-' . Helpers::e($type) . '" role="status">' . icon($i,18) . '<span>' . Helpers::e($message) . '</span></div>';
}

function empty_state(string $icon, string $title, string $text, string $link = '', string $label = ''): string
{
    $btn = $link !== '' ? '<a class="btn btn-primary" href="' . Helpers::e(Helpers::url($link)) . '">' . Helpers::e($label ?: 'Browse') . '</a>' : '';
    return '<div class="empty-state"><div class="icon-circle">' . icon($icon,28) . '</div><h3>' . Helpers::e($title) . '</h3><p>' . Helpers::e($text) . '</p>' . $btn . '</div>';
}

function section_head(string $title, string $subtitle = '', string $link = '', string $label = 'View all'): string
{
    return '<div class="section-head"><div><h2>' . Helpers::e($title) . '</h2>' . ($subtitle !== '' ? '<p>' . Helpers::e($subtitle) . '</p>' : '') . '</div>'
        . ($link !== '' ? '<a class="section-link" href="' . Helpers::e(Helpers::url($link)) . '">' . Helpers::e($label) . ' ' . icon('arrow-right',15) . '</a>' : '') . '</div>';
}

function product_grid(array $products, string $columns = '4', array $opts = []): string
{
    if ($products === []) { return empty_state('package','No products found','Try adjusting your filters or explore another category.', '/shop', 'Browse all products'); }
    $cls = 'product-grid' . ($columns !== '4' ? ' grid-' . $columns : '');
    // One lookup fills the option word for every card ("Choose size").
    $missing = [];
    foreach ($products as $row) { if (!isset($row['variant_label']) && (string)($row['product_type'] ?? '') === 'variable') { $missing[] = (string)$row['id']; } }
    $labels = $missing === [] ? [] : CatalogRepository::variantLabels($missing);
    foreach ($products as $k => $row) {
        if (!isset($row['variant_label']) && isset($labels[(string)$row['id']])) { $products[$k]['variant_label'] = $labels[(string)$row['id']]; }
    }
    $out = '<div class="' . $cls . '" data-product-grid>';
    foreach ($products as $p) { $out .= product_card($p, $opts); }
    return $out . '</div>';
}

function status_badge(string $status): string
{
    $map = [
        'pending'=>'warning','confirmed'=>'info','processing'=>'info','packed'=>'info','shipped'=>'brand','delivered'=>'success',
        'cancelled'=>'danger','return_requested'=>'warning','returned'=>'neutral','refunded'=>'neutral',
        'paid'=>'success','failed'=>'danger','authorized'=>'info','partially_refunded'=>'warning',
        'active'=>'success','draft'=>'neutral','inactive'=>'neutral','archived'=>'neutral','approved'=>'success','rejected'=>'danger',
        'open'=>'warning','resolved'=>'success','closed'=>'neutral','completed'=>'success',
    ];
    return '<span class="badge badge-' . ($map[$status] ?? 'neutral') . '">' . Helpers::e(ucwords(str_replace('_',' ',$status))) . '</span>';
}

/**
 * Payment chip for an order. Cash on delivery has nothing pending online, so it
 * must never read "Pending" next to the order status — it reads "Pay on
 * delivery". Manual wallet transfers read "TrxID under review" until an admin
 * approves them, and "Paid" after that.
 */
function payment_badge(array $order, string $paymentRowStatus = ''): string
{
    $method = strtolower((string)($order['payment_method'] ?? 'cod'));
    $status = strtolower((string)($order['payment_status'] ?? 'pending'));
    $row = strtolower($paymentRowStatus);
    $chip = static fn(string $tone, string $label): string => '<span class="badge badge-' . $tone . '">' . Helpers::e($label) . '</span>';

    if ($status === 'refunded') { return $chip('neutral', 'Refunded'); }
    if ($status === 'partially_refunded') { return $chip('warning', 'Partly refunded'); }
    if ($status === 'failed') { return $chip('danger', 'Transfer not found'); }
    if ($method === 'cod') {
        return $status === 'paid' ? $chip('success', 'Paid') : $chip('info', 'Pay on delivery');
    }
    if ($method === 'cod_advance' || $status === 'pending' || $status === 'authorized') {
        $approved = $row === 'paid' || $status === 'paid';
        if ($method === 'cod_advance') {
            return $approved ? $chip('success', 'Delivery charge paid') : $chip('warning', 'TrxID under review');
        }
        return $approved ? $chip('success', 'Paid') : $chip('warning', 'TrxID under review');
    }
    return $status === 'paid' ? $chip('success', 'Paid') : $chip('neutral', ucwords(str_replace('_', ' ', $status)));
}

function skeleton_grid(int $n = 4): string
{
    $out = '<div class="product-grid" aria-hidden="true">';
    for ($i=0;$i<$n;$i++) { $out .= '<div class="card" style="padding:0;overflow:hidden"><div class="skeleton" style="aspect-ratio:1;border-radius:0"></div><div style="padding:14px"><div class="skeleton" style="height:12px;width:40%;margin-bottom:10px"></div><div class="skeleton" style="height:14px;width:85%;margin-bottom:10px"></div><div class="skeleton" style="height:18px;width:35%"></div></div></div>'; }
    return $out . '</div>';
}

if (!function_exists('wallet_logo')) {
    /** Brand logo for a mobile wallet (inline file so it works offline). */
    function wallet_logo(string $key, string $class = ''): string
    {
        $map = [
            'nagad' => ['file' => '/assets/img/pay/nagad.svg', 'label' => 'Nagad'],
            'bkash' => ['file' => '/assets/img/pay/bkash.svg', 'label' => 'bKash'],
        ];
        $k = strtolower(trim($key));
        if (!isset($map[$k])) {
            return '<span class="wallet-logo-fallback">' . Helpers::e(ucfirst($k)) . '</span>';
        }
        return '<img class="wallet-logo ' . Helpers::e($class) . '" src="' . $map[$k]['file'] . '" alt="' . Helpers::e($map[$k]['label']) . '" width="72" height="24" loading="lazy" decoding="async">';
    }
}
if (!function_exists('checkout_wallet_numbers')) {
    /**
     * The "where do I send the money" block: brand logo, exact amount, the
     * receiving number with a copy button, and three short steps.
     */
    function checkout_wallet_numbers(array $wallets, int $amountCents): void
    {
        $dials = ['nagad' => '*167#', 'bkash' => '*247#'];
        foreach ($wallets as $key => $w) {
            $key = strtolower((string)$key);
            $label = (string)($w['label'] ?? ucfirst($key));
            $number = (string)($w['number'] ?? '');
            if ($number === '') { continue; }
            $dial = $dials[$key] ?? '';
            echo '<div class="wallet-panel wallet-' . Helpers::e($key) . '" data-wallet-panel="' . Helpers::e($key) . '">';
            echo '<div class="wallet-head">' . wallet_logo($key)
                . '<span class="wallet-pill is-solid">' . Helpers::e((string)($w['type'] ?? 'Personal')) . '</span>'
                . '<span class="wallet-pill">Send Money</span></div>';
            echo '<div class="wallet-amount"><span class="wallet-amount-label">Amount to send — exactly</span>'
                . '<strong class="wallet-amount-value" data-pay-now="' . $amountCents . '">' . Helpers::money($amountCents) . '</strong></div>';
            echo '<div class="wallet-number"><span class="wallet-number-text"><span class="wallet-number-label">' . Helpers::e($label) . ' number</span>'
                . '<strong class="wallet-number-digits">' . Helpers::e($number) . '</strong></span>'
                . '<button type="button" class="wallet-copy pay-copy" data-copy="' . Helpers::e($number) . '">' . icon('copy', 15) . '<span>Copy</span></button></div>';
            echo '<ol class="wallet-steps">';
            if ($dial !== '') {
                echo '<li>Open the ' . Helpers::e($label) . ' app, or dial <strong>' . Helpers::e($dial) . '</strong> and pick <strong>Send Money</strong>.</li>';
            } else {
                echo '<li>Open the ' . Helpers::e($label) . ' app and pick <strong>Send Money</strong>.</li>';
            }
            echo '<li>Send <strong data-pay-now="' . $amountCents . '">' . Helpers::money($amountCents) . '</strong> to the number above.</li>';
            echo '<li>Type the <strong>TrxID</strong> from the confirmation message below.</li>';
            echo '</ol></div>';
        }
    }
}
if (!function_exists('checkout_trx_fields')) {
    /** TrxID + sender number. Both are required for every manual transfer. */
    function checkout_trx_fields(callable $oldVal, string $walletName): void
    {
        echo '<span class="pay-fields">'
            . '<label class="pay-field"><span>Transaction ID (TrxID)</span>'
            . '<input type="text" name="trx_id" value="'.$oldVal('trx_id').'" placeholder="9F7K2LQ1ZX" maxlength="40" autocomplete="off" spellcheck="false" inputmode="text"></label>'
            . '<label class="pay-field"><span>Number you sent from</span>'
            . '<input type="tel" name="sender_number" value="'.$oldVal('sender_number').'" placeholder="01XXXXXXXXX" maxlength="20" autocomplete="tel" inputmode="numeric"></label>'
            . '</span>'
            . '<span class="pay-line pay-line-soft">'.icon('info',16).'<span>Found in the '.Helpers::e($walletName).' message or app — it is the reference of your transfer.</span></span>';
    }
}

if (!function_exists('manual_pay_trust_label')) {
    /** Trust-chip text that follows whichever wallets are switched on. */
    function manual_pay_trust_label(): string
    {
        $labels = [];
        foreach (\AllStore\Services\ManualPayService::wallets() as $w) { $labels[] = (string)($w['label'] ?? ''); }
        $labels = array_values(array_filter($labels));
        // Cash on delivery first: it is the calmest promise a Bangladeshi
        // shopper can read, and leading with a wallet name reads as "pay before
        // you get it".
        if (\AllStore\Services\ManualPayService::codEnabled()) { return 'Cash on delivery'; }
        if ($labels === []) { return 'Secure checkout'; }
        return implode(' & ', $labels) . (count($labels) === 1 ? ' payment' : ' payments');
    }
}
if (!function_exists('manual_pay_badges')) {
    /** Footer payment chips: the live wallets first, then the usual placeholders. */
    function manual_pay_badges(): array
    {
        $out = [];
        foreach (\AllStore\Services\ManualPayService::wallets() as $w) { $out[] = (string)($w['label'] ?? ''); }
        if (\AllStore\Services\ManualPayService::codEnabled()) { $out[] = 'COD'; }
        return array_values(array_filter($out));
    }
}
