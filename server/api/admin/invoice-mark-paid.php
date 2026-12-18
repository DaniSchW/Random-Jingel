<?php
/* Verwaltung > Rechnungen: eine offene manuelle Rechnung (Überweisung) als
 * bezahlt markieren, sobald der Zahlungseingang geprüft wurde. Setzt
 * paid_at und schaltet - falls die Rechnung das vorsieht - Werbefrei für
 * den Nutzer frei (server/lib/billing.php: rj_mark_invoice_paid()).
 * Superadmin-only, wie invoice-create.php.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$id = (string) ($body['id'] ?? '');
if ($id === '') {
  rj_json_error('invalid_input', 400);
}

$db = rj_db();
$ok = rj_mark_invoice_paid($db, $id);
if (!$ok) {
  rj_json_error('not_open', 409, 'Rechnung ist nicht offen oder existiert nicht.');
}

rj_json_response(['ok' => true]);
