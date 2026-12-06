<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Core\Request;
use AllStore\Core\Security;
use AllStore\Models\OrderRepository;
use AllStore\Services\ManualPayService;
require_once APP_ROOT . '/includes/components.php';

/**
 * Public order tracking: a shopper who ordered as a guest (landing page or
 * checkout) can find the order again with the order number or the phone they
 * used. No login is required — knowing the phone or the random order number is
 * the proof of ownership, so a phone-only lookup masks the private details.
 */
$raw = trim((string)(Request::str('q') ?: Request::str('number') ?: ''));
if ($raw === '' && isset($params['number'])) { $raw = trim((string)$params['number']); }
$orders = [];
$order = null;
$masked = false;
$notFound = false;
$digits = preg_replace('/\D/', '', $raw) ?? '';

if ($raw !== '') {
    $tooMany = !Security::rateLimit('track:' . Request::ip(), 25, 300, true);
    if ($tooMany) {
        $notFound = true;
    } elseif (preg_match('/^[A-Za-z]{2,4}-?\d{6,8}-?[A-Za-z0-9]{4,12}$/', $raw) === 1) {
        $candidate = OrderRepository::findByNumber(strtoupper($raw));
        if ($candidate === null) {
            // A pasted number without dashes still finds its order.
            $candidate = OrderRepository::findByNumber(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? ''));
        }
        if ($candidate !== null) { $order = $candidate; }
    }
    if ($order === null && strlen($digits) >= 11) {
        $tail = substr($digits, -10);
        $orders = \AllStore\Core\Database::all(
            "SELECT * FROM orders WHERE REPLACE(REPLACE(REPLACE(customer_phone,' ',''),'-',''),'+','') LIKE :t
             ORDER BY placed_at DESC LIMIT 6",
            ['t' => '%' . $tail]
        );
        $masked = true;
        if (count($orders) === 1) { $order = $orders[0]; }
    }
    if ($order === null && $orders === []) { $notFound = true; }
}

$page = [
    'title' => 'অর্ডার ট্র্যাক করুন · AllStore',
    'description' => 'অর্ডার নম্বর বা মোবাইল নম্বর দিয়ে আপনার অর্ডার কোথায় আছে দেখুন।',
    'body_class' => 'page-content',
];
require APP_ROOT . '/includes/header.php';

$statusSteps = [
    'pending' => ['অর্ডার হয়েছে', 'আমরা অর্ডারটি পেয়েছি'],
    'confirmed' => ['কনফার্ম হয়েছে', 'ফোনে কনফার্ম করা হয়েছে'],
    'processing' => ['প্রস্তুত হচ্ছে', 'প্যাকিং চলছে'],
    'packed' => ['প্যাক হয়েছে', 'কুরিয়ারে দেওয়ার জন্য প্রস্তুত'],
    'shipped' => ['পথে আছে', 'কুরিয়ারে দেওয়া হয়েছে'],
    'delivered' => ['ডেলিভারি হয়েছে', 'পণ্য পৌঁছে দেওয়া হয়েছে'],
];
$terminal = ['cancelled' => 'বাতিল হয়েছে', 'returned' => 'ফেরত এসেছে', 'refunded' => 'রিফান্ড হয়েছে'];

$maskName = static function (string $name): string {
    $name = trim($name);
    if ($name === '') { return ''; }
    $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $first = $chars[0] ?? '';
    return $first . str_repeat('•', max(2, min(6, count($chars) - 1)));
};
$maskLine = static function (string $text): string {
    $text = trim($text);
    if (mb_strlen($text) <= 6) { return str_repeat('•', 4); }
    return mb_substr($text, 0, 4) . '••••' . mb_substr($text, -2);
};
$money = static fn (int $c): string => Helpers::money($c);
?>
<section class="page-hero">
  <div class="container">
    <span class="eyebrow">AllStore</span>
    <h1>অর্ডার ট্র্যাক করুন</h1>
    <p class="text-muted" style="max-width:640px;margin-top:8px">অর্ডার নম্বর (যেমন AS-20261206-1A2B3C4D) অথবা যে মোবাইল নম্বর দিয়ে অর্ডার করেছিলেন সেটি দিন। লগইন লাগবে না।</p>
  </div>
</section>

