#!/usr/bin/env python3
"""Static regression checks for admin order media, generic products and BD checkout."""
from __future__ import annotations

import json
import subprocess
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


def all_text(paths: list[str]) -> str:
    return "\n".join(read(p) for p in paths)


bd = json.loads(read("config/bd_locations.default.json"))
division_count = len(bd["divisions"])
district_count = sum(len(d["districts"]) for d in bd["divisions"])
area_count = sum(len(x["areas"]) for d in bd["divisions"] for x in d["districts"])
thana_count = sum(1 for d in bd["divisions"] for x in d["districts"] for a in x["areas"] if a.get("type") == "thana")
check(
    "Bundled Bangladesh hierarchy has 8 divisions, 64 districts, 495 upazilas and 49 city thanas",
    division_count == 8 and district_count == 64 and area_count == 544 and thana_count == 49,
    f"got {division_count}/{district_count}/{area_count}/thanas={thana_count}",
)
check("Bundled Bangladesh data includes CC-BY attribution", "CC-BY-4.0" in bd.get("_attribution", "") + bd.get("_license", ""))

router = read("src/Core/Router.php")
api_routes = read("src/Core/ApiRoutes.php")
admin_nav = read("includes/admin-layout.php")
check("Admin locations page is routed", "'/admin/locations' => 'admin/locations.php'" in router)
check("Locations and checkout rates API endpoints are mapped", "'locations' => 'locations.php'" in api_routes and "'checkout/shipping-rates' => 'checkout-rates.php'" in api_routes)
check("Admin navigation exposes Bangladesh areas", "['Bangladesh areas','/admin/locations'" in admin_nav)
check("Locations and checkout-rates handlers exist", (ROOT / "api/handlers/locations.php").is_file() and (ROOT / "api/handlers/checkout-rates.php").is_file())

location_service = read("src/Services/LocationService.php")
check("Admin-managed location service has CRUD helpers", all(s in location_service for s in ["publicData()", "save(array", "reset()", "resolve(", "newId("]))
check("Location data uses existing settings table, not a new migration", "bd_locations_json" in location_service and "Helpers::setSetting" in location_service)

checkout = read("pages/checkout.php") + read("pages/checkout-simple-bd.php")
checkout_js = read("assets/js/checkout.js")
bd_js = read("assets/js/bd-locations.js")
addresses = read("pages/account/addresses.php")
check("Checkout renders cascading BD selectors", all(s in checkout for s in ["bdLocationFields", 'id="division_id"', 'id="district_id"', 'id="area_id"']))
check("Reusable BD cascade preserves early selections on cold starts", "/api/locations" in bd_js and "bd-location-change" in bd_js and "bd-locations.js" in checkout and "captureSelection" in bd_js and "selected.district || district.value" in bd_js)
check("Checkout loads live shipping rates", "/api/checkout/shipping-rates" in checkout_js and "data-checkout-total" in checkout_js and "bd-location-change" in checkout_js and "el.addEventListener('change', refreshRates)" in checkout_js and "refreshRates();" in checkout_js)
check("Checkout rate requests are deduplicated and partial-safe", "lastKey" in checkout_js and "const seq = ++requestSeq" in checkout_js and "isBd && partial" in checkout_js and "key === lastKey" in checkout_js)
check("Checkout keeps form values and offers saved addresses", "checkout_old" in checkout and "save_address" in checkout)
check("Checkout default is Bangladesh and structured address is supported", "LocationService::defaultCountry()" in checkout and "division_id" in checkout)
check("Customer address book uses the same BD cascade", all(s in addresses for s in ["LocationService::resolve", "bdLocationFields", "bd-locations.js", 'id="division_id"', "LocationService::defaultCountry()"]))

order_admin = read("admin/order-details.php")
orders_admin = read("admin/orders.php")
check("Admin order detail has image view/download and item CSV", all(s in order_admin for s in ["View image", "Download image", "download_item", "export_items", "OrderMediaService::downloadOrderItem"]))
check("Admin order detail shows exact ordered options and bundle", "OrderRepository::itemDetails" in order_admin and "bundle_items" in order_admin and "product_kind" in order_admin)
check("Admin orders list shows a product thumbnail", "first_item_image" in orders_admin)
check("Admin order CSV exports structured BD address", all(s in read("src/Models/OrderRepository.php") for s in ["'division','district','area'", "resolved_image_url", "itemsCsv"]))

media = read("src/Services/OrderMediaService.php")
check("Order image download is SSRF-guarded and size-limited", all(s in media for s in ["gethostbynamel", "FILTER_FLAG_NO_PRIV_RANGE", "CURLOPT_FOLLOWLOCATION => false", "MAX_BYTES"]))
check("Order image download always emits a labelled fallback", "image/svg+xml" in media and "Original product image is unavailable" in media)

product_form = read("admin/product-form.php")
product_page = read("pages/product.php")
app_js = read("assets/js/app.js")
check("Admin product form supports all product kinds and custom fields", all(s in product_form for s in ["product_kind", "custom_options", "digital_file_url", "bundle_items", "service_details", "name=\"spec[", 'name="digital_file"', "UploadService::store($digitalFile, true, true)"]))
check("Storefront renders custom order fields and bundle/service details", "data-custom-option" in product_page and "bundle_items" in product_page and "service_details" in product_page)
check("Add-to-cart sends custom order fields", "data-custom-option" in app_js and "custom_options: customOptions" in app_js)

catalog = read("src/Models/CatalogRepository.php")
cart_service = read("src/Services/CartService.php")
checkout_service = read("src/Services/CheckoutService.php")
check("Generic product metadata uses existing attribute tables", all(s in catalog for s in ["SYSTEM_META", "productMeta(", "validateCustomOptions(", "saveProductSpecs("]))
check("Custom products become deterministic cart variants", all(s in cart_service for s in ["customVariant(", "CatalogRepository::customOptions", "requires_shipping", "needsShipping()"]))
check("Checkout validates BD selection and skips shipping for digital-only orders", all(s in checkout_service for s in ["LocationService::resolve", "digital_only", "save_address", "orderStockVariantId", "Select your division, district and upazila/thana for delivery."]))
check("Shipping rates honour division/district/upazila and digital-only carts", all(s in read("src/Services/ShippingService.php") for s in ["digitalRate()", "$location['division']", "$location['area']", "normList("]))

customer_order = read("pages/account/order-details.php")
confirmation = read("pages/order-confirmation.php")
check("Customer order views show item images, options and authorised digital downloads", all(s in customer_order for s in ["OrderRepository::itemDetails", "canShowDigitalDownloads", "Download digital item"]) and "OrderRepository::itemDetails" in confirmation)

