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
    'title' => 'Track your order · AllStore',
    'description' => 'Track your order with the order number or the mobile number you ordered with.',
    'body_class' => 'page-content',
];
require APP_ROOT . '/includes/header.php';

$statusSteps = [
    'pending' => ['Order placed', 'We have received your order'],
    'confirmed' => ['Confirmed', 'Verified over the phone'],
    'processing' => ['Processing', 'Getting packed'],
    'packed' => ['Packed', 'Ready for the courier'],
    'shipped' => ['On the way', 'Handed to the courier'],
    'delivered' => ['Delivered', 'Parcel handed over'],
];
$terminal = ['cancelled' => 'Cancelled', 'returned' => 'Returned', 'refunded' => 'Refunded'];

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
    <h1>Track your order</h1>
    <p class="text-muted" style="max-width:640px;margin-top:8px">Enter your order number (for example AS-20261206-1A2B3C4D) or the mobile number you ordered with. No login needed.</p>
  </div>
</section>

<section class="section">
  <div class="container-narrow">
    <form class="card card-pad" method="get" action="/track" style="margin-bottom:22px">
      <label for="trackQ" style="display:block;font-weight:600;font-size:13px;margin-bottom:8px">Order number or mobile number</label>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <input class="input" id="trackQ" name="q" value="<?= Helpers::e($raw) ?>" placeholder="AS-20261206-1A2B3C4D or 01XXXXXXXXX" style="flex:1;min-width:240px" autocomplete="off" required>
        <button class="btn btn-primary" type="submit"><?= icon('search', 15) ?> Track</button>
      </div>
      <p class="text-subtle" style="font-size:12px;margin-top:10px">Your order number is shown right after you order and sent by SMS.</p>
    </form>

