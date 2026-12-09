<?php
declare(strict_types=1);
namespace AllStore\Services;

use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Security;
use AllStore\Core\Request;
use AllStore\Core\AppException;
use AllStore\Core\Logger;

final class ReviewService
{
    public static function submit(string $userId, array $in): string
    {
        if (!Security::rateLimit('review:' . $userId, 8, 3600)) { throw new AppException('Too many reviews. Please try again later.', 429); }
        $productId = (string)($in['product_id'] ?? '');
        $rating = (int)($in['rating'] ?? 0);
        $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 120);
        $body = mb_substr(trim((string)($in['body'] ?? '')), 0, 2000);
        if ($rating < 1 || $rating > 5 || mb_strlen($body) < 10) { throw new AppException('Choose a rating and write at least 10 characters.', 422); }
        if (!Database::first("SELECT id FROM products WHERE id=:p AND status='active' AND deleted_at IS NULL", ['p'=>$productId])) {
            throw new AppException('Product not found.', 404);
        }
        if (Database::first('SELECT id FROM reviews WHERE product_id=:p AND user_id=:u', ['p'=>$productId,'u'=>$userId])) {
            throw new AppException('You have already reviewed this product.', 409);
        }
        // Verified purchase only: a delivered order containing this product.
        $order = Database::first("SELECT o.id FROM orders o JOIN order_items oi ON oi.order_id=o.id
            WHERE o.user_id=:u AND o.status='delivered' AND oi.product_id=:p LIMIT 1", ['u'=>$userId,'p'=>$productId]);
        $verified = $order ? 1 : 0;
        $id = Helpers::uuid();
        Database::insert('reviews', ['id'=>$id,'product_id'=>$productId,'user_id'=>$userId,'order_id'=>$order['id'] ?? null,
            'rating'=>$rating,'title'=>$title,'body'=>$body,'image_urls'=>'[]','is_verified'=>$verified,
            'status'=>'pending','created_at'=>Helpers::now(),'updated_at'=>Helpers::now()]);
        Logger::audit('review.submitted','reviews',$id,['product_id'=>$productId,'verified'=>$verified]);
        return $id;
    }
    public static function moderate(string $id, string $status): void
    {
        if (!in_array($status, ['approved','rejected','pending'], true)) { throw new AppException('Invalid review status.', 422); }
        $r = Database::first('SELECT * FROM reviews WHERE id=:i', ['i'=>$id]);
        if (!$r) { throw new AppException('Review not found.', 404); }
        Database::update('reviews', ['status'=>$status,'updated_at'=>Helpers::now()], 'id=:i', ['i'=>$id]);
        self::recalculate((string)$r['product_id']);
        Logger::audit('review.moderated','reviews',$id,['status'=>$status]);
    }
    public static function reply(string $id, string $text): void
    {
        Database::update('reviews', ['admin_reply'=>mb_substr(trim($text),0,1000),'updated_at'=>Helpers::now()], 'id=:i', ['i'=>$id]);
        Logger::audit('review.replied','reviews',$id);
    }
    public static function recalculate(string $productId): void
    {
        if ($productId === '') { return; }
        $r = Database::first("SELECT COALESCE(AVG(rating),0) AS avg, COUNT(*) AS n FROM reviews WHERE product_id=:p AND status='approved'", ['p'=>$productId]);
        $count = (int)($r['n'] ?? 0);
        if ($count === 0) {
            // No approved review yet: keep the catalogue's own figure instead of
            // blanking a rating the shop put there on purpose.
            return;
        }
        Database::update('products', ['rating_avg'=>round((float)($r['avg'] ?? 0),2),'rating_count'=>$count,'updated_at'=>Helpers::now()], 'id=:i', ['i'=>$productId]);
    }

    /** Recalculate every product that has at least one approved review. */
    public static function recalculateAll(): int
    {
        $rows = Database::all("SELECT product_id, ROUND(AVG(rating),2) AS avg, COUNT(*) AS n FROM reviews WHERE status='approved' GROUP BY product_id");
        foreach ($rows as $r) {
            Database::update('products', ['rating_avg'=>(float)$r['avg'],'rating_count'=>(int)$r['n'],'updated_at'=>Helpers::now()], 'id=:i', ['i'=>(string)$r['product_id']]);
        }
        return count($rows);
    }

