<?php
/* Verwaltung > Status: an authenticated, richer sibling of
 * server/api/health.php (which stays public and unauthenticated so it
 * works even before anyone can log in). Covers the same DB/schema/upload
 * checks plus things only relevant once the app is actually running:
 * PHP version, free disk space, total storage used, and the live TLS
 * certificate's remaining lifetime on APP_BASE_URL's host.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/migrate.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
rj_require_admin();

function rj_dir_size_recursive(string $dir): int {
  if (!is_dir($dir)) return 0;
  $total = 0;
  foreach (scandir($dir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    $path = $dir . '/' . $entry;
    $total += is_dir($path) ? rj_dir_size_recursive($path) : filesize($path);
  }
  return $total;
}

// Opens a brief TLS connection to read the live certificate's expiry -
// doesn't touch the DB or secrets, just what any browser visiting the
// site would see.
function rj_ssl_days_left(string $host): array {
  $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
  $client = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
  if (!$client) {
    return ['days_left' => null, 'error' => $errstr ?: 'Verbindung fehlgeschlagen'];
  }
  $params = stream_context_get_params($client);
  fclose($client);
  $cert = $params['options']['ssl']['peer_certificate'] ?? null;
  if (!$cert) {
    return ['days_left' => null, 'error' => 'Zertifikat nicht lesbar'];
  }
  $info = openssl_x509_parse($cert);
  if (!$info || !isset($info['validTo_time_t'])) {
    return ['days_left' => null, 'error' => 'Zertifikat nicht lesbar'];
  }
  $days = (int) floor(($info['validTo_time_t'] - time()) / 86400);
  return ['days_left' => $days, 'error' => null];
}

$result = ['checks' => []];

try {
  $db = rj_db();
  $result['checks']['db_connection'] = ['ok' => true, 'detail' => null];
} catch (Throwable $e) {
  rj_json_response(['checks' => ['db_connection' => ['ok' => false, 'detail' => $e->getMessage()]]], 500);
}

$expectedTables = ['users', 'sessions', 'auth_tokens', 'auth_rate_limits', 'categories', 'jingles', 'user_settings'];
$existing = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$missing = array_values(array_diff($expectedTables, $existing));
$result['checks']['schema'] = $missing
  ? ['ok' => false, 'detail' => 'Fehlende Tabellen: ' . implode(', ', $missing)]
  : ['ok' => true, 'detail' => count($existing) . ' Tabellen gefunden'];

$uploadsDir = __DIR__ . '/../../uploads';
$uploadsWritable = is_writable($uploadsDir);
$result['checks']['uploads_dir_writable'] = ['ok' => $uploadsWritable, 'detail' => $uploadsWritable ? null : "{$uploadsDir} ist nicht beschreibbar"];

$pendingMigrations = rj_pending_migrations($db);
$result['checks']['migrations'] = [
  'ok' => count($pendingMigrations) === 0,
  'detail' => count($pendingMigrations) === 0 ? null : implode(', ', $pendingMigrations),
];

$mailAvailable = function_exists('mail');
$result['checks']['mail_function_available'] = ['ok' => $mailAvailable, 'detail' => $mailAvailable ? null : 'mail() ist nicht verfügbar'];

// Never exposes the actual key/secret values (not even partially) - just
// whether they were set at all, so an admin can tell at a glance if the
// "Werbefrei"-Abo is actually wired up. See server/api/admin/stripe-
// settings.php (superadmin-only) for where they're actually entered.
$stripeSettings = rj_stripe_settings($db);
$stripeKeysSet = $stripeSettings['secret_key'] !== '' && $stripeSettings['webhook_secret'] !== '';
$result['checks']['stripe_configured'] = [
  'ok' => $stripeKeysSet,
  'detail' => $stripeKeysSet ? null : 'In Verwaltung > Stripe eintragen',
];

// Erinnerungs-Mails und nachgeholte Rechnungen laufen über den Cron
// (server/cron/migrate.php).
// Nur relevant, sobald es überhaupt Werbefrei-Kunden gibt.
$lastRun = rj_dt(rj_adfree_last_run($db));
$hasCustomers = (int) $db->query('SELECT COUNT(*) FROM users WHERE adfree_paid_until > UTC_TIMESTAMP()')->fetchColumn() > 0;
$runOk = $lastRun !== null && $lastRun > rj_utc_now()->modify('-3 hours');
$result['checks']['billing_cron'] = [
  'ok' => (!$hasCustomers && $lastRun === null) ? null : $runOk,
  'detail' => $lastRun ? $lastRun->format(DateTime::ATOM) : null,
];

$diskFree = @disk_free_space($uploadsDir);
$result['checks']['disk_free'] = ['ok' => $diskFree === false || $diskFree > 500 * 1024 * 1024, 'detail' => $diskFree === false ? null : $diskFree];

$cfg = rj_config();
$host = parse_url($cfg['APP_BASE_URL'] ?? '', PHP_URL_HOST);
if ($host) {
  $ssl = rj_ssl_days_left($host);
  $result['checks']['ssl'] = ['ok' => $ssl['error'] === null && $ssl['days_left'] !== null && $ssl['days_left'] > 14, 'detail' => $ssl['error'] ?? $ssl['days_left']];
} else {
  $result['checks']['ssl'] = ['ok' => null, 'detail' => null];
}

$userCount = (int) $db->query('SELECT COUNT(*) AS n FROM users')->fetch()['n'];
$jingleCount = (int) $db->query('SELECT COUNT(*) AS n FROM jingles WHERE deleted = 0')->fetch()['n'];
$storageBytes = rj_dir_size_recursive($uploadsDir);

$result['totals'] = [
  'user_count' => $userCount,
  'jingle_count' => $jingleCount,
  'storage_bytes' => $storageBytes,
  'php_version' => PHP_VERSION,
];

rj_json_response($result);
