<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/sameday.php';
require_once __DIR__ . '/../includes/eurosender.php';

ggs_require_admin();

$db = ggs_db();
$id = (int) ($_GET['id'] ?? 0);

$stmt = $db->prepare('SELECT * FROM orders WHERE id = ?');
$stmt->execute([$id]);
$order = $stmt->fetch();

if (!$order) {
  header('Location: /studio/admin/orders.php');
  exit;
}

$validStatuses = ['pending','paid','processing','printing','shipped','delivered','cancelled'];
$notice = '';
$noticeError = false;
$samedayHistory = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';
  if (!ggs_admin_verify_csrf()) {
    $notice = 'Your session expired. Refresh and try again.';
  } elseif ($action === 'update_status' && in_array($_POST['status'] ?? '', $validStatuses, true)) {
    $nextStatus = (string) $_POST['status'];
    $note = trim((string) ($_POST['status_note'] ?? ''));
    $changed = $nextStatus !== $order['status'] || $note !== '';
    if ($nextStatus !== $order['status']) {
      $db->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$nextStatus, $id]);
      $order['status'] = $nextStatus;
    }
    if ($changed) {
      $db->prepare('INSERT INTO order_status_history (order_id, status, note, created_by_admin_id) VALUES (?, ?, ?, ?)')
        ->execute([$id, $nextStatus, $note, $_SESSION['admin_id'] ?? null]);
      ggs_send_customer_order_status_update($order, $note, in_array($nextStatus, ['shipped', 'delivered'], true));
    }
    $notice = 'Status updated. Customer email preferences were applied.';
  } elseif ($action === 'update_tracking') {
    $tracking = trim((string) ($_POST['tracking_number'] ?? ''));
    if (strlen($tracking) > 100) {
      $notice = 'Tracking number must be 100 characters or fewer.';
    } else {
      $changed = $tracking !== (string) ($order['tracking_number'] ?? '');
      $db->prepare('UPDATE orders SET tracking_number = ? WHERE id = ?')->execute([$tracking, $id]);
      $order['tracking_number'] = $tracking;
      if ($changed) {
        $note = $tracking === '' ? 'Tracking number removed.' : 'Tracking number added or updated.';
        $db->prepare('INSERT INTO order_status_history (order_id, status, note, created_by_admin_id) VALUES (?, ?, ?, ?)')
          ->execute([$id, $order['status'], $note, $_SESSION['admin_id'] ?? null]);
        if ($tracking !== '') ggs_send_customer_order_status_update($order, $note, true);
      }
      $notice = 'Tracking number saved. Customer email preferences were applied.';
    }
  } elseif ($action === 'send_update') {
    ggs_send_order_update($order);
    $notice = 'Update email sent to customer.';
  } elseif ($action === 'generate_sameday_awb') {
    try {
      $issued = ggs_sameday_issue_order_awb($db, $id);
      $notice = (!empty($issued['existing']) ? 'Existing' : 'New') . ' Sameday AWB: ' . $issued['awb_number'];
      $db->prepare('INSERT INTO order_status_history (order_id, status, note, created_by_admin_id) VALUES (?, ?, ?, ?)')
        ->execute([$id, $order['status'], 'Sameday AWB available: ' . $issued['awb_number'], $_SESSION['admin_id'] ?? null]);
    } catch (Throwable $error) {
      $notice = $error->getMessage();
      $noticeError = true;
    }
  } elseif ($action === 'refresh_sameday_status') {
    try {
      $awb = trim((string) ($order['sameday_awb_number'] ?? $order['tracking_number'] ?? ''));
      $samedayHistory = ggs_sameday_awb_history($db, $awb);
      $events = is_array($samedayHistory['data'] ?? null) ? $samedayHistory['data'] : (array_is_list($samedayHistory) ? $samedayHistory : []);
      $last = $events ? end($events) : null;
      $lastStatus = is_array($last) ? trim((string) ($last['status'] ?? $last['name'] ?? $last['statusName'] ?? '')) : '';
      if ($lastStatus !== '') {
        $db->prepare('UPDATE orders SET sameday_last_status = ?, sameday_last_status_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$lastStatus, $id]);
      }
      $notice = 'Sameday tracking refreshed.';
    } catch (Throwable $error) {
      $notice = $error->getMessage();
      $noticeError = true;
    }
  } elseif ($action === 'cancel_sameday_awb') {
    try {
      $awb = trim((string) ($order['sameday_awb_number'] ?? ''));
      ggs_sameday_cancel_awb($db, $awb);
      $db->prepare('UPDATE orders SET sameday_awb_status = "cancelled", sameday_cancelled_at = UTC_TIMESTAMP(), sameday_error = NULL WHERE id = ?')->execute([$id]);
      $db->prepare('INSERT INTO order_status_history (order_id, status, note, created_by_admin_id) VALUES (?, ?, ?, ?)')
        ->execute([$id, $order['status'], 'Sameday AWB cancelled: ' . $awb, $_SESSION['admin_id'] ?? null]);
      $notice = 'Sameday AWB cancelled.';
    } catch (Throwable $error) {
      $notice = $error->getMessage();
      $noticeError = true;
    }
  } elseif ($action === 'generate_eurosender_shipment') {
    try {
      if (!ggs_eurosender_booking_enabled()) throw new RuntimeException('Eurosender automatic booking is disabled in config.php.');
      $issued = ggs_eurosender_issue_order($db, $id);
      $notice = (!empty($issued['existing']) ? 'Existing' : 'New') . ' Eurosender shipment: ' . $issued['order_code'];
      $db->prepare('INSERT INTO order_status_history (order_id, status, note, created_by_admin_id) VALUES (?, ?, ?, ?)')
        ->execute([$id, $order['status'], 'Eurosender shipment available: ' . $issued['order_code'], $_SESSION['admin_id'] ?? null]);
    } catch (Throwable $error) {
      $notice = $error->getMessage();
      $noticeError = true;
    }
  } elseif ($action === 'refresh_eurosender_status') {
    try {
      $code = trim((string) ($order['eurosender_order_code'] ?? ''));
      if ($code === '') throw new RuntimeException('No Eurosender order code is stored.');
      $remote = ggs_eurosender_get_order($code);
      $status = trim((string) ($remote['status'] ?? ''));
      $trackingNumber = '';
      $trackingUrl = '';
      foreach ((array) ($remote['parcels']['packages'] ?? []) as $parcel) {
        if (!is_array($parcel)) continue;
        $trackingNumber = trim((string) ($parcel['tracking']['number'] ?? $parcel['trackingNumber'] ?? $trackingNumber));
        $trackingUrl = trim((string) ($parcel['tracking']['url'] ?? $parcel['trackingUrl'] ?? $trackingUrl));
      }
      $db->prepare('UPDATE orders SET eurosender_status = ?, eurosender_tracking_url = NULLIF(?, ""), tracking_number = COALESCE(NULLIF(?, ""), tracking_number), eurosender_last_status_at = UTC_TIMESTAMP(), eurosender_error = NULL WHERE id = ?')
        ->execute([$status, $trackingUrl, $trackingNumber, $id]);
      $notice = 'Eurosender status refreshed.';
    } catch (Throwable $error) {
      $notice = $error->getMessage();
      $noticeError = true;
    }
  }

  $stmt = $db->prepare('SELECT * FROM orders WHERE id = ?');
  $stmt->execute([$id]);
  $order = $stmt->fetch();
}