helpers = read("src/Core/Helpers.php")
check("Shared helpers safely format media, options and stock variants", all(s in helpers for s in ["safeMediaUrl(", "orderItemDetails(", "orderStockVariantId(", "canShowDigitalDownloads(", "supabase-private:"]))
check("Private digital files resolve to signed URLs in order views", "UploadService::url" in read("src/Models/OrderRepository.php") and "UploadService::url" in media)

settings = read("admin/settings.php")
seed = read("database/seed.php")
check("Store defaults and seed target Bangladesh", "checkout_default_country" in settings and "checkout_default_country'=>'BD'" in seed and "'default_country'=>'BD'" in seed)
check("Seed includes Bangladesh delivery-zone defaults", "delivery_zone_config_json" in seed and "DeliveryZoneService::defaultConfig()" in seed)
check("Storefront currency defaults to BDT", "APP_CURRENCY', 'BDT'" in read("src/Core/Config.php") and "APP_CURRENCY=BDT" in read(".env.example"))
check("Storefront chrome avoids delivery-charge fluff", "New arrivals every week" in read("includes/header.php") and "Bangladesh delivery from" not in read("includes/header.php").replace("'Bangladesh delivery from'","") and "DeliveryZoneService::publicHeadline()" not in read("includes/home-sections.php") and "Complimentary shipping on orders over $75" not in read("database/seed.php"))
tokens_css = read("assets/css/tokens.css")
check(
    "Bengali font is bundled locally with OFL attribution",
    "Noto Sans Bengali" in tokens_css
    and "unicode-range: U+0980-09F2" in tokens_css
    and "Noto Sans Bengali" in read("docs/FONT_LICENSES.md")
    and all((ROOT / f"assets/fonts/noto-sans-bengali-{w}.ttf").is_file() for w in (400, 600, 700))
    and (ROOT / "assets/fonts/OFL.txt").is_file(),
)
# The taka sign is in almost every price on the site. Keeping it out of the
# Bengali ranges means a price-only page never downloads a full Bengali face.
check(
    "Taka sign has its own tiny face instead of pulling in Bengali fonts",
    'unicode-range: U+09F3' in tokens_css
    and '"AllStore Taka"' in tokens_css
    and (ROOT / "assets/fonts/taka-sign.woff2").is_file()
    and (ROOT / "assets/fonts/taka-sign.woff2").stat().st_size < 4_000
    and "U+09F3" not in tokens_css.split("AllStore Taka")[0].split("Noto Sans Bengali")[-1],
)

# UI / delivery-charge release, 2026-11-25.
delivery_service = read("src/Services/DeliveryZoneService.php")
router = read("src/Core/Router.php")
admin_nav = read("includes/admin-layout.php")
admin_css = read("assets/css/admin.css")
check("Admin delivery-charge service uses settings and three BD zones", all(s in delivery_service for s in ["delivery_zone_config_json", "dhaka_city", "dhaka_sub_area", "outside_dhaka", "rateForLocation(", "classify("]))
check("Dhaka city rates are scoped to Dhaka division", "$isDhakaDivision = self::matchesAny($divisionFields" in delivery_service and "Kushtia Mirpur" in delivery_service and "'Dhaka City'" in delivery_service and "'Dhaka District'" not in delivery_service)
check("Simple BD checkout is admin-configurable and server-validated", "simple_bd_checkout" in delivery_service and "simpleCheckoutEnabled()" in delivery_service and "simple_bd_checkout" in read("admin/delivery-charges.php") and "data-simple-bd" in read("pages/checkout-simple-bd.php") and "simpleBd" in read("src/Services/CheckoutService.php") and "findDistrictAny" in read("assets/js/bd-locations.js"))
check("Shipping service applies server-side BD zone rates", "DeliveryZoneService::rateForLocation" in read("src/Services/ShippingService.php") and "DeliveryZoneService::enabled()" in read("src/Services/ShippingService.php"))
check("Admin delivery-charges and setup-guide pages are routed", "'/admin/delivery-charges'" in router and "'/admin/setup-guide'" in router and (ROOT / "admin/delivery-charges.php").is_file() and (ROOT / "admin/setup-guide.php").is_file())
check("Admin navigation is grouped with Delivery and Setup guide", all(s in admin_nav for s in ["'Delivery' =>", "Delivery charges", "Setup guide", "'System' =>"]) and "groupNotes" not in admin_nav and "linkNotes" not in admin_nav and "nav-new" not in admin_nav)
check("Admin shipping address has a structured card and copy button", all(s in order_admin for s in ["address-card", "address-copy-btn", "data-copy-address", "address-copy-preview", "DeliveryZoneService::classify"]))
check("Admin copy handler and address styles exist", "data-copy-address" in read("assets/js/admin.js") and "address-card" in admin_css and "copy'" in read("includes/icons.php"))
check("Checkout has professional styling and auto-zone notice", all(s in checkout for s in ["checkout.css", "checkout-hero", "checkout-summary", 'id="checkoutDeliveryZone"', "delivery-zone-note"]) and "zone" in read("api/handlers/checkout-rates.php") and "showZone" in checkout_js)
order_views = [read("pages/cart.php"), read("pages/order-confirmation.php"), read("pages/account/order-details.php"), order_admin]
check("Zero discount is not shown as a negative amount", "discount_cents'] ?? 0) > 0 ? '−' : ''" in read("api/handlers/_common.php") and "discount_cents'] > 0 ? '−' : ''" in checkout and all("> 0 ? '−' : ''" in v for v in order_views) and "−'.Helpers::money($totals['discount_cents'])" not in checkout)
check("Product view has professional styling and delivery summary", all(s in product_page for s in ["product.css", "pdp-shell", "pdp-trust", "DeliveryZoneService::publicSummary"]) and (ROOT / "assets/css/product.css").is_file() and (ROOT / "assets/css/checkout.css").is_file())
# --- round 15: the shop's own category catalogue ---------------------------
taxonomy = read("src/Data/CatalogTaxonomy.php")
admin_categories = read("admin/categories.php")
check(
    "Catalogue ships the ten shop groups with English and Bengali names",
    taxonomy.startswith("<?php")
    and taxonomy.count("'name' =>") >= 102
    and taxonomy.count("'name_bn' =>") >= 102
    and "\u09b2\u09c7\u09a1\u09bf\u09b8 \u0989\u0987\u09a8\u09cd\u099f\u09be\u09b0" in taxonomy   # লেডিস উইন্টার
    and "'name' => 'Men\\'s Winter'" in taxonomy
    and "'name' => 'Polo T-Shirt'" in taxonomy,
)
check(
    "Storefront prints English names while the admin panel shows Bengali",
    "admin_cat_label" in admin_categories
    and "withLabels" in admin_categories
    and "name_bn" not in read("includes/components.php")
    and "name_bn" not in read("includes/home-sections.php")
    and "name_bn" not in read("includes/header.php"),
)
check(
    "Bengali category labels need no schema change on the live database",
    "category_labels_bn" in read("src/Models/CatalogRepository.php")
    and "Helpers::setSetting" in read("src/Models/CatalogRepository.php")
    and "ADD COLUMN" not in read("scripts/apply_catalog_taxonomy.php"),
)
check(
    "Category tree lists each parent directly above its children",
    "orderedForAdmin" in read("src/Models/CatalogRepository.php")
    and "orderedForAdmin" in admin_categories,
)
check("Home grids are compact and the PDP purchase panel is enlarged", "grid-template-columns: repeat(4, minmax(0,1fr))" in read("assets/css/app.css") and "minmax(420px, .98fr)" in read("assets/css/product.css") and "min-height: 58px" in read("assets/css/product.css") and "Ships from our main warehouse" not in product_page)

