<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Session;
use AllStore\Services\LocationService;
use AllStore\Services\DeliveryZoneService;
use AllStore\Services\UploadService;
use AllStore\Services\CloudinaryService;
use AllStore\Services\MediaAudit;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('dashboard.view');

/* "Check image storage": proves the Cloudinary credentials work and says
   whether every image in the database is a URL (never a stored file). */
if (Request::isPost() && Request::str('action','',30) === 'check_media') {
    Session::requireCsrf();
    $ping = CloudinaryService::ping();
    Session::flash($ping['ok'] ? 'success' : 'error', $ping['ok']
        ? 'Cloudinary is connected — ' . $ping['total'] . ' image(s) in the /' . CloudinaryService::folder() . ' folder. Only URLs are saved in the database.'
        : 'Cloudinary check failed: ' . $ping['error']);
    Response::redirect('/admin/setup-guide');
}
LocationService::ensureDefaults();
$geo = LocationService::counts();
$delivery = DeliveryZoneService::publicSummary();

admin_header(['title'=>'Setup guide','active'=>'setup-guide']);
echo '<div class="row-between wrap" style="margin-bottom:16px"><div><h2>Setup guide</h2><p class="text-muted" style="font-size:13px;margin-top:4px">Store setup in six steps</p></div><span class="badge badge-brand">'.($delivery['enabled']?'Delivery active':'Delivery off').'</span></div>';
echo '<div class="stat-grid" style="margin-bottom:16px">';
echo '<div class="stat-card"><div class="stat-label">Divisions</div><div class="stat-value">'.(int)$geo['divisions'].'</div></div>';
echo '<div class="stat-card"><div class="stat-label">Districts</div><div class="stat-value">'.(int)$geo['districts'].'</div></div>';
echo '<div class="stat-card"><div class="stat-label">Thanas</div><div class="stat-value">'.(int)$geo['areas'].'</div></div>';
echo '<div class="stat-card"><div class="stat-label">Zones</div><div class="stat-value">'.($delivery['enabled']?'3':'Off').'</div></div>';
echo '</div>';
$steps = [
    ['1','Bangladesh areas','Manage divisions, districts and thanas','/admin/locations','Areas','map'],
    ['2','Delivery charges','Set three zone rates, free-over and simple checkout','/admin/delivery-charges','Charges','banknote'],
    ['3','Products','Add physical, digital, custom or bundle products','/admin/products/new','Add product','box'],
    ['4','Orders','Review items, exact options and copy-ready addresses','/admin/orders','Orders','cart'],
    ['5','Shipping','Advanced carrier and country rules','/admin/shipping','Shipping','truck'],
    ['6','Settings','Store identity, currency and security','/admin/settings','Settings','settings'],
];
echo '<div class="setup-grid">';
foreach ($steps as [$n,$title,$text,$href,$cta,$ic]) {
    echo '<div class="setup-card"><span class="num">'.Helpers::e($n).'</span><h3>'.icon($ic,17).' '.Helpers::e($title).'</h3><p>'.Helpers::e($text).'</p><a class="btn btn-outline btn-sm" href="'.Helpers::url($href).'">'.Helpers::e($cta).' '.icon('arrow-right',13).'</a></div>';
}
echo '</div>';
echo '<div class="admin-grid-2" style="margin-top:18px"><div class="card card-pad"><h3 style="margin-bottom:12px">Current delivery</h3>';
if (!$delivery['enabled']) { echo '<div class="alert alert-warning">'.icon('alert',16).'<span>Zone rates are off.</span></div>'; }
else {
    echo '<table class="zone-preview"><thead><tr><th>Zone</th><th>Charge</th></tr></thead><tbody>';
    foreach ($delivery['zones'] as $z) { echo '<tr><td>'.Helpers::e($z['label']).'</td><td><strong>'.Helpers::e($z['charge_label']).'</strong></td></tr>'; }
    echo '</tbody></table>';
    echo '<div class="toggle-row" style="margin-top:12px"><span>Free over</span><span class="badge badge-neutral">'.Helpers::e($delivery['free_over_label']).((int)$delivery['free_over_cents']===0?' · off':'').'</span></div>';
    echo '<div class="toggle-row"><span>Simple checkout</span><span class="badge '.($delivery['simple_checkout']?'badge-brand':'badge-neutral').'">'.($delivery['simple_checkout']?'On':'Off').'</span></div>';
}
echo '</div><div class="card card-pad"><h3 style="margin-bottom:12px">Image storage</h3>';
$media = UploadService::status();
$audit = MediaAudit::report();
if ($media['provider'] === 'cloudinary') {
    echo '<div class="alert alert-success">'.icon('check',16).'<span>Product images upload to Cloudinary ('.Helpers::e($media['cloudinary']['cloud_name']).' · /'.Helpers::e($media['cloudinary']['folder']).'). Only the secure URL is stored in the database.</span></div>';
} elseif ($media['ready']) {
    echo '<div class="alert alert-warning">'.icon('alert',16).'<span>Cloudinary is not configured, so images fall back to '.Helpers::e($media['label']).'. Add CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY and CLOUDINARY_API_SECRET in Vercel → Settings → Environment Variables.</span></div>';
} else {
    echo '<div class="alert alert-warning">'.icon('alert',16).'<span>Image storage is not configured. Add CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY and CLOUDINARY_API_SECRET in Vercel → Settings → Environment Variables, then redeploy.</span></div>';
}
echo '<div class="toggle-row"><span>Public images</span><span class="badge badge-neutral">'.Helpers::e($media['label']).'</span></div>';
echo '<div class="toggle-row"><span>Private files</span><span class="badge badge-neutral">'.(UploadService::configured() ? 'Supabase Storage' : (CloudinaryService::configured() ? 'Cloudinary (fallback)' : 'Not configured')).'</span></div>';
echo '<div class="toggle-row"><span>Admin upload route</span><span class="badge badge-neutral">POST /api/admin/media/upload</span></div>';

