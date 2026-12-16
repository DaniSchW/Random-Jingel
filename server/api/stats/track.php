<?php
/* Public, anonymous "visit ended" beacon - see js/stats.js. Deliberately
 * collects nothing beyond how long the tab was open: no IP, no user
 * agent, no cookie/session, no identifier of any kind. The in-memory
 * timer that produces $duration lives only for the page's lifetime on
 * the client and is never persisted there either (not even
 * sessionStorage), so there's nothing here that could link two visits
 * together - that's what keeps this genuinely cookieless and
 * consent-free rather than just "no cookies, but fingerprinted".
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';

rj_require_method('POST');

$body = rj_json_body();
$duration = $body['duration'] ?? null;

// sendBeacon can't set a custom header or be read for a response, so this
// is the only sanity check available - reject anything that isn't a
// plausible visit length. A rejected/bad value is just dropped, never
// something that could corrupt the aggregate stats.
if (!is_int($duration) && !is_float($duration)) {
  rj_json_error('invalid_duration', 400);
}
$duration = (int) round($duration);
if ($duration < 0 || $duration > 86400) {
  rj_json_error('invalid_duration', 400);
}

$db = rj_db();
$db->prepare('INSERT INTO stats_visits (visited_at, duration_seconds) VALUES (UTC_TIMESTAMP(), ?)')
  ->execute([$duration]);

rj_json_response(['ok' => true]);
