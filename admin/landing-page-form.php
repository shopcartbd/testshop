<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\AppException;
use AllStore\Core\Auth;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Session;
use AllStore\Models\LandingRepository;
use AllStore\Services\UploadService;

require_once APP_ROOT . '/includes/admin-helpers.php';
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('cms.manage');

$id = (string)($_GET['id'] ?? '');
$existing = $id !== '' ? LandingRepository::find($id) : null;
if ($id !== '' && $existing === null) {
    Session::flash('error', 'This landing page no longer exists.');
    Response::redirect('/admin/landing-pages');
}
$page = $existing ?? LandingRepository::normalise([]);
$errors = [];

if (Request::isPost()) {
    Session::requireCsrf();
    $in = [
        'title' => (string)Request::input('title', ''),
        'slug' => (string)Request::input('slug', ''),
        'badge' => (string)Request::input('badge', ''),
        'headline' => (string)Request::input('headline', ''),
        'subheadline' => (string)Request::input('subheadline', ''),
        'description' => (string)Request::input('description', ''),
        'price_cents' => (int)round(((float)Request::input('price', 0)) * 100),
        'compare_cents' => (int)round(((float)Request::input('compare', 0)) * 100),
        'product_id' => (string)Request::input('product_id', ''),
        'features' => (string)Request::input('features', ''),
        'faq' => (string)Request::input('faq', ''),
        'options' => (string)Request::input('options', ''),
        'options_label' => (string)Request::input('options_label', ''),
        'cod_enabled' => !empty(Request::input('cod_enabled')),
        'nagad_enabled' => !empty(Request::input('nagad_enabled')),
        'bkash_enabled' => !empty(Request::input('bkash_enabled')),
        'cod_advance_enabled' => !empty(Request::input('cod_advance_enabled')),
        'free_delivery' => !empty(Request::input('free_delivery')),
        'delivery_inside_cents' => (int)round(((float)Request::input('delivery_inside', 0)) * 100),
        'delivery_outside_cents' => (int)round(((float)Request::input('delivery_outside', 0)) * 100),
        'duration_days' => (int)Request::input('duration_days', 0),
        'delivery_note' => (string)Request::input('delivery_note', ''),
        'cta_label' => (string)Request::input('cta_label', ''),
        'phone' => (string)Request::input('phone', ''),
        'whatsapp' => (string)Request::input('whatsapp', ''),
        'is_active' => !empty(Request::input('is_active')),
    ];

    // Exact end time (optional). The form uses Bangladesh time, the app stores UTC.
    $expiresInput = trim((string)Request::input('expires_at', ''));
    if ($expiresInput !== '') {
        try {
            $dt = new \DateTimeImmutable($expiresInput, new \DateTimeZone('Asia/Dhaka'));
            $in['expires_at'] = $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $in['duration_days'] = 0;
        } catch (\Throwable $e) {
            Session::flash('error', 'The end date is not valid.');
        }
    }

    // Gallery: keep what survived, then appended URLs and uploads, in order.
    $kept = [];
    foreach ((array)Request::input('keep_image', []) as $url) {
        $url = trim((string)$url);
        if ($url !== '' && in_array($url, $page['gallery'], true)) { $kept[] = $url; }
    }
    foreach (preg_split('/\r\n|\r|\n/', (string)Request::input('image_urls', '')) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') { continue; }
        $safe = Helpers::safeMediaUrl($line);
        if ($safe !== '' && !in_array($safe, $kept, true)) { $kept[] = $safe; }
    }
    if (isset($_FILES['image_files']) && is_array($_FILES['image_files']['name'] ?? null)) {
        $count = count($_FILES['image_files']['name']);
        for ($i = 0; $i < $count; $i++) {
            if ((int)($_FILES['image_files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { continue; }
            if (count($kept) >= LandingRepository::MAX_IMAGES) { break; }
            try {
                $kept[] = UploadService::store([
                    'name' => $_FILES['image_files']['name'][$i],
                    'type' => $_FILES['image_files']['type'][$i],
                    'tmp_name' => $_FILES['image_files']['tmp_name'][$i],
                    'error' => $_FILES['image_files']['error'][$i],
                    'size' => $_FILES['image_files']['size'][$i],
                ]);
            } catch (\Throwable $e) {
                Session::flash('error', 'One image failed to upload: ' . $e->getMessage());
            }
        }
    }
    $in['gallery'] = array_slice($kept, 0, LandingRepository::MAX_IMAGES);
    if (trim((string)$in['slug']) === '' && trim((string)$in['title']) !== '') {
        $in['slug'] = Helpers::slugify((string)$in['title']);
    }

    try {
        if ((int)$in['price_cents'] <= 0) { throw new AppException('Enter the selling price.', 422, ['price' => 'Required']); }
        if ($in['gallery'] === []) { throw new AppException('Add at least one image — nobody orders without a photo.', 422, ['images' => 'Required']); }
        $saved = LandingRepository::save($in, (string)($existing['id'] ?? ''));
        Session::flash('success', 'Saved. The share link is ready.');
        Response::redirect('/admin/landing-pages/' . $saved['id']);
    } catch (AppException $e) {
        $errors = $e->errors() ?: ['form' => $e->getMessage()];
        if ($errors === []) { $errors['form'] = $e->getMessage(); }
        $page = LandingRepository::normalise(array_merge($page, $in, [
            'id' => $existing['id'] ?? '',
            'gallery' => $in['gallery'],
            'features' => array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)$in['features']) ?: []))),
            'options' => LandingRepository::cleanOptions((string)$in['options']),
        ]));
    }
}

