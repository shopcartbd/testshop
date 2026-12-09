#!/usr/bin/env python3
"""Static regression checks for the 2026-11-26 cart/account bug-fix release."""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
failures: list[str] = []
checks = 0


def check(name: str, condition: bool, detail: str = "") -> None:
    global checks
    checks += 1
    if not condition:
        failures.append(f"{name}{': ' + detail if detail else ''}")
    print(("PASS " if condition else "FAIL ") + name)


def read(path: str) -> str:
    return (ROOT / path).read_text(encoding="utf-8")


account = read("includes/account-layout.php")
check(
    "Guest account guard runs before account_header()",
    "Auth::requireLogin();" in account
    and account.index("Auth::requireLogin();") < account.index("function account_header("),
)

reviews = read("src/Models/CustomerRepository.php")
check(
    "Eligible reviews use portable ROW_NUMBER()",
    "ROW_NUMBER() OVER" in reviews and "SELECT DISTINCT oi.product_id" not in reviews,
)

shop = read("assets/js/shop.js")
check(
    "Product variant id comes from data-variant-id",
    "btn.dataset.variantId" in shop
    and "btn.dataset.variant ||" not in shop
    and ".pdp-actions [data-add-to-cart]" in shop
    and "firstAvailableVariant.click()" in shop,
)

app = read("assets/js/app.js")
check(
    "Buy now goes to checkout and add-to-cart is optimistic",
    "window.location.href = '/checkout'" in app
    and "adjustCartCount(qty)" in app
    and "csrfRetried" in app
    and "timeout: 30000" in app
    and "progressToast.remove()" in app,
)

cart = read("pages/cart.php")
check(
    "Coupon removal is a real POST form",
    'name="remove" value="1"' in cart
    and '<form method="post" data-ajax-form="/api/cart/coupon"' in cart
    and '<a href="#" data-ajax-form="/api/cart/coupon"' not in cart,
)

footer = read("includes/footer.php")
newsletter = footer.split('<form class="newsletter-form"', 1)[-1].split("</form>", 1)[0]
check("Newsletter error box is inside its form", "data-form-error" in newsletter)

css = read("assets/css/app.css")
check("Newsletter form wraps its error row", "flex-wrap: wrap" in css and ".newsletter-form .field-error" in css)

product = read("pages/product.php")
check(
    "Buy now button is explicitly marked",
    'data-buy-now="1"' in product and "data-go-to-cart" not in product,
)

security = read("src/Core/Security.php")
check("Rate limiter uses one atomic UPSERT", "RETURNING hits" in security and "SELECT hits, window_start FROM rate_limits" not in security)

cart_service = read("src/Services/CartService.php")
check("Cart and line items are cached per request", "$itemsCache" in cart_service and "$cartCache" in cart_service)

session = read("src/Core/Session.php")
check("Session pruning is sampled, not per request", "random_int(1, 200)" in session)

helpers = read("src/Core/Helpers.php")
check("Settings are loaded once per request", "$settingsCache" in helpers)

shipping = read("src/Services/ShippingService.php")
check("Shipping rates are cached per request", "$ratesCache" in shipping)

checkout = read("src/Services/CheckoutService.php")
check("Checkout invalidates cart cache", "CartService::invalidate();" in checkout)

# --- a half-filled product must never look broken --------------------------
pdp_page = read("pages/product.php")
pdp_js = read("assets/js/pdp-options.js")
cart_service = read("src/Services/CartService.php")
check(
    "A size with no price shows the product price, never ৳0.00",
    "data-pdp-base" in pdp_page
    and "$vPrice = (int)$v['price_cents'] > 0" in pdp_page
    and "raw > 0 ? raw : base" in pdp_js
    and "if (price && paid > 0)" in pdp_js,
)
check(
    "Sizes that do not track stock are not announced as sold out",
    "sizesUntracked" in pdp_page
    and "knowsStock" in pdp_js
    and "COALESCE(MAX(stock),0)" in cart_service,
)
check(
    "The cart charges the product price when a size price is missing",
    "if ($price <= 0) { $price = (int)$p['price_cents']; }" in cart_service,
)
check(
    "Saving a product heals sizes that were created with price 0",
    "(int)($row['price_cents'] ?? 0) <= 0" in read("src/Models/CatalogRepository.php"),
)
check(
    "Scripts and stylesheets are stamped from the file, not by hand",
    "Helpers::asset(" in pdp_page
    and "?v=2026" not in pdp_page
    and "filemtime" in read("includes/footer.php")
    and "filemtime" in read("includes/header.php"),
)
# --- admin: two-step category picker, upload queue, save feedback ----------
product_form_src = read("admin/product-form.php")
admin_js = read("assets/js/admin.js")
admin_layout = read("includes/admin-layout.php")
check(
    "Product form picks a category group first, then its sub-categories",
    "data-cat-picker" in product_form_src
    and 'id="category_group"' in product_form_src
    and "data-cat-sub" in product_form_src
    and "data-parent=" in product_form_src
    and "[data-cat-picker]" in admin_js,
)
check(
    "Each photo uploads on its own with a progress bar (slow lines survive)",
    "xhr.upload.onprogress" in admin_js
    and "form.append('file'" in admin_js
    and "form.append('files[]'" not in admin_js
    and "media-item" in read("assets/css/admin.css"),
)
check(
    "Saving a product shows progress instead of a silent wait",
    "is-saving" in admin_js and "is-saving" in read("assets/css/admin.css"),
)
check(
    "Admin CSS/JS are stamped from the file, not hard-coded",
    "?v=2026" not in admin_layout and "Helpers::asset('css/admin.css')" in admin_layout
    and "Helpers::asset('js/admin.js')" in admin_layout,
)
home_sections = read("includes/home-sections.php")
check(
    "The homepage never renders an empty product row",
    "if (($d['products'] ?? []) === []) { return ''; }" in home_sections,
)

