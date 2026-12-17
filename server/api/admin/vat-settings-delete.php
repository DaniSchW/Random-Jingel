<?php
/* Verwaltung > Steuer: removes a scheduled VAT regime entry. Only allowed
 * while it's still in the future - once an entry's effective_from has
 * passed, it may already be the one rj_current_vat_setting() is using (or
 * have been used for an already-issued invoice's VAT treatment), so
 * deleting it retroactively would be misleading rather than deleting
 * something that never took effect.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$id = (int) ($body['id'] ?? 0);
if ($id <= 0) {
  rj_json_error('invalid_id', 400);
}

$db = rj_db();
$stmt = $db->prepare('SELECT effective_from FROM billing_vat_settings WHERE id = ?');
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) {
  rj_json_error('not_found', 404);
}
if (strtotime($row['effective_from'] . ' UTC') <= time()) {
  rj_json_error('already_effective', 400, 'Diese Regelung ist bereits aktiv oder vergangen und kann nicht gelöscht werden.');
}

$db->prepare('DELETE FROM billing_vat_settings WHERE id = ?')->execute([$id]);

rj_json_response(['ok' => true]);
