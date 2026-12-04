<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
require_once __DIR__ . '/_common.php';
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Models\CatalogRepository;
api_method('GET'); api_rate('products',120,60);
$f = [
 'q'=>Request::str('q','',120), 'category'=>Request::slug('category'), 'brand'=>Request::slug('brand'),
 'min_price'=>Request::int('min_price',0,0,1000000000), 'max_price'=>Request::int('max_price',0,0,1000000000),
 'rating'=>Request::int('rating',0,0,5), 'in_stock'=>Request::bool('in_stock'), 'on_sale'=>Request::bool('on_sale'),
 'featured'=>Request::bool('featured'), 'best_seller'=>Request::bool('best_seller'), 'new_arrival'=>Request::bool('new_arrival'),
 'trending'=>Request::bool('trending'), 'flash'=>Request::bool('flash'), 'sort'=>Request::str('sort','recommended',30),
 'page'=>Request::int('page',1,1,10000), 'per_page'=>Request::int('per_page',12,1,60),
];
$attrs = Request::input('attributes',[]);
$f['attributes'] = is_array($attrs) ? $attrs : [];
$r = CatalogRepository::listing($f);
// Attach the live flash price (when there is one) so cards appended by
// "Load more" quote the same number the server-rendered cards do.
$flashMap = \AllStore\Services\FlashPricing::all();
foreach ($r['items'] as &$row) {
    $flash = is_array($row) ? ($flashMap[(string)($row['id'] ?? '')] ?? null) : null;
    if ($flash !== null
        && (int)$flash['sale_price_cents'] > 0
        && (int)$flash['sale_price_cents'] < (int)($row['price_cents'] ?? 0)) {
        $row['sale_price_cents'] = (int)$flash['sale_price_cents'];
        $row['flash_ends_at'] = (string)$flash['flash_ends_at'];
    }
}
unset($row);
// Same option word the server-rendered cards use.
$variableIds = [];
foreach ($r['items'] as $row) {
    if (is_array($row) && (string)($row['product_type'] ?? '') === 'variable') { $variableIds[] = (string)$row['id']; }
}
if ($variableIds !== []) {
    $labels = CatalogRepository::variantLabels($variableIds);
    foreach ($r['items'] as &$row) {
        if (is_array($row) && isset($labels[(string)($row['id'] ?? '')])) { $row['variant_label'] = $labels[(string)$row['id']]; }
    }
    unset($row);
}
Response::ok('Products loaded.', [
 'items'=>api_safe_products($r['items']), 'total'=>$r['total'], 'page'=>$r['page'],
 'per_page'=>$r['per_page'], 'pages'=>$r['pages'], 'filters'=>$f,
]);
