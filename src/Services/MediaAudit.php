<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Database;
use Throwable;

/**
 * Where are the shop's images actually kept?
 *
 * The rule for this store is simple and must hold everywhere:
 *   • the picture file itself lives on Cloudinary,
 *   • the database (Supabase Postgres) only keeps the secure URL string.
 *
 * This class proves it by scanning every image column the storefront and the
 * admin write to, and reporting how many values are Cloudinary URLs, other
 * HTTPS URLs, bundled theme assets, or old local-disk paths that would 404 in
 * production (those need a re-upload). Nothing here writes to the database, so
 * it is safe to run from an admin screen.
 */
final class MediaAudit
{
    /** table => [label, columns...] */
    private const SOURCES = [
        'product_images'     => ['Product photos', ['url']],
        'product_variants'   => ['Size / variant photos', ['image_url']],
        'categories'         => ['Category images', ['image_url']],
        'brands'             => ['Brand logos', ['logo_url']],
        'banners'            => ['Banners', ['image_url', 'mobile_image_url']],
        'blogs'              => ['Blog covers', ['image_url']],
        'order_items'        => ['Order line photos (snapshot)', ['image_url']],
        'cart_items'         => ['Cart line photos', ['image_url']],
    ];

    private const SETTINGS_KEYS = ['site_logo_url', 'site_favicon_url', 'logo_url', 'favicon_url'];

    /**
     * @return array{
     *   cloudinary:int, https:int, theme:int, local:int, other:int, empty:int, total:int,
     *   rows:array<int,array{table:string,label:string,cloudinary:int,https:int,theme:int,local:int}>,
     *   local_samples:array<int,string>
     * }
     */
    public static function report(): array
    {
        $out = [
            'cloudinary' => 0, 'https' => 0, 'theme' => 0, 'local' => 0, 'other' => 0, 'empty' => 0, 'total' => 0,
            'rows' => [], 'local_samples' => [],
        ];
        foreach (self::SOURCES as $table => [$label, $columns]) {
            $counts = ['cloudinary'=>0, 'https'=>0, 'theme'=>0, 'local'=>0];
            foreach ($columns as $column) {
                try {
                    $values = Database::all('SELECT ' . $column . ' AS v FROM ' . $table);
                } catch (Throwable $e) {
                    continue;   // table or column not present in this deployment
                }
                foreach ($values as $row) {
                    $value = trim((string)($row['v'] ?? ''));
                    $kind = self::classify($value);
                    $out['total']++;
                    if ($kind === 'empty') { $out['empty']++; continue; }
                    if (isset($counts[$kind])) { $counts[$kind]++; }
                    else { $out['other']++; continue; }
                    $out[$kind]++;
                    if ($kind === 'local' && count($out['local_samples']) < 12) { $out['local_samples'][] = $value; }
                }
            }
            if (array_sum($counts) > 0) {
                $out['rows'][] = ['table'=>$table, 'label'=>$label] + $counts;
            }
        }
        // Logo / favicon live in settings as plain text values.
        try {
            $settings = Database::all('SELECT * FROM settings');
            foreach ($settings as $row) {
                $key = (string)($row['key'] ?? '');
                if (!in_array($key, self::SETTINGS_KEYS, true)) { continue; }
                $kind = self::classify(trim((string)($row['value'] ?? '')));
                $out['total']++;
                if ($kind === 'empty') { $out['empty']++; continue; }
                if (isset($out[$kind])) { $out[$kind]++; }
                if ($kind === 'local' && count($out['local_samples']) < 12) { $out['local_samples'][] = (string)($row['value'] ?? ''); }
            }
        } catch (Throwable $e) {
            // Older schema: settings may use different column names.
        }
        $out['affected_products'] = self::productsWithLocalImages();
        return $out;
    }

    /**
     * Products whose main photo is still a local-disk path. Those files only
     * exist on a development machine, so on the live server the card shows the
     * placeholder — the merchant needs to re-upload them (one tap each).
     *
     * @return array<int,array{id:string,name:string,slug:string,url:string}>
     */
    public static function productsWithLocalImages(int $limit = 30): array
    {
        try {
            $rows = Database::all("SELECT p.id, p.name, p.slug,
                    (SELECT pi.url FROM product_images pi WHERE pi.product_id=p.id ORDER BY pi.is_primary DESC, pi.sort_order ASC LIMIT 1) AS url
                FROM products p
                WHERE p.deleted_at IS NULL
                  AND EXISTS (SELECT 1 FROM product_images pi WHERE pi.product_id=p.id AND pi.url LIKE '/storage/uploads/%')
                ORDER BY p.updated_at DESC");
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id'=>(string)$row['id'], 'name'=>(string)$row['name'], 'slug'=>(string)$row['slug'], 'url'=>(string)($row['url'] ?? '')];
            if (count($out) >= $limit) { break; }
        }
        return $out;
    }

    /** cloudinary | https | theme | local | empty */
    public static function classify(string $value): string
    {
        if ($value === '') { return 'empty'; }
        if (str_starts_with($value, 'supabase-private:')) { return 'https'; }
        if (preg_match('#^https?://res\.cloudinary\.com/#i', $value) === 1) { return 'cloudinary'; }
        if (preg_match('#^https://#i', $value) === 1) { return 'https'; }
        if (str_starts_with($value, '/assets/')) { return 'theme'; }
        if (str_starts_with($value, '/storage/uploads/')) { return 'local'; }
        return 'other';
    }
}