simple_checkout = read("pages/checkout-simple-bd.php")
check("Simple BD checkout shows visible division before district, thana and address",
      'data-simple-bd="1"' in simple_checkout
      and 'id="division_id" name="division_id" data-selected' in simple_checkout
      and 'id="division_id" name="division_id" data-selected="..." hidden' not in simple_checkout
      and 'type="email"' not in simple_checkout
      and simple_checkout.index('>Division *<') < simple_checkout.index('>District *<')
      < simple_checkout.index('Thana / Upazila') < simple_checkout.index('Full address'))
check("BD cascade uses the visible division-first flow for simple checkout too",
      "fillDistrictsSimple" not in bd_js and "populateSimple" not in bd_js
      and "captureSelection" in bd_js and "findDistrictAny" in bd_js
      and "division.required = district.required = area.required = required" in bd_js)

checkout_gallery_js = read("assets/js/product-gallery.js")
check("Admin product form accepts multiple gallery image uploads",
      all(x in product_form for x in ['name="gallery_files[]"', 'multiple', "array_slice($images, 0, 20)", "UploadService::store($file)",
                                      'data-media-max="20"'])
      and 'id="image_file"' not in product_form)
check("PDP gallery has a large image, thumbnails below and a PDP-only switcher",
      all(x in product_page for x in ['data-pdp-main', 'data-pdp-thumbs', 'data-pdp-thumb', 'product-gallery.js'])
      and 'data-gallery-thumb' not in product_page
      and (ROOT / "assets/js/product-gallery.js").is_file()
      and all(x in checkout_gallery_js for x in ['[data-pdp-main]', '[data-pdp-thumb]', 'img.src = url']))
check("PDP gallery CSS is scoped to the product page only",
      "grid-template-columns: 1fr" in read("assets/css/product.css")
      and ".pdp-gallery-wrap .gallery-thumbs" in read("assets/css/product.css")
      and "repeat(4, minmax(0,1fr))" in read("assets/css/app.css")
      and "data-pdp-thumb" not in read("assets/js/shop.js") and "data-pdp-main" not in read("assets/js/shop.js"))

# COD confirmation must never require payment_status=paid. 2026-11-27 audit.
order_repo = read("src/Models/OrderRepository.php")
order_details = read("pages/account/order-details.php")
update_start = order_repo.index("public static function updateStatus")
update_end = order_repo.index("private static function restoreStock", update_start)
update_body = order_repo[update_start:update_end]
check(
    "COD order status transitions are independent of payment status",
    "public const PAYMENT_STATUSES = ['pending','authorized','paid','failed','refunded','partially_refunded']" in order_repo
    and "cod_pending" not in order_repo
    and "public const TRANSITIONS" in order_repo
    and "'pending'=>['confirmed','processing','cancelled']" in order_repo
    and "statusChoices(" in order_repo
    and "isTransitionAllowed(" in order_repo
    and "never gate this on paid" in update_body
    and "payment_status" not in update_body,
)
admin_orders = read("admin/orders.php")
admin_order_details = read("admin/order-details.php")
admin_products = read("admin/products.php")
admin_customers_page = read("admin/customers.php")
admin_tickets_page = read("admin/tickets.php")
admin_logs_page = read("admin/activity-logs.php")
check(
    "Administrators can delete an order with its children and stock restored",
    "public static function deleteOrder" in order_repo
    and "'order_items','order_status_history','payments','transactions','shipments','invoices','return_requests','refunds'"
        in order_repo.replace('"', "'")
    and "restoreStock($orderId)" in order_repo
    and "name=\"action\" value=\"delete\"" in admin_orders
    and "Delete order" in admin_order_details,
)
check(
    "Products, customers, tickets and activity logs have working delete actions",
    'name="delete_id"' in admin_products
    and 'form="rowdel-' in admin_products
    and "CatalogRepository::deleteProduct($singleDelete)" in admin_products
    and "admin.customer.deleted" in admin_customers_page
    and "Staff and administrator accounts cannot be deleted here" in admin_customers_page
    and "admin.ticket.deleted" in admin_tickets_page
    and "admin.audit_logs.cleared" in admin_logs_page
    and 'value="90"' in admin_logs_page,
)

check(
    "Customer cancellation is allowed only while the order is still pending",
    "public static function canCustomerCancel" in order_repo
    and "(string)$o['status'] !== 'pending'" in order_repo
    and "has already been confirmed, so it can no longer be cancelled" in order_repo
    and order_details.count("OrderRepository::canCustomerCancel($order)") >= 1
    and ">Cancel this order</button>" in order_details
    and "in_array($order['status'],['pending','confirmed','processing'],true)" not in order_details,
)

check(
    "Admin order page confirms COD before payment and shows only valid next statuses",
    all(x in order_admin for x in [
        "OrderRepository::statusChoices", "OrderRepository::PAYMENT_STATUSES",
        "COD orders can be confirmed while payment is Pending",
        "confirm COD order", "Update payment status",
        "Status transition / COD confirmation",
    ])
    and "foreach (OrderRepository::STATUSES as $s)" not in order_admin
    and "cod_pending" not in order_admin
    and "Confirm payment" not in order_admin,
)
check(
    "Admin payments choices match the DB CHECK constraint",
    all(x in read("admin/payments.php") for x in ["'authorized'=>'Authorized'", "'partially_refunded'=>'Partially Refunded'"])
    and "cod_pending" not in read("admin/payments.php"),
)
check(
    "Digital download helper no longer references invalid cod_pending",
    "cod_pending" not in helpers,
)
check(
    "Standalone admin status API has no payment gate",
    "OrderRepository::updateStatus" in read("api/handlers/admin-order-status.php")
    and "payment_status" not in read("api/handlers/admin-order-status.php"),
)

