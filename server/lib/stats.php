<?php
/* Shared logic for the minimal, cookieless usage-stats feature: how many
 * app sessions happened and how long they lasted, nothing else. No IP, no
 * identifiers, no device info is ever stored - see js/stats.js and
 * server/api/stats/track.php for how a row gets here.
 */

// Rows older than this are deleted on every cron/migrate.php run (see
// rj_cleanup_old_stats below) - the retention window the user asked for.
const RJ_STATS_RETENTION_DAYS = 30;

function rj_cleanup_old_stats(PDO $db): int {
  $stmt = $db->prepare('DELETE FROM stats_visits WHERE visited_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)');
  $stmt->execute([RJ_STATS_RETENTION_DAYS]);
  return $stmt->rowCount();
}
