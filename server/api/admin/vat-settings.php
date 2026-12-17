<?php
/* Verwaltung > Steuer: lists every scheduled VAT regime entry
 * (Kleinunternehmer/§19 UStG <-> Regelbesteuerung) plus the one that
 * actually applies right now, per server/lib/billing.php's
 * rj_current_vat_setting(). Superadmin-only, like every other write-
 * adjacent thing in Verwaltung that affects money/legal documents.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
rj_require_superadmin();

$db = rj_db();

$stmt = $db->query('SELECT id, effective_from, kleinunternehmer, vat_rate_percent, created_at FROM billing_vat_settings ORDER BY effective_from DESC');
$entries = array_map(function (array $row): array {
  return [
    'id' => (int) $row['id'],
    'effective_from' => rj_datetime_to_iso($row['effective_from']),
    'kleinunternehmer' => (bool) $row['kleinunternehmer'],
    'vat_rate_percent' => (float) $row['vat_rate_percent'],
    'created_at' => rj_datetime_to_iso($row['created_at']),
  ];
}, $stmt->fetchAll());

rj_json_response([
  'current' => rj_current_vat_setting($db),
  'entries' => $entries,
]);
