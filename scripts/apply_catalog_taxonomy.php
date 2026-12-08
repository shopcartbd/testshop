<?php
declare(strict_types=1);
/**
 * Replaces the category tree with the shop's real catalogue.
 *
 * Usage:
 *   php scripts/apply_catalog_taxonomy.php            # apply
 *   php scripts/apply_catalog_taxonomy.php --dry-run  # show what would happen
 *
 * Rules
 *  - The tree comes from src/Data/CatalogTaxonomy.php (English name for the
 *    storefront, Bengali name for the admin panel).
 *  - Existing categories that are no longer in the catalogue are removed.
 *  - Products are never deleted: each one is moved to the closest new category
 *    (by name keywords) and only left without a category if nothing fits.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Data\CatalogTaxonomy;

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$dry = in_array('--dry-run', $argv ?? [], true);
$log = static function (string $line): void { fwrite(STDOUT, $line . "\n"); };

/* --------------------------------------------------------------- schema */
$hasBn = Database::hasColumn('categories', 'name_bn');
if (!$hasBn) {
    if ($dry) {
        $log('would add column categories.name_bn');
    } else {
        Database::run(Database::driver() === 'local'
            ? 'ALTER TABLE categories ADD COLUMN name_bn TEXT'
            : 'ALTER TABLE categories ADD COLUMN IF NOT EXISTS name_bn TEXT');
        $log('added column categories.name_bn');
        $hasBn = true;
    }
}

/* ------------------------------------------------------------- taxonomy */
$groups = CatalogTaxonomy::groups();
$wanted = []; // slug => ['name','name_bn','parent'=>null|slug,'icon','sort','depth']
$sort = 0;
foreach ($groups as $g) {
    $slug = Helpers::slugify($g['name']);
    $wanted[$slug] = ['name'=>$g['name'], 'name_bn'=>$g['name_bn'], 'parent'=>null, 'icon'=>$g['icon'], 'sort'=>$sort++, 'depth'=>0];
    $childSort = 0;
    foreach ($g['children'] as $child) {
        $cs = Helpers::slugify($child['name']);
        if (isset($wanted[$cs])) { $log('skip duplicate slug ' . $cs); continue; }
        $wanted[$cs] = ['name'=>$child['name'], 'name_bn'=>$child['name_bn'], 'parent'=>$slug, 'icon'=>$g['icon'], 'sort'=>$childSort++, 'depth'=>1];
    }
}
$log(count($wanted) . ' categories in the catalogue (' . count($groups) . ' groups)');

$existing = Database::all('SELECT id,name,slug,parent_id' . ($hasBn ? ',name_bn' : '') . ' FROM categories');
$bySlug = [];
foreach ($existing as $row) { $bySlug[$row['slug']] = $row; }

/* Keep products that already sit in a category which survives this run. */
$ids = [];        // slug => id
$toDrop = [];     // old rows that disappear
$now = Helpers::now();