    /**
     * Reviewer profile for a review the shop adds on a customer's behalf. It is
     * archived (deleted_at set) so it never clutters the customer list, while the
     * review can still show the name the shop typed in.
     */
    public static function reviewerProfileId(string $name): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if ($name === '') { $name = 'Verified buyer'; }
        $name = mb_substr($name, 0, 80);
        $email = 'reviewer+' . substr(hash('sha256', mb_strtolower($name)), 0, 20) . '@reviews.allstore.local';
        $existing = Database::first('SELECT id FROM profiles WHERE email=:e', ['e'=>$email]);
        if ($existing) { return (string)$existing['id']; }
        $id = Helpers::uuid();
        $roleId = (string)(Database::value("SELECT id FROM roles WHERE slug='customer'") ?? '');
        Database::insert('profiles', [
            'id'=>$id,
            'email'=>$email,
            'password_hash'=>password_hash(Helpers::token(24), PASSWORD_DEFAULT),
            'full_name'=>$name,
            'role_id'=>$roleId !== '' ? $roleId : null,
            'status'=>'active',
            'email_verified'=>1,
            'created_at'=>Helpers::now(),
            'updated_at'=>Helpers::now(),
            'deleted_at'=>Helpers::now(),
        ]);
        return $id;
    }

    /** Review added from the admin panel: product, name and stars chosen there. */
    public static function createByAdmin(array $in): string
    {
        $productId = (string)($in['product_id'] ?? '');
        if (!Database::first('SELECT id FROM products WHERE id=:p AND deleted_at IS NULL', ['p'=>$productId])) {
            throw new AppException('Choose the product this review belongs to.', 422);
        }
        $rating = (int)($in['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) { throw new AppException('Choose a star rating from 1 to 5.', 422); }
        $name = mb_substr(trim((string)($in['reviewer'] ?? '')), 0, 80);
        $body = mb_substr(trim((string)($in['body'] ?? '')), 0, 2000);
        $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 120);
        $status = in_array((string)($in['status'] ?? ''), ['approved','pending','rejected'], true) ? (string)$in['status'] : 'approved';
        $userId = self::reviewerProfileId($name);
        $id = Helpers::uuid();
        Database::insert('reviews', ['id'=>$id,'product_id'=>$productId,'user_id'=>$userId,'order_id'=>null,
            'rating'=>$rating,'title'=>$title,'body'=>$body,'image_urls'=>'[]',
            'is_verified'=>!empty($in['is_verified']) ? 1 : 0,
            'status'=>$status,'admin_reply'=>mb_substr(trim((string)($in['admin_reply'] ?? '')), 0, 1000),
            'created_at'=>Helpers::now(),'updated_at'=>Helpers::now()]);
        self::recalculate($productId);
        Logger::audit('admin.review.created','reviews',$id,['product_id'=>$productId,'rating'=>$rating,'status'=>$status]);
        return $id;
    }

    /** Permanently remove a review and put the product's star rating back in sync. */
    public static function deleteReview(string $id): string
    {
        $r = Database::first('SELECT id, product_id FROM reviews WHERE id=:i', ['i'=>$id]);
        if (!$r) { throw new AppException('Review not found.', 404); }
        Database::delete('reviews', 'id=:i', ['i'=>$id]);
        $productId = (string)$r['product_id'];
        $left = (int)Database::value("SELECT COUNT(*) FROM reviews WHERE product_id=:p AND status='approved'", ['p'=>$productId]);
        if ($left === 0) {
            // The last published review is gone, so no stars should be left behind.
            Database::update('products', ['rating_avg'=>0,'rating_count'=>0,'updated_at'=>Helpers::now()], 'id=:i', ['i'=>$productId]);
        } else {
            self::recalculate($productId);
        }
        Logger::audit('admin.review.deleted','reviews',$id);
        return (string)$r['product_id'];
    }

    /** Update one review from the admin panel and refresh the product rating. */
    public static function updateByAdmin(string $id, array $in): void
    {
        $r = Database::first('SELECT * FROM reviews WHERE id=:i', ['i'=>$id]);
        if (!$r) { throw new AppException('Review not found.', 404); }
        $rating = (int)($in['rating'] ?? $r['rating']);
        if ($rating < 1 || $rating > 5) { throw new AppException('Choose a star rating from 1 to 5.', 422); }
        $status = in_array((string)($in['status'] ?? ''), ['approved','pending','rejected'], true) ? (string)$in['status'] : (string)$r['status'];
        Database::update('reviews', [
            'rating'=>$rating,
            'title'=>mb_substr(trim((string)($in['title'] ?? $r['title'] ?? '')), 0, 120),
            'body'=>mb_substr(trim((string)($in['body'] ?? $r['body'] ?? '')), 0, 2000),
            'status'=>$status,
            'admin_reply'=>mb_substr(trim((string)($in['admin_reply'] ?? $r['admin_reply'] ?? '')), 0, 1000),
            'is_verified'=>!empty($in['is_verified']) ? 1 : 0,
            'updated_at'=>Helpers::now(),
        ], 'id=:i', ['i'=>$id]);
        self::recalculate((string)$r['product_id']);
        Logger::audit('admin.review.updated','reviews',$id,['rating'=>$rating,'status'=>$status]);
    }

    public static function allForAdmin(?string $status = null): array
    {
        $w = $status ? 'WHERE r.status=:s' : '';
        $p = $status ? ['s'=>$status] : [];
        return Database::all("SELECT r.*, p.name AS product_name, pr.full_name AS customer
            FROM reviews r JOIN products p ON p.id=r.product_id JOIN profiles pr ON pr.id=r.user_id
            $w ORDER BY r.created_at DESC LIMIT 200", $p);
    }
}
