<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) {
    // Some hosts (Pxxl, Apache/nginx with DirectoryIndex) serve /admin/ by
    // executing this file directly instead of the front controller, which used
    // to answer plain "Forbidden". Bootstrap and let the router do its job.
    require dirname(__DIR__) . '/includes/bootstrap.php';
    \AllStore\Core\Router::dispatch();
    exit;
}
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Models\ReportRepository;
use AllStore\Services\TrafficService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('dashboard.view');
$d = ReportRepository::dashboard(Request::int('days',30,7,365));
$m = $d['metrics'];
$att = $d['attention'] ?? ['low_stock'=>[], 'pending_orders_list'=>[]];
$traffic = TrafficService::summary(30);
$chart = $d['sales_chart'];
$max = max(1, max(array_map('intval', array_values($chart))));
$w = 720; $h = 190; $n = count($chart); $pts=[]; $i=0;
foreach ($chart as $day=>$v) { $x = $n <= 1 ? 0 : round($i/($n-1)*$w,1); $y = round($h - ((int)$v/$max)*$h,1); $pts[]=$x.','.$y; $i++; }
$poly = implode(' ', $pts);
$area = $n > 1 ? '0,'.$h.' '.$poly.' '.$w.','.$h : '';

// Traffic sparkline: one small bar per day for the last 30 days.
$tv = array_values($traffic['series']);
$tPeak = 1;
foreach ($tv as $row) { $tPeak = max($tPeak, (int)$row[0]); }
$barW = 9; $barGap = 5; $tH = 74;
$tW = max(120, count($tv) * ($barW + $barGap));
$tBars = '';
foreach ($tv as $idx => $row) {
    $v = (int)$row[0];
    $bh = (int)round($v / $tPeak * $tH);
    $x = $idx * ($barW + $barGap);
    $tBars .= '<rect x="' . $x . '" y="' . ($tH - max(2, $bh)) . '" width="' . $barW . '" height="' . max(2, $bh)
        . '" rx="3" fill="' . ($v > 0 ? 'var(--c-brand)' : 'var(--c-border)') . '" opacity="' . ($v > 0 ? '.85' : '.55') . '"></rect>';
}

