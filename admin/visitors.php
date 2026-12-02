<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Services\TrafficService;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('dashboard.view');
$days = Request::int('days', 14, 7, 90);
$t = TrafficService::summary($days);

$kpi = static function (string $label, string $value, string $iconName, string $sub = '', bool $accent = false): string {
    return '<div class="dash-kpi' . ($accent ? ' accent' : '') . '"><div class="dash-kpi-top"><span>' . Helpers::e($label) . '</span>'
        . '<span class="dash-icon">' . icon($iconName, 18) . '</span></div><strong>' . Helpers::e($value) . '</strong>'
        . ($sub !== '' ? '<span class="dash-kpi-sub">' . Helpers::e($sub) . '</span>' : '') . '</div>';
};

// Bars for the daily views chart (220px tall).
$series = $t['series'];
$views = array_map(static fn(array $row): int => (int)$row[0], array_values($series));
$visitors = array_map(static fn(array $row): int => (int)$row[1], array_values($series));
$peak = max(1, max($views));
$barW = 22; $gap = 8; $chartH = 150;
$chartW = max(320, count($views) * ($barW + $gap));
$bars = '';
$daysWithData = count(array_filter($views, static fn(int $v): bool => $v > 0));
$i = 0;
foreach ($views as $v) {
    $h = (int)round($v / $peak * $chartH);
    $x = $i * ($barW + $gap);
    $bars .= '<rect x="' . $x . '" y="' . ($chartH - max(2, $h)) . '" width="' . $barW . '" height="' . max(2, $h)
        . '" rx="5" fill="' . ($v > 0 ? 'var(--c-brand)' : 'var(--c-border)') . '" opacity="' . ($v > 0 ? '.9' : '.6') . '"><title>'
        . Helpers::e((string)array_keys($series)[$i]) . ': ' . $v . ' views · ' . $visitors[$i] . ' visitors</title></rect>';
    $i++;
}

admin_header(['title' => 'Visitors', 'subtitle' => 'Storefront traffic · no cookies, no personal data', 'active' => 'visitors']);
?>
<div class="dash-head">
  <div>
    <h2>Visitors</h2>
    <span>Every page view is counted on the server. IP addresses are stored only as a salted one-way hash; visitors sending “Do Not Track” are skipped.</span>
  </div>
  <form method="get" class="dash-filter">
    <select class="select" name="days" aria-label="Period">
      <?php foreach ([7, 14, 30, 90] as $d): ?>
        <option value="<?= $d ?>"<?= $t['days'] === $d ? ' selected' : '' ?>><?= $d ?> days</option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-primary btn-sm" type="submit">Apply</button>
  </form>
</div>

<?php if (!$t['available']): ?>
  <div class="card card-pad" style="margin-bottom:16px">
    <div class="row-between wrap" style="margin-bottom:8px">
      <h3 style="margin:0">One-time setup needed</h3>
      <span class="badge badge-warning">Not collecting yet</span>
    </div>
    <p class="text-muted" style="font-size:13px;margin-bottom:10px">
      The analytics table does not exist in the database yet. Nothing else is affected — the shop keeps working and no visitor data is being stored.
      Open <strong>Supabase → SQL Editor</strong> and run this once (safe to re-run):
    </p>
    <pre class="code-block" id="visitor_sql"><?= Helpers::e(TrafficService::SETUP_SQL) ?></pre>
    <button class="btn btn-outline btn-sm" type="button" data-copy="<?= Helpers::e(TrafficService::SETUP_SQL) ?>"><?= icon('copy', 14) ?> Copy SQL</button>
    <p class="field-hint" style="margin-top:10px">After running it, reload this page — numbers start from that moment.</p>
  </div>
<?php endif; ?>

