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
    Session::flash('success', 'অর্ডার লিমিট আপডেট হয়েছে।');
    Response::redirect('/admin/order-limits');
}

$limits = OrderGuard::limits();
$blockedPhone = (int)Database::value(
    "SELECT COUNT(*) FROM orders WHERE created_at >= :since",
    ['since' => gmdate('Y-m-d\TH:i:s\Z', time() - 24 * 3600)]
);

admin_header([
    'title' => 'Order limits',
    'subtitle' => 'একই নম্বর বা একই ডিভাইস থেকে বার বার অর্ডার আটকায়',
    'active' => 'order-limits',
]);

echo '<div class="alert alert-info" style="margin-bottom:16px">' . icon('shield', 16)
    . '<span>এই নিয়মগুলো <b>মূল সাইটের চেকআউট ও প্রতিটি ল্যান্ডিং পেজ — দুই জায়গাতেই</b> কাজ করে। '
    . 'নতুন কাস্টমার স্বাভাবিকভাবে অর্ডার করতে পারবে; শুধু একই নম্বর/ডিভাইস থেকে নির্দিষ্ট সংখ্যার বেশি অর্ডার ব্লক হবে। '
    . 'ব্লক হলে কাস্টমার বাংলায় মেসেজ দেখবে এবং আপনার নম্বরে ফোন/WhatsApp করার নির্দেশ পাবে।</span></div>';

echo '<form method="post">' . Session::csrfField();
echo '<div class="card card-pad" style="max-width:720px">';
echo '<h3 class="lp-admin-h">নিয়ম সেট করুন</h3>';

echo '<div class="field"><label for="l-phone-max">একই মোবাইল নম্বরে সর্বোচ্চ কতটি অর্ডার</label>';
echo '<input class="input" id="l-phone-max" name="phone_max" type="number" min="1" max="50" value="' . (int)$limits['phone_max'] . '">';
echo '<p class="field-hint">সুপারিশ: ২ — আসল কাস্টমার ঠিক থাকে, ফেক অর্ডার আটকায়</p></div>';

echo '<div class="field"><label for="l-phone-hours">কত ঘণ্টার মধ্যে হিসাব হবে</label>';
echo '<input class="input" id="l-phone-hours" name="phone_hours" type="number" min="1" max="720" value="' . (int)$limits['phone_hours'] . '">';
echo '<p class="field-hint">২৪ = গত এক দিনের মধ্যে</p></div>';

echo '<div class="field"><label for="l-same">একই পণ্য সর্বোচ্চ কতবার</label>';
echo '<input class="input" id="l-same" name="same_product_max" type="number" min="0" max="50" value="' . (int)$limits['same_product_max'] . '">';
echo '<p class="field-hint">১ = একই পণ্য একবারই। ভিন্ন পণ্য অর্ডারে বাধা নেই। ০ দিলে এই নিয়ম বন্ধ।</p></div>';

echo '<div class="field"><label for="l-ip">একই IP/ডিভাইস থেকে ঘণ্টায় সর্বোচ্চ অর্ডার</label>';
echo '<input class="input" id="l-ip" name="ip_hour_max" type="number" min="0" max="500" value="' . (int)$limits['ip_hour_max'] . '">';
echo '<p class="field-hint">০ দিলে এই নিয়ম বন্ধ। শেয়ার্ড নেটওয়ার্কে (অফিস/হোস্টেল) খুব কম রাখবেন না।</p></div>';

echo '<div class="field"><label for="l-sec">ফর্ম পূরণে ন্যূনতম সময় (সেকেন্ড)</label>';
echo '<input class="input" id="l-sec" name="min_seconds" type="number" min="0" max="120" value="' . (int)$limits['min_seconds'] . '">';
echo '<p class="field-hint">বট সাধারণত ১ সেকেন্ডেই ফর্ম সাবমিট করে। ৩ সেকেন্ড ভালো। ০ দিলে বন্ধ।</p></div>';

echo '<div class="lp-admin-submit"><button class="btn btn-primary" type="submit">' . icon('check', 16) . 'সেভ করুন</button>';
echo '<a class="btn btn-outline" href="' . Helpers::url('/admin/landing-pages') . '">ল্যান্ডিং পেজ</a></div>';
echo '</div></form>';

echo '<div class="card card-pad" style="max-width:720px;margin-top:16px"><h3 class="lp-admin-h">গত ২৪ ঘণ্টা</h3>';
echo '<div class="lp-admin-stats" style="margin:0">';
echo '<div><span>সর্বমোট অর্ডার</span><strong>' . $blockedPhone . '</strong></div>';
echo '<div><span>নম্বর লিমিট</span><strong>' . (int)$limits['phone_max'] . 'টি / ' . (int)$limits['phone_hours'] . ' ঘণ্টা</strong></div>';
echo '</div>';
echo '<p class="text-muted" style="font-size:12.5px;line-height:1.7;margin:12px 0 0">সন্দেহজনক কিছু দেখলে <a href="' . Helpers::url('/admin/orders') . '">Orders</a> থেকে বাতিল করুন — বাতিল অর্ডার লিমিটে গণনা হয় না।</p>';
echo '</div>';

admin_footer();