$products = Database::all("SELECT id, name FROM products WHERE deleted_at IS NULL ORDER BY name LIMIT 300");
$publicUrl = $existing !== null ? LandingRepository::shareUrl($page) : '';
$isNew = $existing === null;
$durationOptions = [1 => '1 day', 3 => '3 days', 5 => '5 days', 7 => '7 days', 10 => '10 days', 15 => '15 days', 30 => '30 days'];
$faqLines = array_map(static fn (array $f): string => $f['q'] . ' | ' . $f['a'], $page['faq']);
$optionLines = array_map(static fn (array $o): string => $o['label'] . ((int)$o['delta_cents'] !== 0 ? '|' . ((int)$o['delta_cents'] > 0 ? '+' : '') . rtrim(rtrim(number_format($o['delta_cents'] / 100, 2, '.', ''), '0'), '.') : ''), $page['options']);

admin_header([
    'title' => $isNew ? 'New landing page' : 'Edit: ' . $page['title'],
    'subtitle' => 'Offer, price, sizes, payment and schedule in one place',
    'active' => 'landing-pages',
]);

echo '<form method="post" enctype="multipart/form-data" class="lp-form-admin">' . Session::csrfField();
if (!empty($errors['form'])) { echo '<div class="alert alert-error" style="margin-bottom:14px">' . icon('alert', 16) . '<span>' . Helpers::e((string)$errors['form']) . '</span></div>'; }
echo '<div class="admin-grid-2">';

/* ---------------------------------------------------------------- left column */
echo '<div>';

