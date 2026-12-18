<?php
/* Verwaltung > Rechnungen: every issued invoice across all users, so an
 * admin can see who got which invoice without needing direct DB access.
 * Read-only overview - rj_require_admin() (same bar as users.php), not
 * superadmin-only like the VAT regime itself, since this is just viewing
 * already-issued records, not changing financial/legal settings.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';

rj_require_method('GET');
rj_require_admin();

$db = rj_db();
$stmt = $db->query(
  "SELECT i.id, i.invoice_number, i.issued_at, i.user_id, u.email AS user_email,
          i.customer_name, i.customer_email, i.amount_gross_cents, i.currency,
          i.kleinunternehmer, i.vat_rate_percent,
          i.status, i.source, i.due_at, i.paid_at, i.grants_ad_free_days, i.line_description
   FROM invoices i
   JOIN users u ON u.id = i.user_id
   ORDER BY i.issued_at DESC"
);

$rows = array_map(function (array $row): array {
  return [
    'id' => $row['id'],
    'invoice_number' => $row['invoice_number'],
    'issued_at' => rj_datetime_to_iso($row['issued_at']),
    'user_id' => $row['user_id'],
    'user_email' => $row['user_email'],
    'customer_name' => $row['customer_name'],
    'customer_email' => $row['customer_email'],
    'amount_gross_cents' => (int) $row['amount_gross_cents'],
    'currency' => $row['currency'],
    'kleinunternehmer' => (bool) $row['kleinunternehmer'],
    'vat_rate_percent' => (float) $row['vat_rate_percent'],
    'status' => $row['status'],
    'source' => $row['source'],
    'due_at' => $row['due_at'],
    'paid_at' => rj_datetime_to_iso($row['paid_at']),
    'grants_ad_free_days' => $row['grants_ad_free_days'] !== null ? (int) $row['grants_ad_free_days'] : null,
    'line_description' => $row['line_description'],
  ];
}, $stmt->fetchAll());

rj_json_response($rows);
