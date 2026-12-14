<?php
/**
 * POST /api/create-order.php
 * ARCHITECTURE.md section 6.3, step 2:
 *   - validate customer + cart data
 *   - save order in MySQL with status 'pending'
 *   - Online payment: create the matching order via
 *     the Revolut Merchant API and return the public_id so the client can
 *     mount the embedded Checkout Widget.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/customer-auth.php';
require_once __DIR__ . '/../includes/product-content.php';
require_once __DIR__ . '/../includes/product-personalization.php';
require_once __DIR__ . '/../includes/sameday.php';
require_once __DIR__ . '/../includes/eurosender.php';

ggs_cors_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
  ggs_json_response(['success' => false, 'error' => 'Method not allowed'], 405);
}

$body = ggs_read_json_body();

$dummyCodEnabled = ggs_eurosender_sandbox_dummy_checkout_enabled() && ggs_eurosender_booking_enabled();
$paymentMethod = (string) ($body['payment_method'] ?? 'card');
if ($paymentMethod === 'test_cod') {
  if (!$dummyCodEnabled) ggs_json_response(['success' => false, 'error' => 'Test checkout is not enabled'], 403);
} elseif ($paymentMethod !== 'card' || (defined('REVOLUT_ENABLED') && REVOLUT_ENABLED !== true)) {
  ggs_json_response(['success' => false, 'error' => 'Online payment is not available'], 503);
} elseif ($dummyCodEnabled) {
  ggs_json_response(['success' => false, 'error' => 'Revolut is disabled during the Eurosender sandbox checkout'], 503);
}

$required = ['first_name', 'last_name', 'email', 'street', 'house_number', 'city', 'postal', 'country', 'items'];
foreach ($required as $field) {
  if (empty($body[$field])) {
    ggs_json_response(['success' => false, 'error' => "Missing field: {$field}"], 422);
  }
}

if (!filter_var($body['email'], FILTER_VALIDATE_EMAIL)) {
  ggs_json_response(['success' => false, 'error' => 'Invalid email address'], 422);
}

if (!is_array($body['items']) || count($body['items']) === 0) {
  ggs_json_response(['success' => false, 'error' => 'Cart is empty'], 422);
}

$db = ggs_db();
$customerAccount = ggs_customer_current();
if ($customerAccount && !ggs_customer_verify_csrf()) {
  ggs_json_response(['success' => false, 'error' => 'Your session expired. Refresh checkout and try again.'], 403);
}
$customerAccountId = $customerAccount && strtolower($customerAccount['email']) === strtolower(trim((string) $body['email']))
  ? (int) $customerAccount['id']
  : null;

// Re-price every line item from the database — never trust client-sent prices.
$orderItems = [];
$quantityByProduct = [];
$subtotalEur = 0.0;

foreach ($body['items'] as $item) {
  if (empty($item['product_id']) || empty($item['qty'])) {
    ggs_json_response(['success' => false, 'error' => 'Malformed cart item'], 422);
  }

  $stmt = $db->prepare('SELECT id, slug, name_en, price_eur, stock, shipping_length_cm, shipping_width_cm, shipping_height_cm, shipping_weight_kg FROM products WHERE id = ? AND status = ?');
  $stmt->execute([(int) $item['product_id'], 'published']);
  $product = $stmt->fetch();

  if (!$product) {
    ggs_json_response(['success' => false, 'error' => 'Product unavailable: ' . $item['product_id']], 422);
  }
  $product = ggs_with_product_content($db, [$product])[0];

  $qty = max(1, (int) $item['qty']);
  $productId = (int) $product['id'];
  $quantityByProduct[$productId] = ($quantityByProduct[$productId] ?? 0) + $qty;
  if ($product['stock'] < $quantityByProduct[$productId]) {
    ggs_json_response(['success' => false, 'error' => "Not enough stock for {$product['name_en']}"], 422);
  }

  $personalizationLimit = ggs_product_personalization_limit($product);
  $personalizationName = ggs_product_personalization_name($item['personalization_name'] ?? null, $personalizationLimit);
  if ($personalizationLimit && $personalizationName === null) {
    ggs_json_response([
      'success' => false,
      'error' => "Enter a name of up to {$personalizationLimit} characters for each Studio Dock.",
    ], 422);
  }

  $orderItem = [
    'product_id' => $productId,
    'name' => $product['name_en'],
    'sku' => trim((string) ($product['sku'] ?? '')),
    'price_eur' => (float) $product['price_eur'],
    'qty' => $qty,
    'shipping_length_cm' => $product['shipping_length_cm'] !== null ? (float) $product['shipping_length_cm'] : null,
    'shipping_width_cm' => $product['shipping_width_cm'] !== null ? (float) $product['shipping_width_cm'] : null,
    'shipping_height_cm' => $product['shipping_height_cm'] !== null ? (float) $product['shipping_height_cm'] : null,
    'shipping_weight_kg' => $product['shipping_weight_kg'] !== null ? (float) $product['shipping_weight_kg'] : null,
  ];
  if ($personalizationName !== null) $orderItem['personalization_name'] = $personalizationName;
  $orderItems[] = $orderItem;
  $subtotalEur += (float) $product['price_eur'] * $qty;
}

// Shipping — Romania / European Union only.
$euCountries = ['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE'];
$country = strtoupper(substr((string) $body['country'], 0, 2));
$streetName = trim((string) $body['street']);
$houseNumber = trim((string) $body['house_number']);
$shippingStreet = $country === 'RO'
  ? $streetName . ', Nr. ' . $houseNumber
  : $streetName . ' ' . $houseNumber;
$county = trim((string) ($body['county'] ?? ''));
$customerType = (($body['customer_type'] ?? 'pf') === 'pj') ? 'pj' : 'pf';
$companyName = trim((string) ($body['company_name'] ?? ''));
$companyCui = strtoupper(preg_replace('/\s+/', '', trim((string) ($body['company_cui'] ?? ''))));
$companyReg = trim((string) ($body['company_reg'] ?? ''));
$companyAddress = trim((string) ($body['company_address'] ?? ''));
$companyCity = trim((string) ($body['company_city'] ?? ''));
$companyCounty = trim((string) ($body['company_county'] ?? ''));
$companyPostal = trim((string) ($body['company_postal'] ?? ''));
$companyCountry = strtoupper(trim((string) ($body['company_country'] ?? '')));
$companyVatPayer = !empty($body['company_vat_payer']) || str_starts_with($companyCui, 'RO');

if ($country === 'RO' && $county === '') {
  ggs_json_response(['success' => false, 'error' => 'County is required for Romanian fiscal invoices'], 422);
}
if (!in_array($country, $euCountries, true)) {
  ggs_json_response(['success' => false, 'error' => 'We only ship within the European Union'], 422);
}
if (!ggs_eurosender_postal_valid($country, trim((string) $body['postal']))) {
  ggs_json_response(['success' => false, 'error' => $country === 'RO' ? 'Romanian postal codes contain exactly 6 digits' : 'Enter a valid postal code'], 422);
}
if ($customerType === 'pj' && ($companyName === '' || $companyCui === '' || $companyAddress === '' || $companyCity === '' || $companyCounty === '' || $companyPostal === '' || !preg_match('/^[A-Z]{2}$/', $companyCountry))) {
  ggs_json_response(['success' => false, 'error' => 'Complete all required company invoice fields'], 422);
}
if ($customerType === 'pj' && !in_array($companyCountry, $euCountries, true)) {
  ggs_json_response(['success' => false, 'error' => 'Company invoice country must be within the European Union'], 422);
}
if (strlen($companyName) > 200 || strlen($companyCui) > 20 || strlen($companyReg) > 50 || strlen($companyAddress) > 500 || strlen($companyCity) > 120 || strlen($companyCounty) > 120 || strlen($companyPostal) > 30) {
  ggs_json_response(['success' => false, 'error' => 'Company invoice details are too long'], 422);
}

$shippingProvider = 'manual';
$shippingMethod = 'standard';
$shippingServiceId = null;
$shippingServiceName = null;
$shippingOohId = null;
$shippingOohName = null;
$shippingOohAddress = null;
$shippingQuoteAmount = null;
$shippingQuoteCurrency = null;
$shippingPackage = null;
$eurosenderServiceType = null;
$eurosenderServiceSubtype = null;
$eurosenderCourierId = null;

if (!$dummyCodEnabled && $country === 'RO' && ggs_sameday_enabled()) {
  if (!ggs_sameday_configured()) ggs_json_response(['success' => false, 'error' => 'Sameday is enabled but its credentials are not configured'], 503);
  $shippingMethod = (string) ($body['shipping_method'] ?? '');
  if (!in_array($shippingMethod, ['home', 'easybox'], true)) ggs_json_response(['success' => false, 'error' => 'Choose a Sameday delivery method'], 422);
  $shippingOohId = $shippingMethod === 'easybox' ? (int) ($body['shipping_ooh_id'] ?? 0) : null;
  if ($shippingMethod === 'easybox' && !$shippingOohId) ggs_json_response(['success' => false, 'error' => 'Choose an Easybox'], 422);

  $quoteOrder = [
    'order_number' => 'CHECKOUT-' . bin2hex(random_bytes(6)),
    'customer_type' => $customerType,
    'customer_name' => trim((string) $body['first_name'] . ' ' . (string) $body['last_name']),
    'customer_email' => (string) $body['email'],
    'customer_phone' => (string) ($body['phone'] ?? ''),
    'shipping_address' => ['street' => $shippingStreet, 'city' => (string) $body['city'], 'county' => $county, 'postal' => (string) $body['postal'], 'country' => $country],
    'items' => $orderItems,
  ];
  try {
    $quote = ggs_sameday_estimate($db, $quoteOrder, $shippingMethod, $shippingOohId);
  } catch (Throwable $error) {
    error_log('GGS Sameday checkout quote failed: ' . $error->getMessage());
    ggs_json_response(['success' => false, 'error' => 'Sameday could not calculate this delivery. Check the address and try again.'], 502);
  }
  $rate = (float) ggs_get_setting('eur_ron_rate', '5.00');
  $shippingEur = $quote['currency'] === 'RON' ? round($quote['amount'] / max($rate, 0.0001), 2) : round($quote['amount'], 2);
  $shippingProvider = 'sameday';
  $shippingServiceId = (int) $quote['service_id'];
  $shippingServiceName = $shippingMethod === 'easybox' ? 'Sameday Easybox' : 'Sameday home delivery';
  $shippingQuoteAmount = (float) $quote['amount'];
  $shippingQuoteCurrency = (string) $quote['currency'];
  $shippingPackage = $quote['package'];
  if ($shippingOohId) {
    $locationStmt = $db->prepare('SELECT name, address, city, county FROM sameday_ooh_locations WHERE ooh_id = ? AND active = 1 AND client_visible = 1 AND ooh_type = 0 LIMIT 1');
    $locationStmt->execute([$shippingOohId]);
    $location = $locationStmt->fetch();
    if (!$location) ggs_json_response(['success' => false, 'error' => 'The selected Easybox is no longer available'], 422);
    $shippingOohName = (string) $location['name'];
    $shippingOohAddress = trim((string) $location['address'] . ', ' . (string) $location['city'] . ', ' . (string) $location['county'], ', ');
  }
} elseif (ggs_eurosender_checkout_enabled()) {
  $requestedService = strtolower(trim((string) ($body['eurosender_service_type'] ?? '')));
  $requestedSubtype = trim((string) ($body['eurosender_service_subtype'] ?? ''));
  $requestedCourierId = max(0, (int) ($body['eurosender_courier_id'] ?? 0));
  $deliveryAddress = [
    'country' => $country,
    'region' => $county,
    'city' => trim((string) $body['city']),
    'zip' => trim((string) $body['postal']),
    'street' => $shippingStreet,
  ];
  try {
    $shippingPackage = ggs_eurosender_package_from_items($orderItems, $subtotalEur);
    // Re-quote on the server. Client-provided prices are never trusted.
    $quote = ggs_eurosender_select_quote($deliveryAddress, $shippingPackage, $requestedService, $requestedSubtype, $requestedCourierId);
  } catch (Throwable $error) {
    error_log('GGS Eurosender checkout selection failed: ' . $error->getMessage());
    ggs_json_response(['success' => false, 'error' => 'The selected delivery rate is no longer available. Recalculate delivery.'], 502);
  }
  $shippingEur = round((float) $quote['amount'], 2);
  $clientShippingEur = $body['shipping_eur'] ?? null;
  if (!is_numeric($clientShippingEur) || abs(round((float) $clientShippingEur, 2) - $shippingEur) > 0.009) {
    ggs_json_response([
      'success' => false,
      'error' => 'The selected delivery price changed. Recalculate delivery before paying.',
    ], 409);
  }
  $shippingProvider = 'eurosender';
  $shippingMethod = 'door_to_door';
  $shippingServiceName = 'Eurosender ' . $quote['label'];
  $shippingQuoteAmount = (float) $quote['amount'];
  $shippingQuoteCurrency = (string) $quote['currency'];
  $eurosenderServiceType = (string) $quote['name'];
  $eurosenderServiceSubtype = (string) $quote['subtype'];
  $eurosenderCourierId = (int) $quote['courier_id'] ?: null;
} elseif ($country === 'RO') {
  $shippingEur = (float) ggs_get_setting('shipping_ro_eur', '5.00');
} elseif (in_array($country, $euCountries, true)) {
  $shippingEur = (float) ggs_get_setting('shipping_eu_eur', '12.00');
} else {
  ggs_json_response(['success' => false, 'error' => 'We only ship within the European Union'], 422);
}

$totalEur = round($subtotalEur + $shippingEur, 2);
$orderNumber = ggs_generate_order_number();
$isDummyCodOrder = $paymentMethod === 'test_cod';
if ($isDummyCodOrder && $shippingProvider !== 'eurosender') {
  ggs_json_response(['success' => false, 'error' => 'Test checkout is only available with Eurosender sandbox shipping'], 422);
}
$orderStatus = $isDummyCodOrder ? 'processing' : 'pending';

$shippingAddress = [
  'street' => $shippingStreet,
  'city' => $body['city'],
  'county' => $county,
  'postal' => $body['postal'],
  'country' => $country,
];
$customerName = trim($body['first_name'] . ' ' . $body['last_name']);
$customerPhone = $body['phone'] ?? '';

$stmt = $db->prepare(
  'INSERT INTO orders
    (order_number, customer_account_id, status, payment_method, customer_type, company_name, company_cui, company_reg, company_address, company_city, company_county, company_postal, company_country, company_vat_payer, customer_name, customer_email, customer_phone, shipping_address, customer_note, items, subtotal_eur, shipping_eur, shipping_provider, shipping_method, shipping_service_id, shipping_service_name, shipping_ooh_id, shipping_ooh_name, shipping_ooh_address, shipping_quote_amount, shipping_quote_currency, shipping_package, eurosender_service_type, eurosender_service_subtype, eurosender_courier_id, eurosender_status, total_eur)
   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$stmt->execute([
  $orderNumber,
  $customerAccountId,
  $orderStatus,
  $paymentMethod,
  $customerType,
  $customerType === 'pj' ? $companyName : null,
  $customerType === 'pj' ? $companyCui : null,
  $customerType === 'pj' ? ($companyReg ?: null) : null,
  $customerType === 'pj' ? $companyAddress : null,
  $customerType === 'pj' ? $companyCity : null,
  $customerType === 'pj' ? $companyCounty : null,
  $customerType === 'pj' ? $companyPostal : null,
  $customerType === 'pj' ? $companyCountry : null,
  $customerType === 'pj' ? ($companyVatPayer ? 1 : 0) : 0,
  $customerName,
  $body['email'],
  $customerPhone,
  json_encode($shippingAddress),
  $body['note'] ?? '',
  json_encode($orderItems),
  $subtotalEur,
  $shippingEur,
  $shippingProvider,
  $shippingMethod,
  $shippingServiceId,
  $shippingServiceName,
  $shippingOohId,
  $shippingOohName,
  $shippingOohAddress,
  $shippingQuoteAmount,
  $shippingQuoteCurrency,
  $shippingPackage ? json_encode($shippingPackage, JSON_UNESCAPED_UNICODE) : null,
  $eurosenderServiceType,
  $eurosenderServiceSubtype,
  $eurosenderCourierId,
  $shippingProvider === 'eurosender' ? 'quoted' : null,
  $totalEur,
]);
$orderId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO order_status_history (order_id, status, note) VALUES (?, ?, ?)')
  ->execute([$orderId, $orderStatus, $isDummyCodOrder
    ? 'Sandbox checkout: dummy cash-on-delivery selection; courier is not asked to collect cash.'
    : 'Order placed']);

if ($isDummyCodOrder) {
  // The dummy checkout is not sent to the courier as COD. Eurosender's own
  // account credit is still used to pay for the sandbox shipment.
  $sandboxBookingStatus = 'failed';
  try {
    $shipment = ggs_eurosender_issue_order($db, $orderId);
    $sandboxBookingStatus = 'booked';
    $db->prepare('INSERT INTO order_status_history (order_id, status, note) VALUES (?, ?, ?)')
      ->execute([$orderId, $orderStatus, 'Eurosender sandbox order created: ' . $shipment['order_code']]);
    $orderStmt = $db->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch() ?: [];
    ggs_notify_new_order($order);
    ggs_send_order_confirmation($order, null);
  } catch (Throwable $error) {
    error_log('Eurosender sandbox booking failed for ' . $orderNumber . ': ' . $error->getMessage());
    $db->prepare('INSERT INTO order_status_history (order_id, status, note) VALUES (?, ?, ?)')
      ->execute([$orderId, $orderStatus, 'Eurosender sandbox booking failed and needs admin review.']);
  }

  ggs_json_response([
    'success' => true,
    'order_number' => $orderNumber,
    'payment_mode' => 'test_cod',
    'eurosender_booking_status' => $sandboxBookingStatus,
  ]);
}

// Charge in whatever currency the customer was actually shown on the
// checkout page (the order summary), not always EUR — otherwise the
// payment popup/widget shows a different amount than what they agreed to,
// which is exactly the mismatch we saw in testing (220 RON on the page vs
// €44.00 in the widget). subtotal/shipping/total stay stored in EUR as the
// canonical bookkeeping currency; only the Revolut charge amount changes.
$requestedCurrency = strtoupper((string) ($body['currency'] ?? 'EUR'));
$chargeCurrency = $requestedCurrency === 'RON' ? 'RON' : 'EUR';
$chargeAmount = $totalEur;
if ($chargeCurrency === 'RON') {
  $rate = (float) ggs_get_setting('eur_ron_rate', '5.00');
  $chargeAmount = round($totalEur * $rate, 2);
}

$revolut = ggs_create_revolut_order($chargeAmount, $chargeCurrency, $orderNumber, $body['email'], $shippingAddress, $customerName, $customerPhone);

if (!$revolut['success']) {
  ggs_json_response(['success' => false, 'error' => $revolut['error'], 'order_number' => $orderNumber], 502);
}

$update = $db->prepare('UPDATE orders SET revolut_order_id = ?, payment_currency = ?, payment_amount = ? WHERE id = ?');
$update->execute([$revolut['id'], $chargeCurrency, $chargeAmount, $orderId]);

ggs_json_response([
  'success' => true,
  'order_number' => $orderNumber,
  'public_id' => $revolut['public_id'],
  'mode' => APP_ENV === 'sandbox' ? 'sandbox' : 'prod',
]);

/**
 * Creates an order on the Revolut Merchant API.
 * https://developer.revolut.com/docs/merchant/create-order
 *
 * @param array{street: string, city: string, postal: string, country: string} $shippingAddress
 */
