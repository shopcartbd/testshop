<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Config;
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
// Keep crawlers on canonical pages only: every extra URL they fetch boots the
// application and keeps a billed instance awake, and faceted URLs add nothing
// to search results.
echo "User-agent: *\n"
   . "Allow: /\n"
   . "Disallow: /admin/\n"
   . "Disallow: /account/\n"
   . "Disallow: /cart\n"
   . "Disallow: /checkout\n"
   . "Disallow: /api/\n"
   . "Disallow: /storage/\n"
   . "Disallow: /src/\n"
   . "Disallow: /database/\n"
   . "Disallow: /scripts/\n"
   . "Disallow: /tests/\n"
   . "Disallow: /search\n"
   . "Disallow: /wishlist\n"
   . "Disallow: /*?sort=\n"
   . "Disallow: /*?page=\n"
   . "Disallow: /*?min=\n"
   . "Disallow: /*?max=\n"
   . "Disallow: /*?attr_\n"
   . "Crawl-delay: 2\n";
echo 'Sitemap: ' . rtrim((string)Config::get('app.url'), '/') . "/sitemap.xml\n";
