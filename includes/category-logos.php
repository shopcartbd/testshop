<?php
declare(strict_types=1);
/**
 * Category logos — one recognisable mark per top-level group.
 *
 * Why this file exists: the home page used to print one generic line icon per
 * category (shirt, heart, star, tag, box…), stored in `categories.icon`. Five of
 * the ten groups shared the same silhouette, so "Men's Winter" and "Men's
 * Products" looked identical at a glance and a shopper could not tell the
 * sections apart.
 *
 * The drawings are Phosphor Icons (https://phosphoricons.com, MIT licence), kept
 * inline as path data on their native 256×256 grid: no extra HTTP request, no
 * image weight on a slow mobile connection, and they stay crisp at any size.
 * Colour is applied by the tile (`--cat`), so the same markup works on the light
 * storefront and in dark mode.
 */

/** slug => [accent colour, icon name, svg inner markup] */
function category_logo_map(): array
{
    return [
        'mens-winter' => ['#14624f', 'hoodie', <<<'SVG'
<path d="M237.31,120.53,183,39.12A16,16,0,0,0,169.73,32H86.27A16,16,0,0,0,73,39.12L18.69,120.53a16,16,0,0,0-2.13,13.09L38,212.21A16,16,0,0,0,53.43,224H80a16,16,0,0,0,16-16V192h64v16a16,16,0,0,0,16,16h26.57A16,16,0,0,0,218,212.21l21.44-78.59A16,16,0,0,0,237.31,120.53ZM80,176V69l24,14.15V136a8,8,0,0,0,16,0V92.57l3.94,2.32a8,8,0,0,0,8.12,0L136,92.57V128a8,8,0,0,0,16,0V83.14L176,69V176ZM169.73,48l2.92,4.39L128,78.71,83.35,52.39,86.27,48ZM80,208H53.43L32,129.41l32-48V176a16,16,0,0,0,16,16Zm122.57,0H176V192a16,16,0,0,0,16-16V81.41l32,48Z"/>
SVG],
        'ladies-winter' => ['#b0557b', 'beanie', <<<'SVG'
<path d="M224,162.16V144a96.18,96.18,0,0,0-72.34-93,28,28,0,1,0-47.32,0A96.18,96.18,0,0,0,32,144v18.16A16,16,0,0,0,24,176v32a16,16,0,0,0,16,16H216a16,16,0,0,0,16-16V176A16,16,0,0,0,224,162.16ZM116,36a12,12,0,1,1,12,12A12,12,0,0,1,116,36Zm12,28a80.09,80.09,0,0,1,80,80v16H48V144A80.09,80.09,0,0,1,128,64Zm-8,112v32H80V176Zm16,0h40v32H136Zm-96,0H64v32H40Zm176,32H192V176h24v32Z"/>
SVG],
        'kids-winter' => ['#3f7fa8', 'snowflake', <<<'SVG'
<path d="M223.77,150.09a8,8,0,0,1-5.86,9.68l-24.64,6,6.46,24.11a8,8,0,0,1-5.66,9.8A8.25,8.25,0,0,1,192,200a8,8,0,0,1-7.72-5.93l-7.72-28.8L136,141.86v46.83l21.66,21.65a8,8,0,0,1-11.32,11.32L128,203.31l-18.34,18.35a8,8,0,0,1-11.32-11.32L120,188.69V141.86L79.45,165.27l-7.72,28.8A8,8,0,0,1,64,200a8.25,8.25,0,0,1-2.08-.27,8,8,0,0,1-5.66-9.8l6.46-24.11-24.64-6a8,8,0,0,1,3.82-15.54l29.45,7.23L112,128,71.36,104.54l-29.45,7.23A7.85,7.85,0,0,1,40,112a8,8,0,0,1-1.91-15.77l24.64-6L56.27,66.07a8,8,0,0,1,15.46-4.14l7.72,28.8L120,114.14V67.31L98.34,45.66a8,8,0,0,1,11.32-11.32L128,52.69l18.34-18.35a8,8,0,0,1,11.32,11.32L136,67.31v46.83l40.55-23.41,7.72-28.8a8,8,0,0,1,15.46,4.14l-6.46,24.11,24.64,6A8,8,0,0,1,216,112a7.85,7.85,0,0,1-1.91-.23l-29.45-7.23L144,128l40.64,23.46,29.45-7.23A8,8,0,0,1,223.77,150.09Z"/>
SVG],
        'mens-products' => ['#b8794c', 't-shirt', <<<'SVG'
<path d="M247.59,61.22,195.83,33A8,8,0,0,0,192,32H160a8,8,0,0,0-8,8,24,24,0,0,1-48,0,8,8,0,0,0-8-8H64a8,8,0,0,0-3.84,1L8.41,61.22A15.76,15.76,0,0,0,1.82,82.48l19.27,36.81A16.37,16.37,0,0,0,35.67,128H56v80a16,16,0,0,0,16,16H184a16,16,0,0,0,16-16V128h20.34a16.37,16.37,0,0,0,14.58-8.71l19.27-36.81A15.76,15.76,0,0,0,247.59,61.22ZM35.67,112a.62.62,0,0,1-.41-.13L16.09,75.26,56,53.48V112ZM184,208H72V48h16.8a40,40,0,0,0,78.38,0H184Zm36.75-96.14a.55.55,0,0,1-.41.14H200V53.48l39.92,21.78Z"/>
SVG],
        'womens-products' => ['#7d4a86', 'dress', <<<'SVG'
<path d="M214.7,209.7a1.89,1.89,0,0,0-.11-.25l-45.48-96.86,20.5-32.18a1.74,1.74,0,0,0,.11-.18,16,16,0,0,0,0-16.46c-.09-.16-.2-.32-.3-.47L168,32.7V8a8,8,0,0,0-16,0V32.42L146.74,39a24,24,0,0,1-37.48,0L104,32.42V8A8,8,0,0,0,88,8V32.7L66.58,63.3c-.1.15-.21.31-.3.47a16,16,0,0,0,0,16.46,1.74,1.74,0,0,0,.11.18l20.5,32.18L41.41,209.45a1.89,1.89,0,0,0-.11.25A16,16,0,0,0,56,232H200a16,16,0,0,0,14.71-22.3ZM80,72,96.43,48.57l.33.42a40,40,0,0,0,62.48,0l.33-.42L176,72l-20.38,32H100.39ZM56,216l45.07-96h53.84L200,216Z"/>
SVG],
        'kids-products' => ['#c08a1e', 'baby', <<<'SVG'
<path d="M92,140a12,12,0,1,1,12-12A12,12,0,0,1,92,140Zm72-24a12,12,0,1,0,12,12A12,12,0,0,0,164,116Zm-12.27,45.23a45,45,0,0,1-47.46,0,8,8,0,0,0-8.54,13.54,61,61,0,0,0,64.54,0,8,8,0,0,0-8.54-13.54ZM232,128A104,104,0,1,1,128,24,104.11,104.11,0,0,1,232,128Zm-16,0a88.11,88.11,0,0,0-84.09-87.91C120.32,56.38,120,71.88,120,72a8,8,0,0,0,16,0,8,8,0,0,1,16,0,24,24,0,0,1-48,0c0-.73.13-14.3,8.46-30.63A88,88,0,1,0,216,128Z"/>
SVG],
        'electronics-items' => ['#2f6f8f', 'headphones', <<<'SVG'
<path d="M201.89,54.66A103.43,103.43,0,0,0,128.79,24H128A104,104,0,0,0,24,128v56a24,24,0,0,0,24,24H64a24,24,0,0,0,24-24V144a24,24,0,0,0-24-24H40.36A88,88,0,0,1,128,40h.67a87.71,87.71,0,0,1,87,80H192a24,24,0,0,0-24,24v40a24,24,0,0,0,24,24h16a24,24,0,0,0,24-24V128A103.41,103.41,0,0,0,201.89,54.66ZM64,136a8,8,0,0,1,8,8v40a8,8,0,0,1-8,8H48a8,8,0,0,1-8-8V136Zm152,48a8,8,0,0,1-8,8H192a8,8,0,0,1-8-8V144a8,8,0,0,1,8-8h24Z"/>
SVG],
        'gift-items' => ['#b8503f', 'gift', <<<'SVG'
<path d="M216,72H180.92c.39-.33.79-.65,1.17-1A29.53,29.53,0,0,0,192,49.57,32.62,32.62,0,0,0,158.44,16,29.53,29.53,0,0,0,137,25.91a54.94,54.94,0,0,0-9,14.48,54.94,54.94,0,0,0-9-14.48A29.53,29.53,0,0,0,97.56,16,32.62,32.62,0,0,0,64,49.57,29.53,29.53,0,0,0,73.91,71c.38.33.78.65,1.17,1H40A16,16,0,0,0,24,88v32a16,16,0,0,0,16,16v64a16,16,0,0,0,16,16H200a16,16,0,0,0,16-16V136a16,16,0,0,0,16-16V88A16,16,0,0,0,216,72ZM149,36.51a13.69,13.69,0,0,1,10-4.5h.49A16.62,16.62,0,0,1,176,49.08a13.69,13.69,0,0,1-4.5,10c-9.49,8.4-25.24,11.36-35,12.4C137.7,60.89,141,45.5,149,36.51Zm-64.09.36A16.63,16.63,0,0,1,96.59,32h.49a13.69,13.69,0,0,1,10,4.5c8.39,9.48,11.35,25.2,12.39,34.92-9.72-1-25.44-4-34.92-12.39a13.69,13.69,0,0,1-4.5-10A16.6,16.6,0,0,1,84.87,36.87ZM40,88h80v32H40Zm16,48h64v64H56Zm144,64H136V136h64Zm16-80H136V88h80v32Z"/>
SVG],
        'jewelry-cosmetics' => ['#a8862f', 'diamond', <<<'SVG'
<path d="M235.33,116.72,139.28,20.66a16,16,0,0,0-22.56,0l-96,96.06a16,16,0,0,0,0,22.56l96.05,96.06h0a16,16,0,0,0,22.56,0l96.05-96.06a16,16,0,0,0,0-22.56ZM128,224h0L32,128,128,32,224,128Z"/>
SVG],
        'home-lifestyle' => ['#5d7c46', 'couch', <<<'SVG'
<path d="M240,106.17V72a16,16,0,0,0-16-16H32A16,16,0,0,0,16,72v34.17A16,16,0,0,0,8,120v48a16,16,0,0,0,16,16h8v16a8,8,0,0,0,16,0V184H208v16a8,8,0,0,0,16,0V184h8a16,16,0,0,0,16-16V120A16,16,0,0,0,240,106.17ZM224,104h-8a16,16,0,0,0-16,16v16H136V72h88ZM120,72v64H56V120a16,16,0,0,0-16-16H32V72Zm112,96H24V120H40v24a8,8,0,0,0,8,8H208a8,8,0,0,0,8-8V120h16Z"/>
SVG],
    ];
}

