<?php
/* Verwaltung > Stripe: saves whichever of the Stripe credential fields
 * and the "Werbefrei" price (adfree_price_cents, applies to every purchase
 * and renewal from now on - running years are never re-priced) were submitted.
 * Each key absent from the request body leaves that value untouched (so
 * re-saving the price, say, never wipes an already-
 * set secret key just because the frontend left that field blank) - an
 * empty string explicitly clears that one field. See rj_save_stripe_
 * settings() in server/lib/billing.php for where this actually writes.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$fields = ['secret_key', 'webhook_secret'];
$values = [];
foreach ($fields as $field) {
  if (!array_key_exists($field, $body)) continue;
  $values[$field] = trim((string) $body[$field]);
}

$price = null;
if (array_key_exists('adfree_price_cents', $body)) {
  $price = filter_var($body['adfree_price_cents'], FILTER_VALIDATE_INT);
  if ($price === false || $price < RJ_ADFREE_MIN_PRICE_CENTS || $price > RJ_ADFREE_MAX_PRICE_CENTS) {
    rj_json_error('invalid_price', 400, 'Der Preis muss zwischen 0,50 € und 1.000,00 € liegen.');
  }
}

if (!$values && $price === null) {
  rj_json_error('nothing_to_save', 400);
}

$db = rj_db();
if ($values) rj_save_stripe_settings($db, $values);
if ($price !== null) rj_adfree_save_price_cents($db, $price);

rj_json_response(['ok' => true]);
