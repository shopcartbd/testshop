<?php
declare(strict_types=1);
if (!defined('ALLSTORE_BOOTSTRAPPED')) { exit('Forbidden'); }
use AllStore\Core\Auth;
use AllStore\Core\Database;
use AllStore\Core\Helpers;
use AllStore\Core\Logger;
use AllStore\Core\Request;
use AllStore\Core\Response;
use AllStore\Core\Session;
use AllStore\Core\AppException;
use AllStore\Services\ReviewService;
require_once APP_ROOT . '/includes/admin-crud.php';
if (!function_exists('stars')) { require_once APP_ROOT . '/includes/components.php'; }
Auth::requireAdmin('reviews.moderate');

const REVIEW_STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];

$filter = Request::str('status', '', 20);
if (!array_key_exists($filter, REVIEW_STATUSES)) { $filter = ''; }
$editId = Request::id('edit');

if (Request::isPost()) {
    Session::requireCsrf();
    $op = Request::str('op', '', 20);
    $id = Request::id('id');
    try {
        if ($op === 'delete') {
            if ($id === '') { throw new AppException('Choose a review to delete.', 422); }
            ReviewService::deleteReview($id);
            Session::flash('success', 'Review deleted and the star rating recalculated.');
        } elseif ($op === 'recalc') {
            $n = ReviewService::recalculateAll();
            Session::flash('success', 'Star ratings refreshed for ' . $n . ' product' . ($n === 1 ? '' : 's') . '.');
        } elseif ($op === 'status') {
            if ($id === '') { throw new AppException('Choose a review to update.', 422); }
            ReviewService::moderate($id, Request::str('status', '', 20));
            Session::flash('success', 'Review status updated.');
        } elseif ($op === 'save') {
            $in = Request::all();
            if ($id !== '') {
                ReviewService::updateByAdmin($id, $in);
                Session::flash('success', 'Review updated.');
            } else {
                ReviewService::createByAdmin($in);
                Session::flash('success', 'Review added — the stars are already showing on the product page.');
            }
        } else {
            throw new AppException('Unknown action.', 422);
        }
    } catch (AppException $e) {
        Session::flash('error', $e->getMessage());
        Response::redirect('/admin/reviews' . ($editId !== '' ? '?edit=' . rawurlencode($editId) : ''));
    } catch (\Throwable $e) {
        Logger::exception($e);
        Session::flash('error', 'That review could not be saved. Please try again.');
        Response::redirect('/admin/reviews');
    }
    Response::redirect('/admin/reviews');
}

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach (Database::all('SELECT status, COUNT(*) AS n FROM reviews GROUP BY status') as $row) {
    if (isset($counts[(string)$row['status']])) { $counts[(string)$row['status']] = (int)$row['n']; }
}
$totalReviews = array_sum($counts);