/* ---- where the images really are, counted from the database ---- */
echo '<h4 style="margin:16px 0 8px">Image audit</h4>';
echo '<p class="text-muted" style="font-size:12px;margin:0 0 10px">Every photo is a URL in the database. The file itself lives on Cloudinary — nothing is stored as a file inside the database.</p>';
echo '<table class="table" style="font-size:12.5px"><thead><tr><th>Where</th><th>Cloudinary</th><th>Other HTTPS</th><th>Theme file</th><th>Local (needs re-upload)</th></tr></thead><tbody>';
foreach ($audit['rows'] as $row) {
    echo '<tr><td>'.Helpers::e($row['label']).'</td><td><strong>'.(int)$row['cloudinary'].'</strong></td><td>'.(int)$row['https'].'</td><td>'.(int)$row['theme'].'</td><td>'.((int)$row['local'] > 0 ? '<span class="badge badge-warning">'.(int)$row['local'].'</span>' : '0').'</td></tr>';
}
echo '<tr><td><strong>Total</strong></td><td><strong>'.(int)$audit['cloudinary'].'</strong></td><td>'.(int)$audit['https'].'</td><td>'.(int)$audit['theme'].'</td><td>'.(int)$audit['local'].'</td></tr>';
echo '</tbody></table>';
if ($audit['affected_products'] !== []) {
    echo '<div class="alert alert-warning" style="margin-top:12px">'.icon('alert',16).'<span>'.count($audit['affected_products']).' product(s) still point at an old local file. Those pictures were saved on a development machine and cannot be served from the live server — open the product and upload the photo again (it then goes to Cloudinary).</span></div>';
    echo '<div class="card" style="margin-top:10px;overflow-x:auto"><table class="table" style="font-size:12.5px;table-layout:fixed;width:100%"><tbody>';
    foreach (array_slice($audit['affected_products'], 0, 12) as $p) {
        echo '<tr>'
            . '<td style="width:46%;word-break:break-word">'.Helpers::e($p['name']).'</td>'
            . '<td class="text-subtle" style="width:38%;font-size:10.5px;word-break:break-all">'.Helpers::e($p['url']).'</td>'
            . '<td class="text-right" style="width:16%;white-space:nowrap"><a class="btn btn-outline btn-sm" href="'.Helpers::e(Helpers::url('/admin/products/' . $p['id'])).'">Fix photo</a></td>'
            . '</tr>';
    }
    echo '</tbody></table></div>';
}
echo '<form method="post" style="margin-top:12px">'.Session::csrfField()
    .'<input type="hidden" name="action" value="check_media">'
    .'<button class="btn btn-primary btn-sm" type="submit">'.icon('shield',14).' Check Cloudinary now</button>'
    .'<span class="field-hint" style="margin-left:8px">Read-only check: credentials + how many images the folder holds.</span></form>';
echo '<p class="text-muted" style="font-size:12px;margin-top:10px">Credentials live only in the server environment. They are never sent to the browser or shown in this panel.</p>';
echo '</div><div class="card card-pad"><h3 style="margin-bottom:12px">Where to find things</h3>';
foreach ([
    'Overview'=>'Dashboard · Reports · Notifications',
    'Catalogue'=>'Products · Categories · Inventory',
    'Sales'=>'Orders · Customers · Coupons',
    'Content'=>'Homepage · Banners · Reviews',
    'Delivery'=>'Areas · Charges · Shipping · Couriers',
    'System'=>'Users · Roles · Settings · Setup guide',
] as $group=>$items) {
    echo '<div class="toggle-row"><span>'.Helpers::e($group).'</span><span class="badge badge-neutral">'.Helpers::e($items).'</span></div>';
}
echo '</div></div>';
admin_footer();
