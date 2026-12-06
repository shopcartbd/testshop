<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Core\Auth;
use AllStore\Core\Session;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Models\CustomerRepository;
use AllStore\Services\CartService;
require_once APP_ROOT . '/includes/account-layout.php';
$uid = (string)Auth::id();
if (Request::isPost()) {
    Session::requireCsrf();
    $itemId = Request::id('item_id');
    if (Request::str('action','',20) === 'move') {
        foreach (CustomerRepository::wishlistItems($uid) as $w) {
            if ($w['id'] === $itemId) {
                $variable = (string)($w['product_type'] ?? 'simple') === 'variable' || (int)($w['variant_count'] ?? 0) > 0;
                if ($variable) {
                    // Keep it saved and send the shopper to the page where the size
                    // can actually be picked.
                    Session::flash('error', 'Choose a size for this item first.');
                    Response::redirect('/product/' . rawurlencode((string)$w['slug']));
                }
                try { CartService::add((string)$w['product_id'], '', 1); CustomerRepository::removeWishlist($uid, $itemId); Session::flash('success','Moved to your cart.'); }
                catch (\AllStore\Core\AppException $e) { Session::flash('error',$e->getMessage()); }
            }
        }
    } else { CustomerRepository::removeWishlist($uid, $itemId); Session::flash('success','Removed from wishlist.'); }
    Response::redirect('/account/wishlist');
}
$items = CustomerRepository::wishlistItems($uid);
// "Choose size" must match the real option name (size, colour, …).
$variantWords = [];
if ($items !== []) {
    $variantWords = \AllStore\Models\CatalogRepository::variantLabels(array_map(static fn ($w) => (string)$w['product_id'], $items));
}
account_header('wishlist','Wishlist','Everything you saved for later.');
if ($items === []) { echo empty_state('heart','Your wishlist is empty','Tap the heart on any product to keep it here.','/shop','Explore products'); account_footer(); return; }
echo '<div class="product-grid wish-grid">';
foreach ($items as $w) {
    $slug = (string)$w['slug'];
    $hasOptions = (string)($w['product_type'] ?? 'simple') === 'variable' || (int)($w['variant_count'] ?? 0) > 0;
    $soldOut = !$hasOptions && (int)($w['stock'] ?? 0) <= 0;
    $compare = (int)($w['compare_cents'] ?? 0);
    $price = (int)$w['price_cents'];
    $cta = $soldOut
        ? '<span class="wish-cta is-muted">Out of stock</span>'
        : ($hasOptions
            // Sizes must be chosen, so the card sends the shopper to the product
            // page instead of dropping an option-less item into the cart.
            ? '<a class="wish-cta" href="' . Helpers::url('/product/' . $slug) . '">' . icon('sliders', 14) . 'Select ' . Helpers::e((string)($variantWords[(string)$w['product_id']] ?? 'options')) . '</a>'
            : '<form method="post">' . Session::csrfField() . '<input type="hidden" name="action" value="move"><input type="hidden" name="item_id" value="' . Helpers::e($w['id']) . '"><button class="wish-cta" type="submit">' . icon('cart', 14) . 'Add to cart</button></form>');
    echo '<article class="product-card is-wish"><div class="product-media"><a href="' . Helpers::url('/product/' . $slug) . '"><img ' . Helpers::imgAttrs($w['image_url'] ?: '/assets/img/products/headphones.jpg', '(max-width: 560px) 46vw, 300px') . ' alt="' . Helpers::e($w['name']) . '"></a>'
        . '<form method="post" class="wish-remove-form">' . Session::csrfField() . '<input type="hidden" name="action" value="remove"><input type="hidden" name="item_id" value="' . Helpers::e($w['id']) . '"><button class="wish-remove" type="submit" aria-label="Remove ' . Helpers::e($w['name']) . ' from wishlist">' . icon('trash', 14) . '</button></form>'
        . '</div>'
        . '<div class="product-body"><a class="product-name" href="' . Helpers::url('/product/' . $slug) . '">' . Helpers::e($w['name']) . '</a>'
        . '<div class="product-price"><span class="now">' . Helpers::money($price) . '</span>'
        . ($compare > $price ? '<span class="was">' . Helpers::money($compare) . '</span>' : '') . '</div>'
        . '<div class="wish-actions">' . $cta . '</div></div></article>';
}
echo '</div>';
account_footer();
