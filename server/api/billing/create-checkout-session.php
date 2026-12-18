<?php
/* Starts the Stripe Checkout for "Werbefrei" (own yearly billing, see
 * server/lib/adfree.php): the first year is paid right away and the
 * payment method is saved for the automatic renewal. The purchase itself
 * is booked by confirm.php (return from Checkout) or the webhook.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$db = rj_db();
$cfg = rj_config();

$stmt = $db->prepare('SELECT adfree_paid_until FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$paidUntil = rj_dt($stmt->fetchColumn() ?: null);
if ($paidUntil && $paidUntil > rj_utc_now()) {
  rj_json_error('already_active', 409, 'Werbefrei ist bereits aktiv.');
}

try {
  $url = rj_adfree_create_checkout($db, $user, rtrim($cfg['APP_BASE_URL'], '/'));
} catch (RuntimeException $e) {
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['url' => $url]);