/**
 * Resolve a logo for a category: an exact slug first, then a keyword match over
 * the slug and its parent's slug (so new sub-categories inherit the right mark),
 * and finally nothing — the tile then falls back to the icon stored in the DB.
 */
function category_logo(string $slug, string $parentSlug = ''): array
{
    $map = category_logo_map();
    $slug = strtolower(trim($slug));
    if (isset($map[$slug])) { return $map[$slug]; }

    $hay = $slug . ' ' . strtolower($parentSlug);
    $rules = [
        'kids-winter'       => ['baby-winter', 'kids-winter', 'baby-overcoat', 'baby-hoodie', 'snowsuit'],
        'ladies-winter'     => ['ladies-winter', 'ladies-jacket', 'ladies-sweater', 'ladies-hoodie', 'ladies-sweatshirt', 'shawl', 'womens-winter', 'wool'],
        'mens-winter'       => ['mens-winter', 'mens-jacket', 'mens-hoodie', 'mens-sweater', 'overcoat', 'denim-padded', 'winter-couple', 'hoodie-jacket', 'hoodie'],
        'mens-products'     => ['mens-products', 'panjabi', 'shirt', 't-shirt', 'trousers', 'pants', 'polo', 'socks', 'mens-bag', 'shoes', 'men'],
        'womens-products'   => ['womens-products', 'saree', 'three-piece', 'two-piece', 'four-piece', 'burqa', 'hijab', 'gown', 'kurti', 'lehenga', 'night-dress', 'night-inner', 'western-dress', 'couple-dress', 'women', 'ladies'],
        'kids-products'     => ['kids-products', 'girls', 'boys', 'kids', 'baby-toys', 'baby-shoes', 'baby-care', 'baby', 'kids-bag'],
        'electronics-items' => ['electronics', 'mobile', 'power-bank', 'smart-watch', 'speaker', 'fan', 'trimmer', 'gadget', 'watch'],
        'gift-items'        => ['gift', 'combo'],
        'jewelry-cosmetics' => ['jewelry', 'cosmetic', 'skin-care', 'bangle', 'supplement'],
        'home-lifestyle'    => ['home', 'decoration', 'appliance', 'umbrella'],
    ];
    foreach ($rules as $key => $needles) {
        foreach ($needles as $n) {
            if ($n !== '' && str_contains($hay, $n)) { return $map[$key]; }
        }
    }
    return ['', '', ''];
}

/** The tile's logo as inline SVG ('' when the category has no logo yet). */
function category_logo_svg(string $slug, string $parentSlug = '', string $label = ''): string
{
    [, , $body] = category_logo($slug, $parentSlug);
    if ($body === '') { return ''; }
    return '<svg class="cat-logo-svg" viewBox="0 0 256 256" width="30" height="30" fill="currentColor" '
        . 'role="img" aria-label="'
        . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" focusable="false">'
        . $body . '</svg>';
}