# --- no-stock shop + real deletes -----------------------------------------
repo_src = read("src/Models/CatalogRepository.php")
products_admin = read("admin/products.php")
check(
    "The product form asks for no stock number at all",
    'id="stock"' not in product_form_src
    and 'id="low_stock_threshold"' not in product_form_src
    and "STOCK_UNTRACKED" in product_form_src
    and "STOCK_UNTRACKED = 999999" in repo_src,
)
check(
    "A product with no stock count never looks sold out",
    "$stockUntracked" in read("pages/product.php")
    and "$stockUntracked ? '' : 'data-stock" in read("pages/product.php")
    and "CatalogRepository::stockTracked" in products_admin,
)
check(
    "Deleting a product removes its rows from the database",
    "Database::delete('products', 'id=:i'" in repo_src
    and "'cart_items', 'wishlist_items', 'recently_viewed', 'reviews'" in repo_src
    and "archiveProduct" in repo_src,
)
check(
    "Deleting a product keeps past orders (order_items are never touched)",
    "order_items" not in repo_src.split("public static function deleteProduct")[1].split("public static function archiveProduct")[0],
)
check(
    "The admin lists deleted products so they can be purged",
    "$status === 'deleted'" in products_admin and "'deleted'" in products_admin,
)

# --- stale pages, responsive PDP, no stock in the admin --------------------
security_src = read("src/Core/Security.php")
pdp_css = read("assets/css/pdp-v4.css")
check(
    "Shop pages are revalidated every time (no stale ৳0.00 pages on a phone)",
    "private, no-cache, must-revalidate, max-age=0" in security_src and "Pragma: no-cache" in security_src,
)
check(
    "A product without a price falls back to its size price",
    "$vPrices" in read("pages/product.php") and "min($vPrices)" in read("pages/product.php"),
)
check(
    "The variant screen has no stock field either",
    'id="stock"' not in read("admin/variants.php") and "STOCK_UNTRACKED" in read("admin/variants.php"),
)
check(
    "The product page keeps its PC layout in desktop mode (980px) and stacks on phones",
    "@media (max-width: 860px)" in pdp_css and "min-width: 861px" in pdp_css,
)

check(
    "Client IP cannot be spoofed through X-Forwarded-For (rate limits hold)",
    "HTTP_CF_CONNECTING_IP" in read("src/Core/Request.php")
    and "array_reverse(array_map('trim', explode(',', $fwd)))" in read("src/Core/Request.php"),
)
check(
    "Maintenance scripts are shell-only (no web-reachable migrations/seeds)",
    all("PHP_SAPI !== 'cli'" in read(f) for f in (
        "database/migrate.php", "database/seed.php", "scripts/vercel_preflight.php",
        "scripts/db_copy_data.php", "scripts/bootstrap_admin.php",
        "scripts/apply_catalog_taxonomy.php")),
)
check(
    "The public health endpoint does not fingerprint the deployment",
    "$privileged" in read("api/handlers/health.php")
    and "'database_connected'" in read("api/handlers/health.php"),
)
check(
    "No stray cookie jar ships in the web root",
    not (ROOT / "x.txt").exists(),
)

