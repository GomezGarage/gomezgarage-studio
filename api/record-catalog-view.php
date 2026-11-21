<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/product-views.php';

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function ggs_catalog_view_response(int $status): void
{
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(['success' => $status < 400], JSON_THROW_ON_ERROR);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Allow: POST');
  ggs_catalog_view_response(405);
}
$raw = file_get_contents('php://input', false, null, 0, 257);
if (!is_string($raw) || strlen($raw) > 256
    || !isset($_SERVER['HTTP_ORIGIN']) || !hash_equals(ALLOWED_ORIGIN, $_SERVER['HTTP_ORIGIN'])
    || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
  ggs_catalog_view_response(400);
}
try {
  $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
  ggs_catalog_view_response(400);
}
if (!is_array($body) || array_keys($body) !== ['page'] || $body['page'] !== 'products') {
  ggs_catalog_view_response(400);
}
try {
  ggs_record_catalog_view(ggs_db());
  ggs_catalog_view_response(200);
} catch (Throwable $error) {
  ggs_catalog_view_response(503);
}
