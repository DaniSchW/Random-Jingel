<?php
/* Verwaltung > Steuer: schedules a new VAT regime entry, effective from a
 * given point in time (usually the future - e.g. "Regelbesteuerung ab
 * 1.1.2027"). Never rewrites or touches any invoice already issued; those
 * each captured their own kleinunternehmer/vat_rate_percent at issuance
 * time (server/lib/invoice.php) and stay as they were.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$effectiveFromIso = (string) ($body['effective_from'] ?? '');
$kleinunternehmer = !empty($body['kleinunternehmer']);
$vatRatePercent = $kleinunternehmer ? 0.0 : (float) ($body['vat_rate_percent'] ?? 0);

$effectiveFrom = rj_iso_to_datetime($effectiveFromIso);
if ($effectiveFrom === null) {
  rj_json_error('invalid_effective_from', 400);
}
if (!$kleinunternehmer && ($vatRatePercent <= 0 || $vatRatePercent > 100)) {
  rj_json_error('invalid_vat_rate', 400, 'MwSt.-Satz muss zwischen 0 und 100 liegen.');
}

$db = rj_db();
$db->prepare(
  'INSERT INTO billing_vat_settings (effective_from, kleinunternehmer, vat_rate_percent) VALUES (?, ?, ?)'
)->execute([$effectiveFrom, $kleinunternehmer ? 1 : 0, $vatRatePercent]);

rj_json_response(['ok' => true]);
