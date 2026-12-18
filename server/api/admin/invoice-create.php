<?php
/* Verwaltung > Rechnungen: manuelle Rechnung für einen Nutzer anlegen -
 * entweder sofort als bezahlt (z.B. bar/PayPal außerhalb von Stripe) oder
 * als offene Rechnung mit Zahlungsziel (Überweisung), die später über
 * invoice-mark-paid.php als bezahlt markiert wird. Optional kann die
 * Rechnung Werbefrei für eine bestimmte Dauer (oder dauerhaft) freischalten
 * - unabhängig von Stripe, siehe server/lib/billing.php. Superadmin-only,
 * wie vat-settings-create.php: das Anlegen von Rechnungen hat finanzielle/
 * rechtliche Tragweite, anders als die reine Ansicht in invoices.php.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/invoice.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$userId = (string) ($body['user_id'] ?? '');
$grossCents = (int) ($body['amount_gross_cents'] ?? 0);
$description = trim((string) ($body['description'] ?? ''));
$paymentMode = (string) ($body['payment_mode'] ?? '');
$dueDays = (int) ($body['due_days'] ?? 14);
$grantsAdFreeDaysRaw = array_key_exists('grants_ad_free_days', $body) ? $body['grants_ad_free_days'] : null;

if ($userId === '' || $grossCents <= 0 || $description === '' || !in_array($paymentMode, ['paid', 'open'], true)) {
  rj_json_error('invalid_input', 400);
}

$db = rj_db();
$stmt = $db->prepare('SELECT id, email FROM users WHERE id = ?');
$stmt->execute([$userId]);
$user = $stmt->fetch();
if (!$user) {
  rj_json_error('user_not_found', 404);
}

$customerName = trim((string) ($body['customer_name'] ?? ''));
$billingAddress = $customerName === '' ? null : [
  'name' => $customerName,
  'line1' => trim((string) ($body['customer_address_line1'] ?? '')) ?: null,
  'line2' => trim((string) ($body['customer_address_line2'] ?? '')) ?: null,
  'zip' => trim((string) ($body['customer_zip'] ?? '')) ?: null,
  'city' => trim((string) ($body['customer_city'] ?? '')) ?: null,
  'country' => trim((string) ($body['customer_country'] ?? '')) ?: null,
];

$charge = [
  'amount_gross_cents' => $grossCents,
  'currency' => 'eur',
  'status' => $paymentMode,
  'source' => 'manual',
  'description' => $description,
];
if ($paymentMode === 'open') {
  $charge['due_at'] = new DateTime('+' . max(1, $dueDays) . ' days');
}
if ($grantsAdFreeDaysRaw !== null) {
  $charge['grants_ad_free_days'] = (int) $grantsAdFreeDaysRaw;
}

$invoice = rj_create_invoice($db, $user['id'], $user['email'], $charge, $billingAddress);

rj_json_response(['ok' => true, 'invoice' => $invoice]);
