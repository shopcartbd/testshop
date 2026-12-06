<?php
declare(strict_types=1);
/** Renders admin-managed homepage sections. */
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Core\Config;
require_once __DIR__ . '/components.php';

if (!function_exists('home_shop_bar')) {
    /**
     * Four facts a shopper wants before they start browsing: how long delivery
     * takes, how they can pay, where the money goes and how to reach a human.
     * Everything is read from the live settings, so it can never contradict the
     * checkout.
     */
    function home_shop_bar(): string
    {
        $zones = \AllStore\Services\DeliveryZoneService::publicSummary()['zones'] ?? [];
        $eta = static function (string $key) use ($zones): string {
            foreach ($zones as $z) {
                if ($z['key'] === $key) { return $z['eta_min'] . '–' . $z['eta_max'] . ' days'; }
            }
            return '';
        };
        $inside = $eta('dhaka_city');
        $outside = $eta('outside_dhaka');
        $cod = \AllStore\Core\Helpers::setting('cod_enabled', '0') === '1';
        $wallets = \AllStore\Services\ManualPayService::wallets();
        $walletLabel = $wallets === [] ? '' : implode(' / ', array_map(static fn ($w) => (string)$w['label'], $wallets));
        $phone = trim((string)\AllStore\Core\Helpers::setting('contact_phone', ''));

        $items = [];
        if ($inside !== '') {
            $items[] = ['truck', 'Nationwide delivery', 'Dhaka ' . $inside . ($outside !== '' ? ' · outside ' . $outside : '')];
        }
        if ($cod) {
            $items[] = ['banknote', 'Cash on delivery', 'Pay when the parcel arrives'];
        }
        if ($walletLabel !== '') {
            $items[] = ['credit-card', $walletLabel . ' payment', 'Send money, we verify the TrxID'];
        }
        if ($phone !== '') {
            $items[] = ['phone', 'Order by phone', $phone];
        }
        if ($items === []) { return ''; }

        $out = '<div class="shop-bar">';
        foreach (array_slice($items, 0, 4) as $it) {
            $out .= '<div class="shop-bar-item"><span class="shop-bar-ico">' . icon($it[0], 16) . '</span>'
                . '<span><strong>' . Helpers::e($it[1]) . '</strong><em>' . Helpers::e($it[2]) . '</em></span></div>';
        }
        return $out . '</div>';
    }
}

