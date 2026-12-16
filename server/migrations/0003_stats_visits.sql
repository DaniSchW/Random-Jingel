-- Minimal, cookieless usage statistics: just how many app sessions
-- happened and how long they lasted, nothing else (no IP, no identifiers,
-- no device info). See js/stats.js and server/api/stats/track.php for how
-- rows get here, and server/lib/stats.php for the 30-day retention
-- cleanup that runs on every cron/migrate.php hit.

CREATE TABLE IF NOT EXISTS stats_visits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  visited_at DATETIME NOT NULL,
  duration_seconds INT UNSIGNED NOT NULL,
  INDEX idx_visited_at (visited_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
