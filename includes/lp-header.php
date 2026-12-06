<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Config;
use AllStore\Core\Helpers;
use AllStore\Core\Request;

require_once APP_ROOT . '/includes/icons.php';

/**
 * Standalone header for product landing pages.
 *
 * A landing page must feel like its own shop, not like a page inside the store:
 * no menu to wander off into, no footer columns, no newsletter. Only the brand,
 * the phone number and one way back to the main site.
 */
$lpDoc = $lpPage ?? [];
$brandName = (string)Config::get('app.name', 'AllStore');
$logo = Helpers::safeMediaUrl((string)Helpers::setting('site_logo_url', ''));
$phone = (string)(($lpDoc['phone'] ?? '') !== '' ? $lpDoc['phone'] : Helpers::setting('contact_phone', ''));
$wa = preg_replace('/\D/', '', (string)(($lpDoc['whatsapp'] ?? '') !== '' ? $lpDoc['whatsapp'] : Helpers::setting('whatsapp_number', '')));
$pageTitle = (string)($lpMeta['title'] ?? $brandName);
$pageDesc = (string)($lpMeta['description'] ?? '');
$cover = (string)($lpMeta['image'] ?? '');
$canonical = rtrim((string)Config::get('app.url'), '/') . (string)($lpDoc['public_url'] ?? '/');
$landingCss = APP_ROOT . '/assets/css/landing.css';
$landingV = (string)(is_file($landingCss) ? filemtime($landingCss) : '1');
?>
<!doctype html>
<html lang="bn" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Helpers::e($pageTitle) ?></title>
<meta name="description" content="<?= Helpers::e(mb_substr($pageDesc, 0, 155)) ?>">
<link rel="canonical" href="<?= Helpers::e($canonical) ?>">
<meta property="og:type" content="product">
<meta property="og:title" content="<?= Helpers::e($pageTitle) ?>">
<meta property="og:description" content="<?= Helpers::e(mb_substr($pageDesc, 0, 155)) ?>">
<meta property="og:url" content="<?= Helpers::e($canonical) ?>">
<?php if ($cover !== ''): ?><meta property="og:image" content="<?= Helpers::e(Helpers::imageUrl($cover)) ?>"><?php endif; ?>
<meta name="theme-color" content="#0f6b4f">
<meta name="robots" content="noindex, follow">
<link rel="icon" href="/assets/img/favicon-32.png" sizes="32x32">
<link rel="stylesheet" href="/assets/css/tokens.css">
<link rel="stylesheet" href="/assets/css/landing.css?v=<?= Helpers::e($landingV) ?>">
<?php if (!empty($lpMeta['refresh'])): ?><meta http-equiv="refresh" content="<?= (int)($lpMeta['refresh_after'] ?? 6) ?>;url=<?= Helpers::e((string)$lpMeta['refresh']) ?>"><?php endif; ?>
<script type="application/ld+json"><?= Helpers::json($lpMeta['jsonld'] ?? []) ?></script>
</head>
<body class="lp-body">
<header class="lp-top">
  <div class="lp-wrap lp-top-inner">
    <a class="lp-brand" href="/" aria-label="<?= Helpers::e($brandName) ?>">
      <?php if ($logo !== ''): ?>
        <img src="<?= Helpers::e(Helpers::imageUrl($logo)) ?>" alt="" height="26">
      <?php else: ?>
        <span class="lp-brand-mark"><?= icon('layers', 18) ?></span>
      <?php endif; ?>
      <span class="lp-brand-name"><?= Helpers::e($brandName) ?></span>
    </a>
    <div class="lp-top-actions">
      <?php if ($wa !== ''): ?>
        <a class="lp-top-wa" href="https://wa.me/<?= Helpers::e($wa) ?>" target="_blank" rel="noopener"><?= icon('message', 15) ?> WhatsApp</a>
      <?php endif; ?>
      <?php if ($phone !== ''): ?>
        <a class="lp-top-phone" href="tel:<?= Helpers::e(preg_replace('/\s+/', '', $phone)) ?>"><?= icon('phone', 15) ?> <?= Helpers::e($phone) ?></a>
      <?php endif; ?>
      <a class="lp-top-link" href="/track"><?= icon('package', 14) ?> ট্র্যাক</a>
      <a class="lp-top-link" href="/">মূল সাইট</a>
    </div>
  </div>
</header>
<main id="lpMain">