# --- Checkout delivery-charge accuracy (2026-11-28 release) -----------------
zone_service = read("src/Services/DeliveryZoneService.php")
loc_service = read("src/Services/LocationService.php")
loc_seed = read("config/bd_locations.default.json")
header_tpl = read("includes/header.php")
check(
    "Dhaka city thanas exist in the bundled location seed",
    '"BD3026T001"' in loc_seed and '"Dhanmondi"' in loc_seed
    and '"Gulshan"' in loc_seed and '"Mirpur"' in loc_seed and '"Uttara"' in loc_seed,
)
check(
    "Saved location hierarchies are merged with a newer bundled seed",
    "seedRevision(" in loc_service and "mergeMissing(" in loc_service
    and "_seed_rev" in loc_service and "syncDefaults(" in loc_service,
)
check(
    "Dhaka-city thanas are classified as the city delivery zone",
    "isDhakaCityThana(" in zone_service and "area_type" in zone_service,
)
check(
    "A free-delivery threshold below the cheapest zone charge is ignored",
    "effectiveFreeOver(" in zone_service and "freeOverIgnored(" in zone_service,
)
check(
    "Cart and checkout never show a zero delivery charge before an area is chosen",
    "Calculated at checkout" in read("pages/cart.php")
    and "Select area" in read("pages/checkout.php")
    and "data-delivery-hint" in read("pages/checkout.php")
    and "deliveryPending" in read("assets/js/checkout.js")
    and "data-delivery-pending" in read("pages/checkout.php"),
)
check(
    "Bangladesh cascade heals a district that belongs to another division",
    "healSelection(" in read("assets/js/bd-locations.js")
    and "districtBelongsToDivision(" in read("assets/js/bd-locations.js"),
)

# --- COD admin UI + payment gateway settings (2026-11-28 release) -----------
gateway_service = read("src/Services/PaymentGatewayService.php")
order_admin = read("admin/order-details.php")
check(
    "COD orders hide the payment status form in the admin",
    "pays the courier on delivery" in order_admin
    and "Cash received (mark paid)" in order_admin
    and "if ($isCodOrder)" in order_admin,
)
check(
    "Payment gateway settings page and service exist",
    "PROVIDERS" in gateway_service and "mask(" in gateway_service
    and "isLive(" in gateway_service
    and read("admin/payment-gateway.php") != "",
)
check(
    "Checkout only lists a gateway that is enabled and complete",
    "PaymentGatewayService::onlineMethods()" in read("src/Services/PaymentService.php")
    and "PaymentGatewayService::stripeConfig()" in read("src/Services/PaymentService.php"),
)
check(
    "Admin routes and navigation include payment settings and branding",
    "'/admin/payment-gateway' => 'admin/payment-gateway.php'" in read("src/Core/Router.php")
    and "'/admin/branding' => 'admin/branding.php'" in read("src/Core/Router.php")
    and "/admin/payment-gateway" in read("includes/admin-layout.php")
    and "/admin/branding" in read("includes/admin-layout.php"),
)
check(
    "Favicon set ships with a manifest and stays admin-configurable",
    all(__import__("os").path.isfile(ROOT.joinpath("assets/img", name)) for name in [
        "favicon.svg", "favicon.ico", "favicon-16.png", "favicon-32.png",
        "favicon-192.png", "favicon-512.png", "favicon-180.png", "site.webmanifest",
    ])
    and "site.webmanifest" in header_tpl
    and "favicon-180.png" in header_tpl
    and "site_logo_url" in header_tpl and "favicon_url" in header_tpl,
)
check(
    "Branding page manages logo and favicon uploads",
    "site_logo_url" in read("admin/branding.php") and "favicon_url" in read("admin/branding.php")
    and "UploadService::store" in read("admin/branding.php"),
)

check(
    "Cloudinary service signs uploads server-side and validates images",
    "ksort($clean" in read("src/Services/CloudinaryService.php")
    and "sha1(implode('&', $pairs) . $secret)" in read("src/Services/CloudinaryService.php")
    and "Security::validateUpload" in read("src/Services/CloudinaryService.php")
    and "CLOUDINARY_CLOUD_NAME" in read("src/Services/CloudinaryService.php"),
)
check(
    "Cloudinary credentials are read from the environment only",
    all(k in read("src/Core/Config.php") for k in ("CLOUDINARY_CLOUD_NAME", "CLOUDINARY_API_KEY", "CLOUDINARY_API_SECRET"))
    and "'cloudinary' => static::cloudinary()" in read("src/Core/Config.php"),
)
check(
    "Public image uploads route to Cloudinary, private files stay on Supabase",
    "CloudinaryService::uploadImage($file)['secure_url']" in read("src/Services/UploadService.php")
    and "!$private && !$allowPdf && CloudinaryService::configured()" in read("src/Services/UploadService.php"),
)
check(
    "Admin media upload API route is registered and admin-protected",
    "'admin/media/upload' => 'admin-media-upload.php'" in read("src/Core/ApiRoutes.php")
    and "api_require_admin('products.manage')" in read("api/handlers/admin-media-upload.php")
    and "api_csrf()" in read("api/handlers/admin-media-upload.php")
    and "Response::ok(" in read("api/handlers/admin-media-upload.php"),
)
check(
    "The upload route never echoes a credential",
    "CLOUDINARY_API_SECRET" not in read("api/handlers/admin-media-upload.php").split("Response::ok")[-1]
    and "apiSecret()" not in read("api/handlers/admin-media-upload.php"),
)
check(
    "Product form uploads through the server API and only saves the URL",
    'data-media-upload="1"' in read("admin/product-form.php")
    and "/api/admin/media/upload" in read("admin/product-form.php")
    and "name=\"gallery_urls\"" in read("admin/product-form.php"),
)
check(
    "Admin JS posts the file to the media route before saving",
    "data-media-upload" in read("assets/js/admin.js")
    and "FormData()" in read("assets/js/admin.js")
    and "'X-CSRF-TOKEN'" in read("assets/js/admin.js"),
)
check(
    "Generic admin image fields also go through the media route",
    "data-media-upload" in read("includes/admin-crud.php")
    and "/api/admin/media/upload" in read("includes/admin-crud.php"),
)
check(
    "Setup guide reports the active image provider without secrets",
    "Image storage" in read("admin/setup-guide.php")
    and "UploadService::status()" in read("admin/setup-guide.php"),
)
check(
    "Cloudinary variables are documented for Vercel",
    all(k in read("docs/ENVIRONMENT_VARIABLES.md") for k in ("CLOUDINARY_CLOUD_NAME", "CLOUDINARY_API_KEY", "CLOUDINARY_API_SECRET"))
    and all(k in read(".env.example") for k in ("CLOUDINARY_CLOUD_NAME", "CLOUDINARY_API_KEY", "CLOUDINARY_API_SECRET"))
    and (ROOT / "docs/CLOUDINARY_MEDIA.md").is_file(),
)
check(
    "Cloudinary misconfiguration names the wrong variable, never the value",
    "CLOUDINARY_CLOUD_NAME does not match this API key" in read("src/Services/CloudinaryService.php")
    and "cloud[ _]?name" in read("src/Services/CloudinaryService.php"),
)
check(
    "Health check reports the media provider without exposing credentials",
    "'media_provider' => UploadService::provider()" in read("api/handlers/health.php")
    and "CloudinaryService::missingEnv()" in read("api/handlers/health.php"),
)
cloudinary_secret_re = re.compile(r"(?:cloudinary://[A-Za-z0-9_\-]{6,}:|api_secret\s*=\s*['\"][A-Za-z0-9_\-]{8,})")
secret_hits = []
for path in list(ROOT.rglob("*.php")) + list(ROOT.rglob("*.js")) + list(ROOT.rglob("*.md")) + list(ROOT.rglob("*.example")):
    if any(part in {".git", "node_modules", ".venv", "__pycache__", "vendor"} for part in path.parts):
        continue
    try:
        text = path.read_text(errors="ignore")
    except OSError:
        continue
    if cloudinary_secret_re.search(text):
        secret_hits.append(str(path.relative_to(ROOT)))
