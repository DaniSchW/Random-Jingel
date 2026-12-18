<?php
/* Verwaltung > Nutzer: einen Account manuell und zeitlich befristet
 * werbefrei schalten (oder die Freischaltung widerrufen) - unabhängig von
 * Stripe. Eigenständige "Schnell-Freischaltung" ohne zugehörige Rechnung;
 * siehe invoice-create.php für den Fall, dass die Freischaltung an eine
 * Rechnung gekoppelt sein soll. Superadmin-only, wie invoice-create.php.
 *
 * days: Anzahl Tage ab jetzt, <= 0 für dauerhaft, null zum Widerrufen.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
rj_require_superadmin();

$body = rj_json_body();
$userId = (string) ($body['user_id'] ?? '');
if ($userId === '') {
  rj_json_error('invalid_input', 400);
}

$db = rj_db();
$stmt = $db->prepare('SELECT id FROM users WHERE id = ?');
$stmt->execute([$userId]);
if (!$stmt->fetch()) {
  rj_json_error('user_not_found', 404);
}

$daysRaw = array_key_exists('days', $body) ? $body['days'] : null;
$days = $daysRaw === null ? null : (int) $daysRaw;

rj_set_manual_ad_free($db, $userId, $days);

rj_json_response(['ok' => true]);
