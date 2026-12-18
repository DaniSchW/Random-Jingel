<?php
/* Öffentliche Kündigung ohne Anmeldung (kuendigen.html, § 312k BGB).
 * Antwortet immer gleich, egal ob es zur E-Mail-Adresse ein Konto gibt -
 * sonst ließe sich damit prüfen, wer Random Jingle nutzt. Die Bestätigung
 * geht per E-Mail an die Adresse des Kontos, der Betreiber bekommt jede
 * Kündigung zusätzlich gemeldet.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$body = rj_json_body();
$email = trim((string) ($body['email'] ?? ''));
$name = trim((string) ($body['name'] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
  rj_json_error('invalid_email', 400, 'Bitte eine gültige E-Mail-Adresse angeben.');
}
if (!rj_check_rate_limit('cancel-public:' . rj_client_ip(), 10, 3600)) {
  rj_json_error('rate_limited', 429, 'Zu viele Anfragen. Bitte später erneut versuchen.');
}

$now = rj_utc_now();
rj_adfree_cancel_by_email(rj_db(), $email, $name !== '' ? $name : null, $now);

rj_json_response(['ok' => true, 'received_at' => $now->format(DateTime::ATOM)]);
