<?php
/* Verwaltung > Nutzung: the 30-day usage overview (visit count + average
 * duration per day), fed by server/api/stats/track.php. Admin/superadmin
 * only, like the rest of Verwaltung.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/stats.php';

rj_require_method('GET');
rj_require_admin();

$db = rj_db();

$stmt = $db->prepare(
  'SELECT DATE(visited_at) AS day, COUNT(*) AS visits, AVG(duration_seconds) AS avg_duration
   FROM stats_visits
   WHERE visited_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
   GROUP BY DATE(visited_at)
   ORDER BY day DESC'
);
$stmt->execute([RJ_STATS_RETENTION_DAYS]);
$days = array_map(function ($row) {
  return [
    'date' => $row['day'],
    'visits' => (int) $row['visits'],
    'avg_duration_seconds' => (int) round((float) $row['avg_duration']),
  ];
}, $stmt->fetchAll());

$totalsStmt = $db->prepare(
  'SELECT COUNT(*) AS visits, AVG(duration_seconds) AS avg_duration
   FROM stats_visits
   WHERE visited_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)'
);
$totalsStmt->execute([RJ_STATS_RETENTION_DAYS]);
$totalsRow = $totalsStmt->fetch();

rj_json_response([
  'days' => $days,
  'totals' => [
    'visits' => (int) $totalsRow['visits'],
    'avg_duration_seconds' => $totalsRow['avg_duration'] !== null ? (int) round((float) $totalsRow['avg_duration']) : 0,
  ],
]);
