<?php
/* "Werbefrei"-Status + Rechnungen des angemeldeten Nutzers für den
 * Konto-Dialog. ad_free ist das eine Feld, das die Werbe-Logik braucht;
 * adfree beschreibt die eigene Jahresabrechnung (Laufzeit, Verlängerung,
 * Kündigung, Zahlungsmittel), offer den aktuellen Preis für Neukunden.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
$user = rj_require_session();
$db = rj_db();

$stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$row = $stmt->fetch();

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

$legacyActive = !empty($row['stripe_subscription_id'])
  && in_array($row['subscription_status'], ['active', 'trialing', 'past_due'], true);

rj_json_response([
  'ad_free' => rj_user_ad_free($row),
  'adfree' => rj_adfree_status_for_user($db, $row),
  'offer' => [
    'purchasable' => rj_adfree_purchasable($db),
    'price_cents' => rj_adfree_price_cents($db),
    'currency' => 'eur',
  ],
  // Altes Stripe-Abo (vor der Umstellung): weiter über das Stripe-Portal.
  'subscription_status' => $row['subscription_status'],
  'current_period_end' => rj_datetime_to_iso($row['subscription_current_period_end'] ?? null),
  'has_subscription' => $legacyActive,
  'manual_ad_free_until' => rj_datetime_to_iso($row['manual_ad_free_until'] ?? null),
  'invoices' => $invoices,
]);
