<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Helpers;
use AllStore\Services\HomepageService;
use AllStore\Core\Config;
use AllStore\Core\Logger;
use AllStore\Models\CmsRepository;
require_once APP_ROOT . '/includes/home-sections.php';
$sections = HomepageService::resolve();
$page = [
    'title' => (string)Config::get('app.name') . ' — ' . Helpers::setting('store_tagline','Everything you need, thoughtfully curated'),
    'description' => Helpers::setting('store_tagline','A modern marketplace for considered everyday goods.'),
    'body_class' => 'page-home',
];
// A live flash campaign belongs on the first screen even when the homepage
// builder has no flash row configured — a countdown is the strongest reason to
// tap on a shop this size. Inserted once, right under the hero.
$keys = array_map(static fn(array $row): string => (string)$row['key'], $sections);
if (!in_array('flash_sale', $keys, true)) {
    try {
        $flashProducts = CmsRepository::flashProducts(4);
        $sale = CmsRepository::flashSale();
        if ($flashProducts !== []) {
            $flashRow = [
                'row' => ['section_key' => 'flash_sale'],
                'key' => 'flash_sale',
                'title' => 'Flash sale',
                'subtitle' => 'Limited-time prices — the clock is running',
                'config' => [],
                'data' => ['products' => $flashProducts, 'countdown' => $sale['ends_at'] ?? null],
            ];
            $at = in_array('hero_slider', $keys, true) ? 1 : 0;
            array_splice($sections, $at, 0, [$flashRow]);
        }
    } catch (Throwable $e) {
        Logger::exception($e);
    }
}
require APP_ROOT . '/includes/header.php';
foreach ($sections as $s) { echo render_home_section($s); }
require APP_ROOT . '/includes/footer.php';
