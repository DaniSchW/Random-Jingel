<?php
/* Stripe webhook endpoint. No session auth here - Stripe calls this
 * directly, authenticated solely by the signature on the raw request
 * body (rj_stripe_verify_webhook_signature()). All the actual event
 * handling lives in server/lib/billing.php (rj_apply_stripe_webhook_event
 * and friends) so it stays unit-testable without an HTTP round trip.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');

$payload = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
$cfg = rj_config();
$secret = $cfg['STRIPE_WEBHOOK_SECRET'] ?? '';

if ($secret === '' || $secret === 'change-me') {
  rj_json_error('webhook_not_configured', 500);
}
if (!rj_stripe_verify_webhook_signature($payload, $sigHeader, $secret)) {
  rj_json_error('invalid_signature', 400);
}

$event = json_decode($payload, true);
if (!is_array($event) || !isset($event['type'])) {
  rj_json_error('invalid_payload', 400);
}

rj_apply_stripe_webhook_event(rj_db(), $event);

rj_json_response(['received' => true]);