check("No Cloudinary secret is hard-coded in the source tree", not secret_hits, ", ".join(secret_hits[:3]))

# No exact token literal may enter this release either.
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

# Password recovery: a locked-out customer always has a working way back in.
check(
    "Forgot-password page never reveals whether an email exists",
    "If an account exists for that address" in read("pages/account/forgot-password.php")
    and "cannot send email right now" in read("pages/account/forgot-password.php")
    and "Contact the store" in read("pages/account/forgot-password.php"),
)
check(
    "Admin can issue a reset link from the customer page",
    'value="reset_link"' in read("admin/customer-details.php")
    and "reset-password?token=" in read("admin/customer-details.php")
    and "data-copy" in read("admin/customer-details.php"),
)
check(
    "Admin can set a password directly and it revokes sessions",
    "adminSetPassword" in read("src/Core/Auth.php")
    and "value=\"set_password\"" in read("admin/customer-details.php")
    and "Database::delete('sessions', 'user_id=:u'" in read("src/Core/Auth.php"),
)
check(
    "Reset links are single use and expire",
    "used_at IS NULL" in read("src/Core/Auth.php")
    and "Helpers::fromOffset(3600)" in read("src/Core/Auth.php")
    and "used_at'=>Helpers::now()" in read("src/Core/Auth.php"),
)

check(
    "Unusable reset links render a request-new-link state instead of a form",
    "resetTokenValid" in read("src/Core/Auth.php")
    and "$linkOk" in read("pages/account/reset-password.php")
    and "if ($linkOk) echo" in read("pages/account/reset-password.php"),
)

# Real email delivery: provider adapters, an admin self-test, and no faked sends.
mail_service = read("src/Services/MailService.php")
check(
    "Mail service supports Brevo, Resend, SendGrid and Mailgun payloads",
    all(f"case '{slug}'" in mail_service for slug in ("brevo", "resend", "sendgrid", "mailgun", "gmail"))
    and "'textContent'" in mail_service and "'personalizations'" in mail_service,
)
check(
    "Gmail bridge posts the shared secret and follows the Apps Script redirect",
    "'secret' => $key" in mail_service and "postFollowing" in mail_service
    and "script.google.com" in mail_service,
)
check(
    "Unconfigured mail is reported instead of pretending to send",
    "mail.skipped_not_configured" in mail_service
    and "not configured (MAIL_PROVIDER" in mail_service,
)
check(
    "Admin can send a self-test email without exposing the API key",
    "value=\"test_email\"" in read("admin/settings.php")
    and "function sendTest" in mail_service
    and "mail.key" not in read("admin/settings.php"),
)
check(
    "Health reports which mail provider is active",
    "'mail_provider' => MailService::providerLabel()" in read("api/handlers/health.php"),
)

# The add-product form must ask for the product type exactly once.
check(
    "Add-product form asks for the product type only once",
    'name="product_type"' not in read("admin/product-form.php")
    and read("admin/product-form.php").count('name="product_kind"') == 1
    and "data-kind-field=" in read("admin/product-form.php"),
)
check(
    "Kind-specific product fields hide unless they apply",
    "syncKind" in read("assets/js/admin.js") and "#product_kind_hint" in read("assets/js/admin.js"),
)

# Visitor analytics: privacy-first, admin only, and never breaks the storefront.
traffic = read("src/Services/TrafficService.php")
check(
    "Traffic service hashes IPs, respects Do Not Track and skips bots",
    "hash_hmac('sha256', $ip" in traffic and "HTTP_DNT" in traffic and "bot|crawl|spider" in traffic,
)
check(
    "Page views are only collected for storefront pages",
    "TrafficService::record" in read("src/Core/Router.php")
    and "str_starts_with($file, 'admin/')" in read("src/Core/Router.php"),
)
check(
    "Analytics table ships as a migration and in the base schema",
    "page_views" in read("database/migrations/006_page_views.sql")
    and "page_views" in read("database/migrations/001_schema.sql"),
)
check(
    "Visitors screen is admin-only and offers a one-time setup card",
    "Auth::requireAdmin('dashboard.view')" in read("admin/visitors.php")
    and "One-time setup needed" in read("admin/visitors.php")
    and "['Visitors','/admin/visitors','visitors','activity']" in read("includes/admin-layout.php"),
)
check(
    "Dashboard surfaces traffic, attention items and quick actions",
    "Storefront traffic" in read("admin/index.php")
    and "Needs attention" in read("admin/index.php")
    and "Quick actions" in read("admin/index.php"),
)

# Storefront polish stays additive and never touches the homepage.
polish = read("assets/css/polish.css")
home_v2 = read("assets/css/home-v2.css")
header_tpl = read("includes/header.php")
manifest = json.loads(read("assets/min/manifest.json"))
bundled_css = {name for entry in manifest["bundles"] for name in entry["sources"]}
check(
    "Homepage and inner pages load separate design layers",
    "body:not(.page-home)" in polish
    and "prefers-reduced-motion" in polish
    and ".page-home" in home_v2
    # header loads one shared bundle plus the home-only sheet, and the sources of
    # both design layers really are inside those bundles
    and "site.min.css" in header_tpl
    and "home.min.css" in header_tpl
    and "polish.css" in bundled_css
    and "home-v2.css" in bundled_css
    and "page-home" in header_tpl,
)
check(
    "Base stylesheets stay untouched by both design layers",
    "polish.css" not in read("assets/css/app.css")
    and "polish.css" not in read("assets/css/responsive.css")
    and "home-v2.css" not in read("assets/css/app.css")
    and "home-v2.css" not in read("assets/css/responsive.css"),
)

