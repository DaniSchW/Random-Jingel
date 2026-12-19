<?php
/* Verwaltung > Nutzer > Details (Zeile aufklappen): alle gespeicherten
 * Daten eines Kontos inkl. Rechnungsanschrift, Zahlungen, Rechnungen und
 * Land des letzten Logins. Lesend, daher dieselbe Hürde wie users.php
 * (admin oder superadmin). Logik: server/lib/admin_users.php.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/admin_users.php';
require_once __DIR__ . '/../../lib/geoip.php';

rj_require_method('GET');
rj_require_admin();

$userId = (string) ($_GET['user_id'] ?? '');
if ($userId === '' || strlen($userId) > 64) {
  rj_json_error('invalid_input', 400);
}

$db = rj_db();
$detail = rj_admin_user_detail($db, $userId, __DIR__ . '/../../uploads');
if ($detail === null) {
  rj_json_error('user_not_found', 404);
}

// Für Links ins Stripe-Dashboard (Testmodus hat dort eigene URLs).
$secretKey = rj_stripe_settings($db)['secret_key'] ?? '';
$detail['stripe_test_mode'] = (bool) preg_match('/^(sk|rk)_test_/', $secretKey);
$detail['geoip_source'] = rj_geoip_data_version();

rj_json_response($detail);