$items = json_decode($order['items'], true) ?: [];
$address = json_decode($order['shipping_address'], true) ?: [];
$shippingPackage = json_decode((string) ($order['shipping_package'] ?? ''), true) ?: [];

$pageTitle = 'Order ' . $order['order_number'];
$activeNav = 'orders';
require __DIR__ . '/../includes/admin-header.php';
?>

<div class="admin-topbar">
  <div>
    <h1 class="mono"><?= htmlspecialchars($order['order_number']) ?></h1>
    <div class="subtitle"><a href="/studio/admin/orders.php">&larr; Back to orders</a></div>
  </div>
  <span class="status-pill status-<?= htmlspecialchars($order['status']) ?>"><?= htmlspecialchars($order['status']) ?></span>
</div>

<?php if (array_key_exists('invoice_status', $order)): ?>
<div class="admin-panel">
  <h3>Invoice</h3>
  <p>
    Provider: <strong><?= htmlspecialchars($order['invoice_provider'] ?: 'not selected') ?></strong><br>
    Status: <strong><?= htmlspecialchars($order['invoice_status'] ?: 'not issued') ?></strong><br>
    <?php if ($order['invoice_number']): ?>Number: <span class="mono"><?= htmlspecialchars($order['invoice_number']) ?></span><br><?php endif; ?>
    <?php if ($order['invoice_currency']): ?>Currency: <?= htmlspecialchars($order['invoice_currency']) ?><br><?php endif; ?>
    <?php if ($order['invoice_view_url']): ?><a href="<?= htmlspecialchars($order['invoice_view_url']) ?>" target="_blank" rel="noopener noreferrer">Open SmartBill invoice</a><?php endif; ?>
  </p>
  <?php if ($order['invoice_error']): ?><div class="alert-banner"><?= htmlspecialchars($order['invoice_error']) ?></div><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($notice): ?><div class="alert-banner" style="border-color:var(--<?= $noticeError ? 'danger' : 'success' ?>);color:var(--<?= $noticeError ? 'danger' : 'success' ?>);"><?= htmlspecialchars($notice) ?></div><?php endif; ?>