# Admin v2: sidebar drawer needs a scrim and a keyboard escape hatch.
admin_css = read("assets/css/admin.css")
check(
    "Admin mobile drawer has a scrim, a close control and Escape handling",
    "admin-scrim" in read("includes/admin-layout.php")
    and "data-admin-nav-close" in read("includes/admin-layout.php")
    and "data-admin-scrim" in read("assets/js/admin.js")
    and "Escape" in read("assets/js/admin.js")
    and ".admin-scrim" in admin_css,
)
check(
    "Listing hero uses only icons that exist",
    "hero-facts" in read("includes/listing-page.php")
    and all(f"'{name}' =>" in read("includes/icons.php") for name in ("truck", "map-pin", "shield")),
)
# The conversion KPI must never print a ratio built from mismatched windows.
dash = read("admin/index.php")
check(
    "Dashboard conversion compares orders and visits from the same window",
    "orders_chart" in dash
    and "conversionReady" in dash
    and "$m['total_orders'] / max(1, (int)$traffic['month_views'])" not in dash,
)

# Abuse control: every public POST API handler must be rate limited, except the
# payment webhook which is authenticated by its signature instead.
handlers = sorted((ROOT / "api" / "handlers").glob("*.php"))
unlimited = [
    h.name for h in handlers
    if "api_method('POST')" in h.read_text(encoding="utf-8")
    and "api_rate(" not in h.read_text(encoding="utf-8")
    and h.name != "_common.php"
    and (h.name != "webhook-stripe.php" or "HTTP_STRIPE_SIGNATURE" not in h.read_text(encoding="utf-8"))
]
check("Every public POST endpoint is rate limited", unlimited == [], ", ".join(unlimited))

# Security headers must have one owner per header so the wire never shows
# duplicates such as "X-Frame-Options: DENY, DENY".
security_src = read("src/Core/Security.php")
check(
    "Security headers are emitted once (edge headers skipped on Vercel)",
    "getenv('VERCEL')" in security_src
    and "headers_list()" in security_src
    and "function headers(" not in security_src,
)

# Overlays must be genuinely hidden when closed, not merely translated away.
safety = read("assets/css/overlay-safety.css")
check(
    "Closed overlays are hidden and inert (not only translated off-screen)",
    "visibility: hidden" in safety
    and "pointer-events: none" in safety
    and ".drawer.open" in safety
    and "overlay-safety.css" in bundled_css
    and "site.min.css" in read("includes/header.php"),
)
check(
    "Drawers reset on every page load and on back/forward restore",
    "resetOverlays" in read("assets/js/app.js")
    and "pageshow" in read("assets/js/app.js")
    and 'data-close-drawer' in read("includes/header.php"),
)

# Storefront v2 behaviours must keep their safeguards.
ui_js = read("assets/js/ui-v2.js")
check(
    "Mini cart, sticky buy bar and lightbox are wired with close paths",
    "as:cart-added" in ui_js
    and "miniCart" in ui_js
    and "pdpSticky" in ui_js
    and "pdpLightbox" in ui_js
    and "Escape" in ui_js,
)
check(
    "Scroll reveal cannot leave content hidden",
    "js-reveal" in read("assets/css/ui-v2.css")
    and "setTimeout" in ui_js
    and "data-reveal" in ui_js,
)
check(
    "Invoice view exists behind the order invoice link",
    "invoice=1" in read("pages/account/order-details.php")
    and "invoice-doc" in read("pages/account/order-details.php")
    and "data-print-page" in ui_js,
)
check(
    "Admin command palette is keyboard reachable",
    "cmdk" in read("includes/admin-layout.php")
    and "cmdk" in read("assets/js/admin.js")
    and "ctrlKey" in read("assets/js/admin.js"),
)

check(
    "Quick view modal is rendered, styled and closes on every exit path",
    "quickView" in read("includes/footer.php")
    and "data-quick-view" in read("includes/components.php")
    and "data-quick-view" in read("assets/js/shop.js")
    and "quickView" in ui_js
    and "as:cart-added" in ui_js
    and ".qv-panel" in read("assets/css/theme-dark.css"),
)
check(
    "Quick view requires an option before adding a multi-variant product",
    "qvNeedsOption" in ui_js and "Choose an option first." in ui_js,
)
check(
    "Dark theme is opt-in, persisted and rendered before first paint",
    "theme-boot.js" in read("includes/header.php")
    and "theme-dark.css" in bundled_css
    and "data-theme-toggle" in read("includes/header.php")
    and 'html[data-theme="dark"]' in read("assets/css/theme-dark.css")
    and "as:theme" in read("assets/js/theme-boot.js")
    and "as:theme" in ui_js,
)
check(
    "Base stylesheets are still untouched by the theme layer",
    "theme-dark.css" not in read("assets/css/app.css")
    and "data-theme" not in read("assets/css/responsive.css"),
)
check(
    "Cloudinary images expose responsive srcset with automatic format",
    "function imgAttrs" in read("src/Core/Helpers.php")
    and "f_auto" in read("src/Core/Helpers.php")
    and "Helpers::imgAttrs(" in read("includes/components.php")
    and "Helpers::imgAttrs(" in read("pages/product.php"),
)
check(
    "Local seed images degrade to a single src (no fake descriptors)",
    "return '';" in read("src/Core/Helpers.php")
    and "imageSrcSet" in read("src/Core/Helpers.php"),
)
check(
    "Admin data tables fold into cards on phones",
    "cardifyTables" in read("assets/js/admin.js")
    and "data-label" in read("assets/js/admin.js")
    and "as-cards" in read("assets/css/admin.css"),
)

check(
    "Category banners honour a shipped asset without overriding admin uploads",
    "function categoryBanner" in read("src/Core/Helpers.php")
    and "categoryBanner(" in read("pages/category.php")
    and "promo-wide" in read("src/Core/Helpers.php"),
)
check(
    "WhatsApp contact is admin-managed and hidden until configured",
    "whatsapp_number" in read("admin/settings.php")
    and "wa.me/" in read("includes/footer.php")
    and "'whatsapp_number'" in read("includes/footer.php"),
)

