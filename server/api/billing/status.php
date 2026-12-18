<?php
/* Subscription status + invoice list for the logged-in user. ad_free is
 * the one field the frontend's ad-gating actually needs; the rest is for
 * the account dialog's "Abo verwalten" / invoice download UI.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
$user = rj_require_session();
$db = rj_db();

$stmt = $db->prepare('SELECT subscription_status, subscription_current_period_end, stripe_customer_id, manual_ad_free_until FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$row = $stmt->fetch();

$adFree = rj_user_ad_free($row);

$stmt = $db->prepare(
  'SELECT id, invoice_number, issued_at, amount_gross_cents, currency, status, due_at
   FROM invoices WHERE user_id = ? ORDER BY issued_at DESC'
);
$stmt->execute([$user['id']]);
$invoices = array_map(function (array $r): array {
  return [
    'id' => $r['id'],
    'invoice_number' => $r['invoice_number'],
    'issued_at' => rj_datetime_to_iso($r['issued_at']),
    'amount_gross_cents' => (int) $r['amount_gross_cents'],
    'currency' => $r['currency'],
    'status' => $r['status'],
    'due_at' => $r['due_at'],
  ];
}, $stmt->fetchAll());

rj_json_response([
  'ad_free' => $adFree,
  'subscription_status' => $row['subscription_status'],
  'current_period_end' => rj_datetime_to_iso($row['subscription_current_period_end'] ?? null),
  'manual_ad_free_until' => rj_datetime_to_iso($row['manual_ad_free_until'] ?? null),
  'has_subscription' => !empty($row['stripe_customer_id']),
  'invoices' => $invoices,
]);