<?php if ($notFound): ?>
  <div class="card card-pad" style="border-color:#f0d6b4;background:#fff8ee">
    <h3 style="font-size:var(--fs-md);margin-bottom:6px"><?= icon('search', 16) ?> No order found with that information</h3>
    <p class="text-muted" style="font-size:13.5px;line-height:1.8">Check the order number, or enter the 11-digit mobile number you ordered with. Searching too often is rate limited.</p>
    <a class="btn btn-outline btn-sm" href="/contact" style="margin-top:10px"><?= icon('message', 14) ?> Contact us</a>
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
        <span class="text-subtle" style="font-size:12px;letter-spacing:.04em;text-transform:uppercase;font-weight:700">Order number</span>
        <h2 style="font-size:clamp(20px,3vw,26px);letter-spacing:.5px;margin-top:2px"><?= Helpers::e((string)$order['order_number']) ?></h2>
        <p class="text-muted" style="font-size:13px;margin-top:4px">Placed <?= Helpers::e(Helpers::dateNice($order['placed_at'])) ?> · <?= Helpers::e(ManualPayService::methodLabel((string)$order['payment_method'])) ?></p>
      </div>
      <div style="text-align:right">
        <?= status_badge($status) ?>
        <div style="font-size:20px;font-weight:800;margin-top:8px"><?= Helpers::e($money((int)$order['total_cents'])) ?></div>
        <div class="text-subtle" style="font-size:12px">Total</div>
      </div>
    </div>

    <?php if ($isTerminal): ?>
      <div class="card card-pad" style="margin-top:14px;background:#fff5f5;border-color:#f3d0d0">
        <strong><?= Helpers::e($terminal[$status]) ?></strong>
        <p class="text-muted" style="font-size:13px;margin-top:4px">This order is no longer active. Contact us for details.</p>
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
        <?= icon('package', 14) ?> Courier: <strong><?= Helpers::e((string)($shipment['courier_name'] ?? 'To be assigned')) ?></strong>
        <?php if (!empty($shipment['tracking_number'])): ?>
          · Tracking number: <strong><?= Helpers::e((string)$shipment['tracking_number']) ?></strong>
        <?php endif; ?>
        <?php if (!empty($shipment['estimated_delivery'])): ?>
          <br>Estimated delivery: <strong><?= Helpers::e(Helpers::dateNice($shipment['estimated_delivery'])) ?></strong>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="form-grid" style="margin-bottom:18px">
    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:12px"><?= icon('box', 15) ?> Items</h3>
      <?php foreach ($items as $it):
        $details = OrderRepository::itemDetails($it);
        $qty = (int)$it['quantity'];
      ?>
        <div class="order-row" style="align-items:flex-start;gap:10px;padding:9px 0;border-bottom:1px solid var(--c-border)">
          <img src="<?= Helpers::e((string)$details['image_url']) ?>" alt="" width="52" height="52" style="width:52px;height:52px;border-radius:10px;object-fit:cover;border:1px solid var(--c-border)" loading="lazy">
          <div style="flex:1;min-width:0">
            <strong style="font-size:13px;display:block"><?= Helpers::e((string)$it['name']) ?></strong>
            <span class="text-subtle" style="font-size:11.5px">Qty <?= $qty ?> · <?= Helpers::e($money((int)$it['unit_price_cents'])) ?> each</span>
          </div>
          <strong style="font-size:13px"><?= Helpers::e($money((int)$it['total_cents'])) ?></strong>
        </div>
      <?php endforeach; ?>
      <div style="margin-top:12px;font-size:13px">
        <div class="summary-line"><span>Subtotal</span><strong><?= Helpers::e($money((int)$order['subtotal_cents'])) ?></strong></div>
        <div class="summary-line"><span>Delivery</span><strong><?= ((int)$order['shipping_cents'] > 0) ? Helpers::e($money((int)$order['shipping_cents'])) : 'Free' ?></strong></div>
        <?php if ((int)$order['discount_cents'] > 0): ?>
          <div class="summary-line"><span>Discount</span><strong>−<?= Helpers::e($money((int)$order['discount_cents'])) ?></strong></div>
        <?php endif; ?>
        <div class="summary-line total"><span>Total</span><strong><?= Helpers::e($money((int)$order['total_cents'])) ?></strong></div>
      </div>
    </div>

    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:12px"><?= icon('map-pin', 15) ?> Delivery details</h3>
      <p style="font-size:13px;line-height:1.9">
        <strong><?= Helpers::e((string)($addr['full_name'] ?? $order['customer_name'])) ?></strong><br>
        <?= Helpers::e((string)($addr['phone'] ?? $order['customer_phone'])) ?><br>
        <?= Helpers::e(implode(', ', array_unique(array_filter([
            trim((string)($addr['line1'] ?? '')), trim((string)($addr['area'] ?? '')),
            trim((string)($addr['district'] ?? '')), trim((string)($addr['division'] ?? '')),
        ], static fn ($v) => $v !== '')))) ?>
      </p>
      <div style="margin-top:12px;font-size:13px;line-height:1.9">
        <span class="text-subtle">Payment: </span><?= Helpers::e(ManualPayService::methodLabel((string)$order['payment_method'])) ?><br>
        <span class="text-subtle">Payment status: </span><?= payment_badge($order, (string)($payment['status'] ?? '')) ?>
        <?php if ($payment && (int)$payment['amount_cents'] > 0): ?>
          <br><span class="text-subtle">Paid online: </span><strong><?= Helpers::e($money((int)$payment['amount_cents'])) ?></strong>
        <?php endif; ?>
      </div>
      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-outline btn-sm" href="/contact"><?= icon('message', 13) ?> Get help</a>
        <a class="btn btn-ghost btn-sm" href="/track">Look up another order</a>
      </div>
    </div>
  </div>

  <?php if ($history !== []): ?>
    <div class="card card-pad">
      <h3 style="font-size:var(--fs-md);margin-bottom:10px"><?= icon('clock', 15) ?> Order history</h3>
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
    <?= icon('shield', 15) ?> <strong style="font-size:13.5px">Found <?= count($orders) ?> order(s) on this number</strong>
    <p class="text-muted" style="font-size:12.5px;margin-top:4px">For privacy the name and street are partly hidden. Open an order number for the full detail.</p>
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
    <p class="text-subtle" style="font-size:12px;margin-top:12px">Lookups by phone stay masked — knowing your number does not expose your address.</p>
  </div>

<?php elseif ($raw === ''): ?>
  <div class="card card-pad" style="background:#f8fbfa">
    <h3 style="font-size:var(--fs-md);margin-bottom:8px"><?= icon('package', 16) ?> How to find your order</h3>
    <ol style="font-size:13.5px;line-height:2;padding-left:20px;color:var(--c-text-muted)">
      <li>Type the order number shown after checkout (it starts with AS-).</li>
      <li>No order number? Enter the mobile number you ordered with to see its orders.</li>
      <li>If anything is unclear, call our hotline with the order number.</li>
    </ol>
  </div>
<?php endif; ?>
  </div>
</section>
<?php require APP_ROOT . '/includes/footer.php';