check(
    "Caddy answers scanner probes before PHP boots",
    "attackPath" in read("deploy/Caddyfile")
    and "attackBot" in read("deploy/Caddyfile")
    and "request_body" in read("deploy/Caddyfile")
    and "respond @attackPath 403" in read("deploy/Caddyfile"),
)
check(
    "Storefront traffic throttle is wired in and spares local tooling",
    "throttleTraffic" in read("src/Core/Security.php")
    and "Security::throttleTraffic();" in read("includes/bootstrap.php")
    and "isPrivateIp" in read("src/Core/Request.php")
    and "Retry-After" in read("src/Core/Security.php"),
)
check(
    "Throttle budgets come from configuration, not hard-coded literals",
    "traffic_max" in read("src/Core/Config.php")
    and "traffic_admin_max" in read("src/Core/Config.php")
    and "TRAFFIC_LIMIT_MAX" in read("src/Core/Config.php"),
)
check(
    "Hardened response headers cover cross-origin and caching",
    "Cross-Origin-Resource-Policy" in read("src/Core/Security.php")
    and "X-DNS-Prefetch-Control" in read("src/Core/Security.php")
    and "upgrade-insecure-requests" in read("src/Core/Security.php")
    and "private, no-store" in read("src/Core/Security.php"),
)
check(
    "Crawlers are steered away from faceted and account URLs",
    "Crawl-delay" in read("pages/robots.php")
    and "Disallow: /*?sort=" in read("pages/robots.php")
    and "Disallow: /search" in read("pages/robots.php"),
)

check(
    "Manual bKash / Nagad wallets are admin-controlled, never hard-coded",
    "manual_pay_bkash_on" in read("src/Services/ManualPayService.php")
    and "manual_pay_nagad_on" in read("src/Services/ManualPayService.php")
    and "manual_pay_bkash_number" in read("src/Services/ManualPayService.php")
    and "manual_pay_nagad_number" in read("src/Services/ManualPayService.php")
    and "ManualPayService::WALLETS" in read("admin/payment-gateway.php")
    and "ManualPayService::save" in read("admin/payment-gateway.php")
    and "ManualPayService::checkoutMethods" in read("pages/checkout.php"),
)
check(
    "Checkout asks for the TrxID and the sender number of a wallet transfer",
    "checkout_trx_fields" in read("pages/checkout.php")
    and "trx_id" in read("includes/components.php")
    and "sender_number" in read("includes/components.php")
    and "Transaction ID (TrxID)" in read("includes/components.php")
    and "data-pay-card" in read("pages/checkout.php"),
)
check(
    "A customer TrxID can never confirm an order on its own",
    "'status'=>'pending'" in read("src/Services/CheckoutService.php")
    and "ManualPayService::trxValid" in read("src/Services/CheckoutService.php")
    and "transaction_ref" in read("src/Services/CheckoutService.php")
    and "approve_payment" in read("admin/order-details.php")
    and "'confirmed'" in read("admin/order-details.php"),
)
check(
    "Order stays pending until an administrator approves the transfer",
    "payment_status" in read("admin/order-details.php")
    and "order.payment_approved" in read("admin/order-details.php")
    and "order.payment_rejected" in read("admin/order-details.php")
    and "awaitingReview" in read("pages/order-confirmation.php"),
)
check(
    "Checkout offers exactly three payment choices",
    "'cod'," in read("src/Services/ManualPayService.php")
    and "'cod_advance'," in read("src/Services/ManualPayService.php")
    and "'full'," in read("src/Services/ManualPayService.php")
    and "The three options at checkout" in read("admin/payment-gateway.php")
    and "due_later_cents" in read("src/Services/CheckoutService.php"),
)
check(
    "Cash on delivery is switched on and off from the payment settings",
    "name=\"cod_enabled\"" in read("admin/payment-gateway.php")
    and "codEnabled()" in read("src/Services/ManualPayService.php")
    and "if (self::codEnabled())" in read("src/Services/ManualPayService.php"),
)
check(
    "Cash on delivery never shows a pending online payment",
    "Pay on delivery" in read("includes/components.php")
    and "Pay on delivery" in read("includes/admin-crud.php")
    and "payment_badge" in read("pages/order-confirmation.php")
    and "payment_badge" in read("pages/account/order-details.php"),
)


# --- Page-weight budget --------------------------------------------------
# The free hosting plan meters bandwidth and CPU, and most shoppers arrive on a
# phone. These limits keep a future change from silently doubling what every
# visitor has to download.
def dir_bytes(folder: str, suffixes: tuple[str, ...]) -> int:
    total = 0
    for path in (ROOT / folder).rglob("*"):
        if path.is_file() and path.suffix.lower() in suffixes:
            total += path.stat().st_size
    return total


def css_code_bytes(folder: str) -> int:
    """Stylesheet bytes that actually reach a browser.

    The bundler drops comments, so counting them against the CSS budget would
    only punish documentation. Blank lines and comment bodies are removed first
    and the remaining rule text is what the budget measures.
    """
    total = 0
    for path in (ROOT / folder).rglob("*.css"):
        if not path.is_file():
            continue
        text = path.read_text(encoding="utf-8", errors="ignore")
        text = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
        total += sum(len(line.rstrip()) + 1 for line in text.splitlines() if line.strip())
    return total


# What a browser really downloads: the bundles the templates point at, not every
# stylesheet sitting in the repository (admin.css is admin-only and the source
# sheets are only used to build the bundles).
css_bytes = (ROOT / "assets/min/site.min.css").stat().st_size + (ROOT / "assets/min/home.min.css").stat().st_size
js_bytes = (ROOT / "assets/min/site.min.js").stat().st_size
source_css_bytes = css_code_bytes("assets/css")
biggest_img = max((p for p in (ROOT / "assets/img").rglob("*") if p.is_file()), key=lambda p: p.stat().st_size)
check("Bundled storefront CSS stays under 140 KB", css_bytes < 140_000, f"{css_bytes} bytes")
check("Bundled storefront JS stays under 60 KB", js_bytes < 60_000, f"{js_bytes} bytes")
check("CSS sources stay under 300 KB (comments excluded)", source_css_bytes < 300_000, f"{source_css_bytes} bytes")
check(
    "The header ships one bundled stylesheet instead of ten links",
    header_tpl.count('rel="stylesheet" href="/assets/css/') <= 1
    and header_tpl.count('rel="stylesheet" href="/assets/min/') <= 2
    and 'rel="stylesheet" href="/assets/min/site.min.css' in header_tpl
    and read("includes/footer.php").count("/assets/js/") <= 2,
)
check("Every shipped image stays under 115 KB", biggest_img.stat().st_size < 115_000, f"{biggest_img.name} {biggest_img.stat().st_size} bytes")
check(
    "The header hero ships a WebP variant for phones",
    (ROOT / "assets/img/promo-wide.webp").is_file()
    and "promo-wide.webp" in read("includes/header.php")
    and "promo-wide.jpg" in read("includes/header.php"),
)
font_bytes = dir_bytes("assets/fonts", (".ttf", ".woff2"))
check(
    "Bengali web font ships in WOFF2 with a TTF fallback",
    (ROOT / "assets/fonts/noto-sans-bengali-400.woff2").is_file()
    and 'format("woff2")' in read("assets/css/tokens.css")
    and font_bytes < 700_000,
    f"{font_bytes} bytes",
)
check(
    "Health check is cheap by default and detailed on request",
    "$deep = isset($_GET['deep'])" in read("api/handlers/health.php")
    and "if ($deep) {" in read("api/handlers/health.php"),
)


