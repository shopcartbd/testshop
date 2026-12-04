<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Session;
use AllStore\Core\Response;
use AllStore\Core\Database;
use AllStore\Core\Logger;
use AllStore\Core\AppException;
use AllStore\Models\CatalogRepository;
use AllStore\Services\UploadService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('promotions.manage');

$dt = static function (string $v): ?string {
    $v = trim($v);
    if ($v === '') { return null; }
    $t = strtotime($v);
    return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : throw new AppException('Enter a valid date.', 422);
};
/** Photos already returned by the AJAX uploader, plus any files posted with the form. */
$collectImages = static function (\Closure $urls): array {
    $images = $urls();
    $files = $_FILES['flash_files'] ?? null;
    if (is_array($files) && isset($files['name']) && is_array($files['name'])) {
        foreach (array_keys($files['name']) as $i) {
            $file = [
                'name'=>(string)($files['name'][$i] ?? ''),
                'type'=>(string)($files['type'][$i] ?? ''),
                'tmp_name'=>(string)($files['tmp_name'][$i] ?? ''),
                'error'=>(int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                'size'=>(int)($files['size'][$i] ?? 0),
            ];
            if ($file['error'] !== UPLOAD_ERR_OK) { continue; }
            try { $images[] = UploadService::store($file); }
            catch (\Throwable $e) { Logger::exception($e); }
        }
    }
    $clean = [];
    foreach ($images as $u) {
        $u = trim((string)$u);
        if ($u !== '' && preg_match('#^(/assets/|/storage/uploads/[A-Za-z0-9/_\.\-]+|https://)#', $u)) { $clean[] = $u; }
    }
    return array_values(array_slice(array_unique($clean), 0, 12));
};

if (Request::isPost()) {
    Session::requireCsrf();
    try {
        $action = Request::str('action', '', 30);
        $back = Request::id('back');

        if ($action === 'save_sale') {
            $id = Request::id('sale_id');
            $name = trim(Request::str('name', '', 120));
            if ($name === '') { throw new AppException('Campaign name is required.', 422); }
            $data = ['name'=>$name, 'starts_at'=>$dt(Request::str('starts_at','',30)), 'ends_at'=>$dt(Request::str('ends_at','',30)), 'is_active'=>Request::bool('is_active') ? 1 : 0];
            if ($id !== '') { Database::update('flash_sales', $data, 'id=:i', ['i'=>$id]); $saved = $id; }
            else { $saved = Helpers::uuid(); $data['id'] = $saved; $data['created_at'] = Helpers::now(); Database::insert('flash_sales', $data); }
            Logger::audit('admin.flash_sale.saved', 'flash_sales', $saved);
            Session::flash('success', 'Flash sale saved.');
            Response::redirect('/admin/flash-sales?pick=' . $saved);
        }

        if ($action === 'create_product') {
            $sale = Request::id('sale_id');
            if ($sale === '' || !Database::first('SELECT id FROM flash_sales WHERE id=:i', ['i'=>$sale])) { throw new AppException('Create the campaign first.', 422); }
            $name = trim(Request::str('name', '', 180));
            if (mb_strlen($name) < 2) { throw new AppException('Product name is required.', 422); }
            $regular = round(Request::float('price', 0), 2);
            $flash = round(Request::float('sale_price', 0), 2);
            if ($regular <= 0) { throw new AppException('Enter the regular price.', 422); }
            if ($flash <= 0) { throw new AppException('Enter the flash-sale price.', 422); }
            if ($flash > $regular) { throw new AppException('The flash price must be lower than the regular price.', 422); }
            $images = $collectImages(static fn(): array => preg_split('/\r\n|\r|\n/', Request::str('flash_images','',20000)) ?: []);
            $pid = CatalogRepository::saveProduct([
                'name'=>$name,
                'slug'=>Helpers::slugify($name),
                'category_id'=>Request::id('category_id'),
                'short_description'=>mb_substr(trim(Request::str('short_description','',300)), 0, 300),
                'price'=>$regular,
                'stock'=>Request::int('stock', 10, 0, 1000000),
                // Optional "S, M, L" / "40, 41, 42" list. Sizes become real
                // variants, so the product page shows a size chooser and the
                // order keeps the size the shopper picked.
                'sizes'=>Request::str('sizes', '', 400),
                'status'=>'active',
                'is_new_arrival'=>1,
                'is_verified'=>Request::bool('verified') ? '1' : '0',
                'rating_avg'=>Request::float('rating_avg', 0),
                'rating_count'=>Request::int('rating_count', 0, 0, 1000000),
                'images'=>$images,
            ], null);
            // Flash-only: this product lives inside the sale and nowhere else.
            CatalogRepository::saveSystemMeta($pid, 'system-flash-only', '1');
            $offPct = (float)round((($regular - $flash) / $regular) * 100, 2);
            $order = (int)Database::value('SELECT COALESCE(MAX(sort_order),0) FROM flash_sale_items WHERE flash_sale_id=:s', ['s'=>$sale]) + 1;
            Database::insert('flash_sale_items', ['id'=>Helpers::uuid(), 'flash_sale_id'=>$sale, 'product_id'=>$pid,
                'discount_percent'=>$offPct, 'sale_price_cents'=>(int)round($flash * 100), 'sort_order'=>$order]);
            Logger::audit('admin.flash_sale.product_created', 'products', $pid);
            Session::flash('success', '“' . $name . '” added to the sale.'
                . ($images === [] ? ' No photo yet — the card shows a placeholder until you add one.' : ''));
            Response::redirect('/admin/flash-sales?pick=' . $sale);
        }

        if ($action === 'delete_item') {
            $id = Request::id('item_id');
            if ($id === '') { throw new AppException('Missing item id.', 422); }
            Database::delete('flash_sale_items', 'id=:i', ['i'=>$id]);
            Logger::audit('admin.flash_sale.item_deleted', 'flash_sale_items', $id);
            Session::flash('success', 'Removed from the sale — the product is back in the normal shop.');
            Response::redirect('/admin/flash-sales' . ($back !== '' ? '?pick=' . $back : ''));
        }

        if ($action === 'delete_product') {
            $pid = Request::id('product_id');
            if ($pid === '') { throw new AppException('Missing product id.', 422); }
            $p = Database::first('SELECT id,name FROM products WHERE id=:i', ['i'=>$pid]);
            if (!$p) { throw new AppException('Product not found.', 404); }
            CatalogRepository::deleteProduct($pid);
            Database::delete('flash_sale_items', 'product_id=:p', ['p'=>$pid]);
            Logger::audit('admin.flash_sale.product_deleted', 'products', $pid);
            Session::flash('success', '“' . (string)$p['name'] . '” deleted from the sale and the shop.');
            Response::redirect('/admin/flash-sales' . ($back !== '' ? '?pick=' . $back : ''));
        }

        if ($action === 'clear_items') {
            $sale = Request::id('sale_id');
            if ($sale === '') { throw new AppException('Missing campaign id.', 422); }
            Database::delete('flash_sale_items', 'flash_sale_id=:s', ['s'=>$sale]);
            Logger::audit('admin.flash_sale.items_cleared', 'flash_sales', $sale);
            Session::flash('success', 'The campaign is empty now.');
            Response::redirect('/admin/flash-sales?pick=' . $sale);
        }

        if ($action === 'go_live') {
            $id = Request::id('sale_id');
            $s = Database::first('SELECT * FROM flash_sales WHERE id=:i', ['i'=>$id]);
            if (!$s) { throw new AppException('Flash sale not found.', 404); }
            $ends = !empty($s['ends_at']) ? strtotime((string)$s['ends_at']) : null;
            $data = ['is_active'=>1, 'starts_at'=>Helpers::now()];
            if (!$ends || $ends <= time()) { $data['ends_at'] = gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400); }
            Database::update('flash_sales', $data, 'id=:i', ['i'=>$id]);
            Session::flash('success', 'The sale is live now' . (empty($s['ends_at']) || ($ends && $ends <= time()) ? ' — it ends in 7 days (change it in Edit).' : '.'));
            Response::redirect('/admin/flash-sales?pick=' . $id);
        }

        if ($action === 'delete_sale') {
            $id = Request::id('sale_id');
            $s = Database::first('SELECT id,name FROM flash_sales WHERE id=:i', ['i'=>$id]);
            if (!$s) { throw new AppException('Flash sale not found.', 404); }
            $products = Database::all("SELECT DISTINCT p.id FROM flash_sale_items fsi JOIN products p ON p.id=fsi.product_id
                WHERE fsi.flash_sale_id=:s
                  AND EXISTS (SELECT 1 FROM product_attribute_values fv JOIN attributes fa ON fa.id=fv.attribute_id
                    WHERE fv.product_id=p.id AND fa.slug='system-flash-only' AND fv.value_text='1')", ['s'=>$id]);
            foreach ($products as $row) { CatalogRepository::deleteProduct((string)$row['id']); }
            Database::delete('flash_sale_items', 'flash_sale_id=:s', ['s'=>$id]);
            Database::delete('flash_sales', 'id=:i', ['i'=>$id]);
            Logger::audit('admin.flash_sale.deleted', 'flash_sales', $id, ['products_removed'=>count($products)]);
            Session::flash('success', 'Campaign and its ' . count($products) . ' flash-only product(s) deleted.');
            Response::redirect('/admin/flash-sales');
        }

        if ($action === 'toggle_sale') {
            $id = Request::id('sale_id');
            $s = Database::first('SELECT is_active FROM flash_sales WHERE id=:i', ['i'=>$id]);
            if (!$s) { throw new AppException('Flash sale not found.', 404); }
            Database::update('flash_sales', ['is_active'=>(int)$s['is_active'] ? 0 : 1], 'id=:i', ['i'=>$id]);
            Session::flash('success', 'Campaign status updated.');
            Response::redirect('/admin/flash-sales');
        }
    } catch (AppException $e) { Session::flash('error', $e->getMessage()); Response::redirect('/admin/flash-sales'); }
      catch (\Throwable $e) { Logger::exception($e); Session::flash('error', 'Could not update the flash sale.'); Response::redirect('/admin/flash-sales'); }
}

$sales = Database::all('SELECT * FROM flash_sales ORDER BY created_at DESC');
$editId = Request::str('edit', '', 80);
$edit = null; foreach ($sales as $s) { if ($s['id'] === $editId) { $edit = $s; } }
$pickId = Request::str('pick', '', 80);
$pick = null; foreach ($sales as $s) { if ($s['id'] === $pickId) { $pick = $s; } }
if ($pick === null && $sales !== []) { $pick = $sales[0]; }
$pickId = (string)($pick['id'] ?? '');
$categories = Database::all('SELECT id,name FROM categories WHERE deleted_at IS NULL ORDER BY name');
$csrf = Session::csrfField();

/* state of a campaign, used in the switcher */
$stateOf = static function (array $s): array {
    $now = time();
    $starts = !empty($s['starts_at']) ? strtotime((string)$s['starts_at']) : null;
    $ends = !empty($s['ends_at']) ? strtotime((string)$s['ends_at']) : null;
    if (!(int)$s['is_active']) { return ['neutral', 'Off']; }
    if ($ends && $ends <= $now) { return ['danger', 'Ended']; }
    if ($starts && $starts > $now) { return ['neutral', 'Scheduled']; }
    return ['brand', 'Live'];
};

admin_header(['title'=>'Flash sales', 'subtitle'=>'Photo + name + price — the product is created and shown only inside this sale', 'active'=>'flash']);
echo '<div class="admin-split"><div>';

if ($pick === null) {
    echo '<div class="card card-pad"><h3>No campaign yet</h3><p class="field-hint">Create one on the right — a name and an end time is all it needs.</p></div>';
} else {
    [$tone, $label] = $stateOf($pick);
    $items = Database::all('SELECT fi.*, p.name, p.price_cents, p.stock, (SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS image_url
        FROM flash_sale_items fi LEFT JOIN products p ON p.id=fi.product_id
        WHERE fi.flash_sale_id=:s ORDER BY fi.sort_order', ['s'=>$pickId]);
    // Sizes live on the product as variants; one lookup per row keeps the list honest.
    $sizesOf = [];
    foreach ($items as $row) {
        $pid = (string)($row['product_id'] ?? '');
        if ($pid !== '' && !array_key_exists($pid, $sizesOf)) { $sizesOf[$pid] = CatalogRepository::sizeFieldValue($pid); }
    }

    $endsTs = !empty($pick['ends_at']) ? strtotime((string)$pick['ends_at']) : null;
    $startsTs = !empty($pick['starts_at']) ? strtotime((string)$pick['starts_at']) : null;
    $liveNow = (int)$pick['is_active'] === 1 && (!$startsTs || $startsTs <= time()) && (!$endsTs || $endsTs > time());
    echo '<div class="card card-pad pick-card"><div class="row-between wrap" style="margin-bottom:12px"><div><h3 style="margin:0">Add product</h3><div class="text-subtle" style="font-size:12px;margin-top:3px">' . Helpers::e((string)$pick['name']) . '</div></div><span class="badge badge-' . $tone . '">' . $label . '</span></div>';
    if ($liveNow) {
        echo '<div class="flash-note is-live">' . icon('check', 14) . '<span>This sale is <strong>live</strong> — everything you add here shows on the site instantly, and only here.</span></div>';
    } else {
        echo '<div class="flash-note is-off">' . icon('clock', 14) . '<span>This sale is <strong>not live</strong>, so nothing shows on the site yet.</span>'
            . '<form method="post" style="display:inline">' . $csrf . '<input type="hidden" name="action" value="go_live"><input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '"><button class="btn btn-primary btn-sm" type="submit">Make it live now</button></form></div>';
    }
    echo '<form method="post" enctype="multipart/form-data" class="flash-own-form">' . $csrf
        . '<input type="hidden" name="action" value="create_product">'
        . '<input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '">';
    echo '<div class="flash-own-media">'
        . '<label class="flash-photo-drop" for="flash_files">' . icon('image', 26)
        . '<strong>Product photo</strong><span>Camera or gallery</span>'
        . '<em>Up to 12 photos · saved to Cloudinary</em></label>'
        . '<input class="input" type="file" id="flash_files" name="flash_files[]" multiple accept="image/*"'
        . ' data-media-upload="1" data-media-endpoint="' . Helpers::e(Helpers::url('/api/admin/media/upload')) . '"'
        . ' data-media-target="#flash_images" data-media-preview="#flashPreview" data-media-csrf="' . Helpers::e(Session::csrfToken()) . '">'
        . '<textarea class="textarea" id="flash_images" name="flash_images" hidden></textarea>'
        . '<div id="flashPreview" class="flash-photo-preview" data-media-preview-box hidden></div></div>';
    echo '<div class="form-grid flash-own-fields">';
    echo '<div class="field span-2"><label for="fp_name">Product name *</label><input class="input" id="fp_name" name="name" required maxlength="180" placeholder="e.g. Cotton Panjabi — Blue"></div>';
    echo '<div class="field"><label for="fp_price">Regular price *</label><input class="input" type="number" step="0.01" min="0" id="fp_price" name="price" required placeholder="900"></div>';
    echo '<div class="field"><label for="fp_sale">Flash price *</label><input class="input" type="number" step="0.01" min="0" id="fp_sale" name="sale_price" required placeholder="650"></div>';
    echo '<div class="field"><label for="fp_stock">Stock</label><input class="input" type="number" step="1" min="0" id="fp_stock" name="stock" value="10">'
        . '<span class="field-hint">Used for every size unless you set one per size.</span></div>';
    echo '<div class="field span-2"><label for="fp_sizes">Sizes (optional)</label>'
        . '<input class="input" id="fp_sizes" name="sizes" maxlength="400" placeholder="S, M, L, XL — or 40, 41, 42">'
        . '<span class="field-hint">Leave empty for one size / no size choice. Need different stock per size? Write it as <strong>40:5, 41:3, 42:2</strong>. The product page then asks the shopper to pick a size before adding to the cart.</span></div>';
    echo '<div class="field"><label for="fp_cat">Category</label><select class="select" id="fp_cat" name="category_id"><option value="">No category</option>';
    foreach ($categories as $c) { echo '<option value="' . Helpers::e((string)$c['id']) . '">' . Helpers::e((string)$c['name']) . '</option>'; }
    echo '</select></div>';
    echo '<div class="field"><label for="fp_rating">Rating (0–5)</label><input class="input" type="number" step="0.1" min="0" max="5" id="fp_rating" name="rating_avg" value="4.8"></div>';
    echo '<div class="field"><label for="fp_rcount">Reviews</label><input class="input" type="number" step="1" min="0" id="fp_rcount" name="rating_count" value="0"></div>';
    echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="verified" value="1" checked><span>' . icon('check', 13) . ' Verified badge</span></label></div>';
    echo '</div>';
    echo '<div class="flash-own-actions"><button class="btn btn-primary" type="submit">' . icon('plus', 15) . 'Add to the sale</button></div>';
    echo '</form></div>';

    echo '<div class="card pick-card" style="margin-top:16px"><div class="card-header"><h3>In this sale (' . count($items) . ')</h3></div>';
    if ($items === []) {
        echo '<div class="pick-empty">' . icon('sparkles', 20) . '<div><strong>Nothing yet.</strong><p>Add your first product above.</p></div></div>';
    } else {
        echo '<div class="flash-item-list">';
        foreach ($items as $it) {
            $img = Helpers::safeMediaUrl((string)($it['image_url'] ?? ''));
            if ($img === '') { $img = '/assets/img/products/headphones.jpg'; }
            echo '<div class="flash-item"><img src="' . Helpers::e($img) . '" alt="">'
                . '<div class="flash-item-text"><strong>' . Helpers::e((string)$it['name']) . '</strong>'
                . '<small><s>' . Helpers::money((int)($it['price_cents'] ?? 0)) . '</s> ' . Helpers::money((int)$it['sale_price_cents']) . ' · ' . (float)$it['discount_percent'] . '% off</small>'
                . (($sizesOf[(string)$it['product_id']] ?? '') !== ''
                    ? '<small class="flash-item-sizes">' . icon('sliders', 11) . 'Sizes: ' . Helpers::e((string)$sizesOf[(string)$it['product_id']]) . '</small>'
                    : '')
                . '</div>'
                . '<div class="flash-item-actions">'
                . '<form method="post">' . $csrf . '<input type="hidden" name="action" value="delete_item"><input type="hidden" name="item_id" value="' . Helpers::e((string)$it['id']) . '"><input type="hidden" name="back" value="' . Helpers::e($pickId) . '"><button class="btn btn-outline btn-sm" type="submit" data-confirm="Remove this product from the sale? It goes back to the normal shop.">Remove</button></form>'
                . '<form method="post">' . $csrf . '<input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="' . Helpers::e((string)$it['product_id']) . '"><input type="hidden" name="back" value="' . Helpers::e($pickId) . '"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete this product completely? It disappears from the sale and the shop. This cannot be undone.">' . icon('trash', 13) . '</button></form>'
                . '</div></div>';
        }
        echo '</div>';
        echo '<div class="card-foot hint-row"><span class="field-hint">Remove = back to the shop · Delete = gone for good.</span><form method="post" data-confirm-empty>' . $csrf . '<input type="hidden" name="action" value="clear_items"><input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '"><button class="btn btn-outline btn-sm" type="submit">Empty</button></form></div>';
    }
    echo '</div>';
}
echo '</div><div>';

echo '<div class="card card-pad" id="campaign-form"><h3 style="margin-bottom:14px">' . ($edit ? 'Edit' : 'New') . ' flash sale</h3><form method="post">' . $csrf . '<input type="hidden" name="action" value="save_sale"><input type="hidden" name="sale_id" value="' . Helpers::e((string)($edit['id'] ?? '')) . '"><div class="form-grid">';
echo '<div class="field span-2"><label for="name">Name *</label><input class="input" id="name" name="name" required value="' . Helpers::e($edit['name'] ?? '') . '" maxlength="120"></div>';
echo '<div class="field"><label for="starts_at">Starts</label><input class="input" type="datetime-local" id="starts_at" name="starts_at" value="' . Helpers::e(substr((string)($edit['starts_at'] ?? ''), 0, 16)) . '"></div>';
echo '<div class="field"><label for="ends_at">Ends</label><input class="input" type="datetime-local" id="ends_at" name="ends_at" value="' . Helpers::e(substr((string)($edit['ends_at'] ?? ''), 0, 16)) . '"></div>';
echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="is_active" value="1" ' . ((int)($edit['is_active'] ?? 1) ? 'checked' : '') . '><span>Active</span></label></div></div>';
echo '<button class="btn btn-primary" type="submit" style="margin-top:14px">Save</button></form></div>';

echo '<div class="card" style="margin-top:16px"><div class="card-header"><h3>Campaigns</h3></div>';
foreach ($sales as $s) {
    [$tone, $label] = $stateOf($s);
    $count = (int)Database::value('SELECT COUNT(*) FROM flash_sale_items WHERE flash_sale_id=:s', ['s'=>$s['id']]);
    $open = $s['id'] === $pickId;
    echo '<div class="flash-campaign' . ($open ? ' is-open' : '') . '"><div class="flash-campaign-text"><strong>' . Helpers::e((string)$s['name']) . '</strong>'
        . '<small>' . $count . ' products · ' . admin_date($s, 'starts_at') . ' → ' . admin_date($s, 'ends_at') . '</small></div>'
        . '<span class="badge badge-' . $tone . '">' . $label . '</span>'
        . '<div class="flash-item-actions">'
        . '<a class="btn btn-outline btn-sm" href="?pick=' . Helpers::e((string)$s['id']) . '">' . ($open ? 'Opened' : 'Open') . '</a>'
        . '<a class="btn btn-outline btn-sm" href="?edit=' . Helpers::e((string)$s['id']) . '">Edit</a>'
        . '<form method="post" style="display:inline">' . $csrf . '<input type="hidden" name="action" value="toggle_sale"><input type="hidden" name="sale_id" value="' . Helpers::e((string)$s['id']) . '"><button class="btn btn-outline btn-sm" type="submit">' . ((int)$s['is_active'] ? 'Switch off' : 'Switch on') . '</button></form>'
        . '<form method="post" style="display:inline">' . $csrf . '<input type="hidden" name="action" value="delete_sale"><input type="hidden" name="sale_id" value="' . Helpers::e((string)$s['id']) . '"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete this campaign with all of its products? Flash-only products created here are deleted too. This cannot be undone.">' . icon('trash', 13) . '</button></form>'
        . '</div></div>';
}
echo '</div></div></div>';
echo '<script src="/assets/js/admin-flash.js?v=20261125c" defer></script>';
admin_footer();
