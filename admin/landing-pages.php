<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Session;
use AllStore\Models\LandingRepository;

require_once APP_ROOT . '/includes/admin-helpers.php';
require_once APP_ROOT . '/includes/admin-crud.php';
Auth::requireAdmin('cms.manage');

if (Request::isPost()) {
    Session::requireCsrf();
    $id = (string)Request::input('id', '');
    $op = (string)Request::input('op', '');
    try {
        if ($op === 'delete') {
            LandingRepository::delete($id);
            Session::flash('success', 'Landing page deleted.');
        } elseif ($op === 'duplicate') {
            $copy = LandingRepository::duplicate($id);
            Session::flash('success', $copy ? 'Copy created (paused) — edit it, then set it live.' : 'Could not copy.');
        } elseif ($op === 'toggle') {
            $page = LandingRepository::find($id);
            if ($page) {
                LandingRepository::save(array_merge($page, ['is_active' => (int)$page['is_active'] === 1 ? 0 : 1]), $id);
                Session::flash('success', 'Status updated.');
            }
        }
    } catch (\Throwable $e) {
        Session::flash('error', 'Could not complete that action.');
    }
    Response::redirect('/admin/landing-pages');
}

$pages = LandingRepository::all();

admin_header([
    'title' => 'Landing pages',
    'subtitle' => 'Create a one-page offer, get a link, send it to a customer',
    'active' => 'landing-pages',
]);

echo '<div class="card card-pad" style="margin-bottom:18px;display:flex;gap:14px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap">';
echo '<div style="max-width:640px"><h3 style="margin:0 0 6px;font-size:15px">How it works</h3>';
echo '<p class="text-muted" style="font-size:13px;line-height:1.7;margin:0">Each landing page gets its own share link. Send it to a customer and they see the photos, price and details, then order with name, phone and address — no account, no cart. Orders land straight in <b>Orders</b> (Nagad payment or cash on delivery).</p></div>';
echo '<div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-outline" href="' . Helpers::url('/admin/order-limits') . '">' . icon('shield', 15) . 'Order limits</a>'
    . '<a class="btn btn-primary" href="' . Helpers::url('/admin/landing-pages/new') . '">' . icon('plus', 16) . 'New landing page</a></div>';
echo '</div>';

if ($pages === []) {
    echo '<div class="card card-pad" style="text-align:center;padding:44px 20px">';
    echo '<div style="width:54px;height:54px;border-radius:50%;background:#eaf6f0;color:#0f7b4f;display:grid;place-items:center;margin:0 auto 12px">' . icon('external', 24) . '</div>';
    echo '<h3 style="margin:0 0 6px">No landing pages yet</h3>';
    echo '<p class="text-muted" style="font-size:13.5px;margin:0 0 16px">Build the first one — upload photos, set the price and details, done.</p>';
    echo '<a class="btn btn-primary" href="' . Helpers::url('/admin/landing-pages/new') . '">' . icon('plus', 16) . 'Create a landing page</a>';
    echo '</div>';
} else {
    echo '<div class="lp-admin-grid">';
    foreach ($pages as $p) {
        $url = LandingRepository::shareUrl($p);
        $active = (int)$p['is_active'] === 1;
        $expired = !empty($p['expired']);
        $statusLabel = !$active ? 'Paused' : ($expired ? 'Expired' : 'Live');
        $statusClass = !$active ? 'pill-muted' : ($expired ? 'pill-warn' : 'pill-ok');
        $expiryText = '';
        if ((string)$p['expires_at'] !== '') {
            if ($expired) {
                $expiryText = 'Expires: ' . Helpers::e(gmdate('d M Y, H:i', (int)$p['expires_ts'])) . ' UTC';
            } else {
                $leftHours = (int)ceil(((int)$p['expires_ts'] - time()) / 3600);
                $expiryText = $leftHours >= 24 ? floor($leftHours / 24) . 'd ' . ($leftHours % 24) . 'h left' : $leftHours . 'h left';
            }
        }
        echo '<article class="card lp-admin-card">';
        echo '<div class="lp-admin-thumb">';
        if ($p['cover'] !== '') {
            echo '<img src="' . Helpers::e(Helpers::imageUrl($p['cover'])) . '" alt="">';
        } else {
            echo '<span>' . icon('image', 26) . '</span>';
        }
        echo '</div>';
        echo '<div class="lp-admin-body">';
        echo '<div class="lp-admin-head"><strong>' . Helpers::e($p['title']) . '</strong>';
        echo '<span class="pill ' . $statusClass . '">' . $statusLabel . '</span></div>';
        echo '<p class="lp-admin-meta">' . Helpers::e(Helpers::money((int)$p['price_cents']));
        if ((int)$p['compare_cents'] > (int)$p['price_cents']) { echo ' <s>' . Helpers::e(Helpers::money((int)$p['compare_cents'])) . '</s>'; }
        echo ' · ' . (int)$p['orders'] . ' orders</p>';
        if ($expiryText !== '') { echo '<p class="lp-admin-expiry">' . icon('clock', 12) . ' ' . $expiryText . '</p>'; }
        echo '<div class="lp-admin-link"><code>' . Helpers::e($p['public_url']) . '</code>';
        echo '<button type="button" class="btn btn-sm btn-outline" data-copy="' . Helpers::e($url) . '">' . icon('copy', 13) . '<span>Copy link</span></button></div>';
        echo '<div class="lp-admin-actions">';
        echo '<a class="btn btn-sm btn-outline" href="' . Helpers::url('/admin/landing-pages/' . $p['id']) . '">' . icon('edit', 13) . 'Edit</a>';
        echo '<a class="btn btn-sm btn-outline" href="' . Helpers::e($p['public_url']) . '" target="_blank" rel="noopener">' . icon('external', 13) . 'View</a>';
        $share = 'https://wa.me/?text=' . rawurlencode($p['title'] . ' — ' . $url);
        echo '<a class="btn btn-sm btn-outline" href="' . Helpers::e($share) . '" target="_blank" rel="noopener">' . icon('message', 13) . 'Share</a>';
        echo '<form method="post" style="display:inline">' . Session::csrfField()
            . '<input type="hidden" name="id" value="' . Helpers::e($p['id']) . '">'
            . '<button class="btn btn-sm btn-outline" name="op" value="duplicate" type="submit">' . icon('copy', 13) . 'Duplicate</button></form>';
        echo '<form method="post" style="display:inline">' . Session::csrfField()
            . '<input type="hidden" name="id" value="' . Helpers::e($p['id']) . '">'
            . '<button class="btn btn-sm btn-outline" name="op" value="toggle" type="submit">' . ($active ? 'Pause' : 'Go live') . '</button></form>';
        echo '<form method="post" style="display:inline" data-confirm="Delete this landing page? Orders already placed are kept.">' . Session::csrfField()
            . '<input type="hidden" name="id" value="' . Helpers::e($p['id']) . '">'
            . '<button class="btn btn-sm btn-danger" name="op" value="delete" type="submit">' . icon('trash', 13) . '</button></form>';
        echo '</div></div></article>';
    }
    echo '</div>';
}

admin_footer();
