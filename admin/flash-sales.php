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
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('promotions.manage');
$dt=static function(string $v): ?string { $v=trim($v); if($v==='') return null; $t=strtotime($v); return $t ? gmdate('Y-m-d\TH:i:s\Z',$t) : throw new AppException('Enter a valid date.',422); };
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
if (Request::isPost()) {
    Session::requireCsrf();
    try {
        $action=Request::str('action','',30);
        if ($action==='save_sale') {
            $id=Request::id('sale_id'); $name=trim(Request::str('name','',120));
            if ($name==='') throw new AppException('Campaign name is required.',422);
            $data=['name'=>$name,'starts_at'=>$dt(Request::str('starts_at','',30)),'ends_at'=>$dt(Request::str('ends_at','',30)),'is_active'=>Request::bool('is_active')?1:0];
            if ($id!=='') { Database::update('flash_sales',$data,'id=:i',['i'=>$id]); $saved=$id; }
            else { $saved=!empty($_POST['sale_id_hint']) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', (string)$_POST['sale_id_hint']) ? (string)$_POST['sale_id_hint'] : Helpers::uuid(); $data['id']=$saved; $data['created_at']=Helpers::now(); Database::insert('flash_sales',$data); }
            Logger::audit('admin.flash_sale.saved','flash_sales',$saved); Session::flash('success','Flash sale saved.'); Response::redirect('/admin/flash-sales?pick='.$saved);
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
            /* gallery picker: many products at once, one discount for the batch */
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
                $id=Helpers::uuid();
                Database::insert('flash_sale_items',['id'=>$id,'flash_sale_id'=>$sale,'product_id'=>$pid,'discount_percent'=>$pct,'sale_price_cents'=>(int)round((int)$p['price_cents']*(1-$pct/100)),'sort_order'=>$order]);
                $have[$pid]=true; $added++;
            }
            Logger::audit('admin.flash_sale.items_added','flash_sales',$sale);
            Session::flash($added>0?'success':'error', $added>0 ? $added.' product'.($added===1?'':'s').' added to the flash sale'.($skipped>0?' ('.$skipped.' already there):':'.') : 'Nothing was added — every chosen product is already in this sale.');
            Response::redirect('/admin/flash-sales?pick='.$sale);
        } elseif ($action==='delete_item') {
            $id=Request::id('item_id'); if($id==='') throw new AppException('Missing item id.',422);
            Database::delete('flash_sale_items','id=:i',['i'=>$id]); Logger::audit('admin.flash_sale.item_deleted','flash_sale_items',$id); Session::flash('success','Item removed.'); Response::redirect('/admin/flash-sales' . (Request::str('back','',80) !== '' ? '?pick=' . Helpers::e(Request::str('back','',80)) : ''));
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
$sales=Database::all('SELECT * FROM flash_sales ORDER BY created_at DESC');
$editId=Request::str('edit','',80); $edit=null; foreach($sales as $s) if($s['id']===$editId) $edit=$s;
/* which campaign's gallery is open */
$pickId=Request::str('pick','',80);
$pick=null; foreach($sales as $s) if($s['id']===$pickId) $pick=$s;
if ($pick===null && $sales!==[]) { $pick=$sales[0]; }
$pickId=(string)($pick['id'] ?? '');
/* products already inside each campaign, and inside any live campaign */
$inSale=[]; $inLive=[];
$now=Helpers::now();
foreach (Database::all('SELECT fsi.flash_sale_id, fsi.product_id, fs.is_active, fs.starts_at, fs.ends_at FROM flash_sale_items fsi JOIN flash_sales fs ON fs.id=fsi.flash_sale_id') as $r) {
    $inSale[(string)$r['flash_sale_id']][(string)$r['product_id']]=true;
    $live=(int)$r['is_active']===1 && (empty($r['starts_at']) || (string)$r['starts_at']<=$now) && (empty($r['ends_at']) || (string)$r['ends_at']>$now);
    if ($live) { $inLive[(string)$r['product_id']]=true; }
}
$catalog=Database::all("SELECT p.id,p.name,p.sku,p.price_cents,p.compare_cents,p.stock,c.name AS category,
    (SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS image_url
    FROM products p LEFT JOIN categories c ON c.id=p.category_id
    WHERE p.deleted_at IS NULL AND p.status='active' ORDER BY p.name LIMIT 400");
$catNames=[]; foreach ($catalog as $p) { $c=(string)($p['category'] ?? ''); if ($c!=='' && !in_array($c,$catNames,true)) $catNames[]=$c; }
sort($catNames);
$inThisSale = $pickId !== '' ? (array)($inSale[$pickId] ?? []) : [];
$catalogTotal = count($catalog);
$availTotal = 0; foreach ($catalog as $p) { if (!isset($inThisSale[(string)$p['id']])) $availTotal++; }

admin_header(['title'=>'Flash sales','subtitle'=>'Pick products from your catalog — they sell only inside the flash sale, and vanish when the timer ends','active'=>'flash']);
echo '<div class="admin-split"><div>';
if ($pick !== null) {
    $itemsInPick = Database::all('SELECT fi.*,p.name,p.price_cents,(SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS image_url FROM flash_sale_items fi LEFT JOIN products p ON p.id=fi.product_id WHERE fi.flash_sale_id=:s ORDER BY fi.sort_order',['s'=>$pickId]);
    $st=time(); $starts=!empty($pick['starts_at'])?strtotime((string)$pick['starts_at']):null; $ends=!empty($pick['ends_at'])?strtotime((string)$pick['ends_at']):null;
    $badge = !(int)$pick['is_active'] ? '<span class="badge badge-neutral">Switched off</span>' : (($ends && $ends<=$st) ? '<span class="badge badge-danger">Ended — hidden from the shop</span>' : (($starts && $starts>$st) ? '<span class="badge badge-neutral">Scheduled</span>' : '<span class="badge badge-brand">Live in the shop</span>'));
    echo '<div class="card card-pad pick-card"><div class="row-between wrap" style="margin-bottom:6px"><div><h3 style="margin:0">Add products to “'.Helpers::e((string)$pick['name']).'”</h3><div class="text-subtle" style="font-size:12px;margin-top:4px">'.count($itemsInPick).' products in this campaign · '.$availTotal.' available to pick</div></div>'.$badge.'</div>';
    echo '<p class="field-hint" style="margin-bottom:12px">Tick the products you want, set one discount for the batch, and add them together. Products inside a live flash sale are hidden from the normal shop and search, so they are only sold at the flash price — and the whole sale disappears by itself when the end time passes.</p>';
    echo '<form method="post" id="pickForm">'.Session::csrfField().'<input type="hidden" name="action" value="add_items"><input type="hidden" name="sale_id" value="'.Helpers::e($pickId).'">';
    echo '<div class="pick-toolbar"><input class="input" type="search" id="pickSearch" placeholder="Search by name, SKU or category…" autocomplete="off">';
    echo '<select class="select" id="pickCat"><option value="">All categories</option>';
    foreach ($catNames as $c) { echo '<option value="'.Helpers::e($c).'">'.Helpers::e($c).'</option>'; }
    echo '</select><button type="button" class="btn btn-outline btn-sm" id="pickAll">Select all shown</button><button type="button" class="btn btn-outline btn-sm" id="pickNone">Clear</button></div>';
    echo '<div class="pick-grid" id="pickGrid">';
    foreach ($catalog as $p) {
        $pid=(string)$p['id']; $taken=isset($inThisSale[$pid]); $liveElsewhere=!$taken && isset($inLive[$pid]);
        $img=Helpers::safeMediaUrl((string)($p['image_url'] ?? '')); if ($img==='') { $img='/assets/img/products/headphones.jpg'; }
        echo '<label class="pick-tile'.($taken?' is-taken':'').'" data-name="'.Helpers::e(mb_strtolower((string)$p['name'])).'" data-sku="'.Helpers::e(mb_strtolower((string)$p['sku'])).'" data-cat="'.Helpers::e((string)($p['category'] ?? '')).'">';
        echo '<input type="checkbox" name="product_ids[]" value="'.Helpers::e($pid).'" '.($taken?'disabled':'').'>';
        echo '<img src="'.Helpers::e($img).'" alt="" loading="lazy">';
        echo '<span class="pick-tile-body"><strong>'.Helpers::e((string)$p['name']).'</strong><small>'.Helpers::money((int)$p['price_cents']).' · '.Helpers::e((string)($p['category'] ?? 'No category')).'</small></span>';
        if ($taken) { echo '<span class="pick-flag is-in">In this sale</span>'; }
        elseif ($liveElsewhere) { echo '<span class="pick-flag">In another live sale</span>'; }
        echo '<span class="pick-check" aria-hidden="true"></span></label>';
    }
    echo '</div>';
    echo '<div class="pick-foot"><label class="pick-disc"><span>Discount for all picked products</span><input class="input" type="number" name="discount_percent" min="1" max="90" step="0.5" value="20" required><em>%</em></label>';
    echo '<span class="pick-count" id="pickCount">0 selected</span>';
    echo '<button class="btn btn-primary" type="submit" id="pickSubmit" disabled>Add selected products</button></div></form></div>';

    echo '<div class="card pick-card" style="margin-top:16px"><div class="card-header"><h3>In this campaign ('.count($itemsInPick).')</h3><span class="badge badge-neutral">'.Helpers::e((string)($pick['starts_at'] ? admin_date($pick,'starts_at') : 'no start time')).' → '.Helpers::e((string)($pick['ends_at'] ? admin_date($pick,'ends_at') : 'no end time')).'</span></div>';
    if ($itemsInPick === []) {
        echo '<div class="pick-empty">'.icon('sparkles',22).'<div><strong>No products yet.</strong><p>Pick from the gallery above — the section stays hidden on the site until at least one product is added.</p></div></div>';
    } else {
        echo '<div class="pick-grid is-existing">';
        foreach ($itemsInPick as $it) {
            $img=Helpers::safeMediaUrl((string)($it['image_url'] ?? '')); if ($img==='') { $img='/assets/img/products/headphones.jpg'; }
            echo '<div class="pick-tile is-taken"><img src="'.Helpers::e($img).'" alt=""><span class="pick-tile-body"><strong>'.Helpers::e((string)$it['name']).'</strong><small><s>'.Helpers::money((int)$it['price_cents']).'</s> '.Helpers::money((int)$it['sale_price_cents']).' · '.(float)$it['discount_percent'].'% off</small></span>'
                .'<form method="post" class="pick-remove">'.Session::csrfField().'<input type="hidden" name="action" value="delete_item"><input type="hidden" name="item_id" value="'.Helpers::e((string)$it['id']).'"><input type="hidden" name="back" value="'.Helpers::e($pickId).'"><button class="btn btn-danger btn-sm" type="submit" aria-label="Remove">'.icon('trash',13).'</button></form></div>';
        }
        echo '</div>';
        echo '<div class="card-foot hint-row"><span class="field-hint">Removing a product puts it straight back in the normal shop.</span><form method="post" data-confirm-empty>'.Session::csrfField().'<input type="hidden" name="action" value="clear_items"><input type="hidden" name="sale_id" value="'.Helpers::e($pickId).'"><button class="btn btn-outline btn-sm" type="submit">Empty the campaign</button></form></div>';
    }
    echo '</div>';
} else {
    echo '<div class="card card-pad"><h3>Create a campaign first</h3><p class="field-hint">A flash sale needs a name and an end time. Save it on the right, then pick products from your gallery.</p></div>';
}
echo '</div><div>';

/* ---------- create / edit campaign ---------- */
echo '<div class="card card-pad" id="campaign-form"><h3 style="margin-bottom:14px">'.($edit?'Edit':'Create').' flash sale</h3><form method="post">'.Session::csrfField().'<input type="hidden" name="action" value="save_sale"><input type="hidden" name="sale_id" value="'.Helpers::e((string)($edit['id'] ?? '')).'"><div class="form-grid">';
echo '<div class="field span-2"><label for="name">Campaign name *</label><input class="input" id="name" name="name" required value="'.Helpers::e($edit['name'] ?? '').'" maxlength="120"></div>';
echo '<div class="field"><label for="starts_at">Starts at</label><input class="input" type="datetime-local" id="starts_at" name="starts_at" value="'.Helpers::e(substr((string)($edit['starts_at'] ?? ''),0,16)).'"></div>';
echo '<div class="field"><label for="ends_at">Ends at</label><input class="input" type="datetime-local" id="ends_at" name="ends_at" value="'.Helpers::e(substr((string)($edit['ends_at'] ?? ''),0,16)).'"></div>';
echo '<div class="field span-2"><label class="checkbox"><input type="checkbox" name="is_active" value="1" '.((int)($edit['is_active'] ?? 1)?'checked':'').'><span>Campaign active</span></label><p class="field-hint">Product prices drop the moment it starts and go back to normal the moment it ends.</p></div></div><button class="btn btn-primary" type="submit" style="margin-top:14px">Save campaign</button></form></div>';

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
    echo '<div style="padding:16px 20px;border-bottom:1px solid var(--c-border)"><div class="row-between wrap"><div><div class="row" style="gap:8px;align-items:center"><strong>'.Helpers::e($s['name']).'</strong>'.$stateBadge.'</div><div class="text-subtle" style="font-size:11px">'.admin_date($s,'starts_at').' → '.admin_date($s,'ends_at').' · '.count($items).' products</div></div><div class="row" style="gap:6px">'.admin_bool($s,'is_active').'<a class="btn btn-primary btn-sm" href="?pick='.Helpers::e($s['id']).'">Pick products</a><a class="btn btn-outline btn-sm" href="?edit='.Helpers::e($s['id']).'">Edit</a><form method="post" style="display:inline">'.Session::csrfField().'<input type="hidden" name="action" value="toggle_sale"><input type="hidden" name="sale_id" value="'.Helpers::e($s['id']).'"><button class="btn btn-outline btn-sm" type="submit">Toggle</button></form></div></div>';
    if ($items !== []) {
        echo '<div class="pick-strip">';
        foreach (array_slice($items,0,10) as $it) { echo '<span class="pick-strip-item">'.Helpers::e((string)$it['name']).' <em>'.(float)$it['discount_percent'].'%</em></span>'; }
        if (count($items)>10) { echo '<span class="pick-strip-item is-more">+'.(count($items)-10).' more</span>'; }
        echo '</div>';
    }
    echo '</div>';
}
echo '</div></div></div>';
echo '<script src="/assets/js/admin-flash.js?v=20261125a" defer></script>';
admin_footer();
