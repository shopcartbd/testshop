<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Config;
use AllStore\Core\Helpers;

$lpFooterDoc = $lpPage ?? [];
$brandName = (string)Config::get('app.name', 'AllStore');
$support = (string)Helpers::setting('contact_email', '');
$phone = (string)(($lpFooterDoc['phone'] ?? '') !== '' ? $lpFooterDoc['phone'] : Helpers::setting('contact_phone', ''));
$jsPath = APP_ROOT . '/assets/js/landing.js';
$jsV = (string)(is_file($jsPath) ? filemtime($jsPath) : '1');
?>
</main>

<footer class="lp-foot">
  <div class="lp-wrap">
    <div class="lp-foot-grid">
      <div>
        <div class="lp-foot-brand">
          <span class="lp-brand-mark"><?= icon('layers', 16) ?></span>
          <strong><?= Helpers::e($brandName) ?></strong>
        </div>
        <p class="lp-foot-note"><?= Helpers::e(Helpers::setting('footer_about', 'Trusted online store — nationwide delivery in Bangladesh.')) ?></p>
      </div>
      <div class="lp-foot-links">
        <a href="/terms">Terms</a>
        <a href="/return-refund-policy">Returns & refunds</a>
        <a href="/shipping-policy">Delivery policy</a>
        <a href="/privacy-policy">Privacy</a>
        <a href="/track">Track order</a>
        <a href="/contact">Contact</a>
      </div>
      <div class="lp-foot-help">
        <?php if ($phone !== ''): ?><a href="tel:<?= Helpers::e(preg_replace('/\s+/', '', $phone)) ?>"><?= icon('phone', 14) ?> <?= Helpers::e($phone) ?></a><?php endif; ?>
        <?php if ($support !== ''): ?><a href="mailto:<?= Helpers::e($support) ?>"><?= icon('mail', 14) ?> <?= Helpers::e($support) ?></a><?php endif; ?>
      </div>
    </div>
    <div class="lp-foot-bottom">
      <span>© <?= gmdate('Y') ?> <?= Helpers::e($brandName) ?>. All rights reserved.</span>
      <span class="lp-foot-pay">
        <?php foreach (['Cash on delivery', 'Nagad', 'Secure order'] as $badge): ?><span><?= Helpers::e($badge) ?></span><?php endforeach; ?>
      </span>
    </div>
  </div>
</footer>
<script src="/assets/js/landing.js?v=<?= Helpers::e($jsV) ?>" defer></script>
</body>
</html>
