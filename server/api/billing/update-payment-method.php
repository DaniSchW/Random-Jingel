<?php
/* "Zahlungsmittel ändern": Stripe Checkout in setup mode (no charge). If a
 * renewal is currently failing, it is retried right after the new method
 * is saved (see rj_adfree_setup_completed()).
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$cfg = rj_config();

try {
  $url = rj_adfree_create_setup_checkout(rj_db(), $user, rtrim($cfg['APP_BASE_URL'], '/'));
} catch (RuntimeException $e) {
  if ($e->getMessage() === 'no_customer') rj_json_error('no_customer', 400, 'Noch kein Werbefrei gekauft.');
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['url' => $url]);