// 1. basics
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">1 · Product</h3>';
echo '<div class="field"><label for="f-title">Product name <span class="req">*</span></label>';
echo '<input class="input" id="f-title" name="title" value="' . Helpers::e($page['title']) . '" required maxlength="160" placeholder="e.g. Premium cotton panjabi">';
if (!empty($errors['title'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['title']) . '</p>'; }
echo '</div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-headline">Headline (large text)</label><input class="input" id="f-headline" name="headline" value="' . Helpers::e($page['headline']) . '" maxlength="160" placeholder="e.g. Comfortable panjabi for Eid"></div>';
echo '<div class="field"><label for="f-sub">Sub-headline</label><input class="input" id="f-sub" name="subheadline" value="' . Helpers::e($page['subheadline']) . '" maxlength="260" placeholder="Main benefit in one line"></div>';
echo '</div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-slug">Link name (slug)</label><input class="input" id="f-slug" name="slug" value="' . Helpers::e($page['slug']) . '" maxlength="80" placeholder="panjabi-offer"><p class="field-hint">Left blank, it is built from the product name</p>';
if (!empty($errors['slug'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['slug']) . '</p>'; }
echo '</div>';
echo '<div class="field"><label for="f-badge">Badge</label><input class="input" id="f-badge" name="badge" value="' . Helpers::e($page['badge']) . '" maxlength="40" placeholder="Limited stock / New"></div>';
echo '</div>';
echo '<div class="field"><label for="f-desc">Description</label><textarea class="input" id="f-desc" name="description" rows="7" maxlength="5000" placeholder="Features, size, fabric, how to use…">' . Helpers::e($page['description']) . '</textarea><p class="field-hint">Leave a blank line before each new paragraph</p></div>';
echo '</div>';

// 2. price
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">2 · Price & offer</h3>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-price">Selling price (৳) <span class="req">*</span></label>';
echo '<input class="input" id="f-price" name="price" type="number" step="0.01" min="0" value="' . Helpers::e($page['price_cents'] > 0 ? number_format($page['price_cents'] / 100, 2, '.', '') : '') . '" required>';
if (!empty($errors['price'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['price']) . '</p>'; }
echo '</div>';
echo '<div class="field"><label for="f-compare">Compare price (old price)</label>';
echo '<input class="input" id="f-compare" name="compare" type="number" step="0.01" min="0" value="' . Helpers::e($page['compare_cents'] > 0 ? number_format($page['compare_cents'] / 100, 2, '.', '') : '') . '">';
echo '<p class="field-hint">A discount shows when this is above the selling price</p></div></div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-cta">Button label</label><input class="input" id="f-cta" name="cta_label" value="' . Helpers::e($page['cta_label']) . '" maxlength="40" placeholder="Order now"></div>';
echo '<div class="field"><label for="f-product">Linked stock product</label><select class="select" id="f-product" name="product_id"><option value="">— Not linked —</option>';
foreach ($products as $p) {
    echo '<option value="' . Helpers::e((string)$p['id']) . '"' . ((string)$page['product_id'] === (string)$p['id'] ? ' selected' : '') . '>' . Helpers::e((string)$p['name']) . '</option>';
}
echo '</select><p class="field-hint">When linked, orders reduce stock and ordering stops at zero stock</p></div></div>';
echo '</div>';

// 3. options
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">3 · Size / options</h3>';
echo '<div class="field"><label for="f-options">Options</label>';
echo '<textarea class="input" id="f-options" name="options" rows="4" placeholder="M&#10;L&#10;XL|+50">' . Helpers::e(implode("\n", $optionLines)) . '</textarea>';
echo '<p class="field-hint">One per line or comma separated: <code>M, L, XL</code>. For a pricier size write <code>XL|+50</code> (৳50 more); cheaper: <code>M|-20</code>.</p></div>';
echo '<div class="field"><label for="f-options-label">Label</label><input class="input" id="f-options-label" name="options_label" value="' . Helpers::e($page['options_label']) . '" maxlength="60" placeholder="Select size"></div>';
if ($page['options'] !== []) {
    echo '<div class="lp-admin-chips">';
    foreach ($page['options'] as $o) {
        echo '<span>' . Helpers::e($o['label']) . ((int)$o['delta_cents'] !== 0 ? ' · ' . Helpers::e(Helpers::money((int)$o['delta_cents'])) : '') . '</span>';
    }
    echo '</div>';
}
echo '</div>';

// 4. payments & delivery
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">4 · Payment & delivery</h3>';
echo '<div class="field"><span class="lp-label-strong">Payment options</span>';
echo '<label class="checkbox"><input type="checkbox" name="cod_enabled" value="1"' . ((int)$page['cod_enabled'] === 1 ? ' checked' : '') . '><span>Cash on delivery</span></label>';
echo '<label class="checkbox"><input type="checkbox" name="cod_advance_enabled" value="1"' . ((int)$page['cod_advance_enabled'] === 1 ? ' checked' : '') . '><span>Delivery charge only in advance (Nagad) — the rest on delivery</span></label>';
echo '<label class="checkbox"><input type="checkbox" name="nagad_enabled" value="1"' . ((int)$page['nagad_enabled'] === 1 ? ' checked' : '') . '><span>Nagad full payment (uses the main site Nagad number)</span></label>';
echo '<label class="checkbox"><input type="checkbox" name="bkash_enabled" value="1"' . ((int)$page['bkash_enabled'] === 1 ? ' checked' : '') . '><span>bKash full payment — hidden while bKash is off in site settings</span></label>';
if (!empty($errors['payments'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['payments']) . '</p>'; }
echo '</div>';
echo '<div class="field" style="margin-top:6px"><label class="checkbox"><input type="checkbox" name="free_delivery" value="1"' . ((int)$page['free_delivery'] === 1 ? ' checked' : '') . '><span>Free delivery (৳0 charge)</span></label></div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-inside">Inside Dhaka charge (৳)</label><input class="input" id="f-inside" name="delivery_inside" type="number" step="1" min="0" value="' . Helpers::e(number_format($page['delivery_inside_cents'] / 100, 0, '.', '')) . '"></div>';
echo '<div class="field"><label for="f-outside">Outside Dhaka charge (৳)</label><input class="input" id="f-outside" name="delivery_outside" type="number" step="1" min="0" value="' . Helpers::e(number_format($page['delivery_outside_cents'] / 100, 0, '.', '')) . '"></div>';
echo '</div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<p class="text-subtle" style="font-size:12px;margin:-2px 0 10px">Customers pick division → district → thana/upazila. Dhaka division gets the inside charge, every other division the outside charge.</p>';
echo '<div class="field"><label for="f-delivery">Delivery note</label><input class="input" id="f-delivery" name="delivery_note" value="' . Helpers::e($page['delivery_note']) . '" maxlength="120" placeholder="1–2 days in Dhaka, 2–4 days outside"></div>';
echo '<div class="field"><label for="f-phone">Phone</label><input class="input" id="f-phone" name="phone" value="' . Helpers::e($page['phone']) . '" maxlength="24" placeholder="01XXXXXXXXX"></div>';
echo '</div>';
echo '<div class="field"><label for="f-wa">WhatsApp number</label><input class="input" id="f-wa" name="whatsapp" value="' . Helpers::e($page['whatsapp']) . '" maxlength="20" placeholder="8801XXXXXXXXX"></div>';
echo '</div>';

// 5. images
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">5 · Images <span class="req">*</span></h3>';
if (!empty($errors['images'])) { echo '<p class="field-error" style="margin-bottom:8px">' . Helpers::e((string)$errors['images']) . '</p>'; }
if ($page['gallery'] !== []) {
    echo '<div class="lp-admin-imgs">';
    foreach ($page['gallery'] as $url) {
        echo '<label class="lp-admin-img"><img src="' . Helpers::e(Helpers::imageUrl($url)) . '" alt="">';
        echo '<span class="lp-admin-img-x"><input type="checkbox" name="keep_image[]" value="' . Helpers::e($url) . '" checked> Keep</span></label>';
    }
    echo '</div><p class="field-hint" style="margin:6px 0 12px">Untick to drop an image. The first image is the cover.</p>';
}
echo '<div class="field"><label for="f-files">Upload images (several at once)</label>';
echo '<input class="input" type="file" id="f-files" name="image_files[]" accept="image/jpeg,image/png,image/webp" multiple></div>';
echo '<div class="field"><label for="f-urls">…or image links (one per line)</label><textarea class="input" id="f-urls" name="image_urls" rows="2" placeholder="https://res.cloudinary.com/..."></textarea></div>';
echo '</div>';

// 6. content
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">6 · Content</h3>';
echo '<div class="field"><label for="f-features">Key benefits (one per line)</label>';
echo '<textarea class="input" id="f-features" name="features" rows="5" maxlength="1400" placeholder="100% original cotton&#10;Sizes: M, L, XL&#10;Delivery nationwide">' . Helpers::e(implode("\n", $page['features'])) . '</textarea></div>';
echo '<div class="field"><label for="f-faq">FAQ (one per line: question | answer)</label>';
echo '<textarea class="input" id="f-faq" name="faq" rows="4" placeholder="What is the delivery charge? | ৳60 in Dhaka, ৳120 outside&#10;How long does delivery take? | 2–4 days">' . Helpers::e(implode("\n", $faqLines)) . '</textarea></div>';
echo '</div>';

// 7. expiry + publish
echo '<div class="card card-pad"><h3 class="lp-admin-h">7 · Schedule</h3>';
echo '<div class="lp-admin-chips" style="margin-bottom:10px">';
foreach ($durationOptions as $days => $label) {
    $active = (int)$page['duration_days'] === $days && (string)$page['expires_at'] === '';
    echo '<label class="lp-admin-chip"><input type="radio" name="duration_days" value="' . $days . '"' . ($active ? ' checked' : '') . '><span>' . Helpers::e($label) . '</span></label>';
}
echo '<label class="lp-admin-chip"><input type="radio" name="duration_days" value="0"' . ((int)$page['duration_days'] === 0 && (string)$page['expires_at'] === '' ? ' checked' : '') . '><span>No expiry</span></label>';
echo '</div>';
$expiresLocal = '';
if ((string)$page['expires_at'] !== '') {
    try {
        $expiresLocal = (new \DateTimeImmutable((string)$page['expires_at'], new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Asia/Dhaka'))->format('Y-m-d\TH:i');
    } catch (\Throwable $e) { $expiresLocal = ''; }
}
echo '<div class="field"><label for="f-expires">Or an exact end time (Bangladesh time)</label>';
echo '<input class="input" id="f-expires" name="expires_at" type="datetime-local" value="' . Helpers::e($expiresLocal) . '">';
echo '<p class="field-hint">After expiry the link shows an “offer ended” notice and sends visitors to the main site. The day count starts now.</p></div>';
echo '<div class="field"><label class="checkbox"><input type="checkbox" name="is_active" value="1"' . ((int)$page['is_active'] === 1 ? ' checked' : '') . '><span>Live (anyone with the link can order)</span></label></div>';
echo '</div>';

echo '<div class="lp-admin-submit"><button class="btn btn-primary" type="submit">' . icon('check', 16) . ($isNew ? 'Create' : 'Save') . '</button>';
echo '<a class="btn btn-outline" href="' . Helpers::url('/admin/landing-pages') . '">Go back</a></div>';
echo '</div>';

/* --------------------------------------------------------------- right column */
echo '<div>';
echo '<div class="card card-pad" style="position:sticky;top:14px">';
echo '<h3 class="lp-admin-h">Share link</h3>';
if ($isNew) {
    echo '<p class="text-muted" style="font-size:13px;line-height:1.7;margin:0">Saving creates the customer link — copy it and send it on WhatsApp.</p>';
} else {
    echo '<div class="lp-admin-share"><code>' . Helpers::e($publicUrl) . '</code>';
    echo '<button type="button" class="btn btn-primary btn-sm" data-copy="' . Helpers::e($publicUrl) . '">' . icon('copy', 14) . '<span>Copy</span></button></div>';
    $shareText = rawurlencode($page['title'] . ' — ' . Helpers::money((int)$page['price_min_cents']) . "\n" . $publicUrl);
    echo '<div class="lp-admin-share-actions">';
    echo '<a class="btn btn-outline btn-sm" href="https://wa.me/?text=' . $shareText . '" target="_blank" rel="noopener">' . icon('message', 14) . 'WhatsApp</a>';
    echo '<a class="btn btn-outline btn-sm" href="https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($publicUrl) . '" target="_blank" rel="noopener">Facebook</a>';
    echo '<a class="btn btn-outline btn-sm" href="' . Helpers::e($page['public_url']) . '" target="_blank" rel="noopener">' . icon('external', 14) . 'Preview</a>';
    echo '</div>';
    echo '<div class="lp-admin-stats">';
    echo '<div><span>Orders</span><strong>' . (int)$page['orders'] . '</strong></div>';
    echo '<div><span>Status</span><strong>' . ((int)$page['is_active'] === 1 ? ($page['expired'] ? 'Expired' : 'Live') : 'Paused') . '</strong></div>';
    if ((string)$page['expires_at'] !== '' && !$page['expired']) {
        $leftHours = (int)ceil(((int)$page['expires_ts'] - time()) / 3600);
        echo '<div style="grid-column:1/-1"><span>Time left</span><strong>' . ($leftHours >= 24 ? floor($leftHours / 24) . ' d ' . ($leftHours % 24) . ' h' : $leftHours . ' h') . '</strong></div>';
    }
    echo '</div>';
}
echo '<hr style="border:0;border-top:1px dashed var(--c-border);margin:16px 0">';
echo '<h4 style="font-size:12.5px;margin:0 0 6px;color:var(--c-muted)">Where do orders land?</h4>';
echo '<p class="text-muted" style="font-size:12.5px;line-height:1.65;margin:0">Every order arrives as pending in <a href="' . Helpers::url('/admin/orders') . '" >Orders</a>. Customers order without logging in. To stop repeat orders from the same number see <a href="' . Helpers::url('/admin/order-limits') . '" >order limits</a>.</p>';
echo '</div>';
echo '</div>';

echo '</form>';
admin_footer();
