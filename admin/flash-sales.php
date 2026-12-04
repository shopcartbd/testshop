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
$dt = static function (string $v): ?string { $v=trim($v); if($v==='') return null; $t=strtotime($v); return $t ? gmdate('Y-m-d\TH:i:s\Z',$t) : throw new AppException('Enter a valid date.',422); };
/** product ids posted by the gallery picker: unique, well-formed only */
$pickedIds = static function (): array {
    $raw = $_POST['product_ids'] ?? [];
    if (!is_array($raw)) { return []; }
    $out = [];
    foreach ($raw as $id) {
        if (is_string($id) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $id) && !in_array($id, $out, true)) { $out[] = $id; }
    }
    return array_slice($out, 0, 300);
};
/** Uploaded phone photos: URLs already returned by the AJAX uploader first,
 *  then any files the browser posted with the form itself. */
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
        $action = Request::str('action','',30);
        if ($action==='save_sale') {
            $id=Request::id('sale_id'); $name=trim(Request::str('name','',120));
            if ($name==='') throw new AppException('Campaign name is required.',422);
            $data=['name'=>$name,'starts_at'=>$dt(Request::str('starts_at','',30)),'ends_at'=>$dt(Request::str('ends_at','',30)),'is_active'=>Request::bool('is_active')?1:0];
            if ($id!=='') { Database::update('flash_sales',$data,'id=:i',['i'=>$id]); $saved=$id; }
            else { $saved=Helpers::uuid(); $data['id']=$saved; $data['created_at']=Helpers::now(); Database::insert('flash_sales',$data); }
            Logger::audit('admin.flash_sale.saved','flash_sales',$saved); Session::flash('success','Flash sale saved.'); Response::redirect('/admin/flash-sales?pick='.$saved);
        } elseif ($action==='create_product') {
            /* The merchant's own product, added from the phone: photo + name +
               prices. It is created, published and put straight into the sale. */
            $sale = Request::id('sale_id');
            if ($sale==='' || !Database::first('SELECT id FROM flash_sales WHERE id=:i',['i'=>$sale])) { throw new AppException('Choose a campaign first.',422); }
            $name = trim(Request::str('name','',180));
            if (mb_strlen($name) < 2) { throw new AppException('Product name is required.',422); }
            $regular = round(Request::float('price', 0), 2);
            $flash = round(Request::float('sale_price', 0), 2);
            if ($regular <= 0) { throw new AppException('Enter the regular price.',422); }
            if ($flash <= 0) { throw new AppException('Enter the flash-sale price.',422); }
            if ($flash > $regular) { throw new AppException('The flash price must be lower than the regular price.',422); }
            $images = $collectImages(static fn(): array => preg_split('/\r\n|\r|\n/', Request::str('flash_images','',20000)) ?: []);
            $pid = CatalogRepository::saveProduct([
                'name'=>$name,
                'slug'=>Helpers::slugify($name),
                'category_id'=>Request::id('category_id'),
                'short_description'=>mb_substr(trim(Request::str('short_description','',300)),0,300),
                'price'=>$regular,
                'compare_price'=>round(Request::float('compare_price', 0), 2),
                'stock'=>Request::int('stock', 10, 0, 1000000),
                'status'=>$images === [] ? 'draft' : 'active',
                'is_new_arrival'=>1,
                'is_verified'=>Request::bool('verified') ? '1' : '0',
                'rating_avg'=>Request::float('rating_avg', 0),
                'rating_count'=>Request::int('rating_count', 0, 0, 1000000),
                'images'=>$images,
            ], null);
            $offPct = (float)round((($regular - $flash) / $regular) * 100, 2);
            $order = (int)Database::value('SELECT COALESCE(MAX(sort_order),0) FROM flash_sale_items WHERE flash_sale_id=:s',['s'=>$sale]) + 1;
            Database::insert('flash_sale_items',['id'=>Helpers::uuid(),'flash_sale_id'=>$sale,'product_id'=>$pid,
                'discount_percent'=>$offPct,'sale_price_cents'=>(int)round($flash*100),'sort_order'=>$order]);
            Logger::audit('admin.flash_sale.product_created','products',$pid);
            Session::flash('success', '“' . $name . '” created and added to the flash sale'
                . ($images === [] ? ' — add a photo from the product editor so it shows on the card.' : '.'));
            Response::redirect('/admin/flash-sales?pick='.$sale);
        } elseif ($action==='add_item') {
            $sale=Request::id('sale_id'); $pid=Request::id('product_id'); $pct=Request::float('discount_percent',0);
            if ($sale==='' || $pid==='' || $pct<=0 || $pct>90) throw new AppException('Choose a product and a discount between 0 and 90%.',422);
            $s=Database::first('SELECT id FROM flash_sales WHERE id=:i',['i'=>$sale]); $p=Database::first('SELECT id,price_cents FROM products WHERE id=:i AND deleted_at IS NULL',['i'=>$pid]);
            if (!$s || !$p) throw new AppException('Flash sale or product not found.',404);
            if (Database::first('SELECT id FROM flash_sale_items WHERE flash_sale_id=:s AND product_id=:p',['s'=>$sale,'p'=>$pid])) throw new AppException('This product is already in the sale.',409);
            $id=Helpers::uuid();
            Database::insert('flash_sale_items',['id'=>$id,'flash_sale_id'=>$sale,'product_id'=>$pid,'discount_percent'=>$pct,'sale_price_cents'=>(int)round((int)$p['price_cents']*(1-$pct/100)),'sort_order'=>Request::int('sort_order',0,0,1000)]);
            Logger::audit('admin.flash_sale.item_added','flash_sale_items',$id); Session::flash('success','Product added to flash sale.'); Response::redirect('/admin/flash-sales?pick='.$sale);
        } elseif ($action==='add_items') {
            $sale=Request::id('sale_id'); $pct=Request::float('discount_percent',20);
            $ids=$pickedIds();
            if ($sale==='') throw new AppException('Choose a campaign first.',422);
            if ($ids===[]) throw new AppException('Tick at least one product to add.',422);
            if ($pct<=0 || $pct>90) throw new AppException('Choose a discount between 1 and 90%.',422);
            if (!Database::first('SELECT id FROM flash_sales WHERE id=:i',['i'=>$sale])) throw new AppException('Flash sale not found.',404);
            $have=[]; foreach (Database::all('SELECT product_id FROM flash_sale_items WHERE flash_sale_id=:s',['s'=>$sale]) as $r) { $have[(string)$r['product_id']]=true; }
            $order=(int)Database::value('SELECT COALESCE(MAX(sort_order),0) FROM flash_sale_items WHERE flash_sale_id=:s',['s'=>$sale]);
            $added=0; $skipped=0;
            foreach ($ids as $pid) {
                if (isset($have[$pid])) { $skipped++; continue; }
                $p=Database::first("SELECT id,price_cents FROM products WHERE id=:i AND deleted_at IS NULL AND status='active'",['i'=>$pid]);
                if (!$p) { $skipped++; continue; }
                $order++;
                Database::insert('flash_sale_items',['id'=>Helpers::uuid(),'flash_sale_id'=>$sale,'product_id'=>$pid,'discount_percent'=>$pct,'sale_price_cents'=>(int)round((int)$p['price_cents']*(1-$pct/100)),'sort_order'=>$order]);
                $have[$pid]=true; $added++;
            }
            Logger::audit('admin.flash_sale.items_added','flash_sales',$sale);
            Session::flash($added>0?'success':'error', $added>0 ? $added.' product'.($added===1?'':'s').' added to the flash sale'.($skipped>0?' ('.$skipped.' already there):':'.') : 'Nothing was added — every chosen product is already in this sale.');
            Response::redirect('/admin/flash-sales?pick='.$sale);
        } elseif ($action==='delete_item') {
            $id=Request::id('item_id'); if($id==='') throw new AppException('Missing item id.',422);
            Database::delete('flash_sale_items','id=:i',['i'=>$id]); Logger::audit('admin.flash_sale.item_deleted','flash_sale_items',$id); Session::flash('success','Product removed from the sale — it is back in the normal shop if it is still published.');
            $back=Request::id('back');
            Response::redirect('/admin/flash-sales' . ($back !== '' ? '?pick=' . $back : ''));
        } elseif ($action==='delete_product') {
            /* Remove a product completely: out of the sale, the shop, the cart. */
            $pid=Request::id('product_id'); if($pid==='') throw new AppException('Missing product id.',422);
            $p=Database::first('SELECT id,name FROM products WHERE id=:i',['i'=>$pid]);
            if(!$p) throw new AppException('Product not found.',404);
            CatalogRepository::deleteProduct($pid);
            Database::delete('flash_sale_items','product_id=:p',['p'=>$pid]);
            Logger::audit('admin.flash_sale.product_deleted','products',$pid);
            Session::flash('success','“' . (string)$p['name'] . '” deleted from the sale and the shop.');
            $back=Request::id('back');
            Response::redirect('/admin/flash-sales' . ($back !== '' ? '?pick=' . $back : ''));
        } elseif ($action==='clear_items') {
            $sale=Request::id('sale_id'); if($sale==='') throw new AppException('Missing campaign id.',422);
            Database::delete('flash_sale_items','flash_sale_id=:s',['s'=>$sale]); Logger::audit('admin.flash_sale.items_cleared','flash_sales',$sale); Session::flash('success','All products removed from this campaign.'); Response::redirect('/admin/flash-sales?pick='.$sale);
        } elseif ($action==='toggle_sale') {
            $id=Request::id('sale_id'); $s=Database::first('SELECT is_active FROM flash_sales WHERE id=:i',['i'=>$id]);
            if(!$s) throw new AppException('Flash sale not found.',404);
            Database::update('flash_sales',['is_active'=>(int)$s['is_active']?0:1],'id=:i',['i'=>$id]); Session::flash('success','Campaign status updated.'); Response::redirect('/admin/flash-sales');
        }
    } catch (AppException $e) { Session::flash('error',$e->getMessage()); Response::redirect('/admin/flash-sales'); }
      catch (\Throwable $e) { Logger::exception($e); Session::flash('error','Could not update the flash sale.'); Response::redirect('/admin/flash-sales'); }
}
$sales = Database::all('SELECT * FROM flash_sales ORDER BY created_at DESC');
$editId = Request::str('edit','',80); $edit=null; foreach($sales as $s) if($s['id']===$editId) $edit=$s;
$pickId = Request::str('pick','',80);
$pick = null; foreach($sales as $s) if($s['id']===$pickId) $pick=$s;
if ($pick === null && $sales !== []) { $pick = $sales[0]; }
$pickId = (string)($pick['id'] ?? '');
$now = Helpers::now();
$inSale = []; $inLive = [];
foreach (Database::all('SELECT fsi.flash_sale_id, fsi.product_id, fs.is_active, fs.starts_at, fs.ends_at FROM flash_sale_items fsi JOIN flash_sales fs ON fs.id=fsi.flash_sale_id') as $r) {
    $inSale[(string)$r['flash_sale_id']][(string)$r['product_id']]=true;
    $live=(int)$r['is_active']===1 && (empty($r['starts_at']) || (string)$r['starts_at']<=$now) && (empty($r['ends_at']) || (string)$r['ends_at']>$now);
    if ($live) { $inLive[(string)$r['product_id']]=true; }
}
$inThisSale = $pickId !== '' ? (array)($inSale[$pickId] ?? []) : [];
/* Gallery search — the catalogue can hold thousands of rows, so the picker
   only renders one page of matches instead of every product at once. */
