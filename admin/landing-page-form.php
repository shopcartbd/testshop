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
    Session::flash('error', 'That landing page no longer exists.');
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
        'delivery_note' => (string)Request::input('delivery_note', ''),
        'cta_label' => (string)Request::input('cta_label', ''),
        'phone' => (string)Request::input('phone', ''),
        'whatsapp' => (string)Request::input('whatsapp', ''),
        'is_active' => !empty(Request::input('is_active')),
    ];

    // Gallery: keep the URLs already stored (minus anything the admin removed),
    // then append pasted URLs and fresh uploads. Order is what shoppers see.
    $kept = [];
    foreach ((array)Request::input('keep_image', []) as $url) {
        $url = trim((string)$url);
        if ($url !== '' && in_array($url, $page['gallery'], true)) { $kept[] = $url; }
    }
    foreach (preg_split('/\r\n|\r|\n/', (string)Request::input('image_urls', '')) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') { continue; }
        $safe = Helpers::safeMediaUrl($line);
        if ($safe === '') { continue; }
        if (!in_array($safe, $kept, true)) { $kept[] = $safe; }
    }
    if (isset($_FILES['image_files']) && is_array($_FILES['image_files']['name'] ?? null)) {
        $count = count($_FILES['image_files']['name']);
        for ($i = 0; $i < $count; $i++) {
            if ((int)($_FILES['image_files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { continue; }
            if (count($kept) >= 6) { break; }
            try {
                $stored = UploadService::store([
                    'name' => $_FILES['image_files']['name'][$i],
                    'type' => $_FILES['image_files']['type'][$i],
                    'tmp_name' => $_FILES['image_files']['tmp_name'][$i],
                    'error' => $_FILES['image_files']['error'][$i],
                    'size' => $_FILES['image_files']['size'][$i],
                ]);
                $kept[] = $stored;
            } catch (\Throwable $e) {
                Session::flash('error', 'একটা ছবি আপলোড হয়নি: ' . $e->getMessage());
            }
        }
    }
    $in['gallery'] = array_slice($kept, 0, 6);

    // Slug is optional: derived from the title when left blank.
    if (trim((string)$in['slug']) === '' && trim((string)$in['title']) !== '') {
        $in['slug'] = Helpers::slugify((string)$in['title']);
    }

    try {
        if ((int)$in['price_cents'] <= 0) { throw new AppException('অর্ডারের জন্য একটা দাম দিন।', 422, ['price' => 'Required']); }
        if ($in['gallery'] === []) { throw new AppException('অন্তত একটা ছবি দিন — ল্যান্ডিং পেজে ছবি ছাড়া অর্ডার আসে না।', 422, ['images' => 'Required']); }
        $saved = LandingRepository::save($in, (string)($existing['id'] ?? ''));
        Session::flash('success', 'সেভ হয়েছে। শেয়ার লিংক প্রস্তুত।');
        Response::redirect('/admin/landing-pages/' . $saved['id']);
    } catch (AppException $e) {
        $errors = $e->errors() ?: ['form' => $e->getMessage()];
        if ($errors === []) { $errors['form'] = $e->getMessage(); }
        $page = LandingRepository::normalise(array_merge($page, $in, ['id' => $existing['id'] ?? '', 'gallery' => $in['gallery']]));
        $page['features'] = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)$in['features']) ?: [])));
        $page['options'] = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)$in['options']) ?: [])));
    }
}

$products = Database::all("SELECT id, name FROM products WHERE deleted_at IS NULL ORDER BY name LIMIT 300");
$publicUrl = LandingRepository::shareUrl($page);
$isNew = $existing === null;

admin_header([
    'title' => $isNew ? 'নতুন ল্যান্ডিং পেজ' : 'এডিট: ' . $page['title'],
    'subtitle' => 'ছবি, দাম, ডিটেলস — সব এক জায়গায়',
    'active' => 'landing-pages',
]);

