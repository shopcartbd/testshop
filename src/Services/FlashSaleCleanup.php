<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Models\CatalogRepository;

/**
 * Removes flash-sale-only products once their campaign is over.
 *
 * A product created inside the flash sale is invisible everywhere except that
 * sale, so when the timer runs out nobody could ever buy it again. This runs at
 * most once every five minutes (a single settings row holds the timestamp), so
 * the storefront pays almost nothing for it and an expired flash product never
 * lingers in the database.
 *
 * "Delete" means the same archive the admin panel uses: the row keeps its
 * history for past orders but it is gone from the shop, search, cart and the
 * sale.
 */
final class FlashSaleCleanup
{
    private const EVERY = 300;
    private static bool $ran = false;

    /** @return int number of products archived in this run */
    public static function run(bool $force = false): int
    {
        try {
            if (self::$ran && !$force) { return 0; }
            self::$ran = true;
            // The "when did this last run" marker lives in a local file, not in
            // the settings table: a settings write would invalidate every cached
            // page on the site once every five minutes.
            $marker = \AllStore\Core\Cache::enabled()
                ? \AllStore\Core\Cache::dir() . '/flash_cleanup_at'
                : sys_get_temp_dir() . '/allstore_flash_cleanup_at';
            $last = is_file($marker) ? (int)@file_get_contents($marker) : 0;
            if (!$force && $last > time() - self::EVERY) { return 0; }
            @file_put_contents($marker, (string)time());

            $now = Helpers::now();
            $ended = Database::all("SELECT id FROM flash_sales
                WHERE is_active=1 AND ends_at IS NOT NULL AND ends_at <= :n", ['n' => $now]);
            $removed = 0;
            foreach ($ended as $sale) {
                $sid = (string)$sale['id'];
                $products = Database::all("SELECT DISTINCT p.id FROM flash_sale_items fsi
                    JOIN products p ON p.id=fsi.product_id
                    WHERE fsi.flash_sale_id=:s AND p.deleted_at IS NULL
                      AND EXISTS (SELECT 1 FROM product_attribute_values fv JOIN attributes fa ON fa.id=fv.attribute_id
                        WHERE fv.product_id=p.id AND fa.slug='system-flash-only' AND fv.value_text='1')", ['s' => $sid]);
                foreach ($products as $row) {
                    $pid = (string)$row['id'];
                    // Keep it if another live campaign still sells it.
                    $otherLive = Database::first("SELECT 1 AS x FROM flash_sale_items fsi JOIN flash_sales fs ON fs.id=fsi.flash_sale_id
                        WHERE fsi.product_id=:p AND fs.id<>:s AND fs.is_active=1
                          AND (fs.starts_at IS NULL OR fs.starts_at <= :n) AND (fs.ends_at IS NULL OR fs.ends_at > :n2)", ['p' => $pid, 's' => $sid, 'n' => $now, 'n2' => $now]);
                    if ($otherLive) { continue; }
                    CatalogRepository::deleteProduct($pid);
                    $removed++;
                }
                Database::delete('flash_sale_items', 'flash_sale_id=:s', ['s' => $sid]);
                Logger::audit('system.flash_sale.cleaned', 'flash_sales', $sid, ['products_removed' => count($products)]);
            }
            return $removed;
        } catch (\Throwable $e) {
            // Never let housekeeping break a page.
            try { Logger::exception($e); } catch (\Throwable $ignored) {}
            return 0;
        }
    }
}
