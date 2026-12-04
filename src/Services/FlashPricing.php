<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Database;
use AllStore\Core\Helpers;
use Throwable;

/**
 * The single source of truth for "what does this product cost right now".
 *
 * Flash prices used to live only in the flash-sale queries, which meant the
 * storefront advertised ৳650 while the cart, checkout and the invoice charged
 * the regular ৳900. Every price reader (cart, checkout, product page) now asks
 * this class, so the price on the card, in the bag and on the order is the same
 * number. The map is built once per request and loaded lazily, and a campaign
 * that has ended or been switched off simply disappears from it.
 */
final class FlashPricing
{
    /** @var array<string,array{sale_price_cents:int,discount_percent:float,flash_sale_id:string,flash_sale_name:string,flash_ends_at:string}>|null */
    private static ?array $map = null;

    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        if (self::$map !== null) { return self::$map; }
        $now = Helpers::now();
        try {
            $rows = Database::all(
                "SELECT fsi.product_id, fsi.sale_price_cents, fsi.discount_percent,
                        fs.id AS flash_sale_id, fs.name AS flash_sale_name, fs.ends_at AS flash_ends_at
                   FROM flash_sale_items fsi
                   JOIN flash_sales fs ON fs.id = fsi.flash_sale_id
                  WHERE fs.is_active = 1
                    AND (fs.starts_at IS NULL OR fs.starts_at <= :now_a)
                    AND (fs.ends_at IS NULL OR fs.ends_at > :now_b)
                    AND fsi.sale_price_cents > 0
                  ORDER BY fsi.sort_order",
                ['now_a' => $now, 'now_b' => $now]
            );
        } catch (Throwable $e) {
            // A store without the flash tables must still be able to sell.
            return self::$map = [];
        }
        $map = [];
        foreach ($rows as $row) {
            $pid = (string)($row['product_id'] ?? '');
            $cents = (int)($row['sale_price_cents'] ?? 0);
            if ($pid === '' || $cents <= 0) { continue; }
            // Two live campaigns can mention the same product: the lower price wins.
            if (isset($map[$pid]) && (int)$map[$pid]['sale_price_cents'] <= $cents) { continue; }
            $map[$pid] = [
                'sale_price_cents' => $cents,
                'discount_percent' => (float)($row['discount_percent'] ?? 0),
                'flash_sale_id' => (string)($row['flash_sale_id'] ?? ''),
                'flash_sale_name' => (string)($row['flash_sale_name'] ?? ''),
                'flash_ends_at' => (string)($row['flash_ends_at'] ?? ''),
            ];
        }
        return self::$map = $map;
    }

    /** @return array<string,mixed>|null */
    public static function forProduct(string $productId): ?array
    {
        return self::all()[$productId] ?? null;
    }

    /**
     * The price a shopper actually pays for one unit: a live flash price beats
     * the catalogue price, but never a cheaper one (a size variant on clearance
     * must not be raised back up by the sale).
     */
    public static function effectiveCents(string $productId, int $catalogueCents): int
    {
        $flash = self::forProduct($productId);
        if ($flash === null) { return $catalogueCents; }
        $sale = (int)$flash['sale_price_cents'];
        return ($sale > 0 && $sale <= $catalogueCents) ? $sale : $catalogueCents;
    }

    /** Is this product part of a campaign that is live right now? */
    public static function isLive(string $productId): bool
    {
        return self::forProduct($productId) !== null;
    }

    /** Forget the request-scoped map (used after an admin change in tests). */
    public static function flush(): void
    {
        self::$map = null;
    }
}
