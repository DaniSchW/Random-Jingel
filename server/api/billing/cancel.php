<?php
/* Kündigung aus der App (zweiter Schritt nach der Bestätigungsabfrage im
 * Konto-Dialog). Wirksam zum Ende der bezahlten Laufzeit, Bestätigung per
 * E-Mail (§ 312k BGB). Ohne Anmeldung: cancel-public.php.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();

$result = rj_adfree_cancel(rj_db(), $user['id'], 'app');
rj_json_response([
  'status' => $result['status'],
  'effective_at' => $result['effective_at'] ? $result['effective_at']->format(DateTime::ATOM) : null,
]);