<section class="section">
  <div class="container-narrow">
    <form class="card card-pad" method="get" action="/track" style="margin-bottom:22px">
      <label for="trackQ" style="display:block;font-weight:600;font-size:13px;margin-bottom:8px">অর্ডার নম্বর অথবা মোবাইল নম্বর</label>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <input class="input" id="trackQ" name="q" value="<?= Helpers::e($raw) ?>" placeholder="AS-20261206-1A2B3C4D অথবা 01XXXXXXXXX" style="flex:1;min-width:240px" autocomplete="off" required>
        <button class="btn btn-primary" type="submit"><?= icon('search', 15) ?> খুঁজুন</button>
      </div>
      <p class="text-subtle" style="font-size:12px;margin-top:10px">আপনার অর্ডার নম্বরটি অর্ডার করার পরেই স্ক্রিনে ও SMS-এ দেখানো হয়।</p>
    </form>

<?php if ($notFound): ?>
  <div class="card card-pad" style="border-color:#f0d6b4;background:#fff8ee">
    <h3 style="font-size:var(--fs-md);margin-bottom:6px"><?= icon('search', 16) ?> এই তথ্য দিয়ে কোনো অর্ডার পাওয়া যায়নি</h3>
    <p class="text-muted" style="font-size:13.5px;line-height:1.8">অর্ডার নম্বরটি হুবহু লিখুন, অথবা যে নম্বর দিয়ে অর্ডার করেছিলেন সেটি দিন (১১ ডিজিট)। খুব দ্রুত বারবার খুঁজলে কিছুক্ষণ অপেক্ষা করতে হতে পারে।</p>
    <a class="btn btn-outline btn-sm" href="/contact" style="margin-top:10px"><?= icon('message', 14) ?> আমাদের সাথে যোগাযোগ করুন</a>
  </div>
<?php endif; ?>

