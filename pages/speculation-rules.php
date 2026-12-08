<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Response;

/**
 * Chrome's speculation-rules file, referenced by the `Speculation-Rules` response
 * header. Categories and products are prefetched a moment before the tap, which
 * is what makes a product page appear immediately on a slow phone instead of
 * leaving the previous page on screen while the new one downloads.
 * Prefetch only: pages are downloaded, never run, so no views are recorded twice.
 * The URL deliberately has no .json suffix: the edge configs refuse *.json paths.
 */
$rules = [
    'prefetch' => [[
        'source' => 'document',
        'where' => [
            'and' => [
                ['href_matches' => '/*'],
                ['not' => ['selector_matches' => 'a[href*="/logout"], a[href*="/admin"]']],
            ],
        ],
        'eagerness' => 'moderate',
    ]],
];
header('Content-Type: application/speculationrules+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
