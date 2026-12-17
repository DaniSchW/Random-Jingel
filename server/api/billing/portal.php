<?php
/* Starts a Stripe Billing Portal session so a subscriber can update their
 * payment method or cancel self-service - satisfies the German
 * "Kündigungsbutton" requirement (§ 312k BGB) via Stripe's own portal
 * rather than a custom-built cancellation flow.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$cfg = rj_config();

$stmt = rj_db()->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$customerId = $stmt->fetchColumn();
if (!$customerId) {
  rj_json_error('no_subscription', 400, 'Kein Abo vorhanden.');
}

$returnUrl = rtrim($cfg['APP_BASE_URL'], '/') . '/';

try {
  $url = rj_stripe_create_portal_session($customerId, $returnUrl);
} catch (RuntimeException $e) {
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['url' => $url]);