$galQ = trim(Request::str('gal_q','',80));
$galCat = Request::id('gal_cat');
$galWhere = ["p.deleted_at IS NULL", "p.status='active'"]; $galParams = [];
if ($galQ !== '') { $galWhere[] = '(LOWER(p.name) LIKE :gq OR LOWER(p.sku) LIKE :gq)'; $galParams['gq'] = '%' . mb_strtolower($galQ) . '%'; }
if ($galCat !== '') { $galWhere[] = 'p.category_id=:gc'; $galParams['gc'] = $galCat; }
$galTotal = (int)Database::value('SELECT COUNT(*) FROM products p WHERE ' . implode(' AND ', $galWhere), $galParams);
$catalog = Database::all("SELECT p.id,p.name,p.sku,p.price_cents,p.compare_cents,p.stock,c.name AS category,
    (SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS image_url
    FROM products p LEFT JOIN categories c ON c.id=p.category_id
    WHERE " . implode(' AND ', $galWhere) . " ORDER BY p.name LIMIT 60", $galParams);
$categories = Database::all('SELECT id,name FROM categories WHERE deleted_at IS NULL ORDER BY name');
$availTotal = 0; foreach ($catalog as $p) { if (!isset($inThisSale[(string)$p['id']])) $availTotal++; }
$csrf = Session::csrfField();

admin_header(['title'=>'Flash sales','subtitle'=>'Add your own products with photos, or pick from the catalogue — they sell only inside the sale','active'=>'flash']);
echo '<div class="admin-split"><div>';

if ($pick !== null) {
    $itemsInPick = Database::all('SELECT fi.*,p.name,p.price_cents,p.compare_cents,p.stock,p.status,(SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS image_url FROM flash_sale_items fi LEFT JOIN products p ON p.id=fi.product_id WHERE fi.flash_sale_id=:s ORDER BY fi.sort_order',['s'=>$pickId]);
    $st=time(); $starts=!empty($pick['starts_at'])?strtotime((string)$pick['starts_at']):null; $ends=!empty($pick['ends_at'])?strtotime((string)$pick['ends_at']):null;
    $badge = !(int)$pick['is_active'] ? '<span class="badge badge-neutral">Switched off</span>' : (($ends && $ends<=$st) ? '<span class="badge badge-danger">Ended — hidden from the shop</span>' : (($starts && $starts>$st) ? '<span class="badge badge-neutral">Scheduled</span>' : '<span class="badge badge-brand">Live in the shop</span>'));

    /* ---------------- 1. add your own product with photos ---------------- */
    echo '<div class="card card-pad pick-card"><div class="row-between wrap" style="margin-bottom:10px"><div><h3 style="margin:0">Add your own product</h3><div class="text-subtle" style="font-size:12px;margin-top:4px">Photo from your phone + name + price — it is created and goes straight into “' . Helpers::e((string)$pick['name']) . '”.</div></div>' . $badge . '</div>';
    echo '<form method="post" enctype="multipart/form-data" class="flash-own-form">' . $csrf
        . '<input type="hidden" name="action" value="create_product">'
        . '<input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '">';
    echo '<div class="flash-own-media">'
        . '<label class="flash-photo-drop" for="flash_files">' . icon('image', 26)
        . '<strong>Product photo</strong><span>Tap to take a photo or choose from your gallery</span>'
        . '<em>JPEG / PNG / WebP · up to 12 photos</em></label>'
        . '<input class="input" type="file" id="flash_files" name="flash_files[]" multiple accept="image/*"'
        . ' data-media-upload="1" data-media-endpoint="' . Helpers::e(Helpers::url('/api/admin/media/upload')) . '"'
        . ' data-media-target="#flash_images" data-media-preview="#flashPreview" data-media-csrf="' . Helpers::e(Session::csrfToken()) . '">'
        . '<textarea class="textarea" id="flash_images" name="flash_images" hidden></textarea>'
        . '<div id="flashPreview" class="flash-photo-preview" data-media-preview-box hidden></div></div>';
    echo '<div class="form-grid flash-own-fields">';
    echo '<div class="field span-2"><label for="fp_name">Product name *</label><input class="input" id="fp_name" name="name" required maxlength="180" placeholder="e.g. Cotton Panjabi — Blue"></div>';
    echo '<div class="field"><label for="fp_price">Regular price *</label><input class="input" type="number" step="0.01" min="0" id="fp_price" name="price" required placeholder="900"></div>';
    echo '<div class="field"><label for="fp_sale">Flash-sale price *</label><input class="input" type="number" step="0.01" min="0" id="fp_sale" name="sale_price" required placeholder="650"></div>';
    echo '<div class="field"><label for="fp_stock">Stock</label><input class="input" type="number" step="1" min="0" id="fp_stock" name="stock" value="10"></div>';
    echo '<div class="field"><label for="fp_cat">Category</label><select class="select" id="fp_cat" name="category_id"><option value="">No category</option>';
    foreach ($categories as $c) { echo '<option value="' . Helpers::e((string)$c['id']) . '">' . Helpers::e((string)$c['name']) . '</option>'; }
    echo '</select></div>';
    echo '<div class="field span-2"><label for="fp_desc">Short description (optional)</label><input class="input" id="fp_desc" name="short_description" maxlength="300" placeholder="One line shown under the name"></div>';
    echo '<div class="field"><label for="fp_rating">Rating (0–5)</label><input class="input" type="number" step="0.1" min="0" max="5" id="fp_rating" name="rating_avg" value="4.8"><span class="field-hint">Gold stars on the card.</span></div>';
    echo '<div class="field"><label for="fp_rcount">Review count</label><input class="input" type="number" step="1" min="0" id="fp_rcount" name="rating_count" value="0"><span class="field-hint">0 shows “New in store” instead of stars.</span></div>';
    echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="verified" value="1" checked><span>' . icon('check',13) . ' Show a green “Verified” badge on the card</span></label></div>';
    echo '</div>';
    echo '<div class="flash-own-actions"><span class="field-hint">The product is published at the regular price and shown in the sale at the flash price until the timer ends.</span><button class="btn btn-primary" type="submit">' . icon('plus',15) . 'Add product to the sale</button></div>';
    echo '</form></div>';

    /* ---------------- 2. current items ---------------- */
    echo '<div class="card pick-card" style="margin-top:16px"><div class="card-header"><h3>In this campaign (' . count($itemsInPick) . ')</h3><span class="badge badge-neutral">' . Helpers::e((string)($pick['starts_at'] ? admin_date($pick,'starts_at') : 'no start time')) . ' → ' . Helpers::e((string)($pick['ends_at'] ? admin_date($pick,'ends_at') : 'no end time')) . '</span></div>';
    if ($itemsInPick === []) {
        echo '<div class="pick-empty">' . icon('sparkles',22) . '<div><strong>No products yet.</strong><p>Add one above with a photo, or pick from your catalogue below.</p></div></div>';
    } else {
        echo '<div class="flash-item-list">';
        foreach ($itemsInPick as $it) {
            $img = Helpers::safeMediaUrl((string)($it['image_url'] ?? '')); if ($img === '') { $img = '/assets/img/products/headphones.jpg'; }
            $regular = (int)($it['price_cents'] ?? 0); $flashPrice = (int)$it['sale_price_cents'];
            echo '<div class="flash-item"><img src="' . Helpers::e($img) . '" alt="">'
                . '<div class="flash-item-text"><strong>' . Helpers::e((string)$it['name']) . '</strong>'
                . '<small><s>' . Helpers::money($regular) . '</s> ' . Helpers::money($flashPrice) . ' · ' . (float)$it['discount_percent'] . '% off'
                . ' · stock ' . (int)($it['stock'] ?? 0) . '</small></div>'
                . '<div class="flash-item-actions">'
                . '<a class="btn btn-outline btn-sm" href="/admin/products/' . Helpers::e((string)$it['product_id']) . '">Edit</a>'
                . '<form method="post">' . $csrf . '<input type="hidden" name="action" value="delete_item"><input type="hidden" name="item_id" value="' . Helpers::e((string)$it['id']) . '"><input type="hidden" name="back" value="' . Helpers::e($pickId) . '"><button class="btn btn-outline btn-sm" type="submit" data-confirm="Remove this product from the sale? It goes back to the normal shop.">Remove from sale</button></form>'
                . '<form method="post">' . $csrf . '<input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="' . Helpers::e((string)$it['product_id']) . '"><input type="hidden" name="back" value="' . Helpers::e($pickId) . '"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete this product completely? It disappears from the sale, the shop, search and the cart. This cannot be undone.">' . icon('trash',13) . 'Delete</button></form>'
                . '</div></div>';
        }
        echo '</div>';
        echo '<div class="card-foot hint-row"><span class="field-hint">“Remove from sale” puts the product back in the normal shop. “Delete” removes it for good.</span><form method="post" data-confirm-empty>' . $csrf . '<input type="hidden" name="action" value="clear_items"><input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '"><button class="btn btn-outline btn-sm" type="submit">Empty the campaign</button></form></div>';
    }
    echo '</div>';

    /* ---------------- 3. gallery picker ---------------- */
    echo '<div class="card card-pad pick-card" style="margin-top:16px"><div class="row-between wrap" style="margin-bottom:6px"><h3 style="margin:0">Or pick from your catalogue</h3><span class="badge badge-neutral">' . $galTotal . ' products</span></div>';
    echo '<p class="field-hint" style="margin-bottom:12px">Search first, then tick what you want — only ' . count($catalog) . ' products are shown at a time so a big catalogue never slows the page down.</p>';
    echo '<form method="get" class="pick-toolbar" style="margin-bottom:10px"><input type="hidden" name="pick" value="' . Helpers::e($pickId) . '">'
        . '<input class="input" type="search" name="gal_q" value="' . Helpers::e($galQ) . '" placeholder="Search name or SKU…">'
        . '<select class="select" name="gal_cat"><option value="">All categories</option>';
    foreach ($categories as $c) { echo '<option value="' . Helpers::e((string)$c['id']) . '" ' . ($galCat === (string)$c['id'] ? 'selected' : '') . '>' . Helpers::e((string)$c['name']) . '</option>'; }
    echo '</select><button class="btn btn-outline btn-sm" type="submit">' . icon('search',14) . 'Search</button></form>';
    echo '<form method="post" id="pickForm">' . $csrf . '<input type="hidden" name="action" value="add_items"><input type="hidden" name="sale_id" value="' . Helpers::e($pickId) . '">';
    echo '<div class="pick-toolbar"><button type="button" class="btn btn-outline btn-sm" id="pickAll">Select all shown</button><button type="button" class="btn btn-outline btn-sm" id="pickNone">Clear</button></div>';
    echo '<div class="pick-grid" id="pickGrid">';
    foreach ($catalog as $p) {
        $pid=(string)$p['id']; $taken=isset($inThisSale[$pid]); $liveElsewhere=!$taken && isset($inLive[$pid]);
        $img=Helpers::safeMediaUrl((string)($p['image_url'] ?? '')); if ($img==='') { $img='/assets/img/products/headphones.jpg'; }
        echo '<label class="pick-tile' . ($taken?' is-taken':'') . '" data-name="' . Helpers::e(mb_strtolower((string)$p['name'])) . '" data-sku="' . Helpers::e(mb_strtolower((string)$p['sku'])) . '">';
        echo '<input type="checkbox" name="product_ids[]" value="' . Helpers::e($pid) . '" ' . ($taken?'disabled':'') . '>';
        echo '<img src="' . Helpers::e($img) . '" alt="" loading="lazy">';
        echo '<span class="pick-tile-body"><strong>' . Helpers::e((string)$p['name']) . '</strong><small>' . Helpers::money((int)$p['price_cents']) . ' · ' . Helpers::e((string)($p['category'] ?? 'No category')) . '</small></span>';
        if ($taken) { echo '<span class="pick-flag is-in">In this sale</span>'; }
        elseif ($liveElsewhere) { echo '<span class="pick-flag">In another live sale</span>'; }
        echo '<span class="pick-check" aria-hidden="true"></span></label>';
    }
    echo '</div>';
    echo '<div class="pick-foot"><label class="pick-disc"><span>Discount for all picked products</span><input class="input" type="number" name="discount_percent" min="1" max="90" step="0.5" value="20" required><em>%</em></label>';
    echo '<span class="pick-count" id="pickCount">0 selected</span>';
    echo '<button class="btn btn-primary" type="submit" id="pickSubmit" disabled>Add selected products</button></div></form></div>';
} else {
    echo '<div class="card card-pad"><h3>Create a campaign first</h3><p class="field-hint">A flash sale needs a name and an end time. Save it on the right, then add products.</p></div>';
}
echo '</div><div>';

/* ---------- create / edit campaign ---------- */
echo '<div class="card card-pad" id="campaign-form"><h3 style="margin-bottom:14px">'.($edit?'Edit':'Create').' flash sale</h3><form method="post">' . $csrf . '<input type="hidden" name="action" value="save_sale"><input type="hidden" name="sale_id" value="'.Helpers::e((string)($edit['id'] ?? '')).'"><div class="form-grid">';
echo '<div class="field span-2"><label for="name">Campaign name *</label><input class="input" id="name" name="name" required value="'.Helpers::e($edit['name'] ?? '').'" maxlength="120"></div>';
echo '<div class="field"><label for="starts_at">Starts at</label><input class="input" type="datetime-local" id="starts_at" name="starts_at" value="'.Helpers::e(substr((string)($edit['starts_at'] ?? ''),0,16)).'"></div>';
echo '<div class="field"><label for="ends_at">Ends at</label><input class="input" type="datetime-local" id="ends_at" name="ends_at" value="'.Helpers::e(substr((string)($edit['ends_at'] ?? ''),0,16)).'"></div>';
echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="is_active" value="1" '.((int)($edit['is_active'] ?? 1)?'checked':'').'><span>Campaign active</span></label><p class="field-hint">Prices drop the moment it starts and go back to normal the moment it ends.</p></div></div><button class="btn btn-primary" type="submit" style="margin-top:14px">Save campaign</button></form></div>';

echo '<div class="card" style="margin-top:16px"><div class="card-header"><h3>Campaigns</h3></div>';
foreach($sales as $s) {
    $items=Database::all('SELECT fi.*,p.name,p.price_cents FROM flash_sale_items fi LEFT JOIN products p ON p.id=fi.product_id WHERE fi.flash_sale_id=:s ORDER BY fi.sort_order',['s'=>$s['id']]);
    $nowTs = time();
    $startTs = !empty($s['starts_at']) ? strtotime((string)$s['starts_at']) : null;
    $endTs = !empty($s['ends_at']) ? strtotime((string)$s['ends_at']) : null;
    if (!(int)$s['is_active']) { $stateBadge = '<span class="badge badge-neutral">Switched off</span>'; }
    elseif ($endTs && $endTs <= $nowTs) { $stateBadge = '<span class="badge badge-danger">Ended — not shown in the shop</span>'; }
    elseif ($startTs && $startTs > $nowTs) { $stateBadge = '<span class="badge badge-neutral">Scheduled</span>'; }
    else { $stateBadge = '<span class="badge badge-brand">Live in the shop</span>'; }
    echo '<div style="padding:16px 20px;border-bottom:1px solid var(--c-border)"><div class="row-between wrap"><div><div class="row" style="gap:8px;align-items:center"><strong>'.Helpers::e($s['name']).'</strong>'.$stateBadge.'</div><div class="text-subtle" style="font-size:11px">'.admin_date($s,'starts_at').' → '.admin_date($s,'ends_at').' · '.count($items).' products</div></div><div class="row" style="gap:6px">'.admin_bool($s,'is_active').'<a class="btn btn-primary btn-sm" href="?pick='.Helpers::e($s['id']).'">Add products</a><a class="btn btn-outline btn-sm" href="?edit='.Helpers::e($s['id']).'">Edit</a><form method="post" style="display:inline">'.$csrf.'<input type="hidden" name="action" value="toggle_sale"><input type="hidden" name="sale_id" value="'.Helpers::e($s['id']).'"><button class="btn btn-outline btn-sm" type="submit">Toggle</button></form></div></div>';
    if ($items !== []) {
        echo '<div class="pick-strip">';
        foreach (array_slice($items,0,10) as $it) { echo '<span class="pick-strip-item">'.Helpers::e((string)$it['name']).' <em>'.(float)$it['discount_percent'].'%</em></span>'; }
        if (count($items)>10) { echo '<span class="pick-strip-item is-more">+'.(count($items)-10).' more</span>'; }
        echo '</div>';
    }
    echo '</div>';
}
echo '</div></div></div>';
echo '<script src="/assets/js/admin-flash.js?v=20261125b" defer></script>';
admin_footer();
