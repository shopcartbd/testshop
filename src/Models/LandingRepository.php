<?php
declare(strict_types=1);
namespace AllStore\Models;

use AllStore\Core\AppException;
use AllStore\Core\Auth;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;
use AllStore\Services\ManualPayService;
use AllStore\Services\NotificationService;

/**
 * Product landing pages ("one link = one order page").
 *
 * Stored in the existing settings table as one JSON document per page plus a
 * small index of ids. That keeps the feature working on a database account that
 * may not be allowed to create tables (the production user is least-privilege),
 * and it keeps every landing page out of the CMS pages list.
 *
 * Keys: lp:<id>  → the page document,  lp_index → ordered list of ids.
 */
final class LandingRepository
{
    private const PREFIX = 'lp:';
    private const INDEX = 'lp_index';

    /** @return array<int,array> newest first */
    public static function all(): array
    {
        $ids = self::index();
        if ($ids === []) { return []; }
        $rows = Database::all(
            'SELECT key, value FROM settings WHERE key IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_map(static fn (string $id): string => self::PREFIX . $id, $ids)
        );
        $byKey = [];
        foreach ($rows as $row) { $byKey[(string)$row['key']] = (string)$row['value']; }
        $pages = [];
        foreach ($ids as $id) {
            $raw = $byKey[self::PREFIX . $id] ?? '';
            if ($raw === '') { continue; }
            $page = json_decode($raw, true);
            if (is_array($page) && !empty($page['id'])) { $pages[] = self::normalise($page); }
        }
        return $pages;
    }