foreach ($wanted as $slug => $def) {
    $row = $bySlug[$slug] ?? null;
    if ($row) {
        $ids[$slug] = $row['id'];
        if (!$dry) {
            Database::update('categories', [
                'name' => $def['name'], 'name_bn' => $def['name_bn'], 'icon' => $def['icon'],
                'sort_order' => $def['sort'], 'is_active' => 1, 'deleted_at' => null, 'updated_at' => $now,
            ], 'id=:id', ['id'=>$row['id']]);
        }
    } else {
        $ids[$slug] = Helpers::uuid();
        if (!$dry) {
            Database::insert('categories', [
                'id' => $ids[$slug], 'parent_id' => null, 'name' => $def['name'], 'name_bn' => $def['name_bn'],
                'slug' => $slug, 'description' => '', 'image_url' => '', 'icon' => $def['icon'], 'banner_url' => '',
                'seo_title' => $def['name'] . ' | AllStore', 'seo_description' => '', 'sort_order' => $def['sort'],
                'is_active' => 1, 'is_featured' => $def['depth'] === 0 ? 1 : 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
// parents second: rows exist now, so the tree links cleanly
foreach ($wanted as $slug => $def) {
    if ($def['parent'] === null || $dry) { continue; }
    Database::update('categories', ['parent_id' => $ids[$def['parent']]], 'id=:id', ['id'=>$ids[$slug]]);
}

foreach ($existing as $row) {
    if (!isset($wanted[$row['slug']])) { $toDrop[] = $row; }
}
$log(count($toDrop) . ' old categories to remove: ' . implode(', ', array_map(static fn(array $r): string => (string)$r['slug'], $toDrop)));

/* ------------------------------------------------------------- products */
$rules = [
    '/polo/i' => 'polo-t-shirt', '/panjabi/i' => 'panjabi', '/saree/i' => 'saree',
    '/burqa/i' => 'burqa', '/hijab|niqab/i' => 'hijab-niqab', '/three ?piece|3 ?piece/i' => 'three-piece',
    '/hoodie/i' => 'mens-hoodie', '/jacket/i' => 'mens-jacket', '/shawl/i' => 'shawl',
    '/sweater/i' => 'mens-sweater', '/trouser/i' => 'trousers', '/sock/i' => 'socks',
    '/watch/i' => 'mens-watch', '/power ?bank/i' => 'power-bank', '/trimmer/i' => 'trimmer',
    '/speaker/i' => 'speaker', '/fan\b/i' => 'fan', '/bag/i' => 'mens-bag', '/shoe|sneaker|runner/i' => 'shoes',
    '/t-?shirt|tee/i' => 't-shirt', '/shirt/i' => 'solid-shirt', '/dress|gown|kurti/i' => 'western-dress',
    '/jewel|bangle|churi/i' => 'jewelry', '/skin|cream|lotion|sunscreen|balm/i' => 'skin-care',
    '/toy/i' => 'baby-toys', '/supplement|vitamin/i' => 'food-supplement',
    '/umbrella/i' => 'umbrella', '/phone|tablet|mobile/i' => 'mobile-accessories',
    '/headphone|earbud|buds|laptop|keyboard|gadget/i' => 'other-gadgets',
    '/home|chair|table|lamp|cup|tumbler|coffee|decor/i' => 'home-decoration',
];
$oldSlugs = array_map(static fn(array $r): string => (string)$r['slug'], $toDrop);
$products = Database::all('SELECT id,name,category_id FROM products WHERE deleted_at IS NULL');
$moved = 0; $orphaned = 0;
$oldById = [];
foreach ($toDrop as $r) { $oldById[$r['id']] = $r; }

foreach ($products as $p) {
    $catId = (string)($p['category_id'] ?? '');
    $catSlug = '';
    foreach ($existing as $row) { if ($row['id'] === $catId) { $catSlug = (string)$row['slug']; break; } }
    if ($catSlug !== '' && isset($wanted[$catSlug])) { continue; }   // already valid
    $target = null;
    $hay = (string)$p['name'] . ' ' . ($oldById[$catId]['name'] ?? '');
    foreach ($rules as $re => $slug) {
        if (isset($ids[$slug]) && preg_match($re, $hay)) { $target = $ids[$slug]; break; }
    }
    if ($target === null && $catSlug !== '') {
        $fallback = ['electronics'=>'electronics-items', 'fashion-clothing'=>"mens-products",
            'home-living'=>'home-lifestyle', 'beauty-personal-care'=>'jewelry-cosmetics',
            'toys-games'=>'kids-products', 'sports-fitness'=>"mens-products",
            'books-stationery'=>'home-lifestyle', 'grocery-food'=>'home-lifestyle',
            'automotive-accessories'=>'electronics-items', 'pet-supplies'=>'home-lifestyle',
            'travel-outdoor'=>'home-lifestyle', 'other'=>'home-lifestyle'][$catSlug] ?? null;
        if ($fallback !== null && isset($ids[$fallback])) { $target = $ids[$fallback]; }
    }
    if ($target === null) {
        $orphaned++;
        $log('  no home for: ' . $p['name']);
        if (!$dry) { Database::update('products', ['category_id' => null], 'id=:id', ['id'=>$p['id']]); }
        continue;
    }
    $moved++;
    if (!$dry) { Database::update('products', ['category_id' => $target], 'id=:id', ['id'=>$p['id']]); }
}
$log($moved . ' products moved, ' . $orphaned . ' left without a category');

/* ---------------------------------------------------------------- clean */
if (!$dry) {
    Database::tx(static function () use ($toDrop, $ids): void {
        foreach ($toDrop as $row) {
            Database::delete('category_attributes', 'category_id=:c', ['c'=>$row['id']]);
            Database::run('UPDATE products SET category_id=NULL WHERE category_id=:c', ['c'=>$row['id']]);
            Database::delete('categories', 'id=:i', ['i'=>$row['id']]);
        }
    });
    // homepage shows the whole tree in one row
    foreach (Database::all('SELECT id,config FROM homepage_sections WHERE section_key=:k', ['k'=>'categories']) as $row) {
        $cfg = json_decode((string)($row['config'] ?? '{}'), true) ?: [];
        $cfg['limit'] = 12;
        Database::update('homepage_sections', ['config'=>json_encode($cfg), 'updated_at'=>Helpers::now()], 'id=:id', ['id'=>$row['id']]);
    }
    if (class_exists('\\AllStore\\Core\\Cache')) { \AllStore\Core\Cache::bump(); }
}

$log($dry ? 'dry run complete — nothing written' : 'done: ' . count($wanted) . ' categories live');
