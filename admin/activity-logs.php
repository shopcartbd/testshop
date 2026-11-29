<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Database;
use AllStore\Core\Session;
use AllStore\Core\Logger;
use AllStore\Core\AppException;
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('security.manage');
if (Request::isPost()) {
    Session::requireCsrf();
    try {
        $range = Request::str('range','',20);
        $deleted = 0;
        if ($range === 'all') {
            $deleted = Database::exec('DELETE FROM audit_logs');
        } elseif (in_array($range, ['30','90','180'], true)) {
            $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - ((int)$range) * 86400);
            $deleted = Database::exec('DELETE FROM audit_logs WHERE created_at < :c', ['c'=>$cutoff]);
        } else {
            throw new AppException('Choose which logs to clear.', 422);
        }
        Logger::audit('admin.audit_logs.cleared','audit_logs','',['range'=>$range,'deleted'=>$deleted]);
        Session::flash('success', $deleted . ' log entr' . ($deleted === 1 ? 'y' : 'ies') . ' cleared.');
    } catch (AppException $e) { Session::flash('error', $e->getMessage()); }
      catch (\Throwable $e) { Logger::exception($e); Session::flash('error','Logs could not be cleared.'); }
    Response::redirect(Request::path());
}
$q=Request::str('q','',80); $severity=Request::str('severity','',20); $where=['1=1']; $p=[];
if($q!=='') { $where[]='(LOWER(action) LIKE :q OR LOWER(COALESCE(entity,\'\')) LIKE :q2)'; $p['q']='%'.mb_strtolower($q).'%'; $p['q2']='%'.mb_strtolower($q).'%'; }
if(in_array($severity,['info','warning','error','critical'],true)) { $where[]='severity=:s'; $p['s']=$severity; }
$logs=Database::all('SELECT id,actor_email,action,entity,entity_id,severity,ip_address,created_at FROM audit_logs WHERE '.implode(' AND ',$where).' ORDER BY created_at DESC LIMIT 150',$p);
admin_header(['title'=>'Activity logs','subtitle'=>'Append-only administrative and security audit trail','active'=>'activity']);
echo '<form class="admin-toolbar" method="get"><input class="input" type="search" name="q" value="'.Helpers::e($q).'" placeholder="Action or entity…"><select class="select" name="severity"><option value="">All severities</option>';
foreach(['info','warning','error','critical'] as $s) echo '<option value="'.$s.'" '.($severity===$s?'selected':'').'>'.ucfirst($s).'</option>';
echo '</select><button class="btn btn-outline" type="submit">'.icon('search',15).'Filter</button></form>';
echo '<div class="admin-toolbar" style="gap:8px;flex-wrap:wrap"><span class="text-subtle" style="font-size:12px;align-self:center">Clear old activity:</span>'
    .'<form method="post" style="display:inline">'.Session::csrfField().'<input type="hidden" name="range" value="90"><button class="btn btn-outline btn-sm" type="submit" data-confirm="Delete activity log entries older than 90 days? This cannot be undone.">Older than 90 days</button></form>'
    .'<form method="post" style="display:inline">'.Session::csrfField().'<input type="hidden" name="range" value="30"><button class="btn btn-outline btn-sm" type="submit" data-confirm="Delete activity log entries older than 30 days? This cannot be undone.">Older than 30 days</button></form>'
    .'<form method="post" style="display:inline">'.Session::csrfField().'<input type="hidden" name="range" value="all"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete the entire activity log? This cannot be undone and removes the audit trail.">'.icon('trash',13).' Clear all logs</button></form></div>';
echo '<div class="card"><div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Action</th><th>Actor</th><th>Entity</th><th>Severity</th><th>IP</th><th>Date</th></tr></thead><tbody>';
foreach($logs as $l) echo '<tr><td class="cell-strong">'.Helpers::e($l['action']).'</td><td>'.Helpers::e($l['actor_email'] ?: 'System').'</td><td>'.Helpers::e($l['entity'] ?? '—').'<div class="text-subtle" style="font-size:11px">'.Helpers::e($l['entity_id'] ?? '').'</div></td><td>'.admin_status($l,'severity').'</td><td>'.Helpers::e($l['ip_address'] ?? '—').'</td><td>'.admin_date($l,'created_at').'</td></tr>';
echo '</tbody></table></div></div>';
admin_footer();
