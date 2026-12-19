<?php
/* Startet den Stripe Checkout für ein Jahr "Werbefrei" (eigene
 * Jahresabrechnung ohne automatische Verlängerung, siehe
 * server/lib/adfree.php) - Erstkauf oder Verlängerung zum aktuellen Preis.
 * Erfordert accept_terms = true: der Kunde hat AGB, sofortigen Beginn und
 * den Hinweis zum Wertersatz beim Widerruf bestätigt.
 * Verbucht wird der Kauf über confirm.php (Rückkehr) oder den Webhook.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();
$body = rj_json_body();
$db = rj_db();
$cfg = rj_config();

if (($body['accept_terms'] ?? false) !== true) {
  rj_json_error('terms_required', 400, 'Bitte bestätige zuerst die Bedingungen.');
}

$now = rj_utc_now();
$stmt = $db->prepare('SELECT adfree_paid_until FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
if (!rj_adfree_can_extend(rj_dt($stmt->fetchColumn() ?: null), $now)) {
  rj_json_error('already_active', 409, 'Werbefrei ist bereits aktiv.');
}
if (rj_adfree_has_processing_payment($db, $user['id'])) {
  rj_json_error('payment_processing', 409, 'Eine Zahlung wird noch verarbeitet.');
}

$db->prepare('UPDATE users SET adfree_terms_accepted_at = ? WHERE id = ?')->execute([rj_dt_sql($now), $user['id']]);

try {
  $url = rj_adfree_create_checkout($db, $user, rtrim($cfg['APP_BASE_URL'], '/'), $now);
} catch (RuntimeException $e) {
  rj_json_error('stripe_error', 502, $e->getMessage());
}

rj_json_response(['url' => $url]);