echo '<form method="post" enctype="multipart/form-data" class="lp-form-admin">' . Session::csrfField();
if (!empty($errors['form'])) { echo '<div class="alert alert-error" style="margin-bottom:14px">' . icon('alert', 16) . '<span>' . Helpers::e((string)$errors['form']) . '</span></div>'; }
echo '<div class="admin-grid-2">';

/* ---------- left column ---------- */
echo '<div>';
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">মূল তথ্য</h3>';
echo '<div class="field"><label for="f-title">প্রোডাক্টের নাম <span class="req">*</span></label>';
echo '<input class="input" id="f-title" name="title" value="' . Helpers::e($page['title']) . '" required maxlength="160" placeholder="যেমন: প্রিমিয়াম কটন পাঞ্জাবি">';
if (!empty($errors['title'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['title']) . '</p>'; }
echo '</div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-slug">লিংকের নাম (slug)</label><input class="input" id="f-slug" name="slug" value="' . Helpers::e($page['slug']) . '" maxlength="80" placeholder="panjabi-offer"><p class="field-hint">খালি রাখলে নাম থেকেই তৈরি হবে</p>';
if (!empty($errors['slug'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['slug']) . '</p>'; }
echo '</div>';
echo '<div class="field"><label for="f-badge">ব্যাজ (ঐচ্ছিক)</label><input class="input" id="f-badge" name="badge" value="' . Helpers::e($page['badge']) . '" maxlength="60" placeholder="সীমিত স্টক"></div>';
echo '</div>';
echo '<div class="field"><label for="f-headline">হেডলাইন</label><input class="input" id="f-headline" name="headline" value="' . Helpers::e($page['headline']) . '" maxlength="200" placeholder="যা বড় করে দেখাবে"></div>';
echo '<div class="field"><label for="f-sub">সাব-হেডলাইন</label><input class="input" id="f-sub" name="subheadline" value="' . Helpers::e($page['subheadline']) . '" maxlength="300" placeholder="এক লাইনে সুবিধা"></div>';
echo '<div class="field"><label for="f-desc">বিস্তারিত বর্ণনা</label><textarea class="input" id="f-desc" name="description" rows="6" maxlength="4000" placeholder="পণ্যের ফিচার, মাপ, ম্যাটেরিয়াল...">' . Helpers::e($page['description']) . '</textarea><p class="field-hint">প্যারাগ্রাফ আলাদা করতে ফাঁকা লাইন দিন</p></div>';
echo '</div></div>';

/* ---------- pricing ---------- */
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">দাম ও অফার</h3>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-price">বিক্রয় মূল্য (৳) <span class="req">*</span></label>';
echo '<input class="input" id="f-price" name="price" type="number" step="0.01" min="0" value="' . Helpers::e($page['price_cents'] > 0 ? number_format($page['price_cents'] / 100, 2, '.', '') : '') . '" required>';
if (!empty($errors['price'])) { echo '<p class="field-error">' . Helpers::e((string)$errors['price']) . '</p>'; }
echo '</div>';
echo '<div class="field"><label for="f-compare">আগের দাম (কাটা দাম)</label>';
echo '<input class="input" id="f-compare" name="compare" type="number" step="0.01" min="0" value="' . Helpers::e($page['compare_cents'] > 0 ? number_format($page['compare_cents'] / 100, 2, '.', '') : '') . '">';
echo '<p class="field-hint">খালি রাখলে কাটা দাম দেখাবে না</p></div></div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-cta">বাটনের লেখা</label><input class="input" id="f-cta" name="cta_label" value="' . Helpers::e($page['cta_label']) . '" maxlength="40" placeholder="অর্ডার করুন"></div>';
echo '<div class="field"><label for="f-product">স্টকের সাথে যুক্ত প্রোডাক্ট (ঐচ্ছিক)</label><select class="select" id="f-product" name="product_id"><option value="">— যুক্ত নয় —</option>';
foreach ($products as $p) {
    echo '<option value="' . Helpers::e((string)$p['id']) . '"' . ((string)$page['product_id'] === (string)$p['id'] ? ' selected' : '') . '>' . Helpers::e((string)$p['name']) . '</option>';
}
echo '</select><p class="field-hint">যুক্ত করলে অর্ডারে স্টক কমবে</p></div></div>';
echo '<div class="field"><label for="f-options">সাইজ/অপশন (প্রতি লাইনে একটা)</label>';
echo '<textarea class="input" id="f-options" name="options" rows="2" placeholder="M&#10;L&#10;XL">' . Helpers::e(implode("\n", $page['options'])) . '</textarea></div>';
echo '<div class="field"><label for="f-options-label">অপশনের লেবেল</label><input class="input" id="f-options-label" name="options_label" value="' . Helpers::e($page['options_label']) . '" maxlength="60" placeholder="সাইজ বেছে নিন"></div>';
echo '</div>';

/* ---------- images ---------- */
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">ছবি <span class="req">*</span></h3>';
if (!empty($errors['images'])) { echo '<p class="field-error" style="margin-bottom:8px">' . Helpers::e((string)$errors['images']) . '</p>'; }
if ($page['gallery'] !== []) {
    echo '<div class="lp-admin-imgs">';
    foreach ($page['gallery'] as $url) {
        echo '<label class="lp-admin-img"><img src="' . Helpers::e(Helpers::imageUrl($url)) . '" alt="">';
        echo '<span class="lp-admin-img-x"><input type="checkbox" name="keep_image[]" value="' . Helpers::e($url) . '" checked> রাখুন</span></label>';
    }
    echo '</div><p class="field-hint" style="margin:6px 0 12px">টিক তুলে দিলে ছবিটা বাদ যাবে। প্রথম ছবিটাই কভার।</p>';
}
echo '<div class="field"><label for="f-files">ছবি আপলোড (একসাথে কয়েকটা)</label>';
echo '<input class="input" type="file" id="f-files" name="image_files[]" accept="image/jpeg,image/png,image/webp,image/heic" multiple></div>';
echo '<div class="field"><label for="f-urls">…অথবা ছবির লিংক (প্রতি লাইনে একটা)</label><textarea class="input" id="f-urls" name="image_urls" rows="2" placeholder="https://res.cloudinary.com/..."></textarea></div>';
echo '</div>';

/* ---------- content blocks ---------- */
echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">বিশেষ সুবিধা (প্রতি লাইনে একটা)</h3>';
echo '<textarea class="input" name="features" rows="5" maxlength="1200" placeholder="১০০% অরিজিনাল কটন&#10;সাইজ: M, L, XL&#10;সারাদেশে ডেলিভারি">' . Helpers::e(implode("\n", $page['features'])) . '</textarea></div>';

echo '<div class="card card-pad" style="margin-bottom:16px"><h3 class="lp-admin-h">সাধারণ প্রশ্ন (প্রতি লাইনে: প্রশ্ন | উত্তর)</h3>';
$faqLines = array_map(static fn (array $f): string => $f['q'] . ' | ' . $f['a'], $page['faq']);
echo '<textarea class="input" name="faq" rows="4" placeholder="ডেলিভারি চার্জ কত? | ঢাকায় ৬০৳, বাইরে ১২০৳&#10;কতদিনে পাব? | ২–৪ দিন">' . Helpers::e(implode("\n", $faqLines)) . '</textarea></div>';

echo '<div class="card card-pad"><h3 class="lp-admin-h">যোগাযোগ ও বিশ্বাস</h3>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-delivery">ডেলিভারি নোট</label><input class="input" id="f-delivery" name="delivery_note" value="' . Helpers::e($page['delivery_note']) . '" maxlength="200" placeholder="ঢাকায় ১–২ দিন"></div>';
echo '<div class="field"><label for="f-phone">ফোন নম্বর</label><input class="input" id="f-phone" name="phone" value="' . Helpers::e($page['phone']) . '" maxlength="24" placeholder="01XXXXXXXXX"></div>';
echo '</div>';
echo '<div class="admin-grid-2" style="gap:12px">';
echo '<div class="field"><label for="f-wa">WhatsApp নম্বর</label><input class="input" id="f-wa" name="whatsapp" value="' . Helpers::e($page['whatsapp']) . '" maxlength="20" placeholder="8801XXXXXXXXX"></div>';
echo '<div class="field" style="display:flex;align-items:flex-end"><label class="checkbox"><input type="checkbox" name="is_active" value="1"' . ((int)$page['is_active'] === 1 ? ' checked' : '') . '><span>লাইভ (কেউ লিংক খুলতে পারবে)</span></label></div>';
echo '</div></div>';

echo '<div class="lp-admin-submit"><button class="btn btn-primary" type="submit">' . icon('check', 16) . ($isNew ? 'তৈরি করুন' : 'সেভ করুন') . '</button>';
echo '<a class="btn btn-outline" href="' . Helpers::url('/admin/landing-pages') . '">ফিরে যান</a></div>';
echo '</div>';

/* ---------- right column: share panel ---------- */
echo '<div>';
echo '<div class="card card-pad" style="position:sticky;top:14px">';
echo '<h3 class="lp-admin-h">শেয়ার লিংক</h3>';
if ($isNew) {
    echo '<p class="text-muted" style="font-size:13px;line-height:1.7;margin:0">সেভ করলেই এখানে কাস্টমারের জন্য লিংক তৈরি হবে — কপি করে WhatsApp-এ পাঠিয়ে দেবেন।</p>';
} else {
    echo '<p class="text-muted" style="font-size:12.5px;margin:0 0 8px">এই লিংকটা কাস্টমারকে দিলে সে সরাসরি অর্ডার করতে পারবে:</p>';
    echo '<div class="lp-admin-share"><code id="lpShareUrl">' . Helpers::e($publicUrl) . '</code>';
    echo '<button type="button" class="btn btn-primary btn-sm" data-copy="' . Helpers::e($publicUrl) . '">' . icon('copy', 14) . '<span>কপি</span></button></div>';
    $shareText = rawurlencode($page['title'] . ' — ' . Helpers::money((int)$page['price_cents']) . "\n" . $publicUrl);
    echo '<div class="lp-admin-share-actions">';
    echo '<a class="btn btn-outline btn-sm" href="https://wa.me/?text=' . $shareText . '" target="_blank" rel="noopener">' . icon('message', 14) . 'WhatsApp</a>';
    echo '<a class="btn btn-outline btn-sm" href="https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($publicUrl) . '" target="_blank" rel="noopener">Facebook</a>';
    echo '<a class="btn btn-outline btn-sm" href="' . Helpers::e($page['public_url']) . '" target="_blank" rel="noopener">' . icon('external', 14) . 'প্রিভিউ</a>';
    echo '</div>';
    echo '<div class="lp-admin-stats">';
    echo '<div><span>অর্ডার</span><strong>' . (int)$page['orders'] . '</strong></div>';
    echo '<div><span>স্ট্যাটাস</span><strong>' . ((int)$page['is_active'] === 1 ? 'লাইভ' : 'বন্ধ') . '</strong></div>';
    echo '</div>';
}
echo '<hr style="border:0;border-top:1px dashed var(--c-border);margin:16px 0">';
echo '<h4 style="font-size:12.5px;margin:0 0 6px;color:var(--c-muted)">অর্ডার কোথায় আসবে?</h4>';
echo '<p class="text-muted" style="font-size:12.5px;line-height:1.65;margin:0">প্রতিটি অর্ডার <a href="' . Helpers::url('/admin/orders') . '">Orders</a>-এ পেন্ডিং হিসেবে আসবে, পেমেন্ট Nadad/ক্যাশ অন ডেলিভারি। কনফার্ম করার আগে কাস্টমারকে ফোন করে যাচাই করে নিন।</p>';
echo '</div></div>';

echo '</form>';
admin_footer();
