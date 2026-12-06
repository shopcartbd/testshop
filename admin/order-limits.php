<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Session;
use AllStore\Services\OrderGuard;

require_once APP_ROOT . '/includes/admin-helpers.php';
Auth::requireAdmin('settings.manage');

if (Request::isPost()) {
    Session::requireCsrf();
    OrderGuard::save([
        'phone_hours' => Request::int('phone_hours', 24, 1, 720),
        'phone_max' => Request::int('phone_max', 2, 1, 50),
        'same_product_max' => Request::int('same_product_max', 1, 0, 50),
        'ip_hour_max' => Request::int('ip_hour_max', 5, 0, 500),
        'min_seconds' => Request::int('min_seconds', 3, 0, 120),
    ]);
    Logger::audit('admin.order_limits.updated', 'settings');
    Session::flash('success', 'Order limits updated.');
    Response::redirect('/admin/order-limits');
}

$limits = OrderGuard::limits();
$blockedPhone = (int)Database::value(
    "SELECT COUNT(*) FROM orders WHERE created_at >= :since",
    ['since' => gmdate('Y-m-d\TH:i:s\Z', time() - 24 * 3600)]
);

admin_header([
    'title' => 'Order limits',
    'subtitle' => 'Blocks repeat orders from the same number or device',
    'active' => 'order-limits',
]);

echo '<div class="alert alert-info" style="margin-bottom:16px">' . icon('shield', 16)
    . '<span>These rules apply <b>to main-site checkout and every landing page</b>. '
    . 'New customers can order normally; only orders above the limit from one number or device are blocked. '
    . 'A blocked customer sees a clear message and is told to call or WhatsApp your number.</span></div>';

echo '<form method="post">' . Session::csrfField();
echo '<div class="card card-pad" style="max-width:720px">';
echo '<h3 class="lp-admin-h">Set the rules</h3>';

echo '<div class="field"><label for="l-phone-max">Max orders per mobile number</label>';
echo '<input class="input" id="l-phone-max" name="phone_max" type="number" min="1" max="50" value="' . (int)$limits['phone_max'] . '">';
echo '<p class="field-hint">Recommended: 2 — real customers are unaffected, fake orders are blocked</p></div>';

echo '<div class="field"><label for="l-phone-hours">Counting window (hours)</label>';
echo '<input class="input" id="l-phone-hours" name="phone_hours" type="number" min="1" max="720" value="' . (int)$limits['phone_hours'] . '">';
echo '<p class="field-hint">24 = the last day</p></div>';

echo '<div class="field"><label for="l-same">Max times for the same product</label>';
echo '<input class="input" id="l-same" name="same_product_max" type="number" min="0" max="50" value="' . (int)$limits['same_product_max'] . '">';
echo '<p class="field-hint">1 = each product once. Other products are unaffected. 0 turns this rule off.</p></div>';

echo '<div class="field"><label for="l-ip">Max orders per IP/device per hour</label>';
echo '<input class="input" id="l-ip" name="ip_hour_max" type="number" min="0" max="500" value="' . (int)$limits['ip_hour_max'] . '">';
echo '<p class="field-hint">0 turns this rule off. Do not set it very low on shared networks (office/hostel).</p></div>';

echo '<div class="field"><label for="l-sec">Minimum form fill time (seconds)</label>';
echo '<input class="input" id="l-sec" name="min_seconds" type="number" min="0" max="120" value="' . (int)$limits['min_seconds'] . '">';
echo '<p class="field-hint">Bots usually submit in about a second. 3 seconds is good. 0 turns it off.</p></div>';

echo '<div class="lp-admin-submit"><button class="btn btn-primary" type="submit">' . icon('check', 16) . 'Save</button>';
echo '<a class="btn btn-outline" href="' . Helpers::url('/admin/landing-pages') . '">Landing pages</a></div>';
echo '</div></form>';

echo '<div class="card card-pad" style="max-width:720px;margin-top:16px"><h3 class="lp-admin-h">Last 24 hours</h3>';
echo '<div class="lp-admin-stats" style="margin:0">';
echo '<div><span>Total orders</span><strong>' . $blockedPhone . '</strong></div>';
echo '<div><span>Number limit</span><strong>' . (int)$limits['phone_max'] . ' / ' . (int)$limits['phone_hours'] . 'h</strong></div>';
echo '</div>';
echo '<p class="text-muted" style="font-size:12.5px;line-height:1.7;margin:12px 0 0">If something looks suspicious, cancel it from <a href="' . Helpers::url('/admin/orders') . '">Orders</a> — cancelled orders do not count toward the limits.</p>';
echo '</div>';

admin_footer();
