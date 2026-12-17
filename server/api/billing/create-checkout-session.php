<?php
/* Starts a Stripe Checkout session for the "Werbefrei" yearly subscription
 * and hands the client the hosted URL to redirect to. The actual
 * user<->Stripe-customer link and subscription status are only written
 * once Stripe's webhook (webhook.php) confirms the purchase - this
 * endpoint only kicks the flow off.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$cfg = rj_config();

$baseUrl = rtrim($cfg['APP_BASE_URL'], '/');
$successUrl = $baseUrl . '/?billing=success';
$cancelUrl = $baseUrl . '/?billing=cancel';

try {
  $url = rj_stripe_create_checkout_session($user, $successUrl, $cancelUrl);
} catch (RuntimeException $e) {
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['url' => $url]);