// Conversion must compare orders and visits from the SAME window.
$windowOrders = array_sum(array_map('intval', array_values($d['orders_chart'] ?? [])));
$windowViews = (int)$traffic['month_views'];
$conversionBase = max($windowViews, (int)$traffic['month_visitors']);
$conversionReady = $conversionBase >= 25;
$conversion = $conversionReady ? round($windowOrders / $conversionBase * 100, 2) : 0.0;
$deltaDays = (int)$d['days'];
$kpi = static function(string $label,string $value,string $iconName,bool $accent=false,string $sub='',?float $delta=null) use ($deltaDays): string {
    $deltaHtml = '';
    if ($delta === INF) {
        // No baseline yet: a "new" chip explained nothing, so stay quiet.
        $deltaHtml = '';
    } elseif ($delta !== null && is_finite($delta)) {
        $up = $delta >= 0;
        $deltaHtml = '<span class="dash-delta '.($up ? 'up' : 'down').'">'.($up ? '▲' : '▼').' '.number_format(abs($delta), 1).'%<em>vs previous '.max(1,$deltaDays).'d</em></span>';
    }
    return '<div class="dash-kpi'.($accent?' accent':'').'"><div class="dash-kpi-top"><span>'.Helpers::e($label).'</span><span class="dash-icon">'.icon($iconName,18).'</span></div><strong>'.Helpers::e($value).'</strong>'
        . $deltaHtml
        . ($sub !== '' ? '<span class="dash-kpi-sub">'.Helpers::e($sub).'</span>' : '') . '</div>';
};
// Percentage change against the previous window of the same length.
$delta = static function (int|float $now, int|float $before): int|float|null {
    if ($before <= 0) { return $now > 0 ? INF : null; }
    return (($now - $before) / $before) * 100;
};
$revenueDelta = $delta((int)$m['window_revenue_cents'], (int)$m['prev_revenue_cents']);
$ordersDelta = $delta((int)$m['window_orders'], (int)$m['prev_orders']);
$attCount = (int)$m['pending_orders'] + (int)$m['out_of_stock'] + (int)$m['open_tickets'] + (int)$m['pending_reviews'] + (int)$m['open_returns'];
admin_header(['title'=>'Dashboard','subtitle'=>'Today at a glance','active'=>'dashboard']);
?>
<style>
  .dash-kpi-sub { display:block; margin-top:6px; font-size:11px; color:var(--c-muted); }
  .dash-delta { display:inline-flex; align-items:center; gap:6px; margin-top:8px; padding:3px 8px; border-radius:999px; font-size:10.5px; font-weight:700; letter-spacing:.01em; }
  .dash-delta.up { background:var(--c-success-soft); color:var(--c-success); }
  .dash-delta.down { background:var(--c-danger-soft); color:var(--c-danger); }
  .dash-delta em { font-style:normal; font-weight:500; color:var(--c-muted); }
  .dash-kpi.accent .dash-delta { background:rgba(255,255,255,.16); color:#fff; }
  .dash-kpi.accent .dash-delta em { color:#c8e8dc; }
  .dash-kpi.accent .dash-kpi-sub { color:#c8e8dc; }
  .dash-3 { display:grid; grid-template-columns: minmax(0,1.5fr) minmax(260px,.85fr) minmax(260px,.85fr); gap:16px; margin-bottom:16px; align-items:start; }
  @media (max-width:1180px) { .dash-3 { grid-template-columns:1fr; } }
  .dash-spark { padding:14px 18px 4px; overflow-x:auto; }
  .spark-svg { display:block; }
  .spark-scale { display:flex; justify-content:space-between; padding:6px 0 0; font-size:10px; color:var(--c-subtle); font-variant-numeric:tabular-nums; }
  .att-row { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 0; border-bottom:1px solid var(--c-border); font-size:13px; }
  .att-row:last-child { border-bottom:0; }
  .att-row a { font-weight:600; }
  .att-num { font-variant-numeric:tabular-nums; font-weight:700; }
  .att-chip { display:inline-flex; align-items:center; justify-content:center; min-width:24px; height:22px; padding:0 7px; border-radius:7px; background:var(--c-surface-2); font-size:11px; font-weight:700; color:var(--c-brand-dark); }
  .att-chip.warn { background:var(--c-warning-soft); color:var(--c-warning); }
  .dash-quick { display:flex; flex-wrap:wrap; gap:8px; padding:14px 18px 18px; }
</style>
<div class="dash-head">
  <div>
    <h2>Dashboard</h2>
    <span>Last <?= (int)$d['days'] ?> days · <?= (int)$attCount ?> item<?= $attCount === 1 ? '' : 's' ?> need<?= $attCount === 1 ? 's' : '' ?> attention</span>
  </div>
  <form method="get" class="dash-filter">
    <select class="select" name="days" aria-label="Report period">
      <option value="7"<?= $d['days']===7?' selected':'' ?>>7 days</option>
      <option value="30"<?= $d['days']===30?' selected':'' ?>>30 days</option>
      <option value="90"<?= $d['days']===90?' selected':'' ?>>90 days</option>
    </select>
    <button class="btn btn-primary btn-sm" type="submit">Apply</button>
  </form>
</div>
<div class="dash-kpi-grid">
  <?= $kpi('Revenue',Helpers::money((int)$m['total_revenue_cents']),'chart',true,'Today '.Helpers::money((int)$m['today_sales_cents']),$revenueDelta) ?>
  <?= $kpi('Visitors today',number_format((int)$traffic['today_visitors']),'users',false,number_format((int)$traffic['online_now']).' online now') ?>
  <?= $kpi('Orders',(string)(int)$m['total_orders'],'cart',false,(int)$m['pending_orders'].' to process',$ordersDelta) ?>
  <?= $conversionReady
      ? $kpi('Conversion',number_format((float)$conversion,2).'%','trending',false,number_format($windowOrders).' orders ÷ '.number_format($conversionBase).' visits in 30 days')
      : $kpi('Conversion','—','trending',false,'Needs more traffic data (25+ visits)') ?>
  <?= $kpi('Average order',Helpers::money((int)$m['average_order_value_cents']),'banknote') ?>
  <?= $kpi('Customers',(string)(int)$m['total_customers'],'users') ?>
  <?= $kpi('Low stock',(string)(int)$m['low_stock'],'package') ?>
  <?= $kpi('Tickets',(string)(int)$m['open_tickets'],'message') ?>
</div>

<div class="dash-3">
  <section class="card dash-chart-card">
    <div class="dash-panel-head"><h3>Sales trend</h3><span><?= (int)$d['days'] ?> days</span></div>
    <svg viewBox="0 0 <?= $w ?> <?= $h ?>" role="img" aria-label="Sales trend" preserveAspectRatio="none" style="width:100%;height:190px">
      <defs><linearGradient id="dashFill" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#14624f" stop-opacity=".18"/><stop offset="1" stop-color="#14624f" stop-opacity="0"/></linearGradient></defs>
      <line x1="0" y1="<?= $h ?>" x2="<?= $w ?>" y2="<?= $h ?>" stroke="var(--c-border)" stroke-width="1"/>
      <?php if ($area !== ''): ?><polygon points="<?= Helpers::e($area) ?>" fill="url(#dashFill)"/><?php endif; ?>
      <polyline fill="none" stroke="var(--c-brand)" stroke-width="3" stroke-linejoin="round" stroke-linecap="round" points="<?= Helpers::e($poly) ?>"/>
    </svg>
    <div class="dash-chart-foot"><span><?= Helpers::e((string)array_key_first($chart)) ?></span><span><?= Helpers::e((string)array_key_last($chart)) ?></span></div>
  </section>
  <section class="card">
    <div class="dash-panel-head"><h3>Storefront traffic</h3><a class="section-link" href="/admin/visitors">Visitors <?= icon('arrow-right',14) ?></a></div>
    <div class="dash-spark">
      <?php if ((int)$traffic['month_views'] > 0): ?>
        <svg class="spark-svg" viewBox="0 0 <?= $tW ?> <?= $tH + 14 ?>" width="100%" height="<?= $tH + 14 ?>" preserveAspectRatio="none" role="img" aria-label="Daily page views, last 30 days">
          <line x1="0" y1="<?= $tH ?>" x2="<?= $tW ?>" y2="<?= $tH ?>" stroke="var(--c-border)" stroke-width="1"></line>
          <line x1="0" y1="<?= (int)round($tH / 2) ?>" x2="<?= $tW ?>" y2="<?= (int)round($tH / 2) ?>" stroke="var(--c-border)" stroke-width="1" stroke-dasharray="3 5" opacity=".7"></line>
          <?= $tBars ?>
        </svg>
        <div class="spark-scale"><span><?= Helpers::e((string)array_key_first($traffic['series'])) ?></span><span>peak <?= (int)$tPeak ?> views/day</span><span>today</span></div>
      <?php elseif ($traffic['available']): ?>
        <p class="text-muted" style="font-size:12.5px;padding:14px 0">No page views yet — tracking starts with the next visit.</p>
      <?php else: ?>
        <p class="text-muted" style="font-size:12.5px;padding:14px 0">Traffic tracking needs a one-time database setup. <a class="text-brand" href="/admin/visitors">Open Visitors →</a></p>
      <?php endif; ?>
    </div>
    <div style="padding:6px 18px 16px;display:grid;gap:6px;font-size:13px">
      <div class="row-between"><span class="text-muted">Views today</span><strong class="att-num"><?= number_format((int)$traffic['today_views']) ?></strong></div>
      <div class="row-between"><span class="text-muted">Visitors 30d</span><strong class="att-num"><?= number_format((int)$traffic['month_visitors']) ?></strong></div>
      <div class="row-between"><span class="text-muted">Online now</span><strong class="att-num"><?= (int)$traffic['online_now'] ?></strong></div>
    </div>
  </section>
  <section class="card">
    <div class="dash-panel-head"><h3>Needs attention</h3><span><?= (int)$attCount ?></span></div>
    <div style="padding:6px 18px 16px">
      <?php
      $rows = [
        ['Pending orders','/admin/orders',(int)$m['pending_orders'],(int)$m['pending_orders'] > 0],
        ['Out of stock','/admin/inventory',(int)$m['out_of_stock'],(int)$m['out_of_stock'] > 0],
        ['Low stock','/admin/inventory',(int)$m['low_stock'],(int)$m['low_stock'] > 0],
        ['Open tickets','/admin/tickets',(int)$m['open_tickets'],(int)$m['open_tickets'] > 0],
        ['Reviews to approve','/admin/reviews',(int)$m['pending_reviews'],(int)$m['pending_reviews'] > 0],
        ['Return requests','/admin/returns',(int)$m['open_returns'],(int)$m['open_returns'] > 0],
      ];
      foreach ($rows as [$label,$href,$count,$warn]): ?>
        <div class="att-row"><a href="<?= Helpers::e($href) ?>"><?= Helpers::e($label) ?></a><span class="att-chip<?= $warn ? ' warn' : '' ?>"><?= (int)$count ?></span></div>
      <?php endforeach; ?>
    </div>
  </section>
</div>

<div class="dash-3">
  <section class="card dash-list-card">
    <div class="dash-panel-head"><h3>Top products</h3><a class="section-link" href="/admin/reports">Reports <?= icon('arrow-right',14) ?></a></div>
    <div class="dash-list">
      <?php foreach (array_slice($d['top_products'],0,6) as $p): ?>
      <div class="dash-list-row"><div><strong><?= Helpers::e($p['name']) ?></strong><span><?= (int)$p['units'] ?> sold</span></div><strong><?= Helpers::money((int)$p['revenue']) ?></strong></div>
      <?php endforeach; ?>
      <?php if ($d['top_products'] === []): ?><div class="dash-empty">No sales yet</div><?php endif; ?>
    </div>
  </section>
  <section class="card">
    <div class="dash-panel-head"><h3>Restock soon</h3><a class="section-link" href="/admin/inventory">Inventory <?= icon('arrow-right',14) ?></a></div>
    <div style="padding:6px 18px 16px">
      <?php foreach ($att['low_stock'] as $p): ?>
        <div class="att-row"><span><?= Helpers::e($p['name']) ?></span><span class="att-chip<?= (int)$p['stock'] <= 0 ? ' warn' : '' ?>"><?= (int)$p['stock'] ?> left</span></div>
      <?php endforeach; ?>
      <?php if ($att['low_stock'] === []): ?><p class="text-muted" style="font-size:13px;padding:6px 0">Every active product is above its low-stock threshold.</p><?php endif; ?>
    </div>
  </section>
  <section class="card">
    <div class="dash-panel-head"><h3>What customers search</h3><a class="section-link" href="/admin/reports">Reports <?= icon('arrow-right',14) ?></a></div>
    <div style="padding:6px 18px 16px">
      <?php foreach (array_slice($d['search_stats'],0,6) as $s): ?>
        <div class="att-row"><span><?= Helpers::e((string)$s['query']) ?></span><span class="att-chip"><?= (int)$s['searches'] ?></span></div>
      <?php endforeach; ?>
      <?php if ($d['search_stats'] === []): ?><p class="text-muted" style="font-size:13px;padding:6px 0">No searches recorded in this period.</p><?php endif; ?>
    </div>
  </section>
</div>

<section class="card dash-orders" style="margin-bottom:16px">
  <div class="dash-panel-head"><h3>Recent orders</h3><a class="section-link" href="/admin/orders">View all <?= icon('arrow-right',14) ?></a></div>
  <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Payment</th><th>Total</th><th>Date</th></tr></thead><tbody>
  <?php foreach ($d['recent_orders'] as $o): ?>
    <tr><td class="cell-strong"><a href="/admin/orders/<?= rawurlencode($o['order_number']) ?>"><?= Helpers::e($o['order_number']) ?></a></td><td><?= Helpers::e($o['customer_name']) ?></td><td><?= admin_status($o) ?></td><td><?= admin_status($o,'payment_status') ?></td><td><?= Helpers::money((int)$o['total_cents']) ?></td><td><?= admin_date($o,'placed_at') ?></td></tr>
  <?php endforeach; ?>
  <?php if ($d['recent_orders'] === []): ?><tr><td colspan="6" class="dash-empty">No orders yet</td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<section class="card">
  <div class="dash-panel-head"><h3>Quick actions</h3><span>Jump straight in</span></div>
  <div class="dash-quick">
    <a class="btn btn-primary btn-sm" href="/admin/products/new"><?= icon('box',14) ?> Add product</a>
    <a class="btn btn-outline btn-sm" href="/admin/orders"><?= icon('cart',14) ?> Process orders</a>
    <a class="btn btn-outline btn-sm" href="/admin/coupons"><?= icon('tag',14) ?> New coupon</a>
    <a class="btn btn-outline btn-sm" href="/admin/banners"><?= icon('image',14) ?> Edit banners</a>
    <a class="btn btn-outline btn-sm" href="/admin/customers"><?= icon('users',14) ?> Customers</a>
    <a class="btn btn-outline btn-sm" href="/admin/settings"><?= icon('shield',14) ?> Settings</a>
  </div>
</section>
<?php admin_footer(); ?>