<div class="admin-panel">
  <h3>Customer</h3>
  <p><strong><?= htmlspecialchars($order['customer_name']) ?></strong></p>
  <p><?= htmlspecialchars($order['customer_email']) ?><?= $order['customer_phone'] ? ' · ' . htmlspecialchars($order['customer_phone']) : '' ?></p>
  <p><?= htmlspecialchars($address['street'] ?? '') ?>, <?= htmlspecialchars($address['city'] ?? '') ?><?= !empty($address['county']) ? ', ' . htmlspecialchars($address['county']) : '' ?>, <?= htmlspecialchars($address['postal'] ?? '') ?>, <?= htmlspecialchars($address['country'] ?? '') ?></p>
  <?php if (($order['customer_type'] ?? 'pf') === 'pj'): ?>
    <p><strong>Company invoice:</strong> <?= htmlspecialchars($order['company_name'] ?? '') ?><br>
      CUI/CIF: <?= htmlspecialchars($order['company_cui'] ?? '') ?><?= !empty($order['company_reg']) ? ' · Reg. Com: ' . htmlspecialchars($order['company_reg']) : '' ?><br>
      <?= htmlspecialchars($order['company_address'] ?? '') ?>, <?= htmlspecialchars($order['company_city'] ?? '') ?>, <?= htmlspecialchars($order['company_county'] ?? '') ?>, <?= htmlspecialchars($order['company_postal'] ?? '') ?>, <?= htmlspecialchars($order['company_country'] ?? '') ?><br>
      VAT registered: <?= !empty($order['company_vat_payer']) ? 'yes' : 'no' ?>
    </p>
  <?php endif; ?>
  <?php if ($order['customer_note']): ?>
    <p class="form-hint">Note: <?= nl2br(htmlspecialchars($order['customer_note'])) ?></p>
  <?php endif; ?>
</div>

