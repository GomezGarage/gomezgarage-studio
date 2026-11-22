<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/catalog.php';

ggs_require_admin();

$db = ggs_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
  $id = (int) ($_POST['id'] ?? 0);
  if ($id) {
    $db->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
  }
  header('Location: /studio/admin/products.php');
  exit;
}

$viewCountersReady = true;
try {
  $products = $db->query(
    "SELECT p.id, p.name_en, p.category, p.material, p.price_eur, p.stock, p.stock_threshold, p.images, p.status, p.featured,
        COALESCE(v.views_24h, 0) AS views_24h, COALESCE(v.views_previous_24h, 0) AS views_previous_24h
      FROM products p LEFT JOIN (
        SELECT product_id,
          SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS views_24h,
          SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR AND created_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS views_previous_24h
        FROM page_view_events WHERE page_type = 'product' AND
          created_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR
        GROUP BY product_id
      ) v ON v.product_id = p.id ORDER BY p.created_at DESC"
  )->fetchAll();
  $catalogViews = $db->query("SELECT
      COALESCE(SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR), 0) AS views_24h,
      COALESCE(SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR AND created_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR), 0) AS views_previous_24h
    FROM page_view_events WHERE page_type = 'catalog' AND
      created_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR")->fetch();
} catch (Throwable $error) {
  $viewCountersReady = false;
  $products = $db->query(
    'SELECT id, name_en, category, material, price_eur, stock, stock_threshold, images, status, featured FROM products ORDER BY created_at DESC'
  )->fetchAll();
  foreach ($products as &$product) {
    $product['views_24h'] = 0;
    $product['views_previous_24h'] = 0;
  }
  unset($product);
  $catalogViews = ['views_24h' => 0, 'views_previous_24h' => 0];
}

$pageTitle = 'Products';
$activeNav = 'products';
require __DIR__ . '/../includes/admin-header.php';
?>

<div class="admin-topbar">
  <div>
    <h1>Products</h1>
    <div class="subtitle"><?= count($products) ?> total</div>
  </div>
  <a href="/studio/admin/product-edit.php" class="btn btn-primary">+ Add Product</a>
</div>

<div class="stat-grid">
  <?php if (!$viewCountersReady): ?><div class="alert-banner">Import database/migrations/20261122_page_view_events.sql to enable visit counters.</div><?php endif; ?>
  <div class="stat-card"><div class="stat-label">Products page — last 24 hours</div><div class="stat-value"><?= (int) $catalogViews['views_24h'] ?></div></div>
  <div class="stat-card"><div class="stat-label">Products page — previous 24 hours</div><div class="stat-value"><?= (int) $catalogViews['views_previous_24h'] ?></div></div>
</div>

<div class="admin-table-wrap">
  <table class="admin-table">
    <thead>
      <tr><th></th><th>Name</th><th>Category</th><th>Material</th><th>Price</th><th>Last 24h</th><th>Previous 24h</th><th>Stock</th><th>Status</th><th>Featured</th><th></th></tr>
    </thead>
    <tbody>
      <?php if (!$products): ?>
        <tr><td colspan="11">No products yet. <a href="/studio/admin/product-edit.php">Add your first product</a>.</td></tr>
      <?php endif; ?>
      <?php foreach ($products as $p):
        $images = json_decode($p['images'] ?? '[]', true) ?: [];
        $thumb = $images[0] ?? '/studio/assets/images/products/placeholder.svg';
        $lowStock = $p['stock'] <= $p['stock_threshold'];
      ?>
        <tr>
          <td><img class="thumb" src="<?= htmlspecialchars($thumb) ?>" alt=""></td>
          <td><?= htmlspecialchars($p['name_en']) ?></td>
          <td class="mono"><?= htmlspecialchars(ggs_categories()[$p['category']]['en'] ?? $p['category']) ?></td>
          <td><?= htmlspecialchars($p['material']) ?></td>
          <td class="mono"><?= $p['price_eur'] > 0 ? number_format((float) $p['price_eur'], 2) . ' EUR' : 'Not set' ?></td>
          <td class="mono"><?= (int) $p['views_24h'] ?></td>
          <td class="mono"><?= (int) $p['views_previous_24h'] ?></td>
          <td class="mono <?= $lowStock ? 'badge-danger' : '' ?>"><?= (int) $p['stock'] ?></td>
          <td><span class="status-pill status-<?= $p['status'] === 'published' ? 'paid' : 'pending' ?>"><?= htmlspecialchars($p['status']) ?></span></td>
          <td><?= $p['featured'] ? '★' : '—' ?></td>
          <td class="row-actions">
            <a href="/studio/admin/product-edit.php?id=<?= $p['id'] ?>">Edit</a>
            <form method="post" action="/studio/admin/products.php" onsubmit="return confirm('Delete this product?');" style="display:inline;">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $p['id'] ?>">
              <button type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