<?php if ($order !== null && empty($orders)): ?>
  <?php
  $status = (string)$order['status'];
  $addr = (array)Helpers::decode((string)($order['shipping_address'] ?? ''), []);
  $items = OrderRepository::items((string)$order['id']);
  $history = OrderRepository::history((string)$order['id']);
  $shipment = OrderRepository::shipment((string)$order['id']);
  $payment = OrderRepository::payment((string)$order['id']);
  $stepKeys = array_keys($statusSteps);
  $currentIdx = array_search($status, $stepKeys, true);
  $isTerminal = isset($terminal[$status]);
  ?>
  <div class="card card-pad" style="margin-bottom:18px">
    <div class="row-between wrap" style="gap:12px;align-items:flex-start">
      <div>
        <span class="text-subtle" style="font-size:12px;letter-spacing:.04em;text-transform:uppercase;font-weight:700">অর্ডার নম্বর</span>
        <h2 style="font-size:clamp(20px,3vw,26px);letter-spacing:.5px;margin-top:2px"><?= Helpers::e((string)$order['order_number']) ?></h2>
        <p class="text-muted" style="font-size:13px;margin-top:4px">অর্ডার করা হয়েছে <?= Helpers::e(Helpers::dateNice($order['placed_at'])) ?> · <?= Helpers::e(ManualPayService::methodLabel((string)$order['payment_method'])) ?></p>
      </div>
      <div style="text-align:right">
        <?= status_badge($status) ?>
        <div style="font-size:20px;font-weight:800;margin-top:8px"><?= Helpers::e($money((int)$order['total_cents'])) ?></div>
        <div class="text-subtle" style="font-size:12px">সর্বমোট</div>
      </div>
    </div>

    <?php if ($isTerminal): ?>
      <div class="card card-pad" style="margin-top:14px;background:#fff5f5;border-color:#f3d0d0">
        <strong><?= Helpers::e($terminal[$status]) ?></strong>
        <p class="text-muted" style="font-size:13px;margin-top:4px">এই অর্ডারটি আর চলমান নেই। বিস্তারিত জানতে আমাদের সাথে যোগাযোগ করুন।</p>
      </div>
    <?php else: ?>
      <div class="timeline" style="margin-top:18px">
        <?php $i = 0; foreach ($statusSteps as $key => $meta): ?>
          <div class="timeline-item <?= ($currentIdx !== false && $i <= $currentIdx) ? 'done' : '' ?>">
            <strong style="font-size:14px"><?= Helpers::e($meta[0]) ?></strong>
            <span class="text-subtle" style="font-size:12px;display:block"><?= Helpers::e($meta[1]) ?></span>
          </div>
        <?php $i++; endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($shipment): ?>
      <div style="margin-top:8px;padding:12px 14px;border-radius:12px;background:#f6faf8;border:1px dashed #cfe8dc;font-size:13px;line-height:1.9">
        <?= icon('package', 14) ?> কুরিয়ার: <strong><?= Helpers::e((string)($shipment['courier_name'] ?? 'শীঘ্রই দেওয়া হবে')) ?></strong>
        <?php if (!empty($shipment['tracking_number'])): ?>
          · ট্র্যাকিং নম্বর: <strong><?= Helpers::e((string)$shipment['tracking_number']) ?></strong>
        <?php endif; ?>
        <?php if (!empty($shipment['estimated_delivery'])): ?>
          <br>সম্ভাব্য ডেলিভারি: <strong><?= Helpers::e(Helpers::dateNice($shipment['estimated_delivery'])) ?></strong>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="form-grid" style="margin-bottom:18px">
    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:12px"><?= icon('box', 15) ?> পণ্য</h3>
      <?php foreach ($items as $it):
        $details = OrderRepository::itemDetails($it);
        $qty = (int)$it['quantity'];
      ?>
        <div class="order-row" style="align-items:flex-start;gap:10px;padding:9px 0;border-bottom:1px solid var(--c-border)">
          <img src="<?= Helpers::e((string)$details['image_url']) ?>" alt="" width="52" height="52" style="width:52px;height:52px;border-radius:10px;object-fit:cover;border:1px solid var(--c-border)" loading="lazy">
          <div style="flex:1;min-width:0">
            <strong style="font-size:13px;display:block"><?= Helpers::e((string)$it['name']) ?></strong>
            <span class="text-subtle" style="font-size:11.5px">পরিমাণ <?= $qty ?> · <?= Helpers::e($money((int)$it['unit_price_cents'])) ?> প্রতিটি</span>
          </div>
          <strong style="font-size:13px"><?= Helpers::e($money((int)$it['total_cents'])) ?></strong>
        </div>
      <?php endforeach; ?>
      <div style="margin-top:12px;font-size:13px">
        <div class="summary-line"><span>সাবটোটাল</span><strong><?= Helpers::e($money((int)$order['subtotal_cents'])) ?></strong></div>
        <div class="summary-line"><span>ডেলিভারি চার্জ</span><strong><?= ((int)$order['shipping_cents'] > 0) ? Helpers::e($money((int)$order['shipping_cents'])) : 'ফ্রি' ?></strong></div>
        <?php if ((int)$order['discount_cents'] > 0): ?>
          <div class="summary-line"><span>ডিসকাউন্ট</span><strong>−<?= Helpers::e($money((int)$order['discount_cents'])) ?></strong></div>
        <?php endif; ?>
        <div class="summary-line total"><span>সর্বমোট</span><strong><?= Helpers::e($money((int)$order['total_cents'])) ?></strong></div>
      </div>
    </div>

    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:12px"><?= icon('map-pin', 15) ?> ডেলিভারি তথ্য</h3>
      <p style="font-size:13px;line-height:1.9">
        <strong><?= Helpers::e((string)($addr['full_name'] ?? $order['customer_name'])) ?></strong><br>
        <?= Helpers::e((string)($addr['phone'] ?? $order['customer_phone'])) ?><br>
        <?= Helpers::e(implode(', ', array_unique(array_filter([
            trim((string)($addr['line1'] ?? '')), trim((string)($addr['area'] ?? '')),
            trim((string)($addr['district'] ?? '')), trim((string)($addr['division'] ?? '')),
        ], static fn ($v) => $v !== '')))) ?>
      </p>
      <div style="margin-top:12px;font-size:13px;line-height:1.9">
        <span class="text-subtle">পেমেন্ট: </span><?= Helpers::e(ManualPayService::methodLabel((string)$order['payment_method'])) ?><br>
        <span class="text-subtle">পেমেন্ট অবস্থা: </span><?= payment_badge($order, (string)($payment['status'] ?? '')) ?>
        <?php if ($payment && (int)$payment['amount_cents'] > 0): ?>
          <br><span class="text-subtle">অনলাইনে পাঠানো: </span><strong><?= Helpers::e($money((int)$payment['amount_cents'])) ?></strong>
        <?php endif; ?>
      </div>
      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-outline btn-sm" href="/contact"><?= icon('message', 13) ?> সাহায্য নিন</a>
        <a class="btn btn-ghost btn-sm" href="/track">আরেকটি অর্ডার খুঁজুন</a>
      </div>
    </div>
  </div>

  <?php if ($history !== []): ?>
    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:10px"><?= icon('clock', 15) ?> অর্ডার ইতিহাস</h3>
      <?php foreach (array_reverse($history) as $h): ?>
        <div class="order-row" style="padding:7px 0;align-items:center;gap:10px">
          <?= status_badge((string)$h['to_status']) ?>
          <span style="flex:1;font-size:13px"><?= Helpers::e((string)($h['note'] ?? '')) ?></span>
          <small class="text-subtle" style="font-size:11.5px"><?= Helpers::e(Helpers::dateNice($h['created_at'])) ?></small>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