<?php if (array_key_exists('shipping_provider', $order)): ?>
<div class="admin-panel">
  <h3>Delivery</h3>
  <p>
    Provider: <strong><?= htmlspecialchars($order['shipping_provider'] ?: 'manual') ?></strong><br>
    Method: <strong><?= htmlspecialchars($order['shipping_method'] ?: 'standard') ?></strong><br>
    <?php if ($order['shipping_service_name']): ?>Service: <?= htmlspecialchars($order['shipping_service_name']) ?><?= $order['shipping_service_id'] ? ' (#' . (int) $order['shipping_service_id'] . ')' : '' ?><br><?php endif; ?>
    <?php if ($order['shipping_ooh_name']): ?>Easybox: <strong><?= htmlspecialchars($order['shipping_ooh_name']) ?></strong><br><?= htmlspecialchars($order['shipping_ooh_address'] ?? '') ?><br><?php endif; ?>
    <?php if ($order['shipping_quote_amount'] !== null): ?>Quoted shipping: <?= number_format((float) $order['shipping_quote_amount'], 2) ?> <?= htmlspecialchars($order['shipping_quote_currency'] ?: 'RON') ?><br><?php endif; ?>
    <?php if ($shippingPackage): ?>Package: <?= number_format((float) ($shippingPackage['length'] ?? 0), 1) ?> × <?= number_format((float) ($shippingPackage['width'] ?? 0), 1) ?> × <?= number_format((float) ($shippingPackage['height'] ?? 0), 1) ?> cm · <?= number_format((float) ($shippingPackage['weight'] ?? 0), 3) ?> kg<?= !empty($shippingPackage['used_defaults']) ? ' (contains fallback measurements)' : '' ?><br><?php endif; ?>
    <?php if (($order['shipping_provider'] ?? '') === 'sameday'): ?>AWB status: <strong><?= htmlspecialchars($order['sameday_awb_status'] ?: 'not generated') ?></strong><br><?php endif; ?>
    <?php if ($order['sameday_awb_number']): ?>AWB: <span class="mono"><?= htmlspecialchars($order['sameday_awb_number']) ?></span> · <a href="<?= htmlspecialchars(ggs_sameday_tracking_url((string) $order['sameday_awb_number'])) ?>" target="_blank" rel="noopener noreferrer">Track at Sameday</a><br><?php endif; ?>
    <?php if ($order['sameday_last_status']): ?>Last Sameday status: <?= htmlspecialchars($order['sameday_last_status']) ?><br><?php endif; ?>
  </p>
  <?php if ($order['sameday_error']): ?><div class="alert-banner" style="border-color:var(--danger);color:var(--danger);"><?= htmlspecialchars($order['sameday_error']) ?></div><?php endif; ?>

  <?php if (($order['shipping_provider'] ?? '') === 'sameday'): ?>
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
      <?php if (!$order['sameday_awb_number']): ?>
        <form method="post"><input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>"><input type="hidden" name="action" value="generate_sameday_awb"><button type="submit" class="btn btn-primary">Generate / recover AWB</button></form>
      <?php else: ?>
        <a class="btn btn-primary" href="/studio/admin/sameday-awb.php?id=<?= (int) $id ?>&amp;format=A6">Download A6 label</a>
        <a class="btn btn-outline" href="/studio/admin/sameday-awb.php?id=<?= (int) $id ?>&amp;format=A4">Download A4 label</a>
        <form method="post"><input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_sameday_status"><button type="submit" class="btn btn-outline">Refresh tracking</button></form>
        <?php if (($order['sameday_awb_status'] ?? '') !== 'cancelled'): ?><form method="post" onsubmit="return confirm('Cancel this Sameday AWB?');"><input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>"><input type="hidden" name="action" value="cancel_sameday_awb"><button type="submit" class="btn btn-outline">Cancel AWB</button></form><?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if (($order['shipping_provider'] ?? '') === 'eurosender'): ?>
    <p>
      Service type: <strong><?= htmlspecialchars($order['eurosender_service_type'] ?? '') ?></strong><?= !empty($order['eurosender_service_subtype']) ? ' / ' . htmlspecialchars($order['eurosender_service_subtype']) : '' ?><br>
      Booking status: <strong><?= htmlspecialchars($order['eurosender_status'] ?: 'not booked') ?></strong><br>
      <?php if ($order['eurosender_order_code']): ?>Eurosender order: <span class="mono"><?= htmlspecialchars($order['eurosender_order_code']) ?></span><br><?php endif; ?>
      <?php if ($order['tracking_number']): ?>Tracking: <span class="mono"><?= htmlspecialchars($order['tracking_number']) ?></span><?php if ($order['eurosender_tracking_url']): ?> · <a href="<?= htmlspecialchars($order['eurosender_tracking_url']) ?>" target="_blank" rel="noopener noreferrer">Track shipment</a><?php endif; ?><br><?php endif; ?>
      <?php if ($order['eurosender_label_url']): ?><a href="<?= htmlspecialchars($order['eurosender_label_url']) ?>" target="_blank" rel="noopener noreferrer">Open shipping label</a><br><?php endif; ?>
    </p>
    <?php if ($order['eurosender_error']): ?><div class="alert-banner" style="border-color:var(--danger);color:var(--danger);"><?= htmlspecialchars($order['eurosender_error']) ?></div><?php endif; ?>
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
      <?php if (!$order['eurosender_order_code'] && ($order['eurosender_status'] ?? '') !== 'uncertain'): ?>
        <form method="post"><input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>"><input type="hidden" name="action" value="generate_eurosender_shipment"><button type="submit" class="btn btn-primary">Book / retry shipment</button></form>
      <?php else: ?>
        <form method="post"><input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_eurosender_status"><button type="submit" class="btn btn-outline">Refresh Eurosender status</button></form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="admin-panel">
  <h3>Items</h3>
  <div class="admin-table-wrap">
    <table class="admin-table">
      <thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Line total</th></tr></thead>
      <tbody>
        <?php foreach ($items as $item): ?>
          <tr>
            <td>
              <?= htmlspecialchars($item['name']) ?>
              <?php if (isset($item['personalization_name'])): ?>
                <div class="form-hint">Name on the plate: <strong><?= htmlspecialchars($item['personalization_name']) ?></strong></div>
              <?php endif; ?>
            </td>
            <td><?= (int) $item['qty'] ?></td>
            <td class="mono"><?= number_format((float) $item['price_eur'], 2) ?> EUR</td>
            <td class="mono"><?= number_format((float) $item['price_eur'] * $item['qty'], 2) ?> EUR</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p style="margin-top:16px;">
    Subtotal: <span class="mono"><?= number_format((float) $order['subtotal_eur'], 2) ?> EUR</span><br>
    Shipping: <span class="mono"><?= number_format((float) $order['shipping_eur'], 2) ?> EUR</span><br>
    <strong>Total: <span class="mono"><?= number_format((float) $order['total_eur'], 2) ?> EUR</span></strong>
  </p>