# --- Landing page builder -------------------------------------------------
# An admin turns one product into a shareable /lp/<slug> page that takes an order
# without a cart or an account. These checks keep the whole chain in place:
# route -> admin screens -> repository -> normal order tables -> bundled assets.
landing_page = read("pages/landing.php")
landing_repo = read("src/Models/LandingRepository.php")
landing_admin = read("admin/landing-pages.php")
landing_form = read("admin/landing-page-form.php")
landing_js = read("assets/js/landing.js")
check(
    "A landing-page link renders as its own public route",
    "'/lp/{slug}' => 'pages/landing.php'" in read("src/Core/Router.php")
    and "LandingRepository::findBySlug" in landing_page
    # a focused page: its own header/footer, no storefront menu or newsletter
    and "includes/lp-header.php" in landing_page
    and "includes/lp-footer.php" in landing_page
    and "includes/header.php" not in landing_page
    and "includes/footer.php" not in landing_page,
)
check(
    "The admin can create, edit and share a landing page",
    "'/admin/landing-pages' => 'admin/landing-pages.php'" in read("src/Core/Router.php")
    and "'/admin/landing-pages/{id}' => 'admin/landing-page-form.php'" in read("src/Core/Router.php")
    and "['Landing pages','/admin/landing-pages'" in read("includes/admin-layout.php")
    and "data-copy=" in landing_admin
    and "UploadService::store" in landing_form
    and "wa.me/?text=" in landing_form,
)
check(
    "Landing pages are stored without a schema change",
    "'lp:'" in landing_repo
    and "Helpers::setSetting" in landing_repo
    and "CREATE TABLE" not in landing_repo,
)
check(
    "A landing order lands in the normal order pipeline",
    "Database::insert('orders'" in landing_repo
    and "Database::insert('order_items'" in landing_repo
    and "Database::insert('payments'" in landing_repo
    and "Database::insert('invoices'" in landing_repo
    and "'payment_status' => 'pending'" in landing_repo
    and "Database::tx(" in landing_repo,
)
check(
    "Landing ordering needs no account and is rate limited",
    "Session::csrfField" in landing_page
    and "Security::rateLimit('landing_order:" in landing_page
    and "01[3-9]" in landing_repo,
)
check(
    "Landing page scripts obey the CSP (no inline handlers)",
    "onclick=" not in landing_page
    and "javascript:" not in landing_page
    and "data-lp-qty" in landing_js
    and "navigator.clipboard" in landing_js,
)
check(
    "A landing page can take an order without any login",
    "placeOrder" in landing_page
    and "Session::csrfField" in landing_page
    and "'user_id' => Auth::id()" in landing_repo
    and "guest_email" in landing_repo,
)
check(
    "Sizes accept commas and per-size price deltas",
    "explode(',', " in landing_repo
    and "'delta_cents'" in landing_repo
    and "data-delta" in landing_page
    and "currentDelta" in landing_js,
)
check(
    "The landing page offers the same wallets as the checkout, per page",
    "'bkash_enabled'" in landing_repo
    and "in_array($payMethod, ['nagad', 'bkash'], true)" in landing_repo
    and "manual_pay_bkash_on" in landing_repo
    and "bkash_enabled" in read("admin/landing-page-form.php"),
)
check(
    "Each landing page carries its own payment, delivery and expiry settings",
    "cod_enabled" in landing_repo and "nagad_enabled" in landing_repo
    and "delivery_inside_cents" in landing_repo and "delivery_outside_cents" in landing_repo
    and "free_delivery" in landing_repo
    and "isExpired" in landing_repo
    and "has_timer" in landing_page and "data-lp-countdown" in landing_page,
)
check(
    "An expired offer shows a notice and sends the shopper to the shop",
    "lp-expired" in landing_page
    and "LandingRepository::homeFor" in landing_page
    and "Go to the shop" in landing_page,
)
check(
    "A landing page order stores a full BD address the admin can read",
    "LocationService::resolve('BD'" in landing_repo
    and "'division_id' =>" in landing_repo
    and "shipping_address' => $addressJson" in landing_repo
    and "line1" in landing_repo,
)
check(
    "Three payment choices on the landing page, including delivery charge only",
    "cod_advance_enabled" in landing_repo
    and "'cod_advance' : null" in landing_repo
    and "due_later_cents" in landing_repo
    and "cod_advance_enabled" in read("admin/landing-page-form.php"),
)
check(
    "Delivery charge follows the division picked by the shopper",
    "isInsideZone" in landing_js
    and "BD30" in landing_js
    and "Select your area" in landing_page
    and "data-lp-delivery" in landing_page
    and "data-lp-zone" in landing_page,
)
check(
    "A guest can find an order again by number or phone",
    "'/track' => 'pages/track.php'" in read("src/Core/Router.php")
    and "OrderRepository::findByNumber" in read("pages/track.php")
    and "customer_phone" in read("pages/track.php")
    and "/track" in read("includes/lp-footer.php")
    and "/track" in read("includes/footer.php"),
)
check(
    "One phone cannot flood the shop with orders (site-wide)",
    "class OrderGuard" in read("src/Services/OrderGuard.php")
    and "OrderGuard::assertAllowed" in landing_repo
    and "OrderGuard::assertAllowed" in read("src/Services/CheckoutService.php")
    and "order_limit_phone_max" in read("src/Services/OrderGuard.php")
    and "/admin/order-limits" in read("src/Core/Router.php"),
)
check(
    "Bots are filtered without breaking a real shopper",
    "assertHuman" in landing_page
    and "form_started" in landing_page
    and "website" in read("src/Services/OrderGuard.php"),
)

check(
    "Landing page styling is self-contained and mobile first",
    "body.lp-body" in read("assets/css/landing.css")
    and "@media (max-width: 560px)" in read("assets/css/landing.css")
    and "landing.css" in read("includes/lp-header.php")
    and "assets/css/app.css" not in read("includes/lp-header.php"),
)
check(
    "Design polish layer ships and is bundled",
    (ROOT / "assets/css/polish-v4.css").is_file()
    and "polish-v4.css" in bundled_css
    and ".product-card" in read("assets/css/polish-v4.css"),
)
check(
    "Asset bundles are regenerated, not stale",
    subprocess.run(
        [sys.executable, "scripts/bundle_assets.py", "--check"],
        cwd=str(ROOT),
        capture_output=True,
        text=True,
    ).returncode == 0,
)

print(f"Feature release static checks: {checks}, failures: {len(failures)}")
if failures:
    print("Failures:\n - " + "\n - ".join(failures), file=sys.stderr)
    sys.exit(1)
print("Feature release static checks passed.")
