<?php
/* Verwaltung > Stripe: saves whichever of the three Stripe credential
 * fields were submitted. Each key absent from the request body leaves that
 * value untouched (so re-saving the price id, say, never wipes an already-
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
$fields = ['secret_key', 'webhook_secret', 'price_id_adfree_yearly'];
$values = [];
foreach ($fields as $field) {
  if (!array_key_exists($field, $body)) continue;
  $values[$field] = trim((string) $body[$field]);
}

if (!$values) {
  rj_json_error('nothing_to_save', 400);
}

$db = rj_db();
rj_save_stripe_settings($db, $values);

rj_json_response(['ok' => true]);