</div>

<div class="admin-panel">
  <h3>Status</h3>
  <form method="post" class="form-row" style="align-items:end;">
    <input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>">
    <input type="hidden" name="action" value="update_status">
    <div class="form-group">
      <label>Order status</label>
      <select name="status">
        <?php foreach ($validStatuses as $s): ?>
          <option value="<?= htmlspecialchars($s) ?>" <?= $order['status'] === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label>Customer update note (optional)</label><input type="text" name="status_note" maxlength="500" placeholder="e.g. Your part has entered the print queue"></div>
    <div class="form-group"><button type="submit" class="btn btn-primary">Update status and notify</button></div>
  </form>
</div>

<div class="admin-panel">
  <h3>Tracking</h3>
  <form method="post" class="form-row" style="align-items:end;">
    <input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>">
    <input type="hidden" name="action" value="update_tracking">
    <div class="form-group">
      <label>Tracking number</label>
      <input type="text" name="tracking_number" value="<?= htmlspecialchars($order['tracking_number'] ?? '') ?>">
    </div>
    <div class="form-group"><button type="submit" class="btn btn-outline">Save tracking</button></div>
  </form>
  <form method="post" style="margin-top:12px;">
    <input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars(ggs_admin_csrf_token()) ?>">
    <input type="hidden" name="action" value="send_update">
    <button type="submit" class="btn btn-primary">Email status/tracking update to customer</button>
  </form>
</div>

<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