function ggs_create_revolut_order(
  float $amount,
  string $currency,
  string $orderNumber,
  string $customerEmail,
  array $shippingAddress,
  string $customerName,
  string $customerPhone
): array {
  $payload = json_encode([
    'amount' => (int) round($amount * 100), // minor units
    'currency' => $currency,
    'merchant_order_ext_ref' => $orderNumber,
    'email' => $customerEmail,
    'capture_mode' => 'AUTOMATIC',
    'shipping_address' => [
      'street_line_1' => $shippingAddress['street'],
      'city' => $shippingAddress['city'],
      'postcode' => $shippingAddress['postal'],
      'country_code' => $shippingAddress['country'],
    ],
    'customer' => [
      'name' => $customerName,
      'email' => $customerEmail,
      'phone' => $customerPhone,
    ],
  ]);

  $ch = curl_init(REVOLUT_API_BASE . '/orders');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'Authorization: Bearer ' . REVOLUT_SECRET_KEY,
    ],
    CURLOPT_TIMEOUT => 15,
  ]);

  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $curlError = curl_error($ch);

  if ($response === false || $httpCode >= 400) {
    error_log('Revolut create-order failed: ' . ($curlError ?: $response));
    return ['success' => false, 'error' => 'Payment provider unavailable'];
  }

  $data = json_decode($response, true);
  if (empty($data['id']) || empty($data['public_id'])) {
    return ['success' => false, 'error' => 'Unexpected payment provider response'];
  }

  return ['success' => true, 'id' => $data['id'], 'public_id' => $data['public_id']];
}