$edit = $editId !== '' ? Database::first(
    'SELECT r.*, COALESCE(pr.full_name, "Customer") AS reviewer, p.name AS product_name
     FROM reviews r LEFT JOIN profiles pr ON pr.id=r.user_id LEFT JOIN products p ON p.id=r.product_id
     WHERE r.id=:i', ['i' => $editId]) : null;

$products = Database::all('SELECT id, name FROM products WHERE deleted_at IS NULL ORDER BY name ASC LIMIT 300');
$rows = Database::all(
    'SELECT r.*, COALESCE(pr.full_name, "Customer") AS reviewer, pr.email AS reviewer_email, p.name AS product_name, p.slug AS product_slug
     FROM reviews r LEFT JOIN profiles pr ON pr.id=r.user_id LEFT JOIN products p ON p.id=r.product_id'
    . ($filter !== '' ? ' WHERE r.status=:s' : '')
    . ' ORDER BY r.created_at DESC LIMIT 60',
    $filter !== '' ? ['s' => $filter] : []);

admin_header(['title' => 'Reviews & ratings', 'subtitle' => 'Add stars, moderate what shoppers write and reply as the store', 'active' => 'reviews']);
?>
<div class="admin-page-head">
  <form method="post" style="display:inline"><?= Session::csrfField() ?>
    <input type="hidden" name="op" value="recalc">
    <button class="btn btn-outline btn-sm" type="submit" data-confirm="Recalculate every product's star rating from its approved reviews?"><?= icon('rotate', 15) ?> Refresh star ratings</button>
  </form>
  <span class="field-hint" style="margin:0 0 0 10px">Stars on the product page always come from approved reviews (<?= (int)$totalReviews ?> in total).</span>
</div>

<div class="reviews-layout">
  <div class="card" style="align-self:start">
    <div class="card-header"><h3><?= $edit ? 'Edit review' : 'Add a review' ?></h3></div>
    <div class="card-body">
      <form method="post">
        <?= Session::csrfField() ?>
        <input type="hidden" name="op" value="save">
        <input type="hidden" name="id" value="<?= Helpers::e((string)($edit['id'] ?? '')) ?>">
        <div class="form-grid">
          <div class="field span-2">
            <label for="f_product">Product *</label>
            <?php if ($edit): ?>
              <input class="input" type="text" value="<?= Helpers::e((string)($edit['product_name'] ?? 'Product removed')) ?>" disabled>
              <input type="hidden" name="product_id" value="<?= Helpers::e((string)$edit['product_id']) ?>">
            <?php else: ?>
              <select class="select" id="f_product" name="product_id" required>
                <option value="">Choose the product…</option>
                <?php foreach ($products as $prod): ?>
                  <option value="<?= Helpers::e((string)$prod['id']) ?>"><?= Helpers::e((string)$prod['name']) ?></option>
                <?php endforeach; ?>
              </select>
            <?php endif; ?>
          </div>

          <?php if (!$edit): ?>
          <div class="field span-2">
            <label for="f_reviewer">Reviewer name *</label>
            <input class="input" id="f_reviewer" name="reviewer" value="" maxlength="80" required placeholder="e.g. Rahim Uddin">
            <span class="field-hint">Shown on the product page. No account is created for it.</span>
          </div>
          <?php else: ?>
          <div class="field span-2">
            <label>Reviewer</label>
            <input class="input" type="text" value="<?= Helpers::e((string)$edit['reviewer']) ?>" disabled>
          </div>
          <?php endif; ?>

          <div class="field span-2">
            <label>Rating *</label>
            <?= star_input('rating', (int)($edit['rating'] ?? 5), 'adm-star') ?>
            <span class="field-hint">Tap the stars — 5 is the best.</span>
          </div>

          <div class="field span-2">
            <label for="f_title">Title</label>
            <input class="input" id="f_title" name="title" maxlength="120" value="<?= Helpers::e((string)($edit['title'] ?? '')) ?>">
          </div>

          <div class="field span-2">
            <label for="f_body">Review</label>
            <textarea class="textarea" id="f_body" name="body" maxlength="2000" style="min-height:120px"><?= Helpers::e((string)($edit['body'] ?? '')) ?></textarea>
          </div>

          <div class="field">
            <label for="f_status">Show on the site</label>
            <select class="select" id="f_status" name="status">
              <?php foreach (REVIEW_STATUSES as $val => $label): ?>
                <option value="<?= $val ?>" <?= (string)($edit['status'] ?? 'approved') === $val ? 'selected' : '' ?>><?= Helpers::e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="field">
            <label>Badge</label>
            <label class="checkbox"><input type="checkbox" name="is_verified" value="1" <?= (int)($edit['is_verified'] ?? 0) ? 'checked' : '' ?>><span>Verified purchase</span></label>
          </div>

          <div class="field span-2">
            <label for="f_reply">Store reply</label>
            <textarea class="textarea" id="f_reply" name="admin_reply" maxlength="1000" style="min-height:80px" placeholder="Optional public answer shown under the review"><?= Helpers::e((string)($edit['admin_reply'] ?? '')) ?></textarea>
          </div>
        </div>
        <div class="row" style="margin-top:18px">
          <button class="btn btn-primary" type="submit"><?= icon('check', 16) ?> <?= $edit ? 'Save review' : 'Add review' ?></button>
          <?php if ($edit): ?><a class="btn btn-outline" href="/admin/reviews">Cancel</a><?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div class="card" style="min-width:0">
    <div class="card-header"><h3>All reviews</h3></div>
    <div class="card-body">
      <div class="admin-toolbar" style="flex-wrap:wrap;gap:6px">
        <?php
        $chips = ['' => 'All (' . $totalReviews . ')'];
        foreach (REVIEW_STATUSES as $val => $label) { $chips[$val] = $label . ' (' . $counts[$val] . ')'; }
        foreach ($chips as $val => $label):
            $activeChip = $filter === $val;
        ?>
          <a class="btn btn-sm <?= $activeChip ? 'btn-primary' : 'btn-outline' ?>" href="/admin/reviews<?= $val !== '' ? '?status=' . $val : '' ?>"><?= Helpers::e($label) ?></a>
        <?php endforeach; ?>
      </div>
      <div class="admin-table-wrap">
        <table class="admin-table">
          <thead><tr><th>Product &amp; reviewer</th><th>Rating</th><th>What they wrote</th><th>Actions</th></tr></thead>
          <tbody>
          <?php if ($rows === []): ?>
            <tr><td colspan="4" style="text-align:center;padding:30px;color:var(--c-muted)">Nothing here yet — add the first review on the left.</td></tr>
          <?php endif; ?>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td style="max-width:210px">
                <?php if (!empty($r['product_slug'])): ?>
                  <a class="cell-strong" href="/product/<?= rawurlencode((string)$r['product_slug']) ?>#reviews" target="_blank" rel="noopener" style="font-size:12.5px"><?= Helpers::e(mb_strimwidth((string)($r['product_name'] ?? '—'), 0, 34, '…')) ?></a>
                <?php else: ?>
                  <span class="text-subtle" style="font-size:12.5px">Product removed</span>
                <?php endif; ?>
                <div class="text-subtle" style="font-size:11px"><?= Helpers::e(mb_strimwidth((string)$r['reviewer'], 0, 24, '…')) ?><?php if (str_contains((string)($r['reviewer_email'] ?? ''), '@reviews.allstore.local')): ?> · store<?php endif; ?> · <span style="white-space:nowrap"><?= Helpers::e(Helpers::dateNice($r['created_at'])) ?></span></div>
              </td>
              <td style="white-space:nowrap"><?= stars((float)$r['rating'], 14) ?><div class="text-subtle" style="font-size:10.5px;margin-top:3px"><?= (int)$r['rating'] ?>/5 · <?= admin_status($r) ?></div></td>
              <td style="max-width:230px">
                <?php if (!empty($r['title'])): ?><div class="cell-strong" style="font-size:12px"><?= Helpers::e(mb_strimwidth((string)$r['title'], 0, 40, '…')) ?></div><?php endif; ?>
                <div class="text-subtle" style="font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:225px"><?= Helpers::e(mb_strimwidth(trim((string)($r['body'] ?? '')) !== '' ? (string)$r['body'] : '—', 0, 70, '…')) ?></div>
              </td>
              <td>
                <div class="row" style="gap:4px;flex-wrap:nowrap">
                  <a class="btn btn-sm btn-outline" href="/admin/reviews?edit=<?= Helpers::e((string)$r['id']) ?><?= $filter !== '' ? '&status=' . $filter : '' ?>" title="Edit"><?= icon('edit', 13) ?></a>
                  <?php if ((string)$r['status'] !== 'approved'): ?>
                    <form method="post" style="display:inline"><?= Session::csrfField() ?>
                      <input type="hidden" name="op" value="status">
                      <input type="hidden" name="id" value="<?= Helpers::e((string)$r['id']) ?>">
                      <input type="hidden" name="status" value="approved">
                      <button class="btn btn-sm btn-outline" type="submit" title="Show on the site"><?= icon('check', 13) ?></button>
                    </form>
                  <?php else: ?>
                    <form method="post" style="display:inline"><?= Session::csrfField() ?>
                      <input type="hidden" name="op" value="status">
                      <input type="hidden" name="id" value="<?= Helpers::e((string)$r['id']) ?>">
                      <input type="hidden" name="status" value="rejected">
                      <button class="btn btn-sm btn-outline" type="submit" title="Hide from the site"><?= icon('x', 13) ?></button>
                    </form>
                  <?php endif; ?>
                  <form method="post" style="display:inline"><?= Session::csrfField() ?>
                    <input type="hidden" name="op" value="delete">
                    <input type="hidden" name="id" value="<?= Helpers::e((string)$r['id']) ?>">
                    <button class="btn btn-sm btn-danger" type="submit" title="Delete review" aria-label="Delete review" data-confirm="Delete this review permanently? The product's stars are recalculated straight away."><?= icon('trash', 13) ?></button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php admin_footer(); ?>
