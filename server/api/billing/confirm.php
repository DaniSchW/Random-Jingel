<?php
/* Return from Stripe Checkout (?billing=success|pm_updated&session_id=...):
 * books the purchase / new payment method right away instead of waiting
 * for the webhook. Only for the logged-in user's own session.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$body = rj_json_body();
$sessionId = (string) ($body['session_id'] ?? '');
if (!rj_adfree_checkout_session_id_valid($sessionId)) {
  rj_json_error('invalid_session_id', 400);
}

try {
  $state = rj_adfree_confirm_checkout(rj_db(), $user, $sessionId);
} catch (RuntimeException $e) {
  if ($e->getMessage() === 'forbidden') rj_json_error('forbidden', 403);
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['state' => $state]);