    /** @return string[] */
    private static function index(): array
    {
        $raw = (string)Database::value('SELECT value FROM settings WHERE key=:k', ['k' => self::INDEX]);
        $ids = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($ids)) { return []; }
        return array_values(array_filter($ids, static fn ($id) => is_string($id) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $id) === 1));
    }

    private static function writeIndex(array $ids): void
    {
        Helpers::setSetting(self::INDEX, Helpers::json(array_values(array_unique($ids))), 'landing');
    }

    public static function find(string $id): ?array
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $id) !== 1) { return null; }
        $raw = (string)Database::value('SELECT value FROM settings WHERE key=:k', ['k' => self::PREFIX . $id]);
        if ($raw === '') { return null; }
        $page = json_decode($raw, true);
        return is_array($page) && !empty($page['id']) ? self::normalise($page) : null;
    }

    public static function findBySlug(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if (preg_match('/^[a-z0-9\-]{1,80}$/', $slug) !== 1) { return null; }
        foreach (self::all() as $page) {
            if ((string)$page['slug'] === $slug) { return $page; }
        }
        return null;
    }

    public static function slugTaken(string $slug, string $exceptId = ''): bool
    {
        foreach (self::all() as $page) {
            if ((string)$page['slug'] === $slug && (string)$page['id'] !== $exceptId) { return true; }
        }
        return false;
    }

    /** Create or update a landing page. Returns the stored document. */
    public static function save(array $in, string $id = ''): array
    {
        $existing = $id !== '' ? self::find($id) : null;
        if ($id !== '' && $existing === null) { throw new AppException('That landing page no longer exists.', 404); }

        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') { throw new AppException('Give the landing page a product name.', 422, ['title' => 'Required']); }

        $slug = strtolower(trim((string)($in['slug'] ?? '')));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '') { $slug = Helpers::slugify($title); }
        if ($slug === '') { $slug = 'offer'; }
        $slug = mb_substr($slug, 0, 80);
        if (self::slugTaken($slug, $existing['id'] ?? '')) {
            throw new AppException('That link name is already used by another landing page.', 409, ['slug' => 'Already used']);
        }

        $page = [
            'id' => $existing['id'] ?? Helpers::uuid(),
            'slug' => $slug,
            'title' => mb_substr($title, 0, 160),
            'badge' => mb_substr(trim((string)($in['badge'] ?? '')), 0, 60),
            'headline' => mb_substr(trim((string)($in['headline'] ?? '')), 0, 200),
            'subheadline' => mb_substr(trim((string)($in['subheadline'] ?? '')), 0, 300),
            'description' => mb_substr(trim((string)($in['description'] ?? '')), 0, 4000),
            'price_cents' => max(0, (int)($in['price_cents'] ?? 0)),
            'compare_cents' => max(0, (int)($in['compare_cents'] ?? 0)),
            'product_id' => preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', (string)($in['product_id'] ?? '')) === 1 ? (string)$in['product_id'] : '',
            'gallery' => self::cleanList($in['gallery'] ?? [], 6, 500),
            'features' => self::cleanList($in['features'] ?? [], 12, 160),
            'faq' => self::cleanFaq($in['faq'] ?? []),
            'delivery_note' => mb_substr(trim((string)($in['delivery_note'] ?? '')), 0, 200),
            'cta_label' => mb_substr(trim((string)($in['cta_label'] ?? '')) ?: 'অর্ডার করুন', 0, 40),
            'phone' => mb_substr(preg_replace('/[^\d\+\-\s]/', '', (string)($in['phone'] ?? '')) ?: '', 0, 24),
            'whatsapp' => mb_substr(preg_replace('/[^\d]/', '', (string)($in['whatsapp'] ?? '')) ?: '', 0, 20),
            'options_label' => mb_substr(trim((string)($in['options_label'] ?? '')), 0, 60),
            'options' => self::cleanList($in['options'] ?? [], 12, 40),
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'orders' => (int)($existing['orders'] ?? 0),
            'created_at' => $existing['created_at'] ?? Helpers::now(),
            'updated_at' => Helpers::now(),
        ];

        Helpers::setSetting(self::PREFIX . $page['id'], Helpers::json($page), 'landing');
        $ids = self::index();
        array_unshift($ids, $page['id']);
        self::writeIndex($ids);
        Logger::audit($existing ? 'landing.update' : 'landing.create', 'landing_pages', $page['id'], ['slug' => $slug]);
        return self::normalise($page);
    }

    public static function delete(string $id): void
    {
        if (self::find($id) === null) { return; }
        try {
            Database::delete('settings', 'key=:k', ['k' => self::PREFIX . $id]);
        } catch (\Throwable $e) {
            // The production database user is least-privilege and may not hold
            // DELETE on settings. A tombstone keeps the page out of every list
            // and out of findBySlug() without needing that privilege.
            try { Helpers::setSetting(self::PREFIX . $id, '{"__deleted":1}', 'landing'); } catch (\Throwable $e2) { Logger::log('error', 'landing.delete_failed'); }
        }
        self::writeIndex(array_values(array_filter(self::index(), static fn ($x) => $x !== $id)));
        Logger::audit('landing.delete', 'landing_pages', $id);
    }

    /** @param mixed $value @return string[] */
    private static function cleanList(mixed $value, int $max, int $len): array
    {
        if (is_string($value)) { $value = preg_split('/\r\n|\r|\n/', $value) ?: []; }
        if (!is_array($value)) { return []; }
        $out = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item === '') { continue; }
            $out[] = mb_substr($item, 0, $len);
            if (count($out) >= $max) { break; }
        }
        return $out;
    }

    /** FAQ textarea accepts "Question | Answer" lines. */
    private static function cleanFaq(mixed $value): array
    {
        $lines = is_string($value) ? (preg_split('/\r\n|\r|\n/', $value) ?: []) : (array)$value;
        $out = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line === '') { continue; }
            $parts = array_map('trim', explode('|', $line, 2));
            if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') { continue; }
            $out[] = ['q' => mb_substr($parts[0], 0, 160), 'a' => mb_substr($parts[1], 0, 500)];
            if (count($out) >= 10) { break; }
        }
        return $out;
    }

    /** Fill defaults so templates never have to guard every key. */
    public static function normalise(array $page): array
    {
        $defaults = [
            'id' => '', 'slug' => '', 'title' => '', 'badge' => '', 'headline' => '', 'subheadline' => '',
            'description' => '', 'price_cents' => 0, 'compare_cents' => 0, 'product_id' => '',
            'gallery' => [], 'features' => [], 'faq' => [], 'delivery_note' => '', 'cta_label' => 'অর্ডার করুন',
            'phone' => '', 'whatsapp' => '', 'options_label' => '', 'options' => [],
            'is_active' => 1, 'orders' => 0, 'created_at' => '', 'updated_at' => '',
        ];
        $page = array_merge($defaults, $page);
        foreach (['gallery', 'features', 'faq', 'options'] as $list) {
            if (!is_array($page[$list])) { $page[$list] = []; }
        }
        $page['images'] = array_values(array_filter(array_map('strval', $page['gallery'])));
        $page['cover'] = $page['images'][0] ?? '';
        $page['discount_percent'] = ($page['compare_cents'] > $page['price_cents'] && $page['compare_cents'] > 0)
            ? (int)round((($page['compare_cents'] - $page['price_cents']) / $page['compare_cents']) * 100)
            : 0;
        $page['public_url'] = '/lp/' . $page['slug'];
        return $page;
    }

    /**
     * Absolute link to hand to a customer. Falls back to the request host when
     * the configured app URL is still a local development address, so a copied
     * link never says "localhost".
     */
    public static function shareUrl(array $page): string
    {
        $base = rtrim((string)\AllStore\Core\Config::get('app.url'), '/');
        if ($base === '' || preg_match('#//(localhost|127\.0\.0\.1|\[::1\])#i', $base) === 1) {
            $host = (string)($_SERVER['HTTP_HOST'] ?? '');
            if ($host !== '' && preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host) === 1) {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $base = $scheme . '://' . $host;
            }
        }
        return $base . $page['public_url'];
    }

    /**
     * Place an order straight from a landing page: no cart, one product line,
     * manual wallet payment (Nagad) that stays pending until an admin checks the
     * transfer — exactly like the storefront checkout does it.
     *
     * @return array{number:string,total_cents:int,order_id:string}
     */
    public static function placeOrder(array $page, array $in): array
    {
        $name = trim((string)($in['name'] ?? ''));
        $phone = preg_replace('/[^\d\+\-]/', '', (string)($in['phone'] ?? '')) ?? '';
        $address = trim((string)($in['address'] ?? ''));
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
        $qty = max(1, min(10, (int)($in['quantity'] ?? 1)));
        $option = mb_substr(trim((string)($in['option'] ?? '')), 0, 40);
        $trx = mb_substr(preg_replace('/[^\w]/', '', (string)($in['trx_id'] ?? '')) ?? '', 0, 40);

        $errors = [];
        if (mb_strlen($name) < 2) { $errors['name'] = 'আপনার নাম লিখুন'; }
        if (preg_match('/^01[3-9]\d{8}$/', str_replace(['+', ' ', '-'], '', $phone)) !== 1) { $errors['phone'] = '১১ ডিজিটের সঠিক মোবাইল নম্বর দিন'; }
        if (mb_strlen($address) < 8) { $errors['address'] = 'সম্পূর্ণ ঠিকানা লিখুন'; }
        if ($page['options'] !== [] && $option === '') { $errors['option'] = 'একটা অপশন বেছে নিন'; }
        if ($errors !== []) { throw new AppException('Please check the highlighted fields.', 422, $errors); }

        $unit = (int)$page['price_cents'];
        if ($unit <= 0) { throw new AppException('This landing page has no price yet.', 409); }
        $subtotal = $unit * $qty;
        $shipping = 0; // delivery charge is confirmed by the shop after the order is placed
        $total = $subtotal + $shipping;

        $product = null;
        if ($page['product_id'] !== '') {
            $product = Database::first("SELECT id, name, sku, stock, image_url FROM products WHERE id=:i AND deleted_at IS NULL", ['i' => $page['product_id']]);
            if ($product && (int)$product['stock'] < $qty) {
                throw new AppException((int)$product['stock'] > 0 ? 'Only ' . (int)$product['stock'] . ' left in stock.' : 'This item just went out of stock.', 409);
            }
        }

        $orderId = Helpers::uuid();
        $orderNumber = Helpers::orderNumber();
        $now = Helpers::now();
        $lineName = $page['title'] . ($option !== '' ? ' — ' . $option : '');
        $image = (string)($page['cover'] ?: ($product['image_url'] ?? ''));
        $sku = (string)($product['sku'] ?? ('LP-' . strtoupper(substr($page['slug'], 0, 12))));

        Database::tx(static function () use ($page, $orderId, $orderNumber, $now, $unit, $subtotal, $shipping, $total, $qty, $lineName, $image, $sku, $product, $option, $trx, $name, $phone, $address, $note): void {
            if ($product) {
                $newStock = (int)$product['stock'] - $qty;
                Database::exec('UPDATE products SET stock=:s, sold_count=COALESCE(sold_count,0)+:q, updated_at=:t WHERE id=:i AND stock>=:q2',
                    ['s' => $newStock, 'q' => $qty, 't' => Helpers::now(), 'i' => $product['id'], 'q2' => $qty]);
                Database::insert('stock_movements', [
                    'id' => Helpers::uuid(), 'product_id' => $product['id'], 'variant_id' => '',
                    'movement_type' => 'order', 'quantity_change' => -$qty, 'quantity_after' => $newStock,
                    'reference_type' => 'order', 'reference_id' => $orderId, 'note' => 'Landing page order ' . $orderNumber,
                    'created_by' => null, 'created_at' => Helpers::now(),
                ]);
                $fresh = Database::first('SELECT name, low_stock_threshold FROM products WHERE id=:i', ['i' => $product['id']]);
                if ($fresh && $newStock <= (int)$fresh['low_stock_threshold']) {
                    NotificationService::lowStock((string)$fresh['name'], (string)$product['id']);
                }
            }

            Database::insert('orders', [
                'id' => $orderId, 'order_number' => $orderNumber, 'user_id' => Auth::id(),
                'guest_email' => null, 'status' => 'pending', 'payment_status' => 'pending',
                'payment_method' => 'nagad', 'shipping_method' => 'standard',
                'subtotal_cents' => $subtotal, 'discount_cents' => 0, 'shipping_cents' => $shipping,
                'tax_cents' => 0, 'total_cents' => $total, 'coupon_id' => null, 'coupon_code' => null,
                'currency' => (string)\AllStore\Core\Config::get('app.currency'),
                'customer_email' => 'landing@' . (string)(parse_url((string)\AllStore\Core\Config::get('app.url'), PHP_URL_HOST) ?: 'allstore.local'),
                'customer_phone' => $phone, 'customer_name' => $name,
                'shipping_address' => $address, 'billing_address' => $address,
                'customer_note' => ($note !== '' ? $note . ' · ' : '') . 'Landing page: ' . $page['slug'],
                'idempotency_key' => null, 'ip_address' => Request::ip(), 'user_agent' => Request::ua(),
                'placed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            Database::insert('order_items', [
                'id' => Helpers::uuid(), 'order_id' => $orderId,
                'product_id' => (string)($product['id'] ?? ('landing:' . $page['id'])), 'variant_id' => '',
                'name' => mb_substr($lineName, 0, 200), 'sku' => $sku, 'image_url' => $image,
                'options' => Helpers::json([
                    '__landing_id' => $page['id'], '__landing_slug' => $page['slug'],
                    'Option' => $option,
                ]),
                'unit_price_cents' => $unit, 'quantity' => $qty, 'discount_cents' => 0, 'tax_cents' => 0,
                'total_cents' => $subtotal, 'created_at' => $now,
            ]);

            Database::insert('order_status_history', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'from_status' => null,
                'to_status' => 'pending', 'note' => 'Landing page order', 'changed_by' => null, 'created_at' => $now,
            ]);

            $wallet = ManualPayService::all();
            Database::insert('payments', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'provider' => 'nagad', 'method' => 'nagad',
                'status' => 'pending', 'amount_cents' => $total,
                'currency' => (string)\AllStore\Core\Config::get('app.currency'),
                'transaction_ref' => $trx !== '' ? $trx : null,
                'payload' => Helpers::json([
                    'kind' => 'full', 'wallet' => 'nagad',
                    'sender_number' => $phone, 'expected_total_cents' => $total,
                    'receive_number' => (string)($wallet['nagad_number'] ?? ''),
                    'source' => 'landing', 'submitted_at' => $now,
                ]),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            Database::insert('shipments', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'status' => 'pending',
                'estimated_delivery' => gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            Database::insert('invoices', [
                'id' => Helpers::uuid(), 'order_id' => $orderId, 'invoice_number' => 'INV-' . $orderNumber, 'created_at' => $now,
            ]);
            Database::insert('notifications', [
                'id' => Helpers::uuid(), 'user_id' => null, 'admin_only' => 1, 'type' => 'new_order',
                'title' => 'New landing order ' . $orderNumber,
                'body' => $name . ' · ' . $phone . ' · ' . Helpers::money($total),
                'data' => Helpers::json(['landing' => $page['slug']]), 'created_at' => $now,
            ]);
        });

        // Counter shown in the admin list; a single extra write per order.
        $page['orders'] = (int)$page['orders'] + 1;
        Helpers::setSetting(self::PREFIX . $page['id'], Helpers::json($page), 'landing');
        Logger::audit('landing.order', 'orders', $orderId, ['number' => $orderNumber, 'total_cents' => $total]);

        return ['number' => $orderNumber, 'total_cents' => $total, 'order_id' => $orderId];
    }
}