check(
    "Every top-level category has its own logo (no five-tiles-one-icon)",
    len(re.findall(r"=> \['#[0-9a-f]{6}', '", read("includes/category-logos.php"))) >= 10
    and "category_logo_svg($slug" in read("includes/components.php"),
)
check(
    "Category tiles carry inline SVG and no image request",
    (lambda tile: "category_logo_svg(" in tile and "<img" not in tile)(
        read("includes/components.php").split("function category_tile")[1].split("function breadcrumbs")[0]
    )
    and "cat-logo-svg" in read("assets/css/categories-v3.css"),
)
check(
    "The old variant script can never auto-click a product link (page ping-pong)",
    "const optionWrap = qs('[data-option-chips]')" in read("assets/js/shop.js")
    and "qsa('[data-variant]:not(.disabled)')[0]" not in read("assets/js/shop.js"),
)
check(
    "Gallery thumbnails use one small image each",
    "fetchpriority=\"low\"" in read("pages/product.php") and "'w'=>160" in read("pages/product.php"),
)

check(
    "Pages advertise speculation rules for instant product opening",
    "Speculation-Rules" in read("src/Core/Security.php")
    and (ROOT / "pages/speculation-rules.php").is_file()
    and "'/speculation-rules'" in read("src/Core/Router.php"),
)

# Never allow a real classic GitHub PAT or Vercel token into the source tree.
token_re = re.compile(rb"(?:ghp_[A-Za-z0-9]{20,}|vcp_[A-Za-z0-9]{20,})")
token_hits = []
for path in ROOT.rglob("*"):
    if not path.is_file() or path.stat().st_size > 5_000_000:
        continue
    if any(part in {".git", "node_modules", ".venv", "__pycache__"} for part in path.parts):
        continue
    try:
        data = path.read_bytes()
    except OSError:
        continue
    if token_re.search(data):
        token_hits.append(str(path.relative_to(ROOT)))
check("No exact GitHub/Vercel token literal in source tree", not token_hits, ", ".join(token_hits[:3]))

# ---------------------------------------------------------------- order deletion
order_repo = read("src/Models/OrderRepository.php")
check(
    "Order delete skips landing-page pseudo products when restoring stock",
    "landing:" in order_repo and "if (!$real) { continue; }" in order_repo,
)
check(
    "A stock-restore failure can no longer block deleting an order",
    "try { self::restoreStock($orderId); $restocked = true; }" in order_repo,
)
check(
    "Order delete failure surfaces a real message instead of 'Status update failed.'",
    "Status update failed." not in read("admin/orders.php")
    and "could not be deleted" in read("admin/orders.php"),
)

# ---------------------------------------------------------------- review admin
review_service = read("src/Services/ReviewService.php")
check(
    "ReviewService can add, update and delete reviews and resync ratings",
    all(name in review_service for name in (
        "public static function createByAdmin(", "public static function updateByAdmin(",
        "public static function deleteReview(", "public static function recalculateAll(",
        "public static function reviewerProfileId(",
    )),
)
check(
    "Deleting the last published review clears the product star rating",
    "rating_avg'=>0,'rating_count'=>0" in review_service,
)
check(
    "Admin review screen offers a star picker and recalculation",
    "star_input('rating'" in read("admin/reviews.php")
    and "ReviewService::recalculateAll()" in read("admin/reviews.php")
    and "ReviewService::deleteReview(" in read("admin/reviews.php"),
)
check(
    "Admin review screen is no longer the generic CRUD page (which could not create)",
    "admin_crud_page(" not in read("admin/reviews.php"),
)

# ---------------------------------------------------------------- storefront stars
components = read("includes/components.php")
check("Stars render a fractional gold fill layer", "stars-fill" in components and "function star_input(" in components)
check("Star picker is radio based (works without JavaScript)", 'role="radiogroup"' in components and 'type="radio"' in components)
product_page = read("pages/product.php")
check(
    "Product review form actually posts to the reviews API",
    'data-ajax-form="<?= Helpers::e(Helpers::url(\'/api/reviews/create\')) ?>"' in product_page
    and "star_input('rating'" in product_page,
)
check(
    "Reviews tab count uses the live approved-review count",
    "Reviews (<?= (int)$ratingSummary['count'] ?>)" in product_page,
)

# ---------------------------------------------------------------- other deletes
check(
    "Categories screen can archive a category or sub-category",
    'name="op" value="delete"' in read("admin/categories.php"),
)
check(
    "Support ticket list rows can be deleted",
    'name="action" value="delete"' in read("admin/tickets.php"),
)
customers_page = read("admin/customers.php")
check(
    "Customer delete tries a real delete and falls back to archiving",
    "Database::tx(static function () use ($id): void" in customers_page
    and "$hardDeleted" in customers_page,
)

print(f"Bug-fix static checks: {checks}, failures: {len(failures)}")
if failures:
    print("Failures:\n - " + "\n - ".join(failures), file=sys.stderr)
    sys.exit(1)
print("Bug-fix static checks passed.")