<?php elseif ($orders !== []): ?>
  <div class="card card-pad" style="margin-bottom:14px;background:#f6faf8;border-color:#cfe8dc">
    <?= icon('shield', 15) ?> <strong style="font-size:13.5px">এই নম্বরে <?= count($orders) ?>টি অর্ডার পাওয়া গেছে</strong>
    <p class="text-muted" style="font-size:12.5px;margin-top:4px">নিরাপত্তার জন্য পুরো ঠিকানা ও নাম আংশিক দেখা যাচ্ছে। বিস্তারিত দেখতে অর্ডার নম্বরে ক্লিক করুন।</p>
  </div>
  <div class="card card-pad">
    <?php foreach ($orders as $o):
      $addr = (array)Helpers::decode((string)($o['shipping_address'] ?? ''), []);
    ?>
      <div class="order-row" style="align-items:center;gap:10px;padding:12px 0;border-bottom:1px solid var(--c-border)">
        <div style="flex:1;min-width:0">
          <a href="/track?number=<?= Helpers::e(rawurlencode((string)$o['order_number'])) ?>" style="font-weight:700;font-size:13.5px;letter-spacing:.3px"><?= Helpers::e((string)$o['order_number']) ?></a>
          <div class="text-subtle" style="font-size:11.5px;margin-top:2px">
            <?= Helpers::e(Helpers::dateNice($o['placed_at'])) ?> ·
            <?= Helpers::e($maskName((string)$o['customer_name'])) ?> ·
            <?= Helpers::e((string)($addr['area'] ?? $addr['city'] ?? '')) ?>
            <?= Helpers::e((string)($addr['district'] ?? '')) ?>
          </div>
        </div>
        <?= status_badge((string)$o['status']) ?>
        <strong style="font-size:13.5px;min-width:84px;text-align:right"><?= Helpers::e($money((int)$o['total_cents'])) ?></strong>
      </div>
    <?php endforeach; ?>
    <p class="text-subtle" style="font-size:12px;margin-top:12px">নম্বর দেখিয়ে অর্ডার শনাক্ত করা হচ্ছে — কেউ আপনার নম্বর জানলে অর্ডারের বিস্তারিত ঠিকানা দেখতে পাবে না।</p>
  </div>

<?php elseif ($raw === ''): ?>
  <div class="card card-pad" style="background:#f8fbfa">
    <h3 style="font-size:var(--fs-md);margin-bottom:8px"><?= icon('package', 16) ?> কিভাবে খুঁজবেন</h3>
    <ol style="font-size:13.5px;line-height:2;padding-left:20px;color:var(--c-text-muted)">
      <li>অর্ডার করার পর স্ক্রিনে যে অর্ডার নম্বর দেখেছেন সেটি লিখুন (AS- দিয়ে শুরু)।</li>
      <li>নম্বর না থাকলে যে মোবাইল নম্বর দিয়ে অর্ডার করেছেন সেটি দিন — ওই নম্বরের সব অর্ডার দেখাবে।</li>
      <li>সমস্যা হলে আমাদের হটলাইনে কল করুন, অর্ডার নম্বর বললেই হবে।</li>
    </ol>
  </div>
<?php endif; ?>
  </div>
</section>
<?php require APP_ROOT . '/includes/footer.php';