<style>
  .dash-kpi-sub { display:block; margin-top:6px; font-size:11px; color:var(--c-muted); }
  .dash-kpi.accent .dash-kpi-sub { color:#c8e8dc; }
  .code-block { background:var(--c-surface-2); border:1px solid var(--c-border); border-radius:10px; padding:12px 14px; font-size:12px; line-height:1.55; overflow:auto; margin:0 0 10px; white-space:pre-wrap; }
  .traffic-chart { overflow-x:auto; padding:16px 18px 6px; }
  .traffic-legend { display:flex; gap:16px; font-size:11px; color:var(--c-muted); padding:0 18px 14px; }
  .traffic-legend i { display:inline-block; width:9px; height:9px; border-radius:3px; margin-right:5px; }
  .traffic-note { display:flex; align-items:center; gap:8px; margin:0 18px 14px; padding:10px 13px; border-radius:10px; background:var(--c-info-soft); color:#1b4ba8; font-size:12px; border:1px solid #d9e6ff; }
  .traffic-note svg { width:15px; height:15px; flex:0 0 auto; }
  .device-row { display:flex; align-items:center; gap:10px; padding:9px 0; border-bottom:1px solid var(--c-border); font-size:13px; }
  .device-row:last-child { border-bottom:0; }
  .device-bar { flex:1; height:7px; border-radius:6px; background:var(--c-surface-2); overflow:hidden; }
  .device-bar > span { display:block; height:100%; background:var(--c-brand); border-radius:6px; }
  .source-row { display:flex; justify-content:space-between; gap:10px; padding:8px 0; border-bottom:1px solid var(--c-border); font-size:13px; }
  .source-row:last-child { border-bottom:0; }
  .path-cell { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:11.5px; color:var(--c-muted); }
</style>

<div class="dash-kpi-grid">
  <?= $kpi('Visitors today', number_format($t['today_visitors']), 'users', number_format($t['today_views']) . ' page views', true) ?>
  <?= $kpi('Online now', number_format($t['online_now']), 'activity', 'active in the last 5 minutes') ?>
  <?= $kpi('Views today', number_format($t['today_views']), 'chart', ($t['change_pct'] >= 0 ? '+' : '') . $t['change_pct'] . '% vs yesterday') ?>
  <?= $kpi('7-day visitors', number_format($t['week_visitors']), 'users', number_format($t['week_views']) . ' page views') ?>
  <?= $kpi('30-day visitors', number_format($t['month_visitors']), 'users', number_format($t['month_views']) . ' page views') ?>
  <?= $kpi('Views 7d', number_format($t['week_views']), 'chart', number_format($t['week_visitors']) . ' visitors') ?>
  <?= $kpi('Yesterday', number_format($t['yesterday_views']), 'clock', 'page views')
      . $kpi('Pages per visitor', $t['week_visitors'] > 0 ? number_format($t['week_views'] / $t['week_visitors'], 1) : '0', 'sliders', '7-day average') ?>
</div>

<section class="card" style="margin-bottom:16px">
  <div class="dash-panel-head"><h3>Daily traffic</h3><span>Last <?= (int)$t['days'] ?> days</span></div>
  <div class="traffic-chart">
    <svg viewBox="0 0 <?= $chartW ?> <?= $chartH + 18 ?>" width="<?= $chartW ?>" height="<?= $chartH + 18 ?>" role="img" aria-label="Daily page views">
      <line x1="0" y1="<?= $chartH ?>" x2="<?= $chartW ?>" y2="<?= $chartH ?>" stroke="var(--c-border)"></line>
      <?= $bars ?>
    </svg>
  </div>
  <div class="traffic-legend">
    <span><i style="background:var(--c-brand)"></i>Page views (hover a bar for the exact numbers)</span>
    <span><?= Helpers::e((string)array_key_first($series)) ?> → <?= Helpers::e((string)array_key_last($series)) ?></span>
  </div>
  <?php if ($daysWithData < 3): ?>
  <p class="traffic-note"><?= icon('info', 14) ?><span>Traffic history is still building — <?= (int)$daysWithData ?> of <?= count($series) ?> days have data so far. The chart fills in as visitors arrive.</span></p>
  <?php endif; ?>
</section>

<div class="dash-panels">
  <section class="card dash-list-card">
    <div class="dash-panel-head"><h3>Most viewed pages</h3><span>Last 7 days</span></div>
    <div class="admin-table-wrap">
      <table class="admin-table">
        <thead><tr><th>Page</th><th>Views</th><th>Visitors</th></tr></thead>
        <tbody>
        <?php foreach ($t['top_pages'] as $p): ?>
          <tr>
            <td class="cell-strong"><?= Helpers::e($p['label']) ?><div class="path-cell"><?= Helpers::e($p['path']) ?></div></td>
            <td><?= number_format($p['views']) ?></td>
            <td><?= number_format($p['visitors']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if ($t['top_pages'] === []): ?><tr><td colspan="3" class="dash-empty">No traffic recorded yet</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
  <div style="display:grid;gap:16px">
    <section class="card card-pad">
      <div class="dash-panel-head" style="padding:0 0 12px;border-bottom:0"><h3>Devices</h3><span>7 days</span></div>
      <?php foreach ($t['devices'] as $d): ?>
        <div class="device-row">
          <span style="width:64px"><?= Helpers::e($d['device']) ?></span>
          <span class="device-bar"><span style="width:<?= max(2, (int)$d['pct']) ?>%"></span></span>
          <strong style="width:44px;text-align:right"><?= (int)$d['pct'] ?>%</strong>
        </div>
      <?php endforeach; ?>
      <?php if ($t['devices'] === []): ?><p class="text-muted" style="font-size:13px">No data yet.</p><?php endif; ?>
    </section>
    <section class="card card-pad">
      <div class="dash-panel-head" style="padding:0 0 12px;border-bottom:0"><h3>Where they came from</h3><span>30 days</span></div>
      <?php foreach ($t['referrers'] as $r): ?>
        <div class="source-row"><span><?= Helpers::e($r['host']) ?></span><strong><?= number_format($r['views']) ?></strong></div>
      <?php endforeach; ?>
      <?php if ($t['referrers'] === []): ?><p class="text-muted" style="font-size:13px">Direct visits only so far.</p><?php endif; ?>
    </section>
  </div>
</div>

<section class="card dash-orders">
  <div class="dash-panel-head"><h3>Recent visits</h3><span>Newest first</span></div>
  <div class="admin-table-wrap">
    <table class="admin-table">
      <thead><tr><th>When</th><th>Page</th><th>Device</th><th>Source</th></tr></thead>
      <tbody>
      <?php foreach ($t['recent'] as $v): ?>
        <tr>
          <td class="text-subtle" style="font-size:12px"><?= Helpers::e(substr($v['created_at'], 0, 10) === gmdate('Y-m-d') ? 'Today ' . substr($v['created_at'], 11, 5) : gmdate('j M', (int)strtotime($v['created_at'])) . ' · ' . substr($v['created_at'], 11, 5)) ?></td>
          <td class="cell-strong"><?= Helpers::e($v['label']) ?><div class="path-cell"><?= Helpers::e($v['path']) ?></div></td>
          <td><?= Helpers::e($v['device']) ?></td>
          <td><?= $v['referrer_host'] !== '' ? Helpers::e($v['referrer_host']) : '<span class="text-subtle">Direct</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($t['recent'] === []): ?><tr><td colspan="4" class="dash-empty">No visits recorded yet</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php admin_footer(); ?>