function render_home_section(array $s): string
{
    $key = $s['key'];
    $title = $s['title'];
    $sub = $s['subtitle'];
    $d = $s['data'];
    $cfg = $s['config'];
    $out = '<section class="section section-sm" data-section="' . Helpers::e($key) . '"><div class="container">';
    switch ($key) {
        case 'hero_slider':
            $banners = $d['banners'] ?? [];
            if ($banners === []) { return ''; }
            $b = $banners[0];
            // A shop banner, not a landing hero: one clear action, a short line of
            // copy, and enough left over that the first product row is visible on
            // a phone without scrolling.
            $out .= '<div class="hero">'
                . '<div class="hero-copy"><span class="eyebrow">' . icon('sparkles', 12) . ' ' . Helpers::e((string)Config::get('app.name')) . ' selection</span>'
                . '<h1>' . Helpers::e($b['title']) . '</h1><p>' . Helpers::e($b['subtitle']) . '</p>'
                . '<div class="hero-actions"><a class="btn btn-primary btn-lg" href="' . Helpers::e(Helpers::url($b['link_url'] ?: '/shop')) . '">Shop now ' . icon('arrow-right',17) . '</a>'
                . '<a class="hero-more" href="/new-arrivals">New arrivals ' . icon('arrow-right',14) . '</a></div>'
                . '</div><div class="hero-media"><img ' . Helpers::imgAttrs($b['image_url'], '(max-width: 900px) 100vw, 56vw', [640, 960, 1280, 1600], true) . ' alt="' . Helpers::e($b['title']) . '"></div>'
                . (count($banners) > 1 ? '<div class="hero-dots">' . implode('', array_map(static fn($i) => '<button type="button" class="' . ($i === 0 ? 'active' : '') . '" aria-label="Slide ' . ($i+1) . '"></button>', array_keys($banners))) . '</div>' : '')
                . '</div>';
            // Trust + delivery facts sit next to the banner, where a shopper looks
            // before deciding whether the shop is worth their phone number.
            $out .= home_shop_bar();
            break;
        case 'categories':
        case 'featured_categories':
            $out .= section_head($title ?: 'Shop by category', $sub, '/shop', 'All categories');
            $out .= '<div class="category-strip">' . implode('', array_map('category_tile', $d['categories'] ?? [])) . '</div>';
            break;
        case 'flash_sale':
            // Nothing to show (no live campaign, or every item sold out) — an
            // empty dark shell with four 00 boxes read as a broken widget.
            if (($d['products'] ?? []) === []) { return ''; }
            // The countdown only makes sense when a closing time is configured.
            $countdownAt = trim((string)($d['countdown'] ?? ''));
            $countdownHtml = $countdownAt === '' ? '' : '<div class="countdown" data-countdown="' . Helpers::e($countdownAt) . '">'
                . '<div class="cd-box"><strong data-cd>00</strong><span>Days</span></div><div class="cd-box"><strong data-cd>00</strong><span>Hrs</span></div>'
                . '<div class="cd-box"><strong data-cd>00</strong><span>Min</span></div><div class="cd-box"><strong data-cd>00</strong><span>Sec</span></div></div>';
            $out .= '<div class="flash-shell"><div class="section-head"><div><h2>' . Helpers::e($title ?: 'Flash sale') . '</h2><p>' . Helpers::e($sub) . '</p></div>'
                . '<div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">' . $countdownHtml
                . '<a class="section-link" style="color:#fff" href="/flash-sale">View all ' . icon('arrow-right',15) . '</a></div></div>'
                . product_grid($d['products'] ?? [], '4') . '</div>';
            break;
        case 'promo_banners':
            $banners = $d['banners'] ?? [];
            if ($banners === []) { return ''; }
            $out .= '<div class="promo-grid">';
            foreach ($banners as $i => $b) {
                $out .= '<a class="promo-card" href="' . Helpers::e(Helpers::url($b['link_url'] ?: '/deals')) . '"><img ' . Helpers::imgAttrs($b['image_url'], '(max-width: 900px) 100vw, 50vw', [640, 960, 1280]) . ' alt="' . Helpers::e($b['title']) . '"><span class="overlay"></span>'
                    . '<div class="content"><span class="eyebrow" style="color:#cfe6dc">' . Helpers::e($b['subtitle'] ?? '') . '</span><h3>' . Helpers::e($b['title']) . '</h3><p>' . Helpers::e($b['subtitle'] ?? '') . '</p><span class="btn btn-outline" style="border-color:#fff;color:#fff">Discover more</span></div></a>';
            }
            $out .= '</div>';
            break;
        case 'brands':
            $out .= section_head($title ?: 'Featured brands', $sub, '/brands', 'All brands');
            $out .= '<div class="brand-strip">' . implode('', array_map(static fn($b) => '<a class="brand-tile" href="' . Helpers::url('/brand/'.$b['slug']) . '">' . Helpers::e($b['name']) . '</a>', $d['brands'] ?? [])) . '</div>';
            break;
        case 'newsletter':
            // Newsletter is rendered in the shared footer to avoid duplication.
            return '';
        case 'recently_viewed':
            if (($d['products'] ?? []) === []) { return ''; }
            $out .= section_head($title ?: 'Recently viewed', $sub);
            $out .= product_grid($d['products'], '4');
            break;
        default:
            $links = ['best_sellers'=>'/best-sellers','new_arrivals'=>'/new-arrivals','trending'=>'/trending','deals'=>'/deals','recommended'=>'/shop','featured'=>'/shop','products'=>'/shop'];
            $out .= section_head($title ?: 'Selected for you', $sub, $links[$key] ?? '/shop');
            $out .= product_grid($d['products'] ?? [], '4');
            break;
    }
    return $out . '</div></section>';
}
