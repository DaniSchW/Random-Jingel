<?php
/* Cron-triggered schema migration runner, plus the 30-day stats cleanup
 * (see below) piggybacked onto the same hit rather than needing a second
 * KAS cron entry. There's no SSH on this hosting (All-Inkl) and no
 * long-running process, so - same convention as VolleyOrga's
 * "/cron/{token}" - this is a plain URL that All-Inkl's KAS cron feature
 * hits over HTTP on a schedule. It also drives the hourly "Werbefrei"
 * billing run (renewals, reminders) - so run it at least hourly; every
 * minute is fine too (the billing run throttles itself). Set it up in KAS as:
 *
 *   https://app.random-jingle.com/server/cron/migrate.php?token=<CRON_TOKEN>
 *
 * CRON_TOKEN lives in server/config.php (never committed) precisely so
 * this endpoint - reachable by anyone who knows the URL, since there's no
 * session to require here - can't be used by a stranger to run arbitrary
 * pending migrations early or hammer the DB. Applying an already-applied
 * migration is a no-op (see server/lib/migrate.php), so hitting this twice
 * in the same run is harmless; the token is about who gets to trigger it
 * at all, not about double-runs.
 */
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/response.php';
require_once __DIR__ . '/../lib/migrate.php';
require_once __DIR__ . '/../lib/stats.php';
require_once __DIR__ . '/../lib/billing.php';

rj_require_method('GET');

$cfg = rj_config();
$token = $_GET['token'] ?? '';
if (!isset($cfg['CRON_TOKEN']) || $cfg['CRON_TOKEN'] === '' || $cfg['CRON_TOKEN'] === 'change-me' || !hash_equals($cfg['CRON_TOKEN'], (string) $token)) {
  rj_json_error('unauthorized', 401);
}

$db = rj_db();
$results = rj_run_migrations($db);
$ok = !array_filter($results, fn($r) => $r['status'] === 'failed');

// Piggybacks on this same cron hit rather than needing its own KAS cron
// entry: deletes stats_visits rows older than the 30-day retention window
// (see server/lib/stats.php). Cheap even on every run - a single indexed
// DELETE, independent of whether any migration was pending.
$statsDeleted = rj_cleanup_old_stats($db);

// "Werbefrei"-Abrechnung (Verlängerungen, Erinnerungen, Fehlschläge, Ablauf -
// see server/lib/adfree.php). Throttles itself to once per
// RJ_ADFREE_RUN_INTERVAL_MINUTES, so calling this cron every minute is fine.
// Only after all migrations succeeded (it needs migration 0008's columns).
$billing = null;
if ($ok) {
  try {
    $billing = rj_adfree_run($db);
  } catch (Throwable $e) {
    error_log('Random Jingle: Abrechnungslauf fehlgeschlagen: ' . $e->getMessage());
    $billing = ['error' => $e->getMessage()];
  }
}

rj_json_response(['ok' => $ok, 'results' => $results, 'stats_rows_deleted' => $statsDeleted, 'billing' => $billing], $ok ? 200 : 500);
