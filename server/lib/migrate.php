<?php
/* Shared logic for server/cron/migrate.php (the cron-triggered runner) and
 * server/api/admin/status.php (which just wants the pending count).
 *
 * How it works: every file in server/migrations/ is a plain .sql file,
 * named so sorting by filename gives the right order (0001_..., 0002_...).
 * A schema_migrations table (created on demand, below) records which
 * filenames have already run. A pending file's statements are executed in
 * order; once all succeed, the filename is recorded so it never runs
 * again.
 *
 * MySQL auto-commits DDL per statement, so there is no real transactional
 * rollback for a half-applied migration - the mitigation here is the same
 * one server/schema.sql has always relied on: every statement must be
 * written to be safe to re-run. Where MySQL itself has no IF NOT EXISTS
 * for that (e.g. CREATE INDEX), rj_run_migrations() tolerates the specific
 * "this already exists" error codes instead of failing the migration -
 * see $tolerableErrorCodes below.
 */

function rj_migrations_dir(): string {
  return __DIR__ . '/../migrations';
}

function rj_ensure_migrations_table(PDO $db): void {
  $db->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
      version VARCHAR(255) NOT NULL PRIMARY KEY,
      applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
  );
}

// Filenames of every migration, in run order (sorted - the numeric prefix
// is what makes that order meaningful).
function rj_list_migration_files(): array {
  $files = glob(rj_migrations_dir() . '/*.sql') ?: [];
  $names = array_map('basename', $files);
  sort($names, SORT_STRING);
  return $names;
}

function rj_applied_migrations(PDO $db): array {
  rj_ensure_migrations_table($db);
  return $db->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
}

function rj_pending_migrations(PDO $db): array {
  return array_values(array_diff(rj_list_migration_files(), rj_applied_migrations($db)));
}

// Splits a .sql file's content into individual statements. Good enough for
// this project's migrations (no semicolons inside string literals) without
// needing a real SQL parser: strip full-line "--" comments first (so a
// statement immediately preceded by one isn't merged into it and dropped
// as "comment-only"), then split on every remaining semicolon.
function rj_split_sql_statements(string $sql): array {
  $withoutComments = preg_replace('/^\s*--.*$/m', '', $sql);
  $statements = [];
  foreach (explode(';', $withoutComments) as $chunk) {
    $trimmed = trim($chunk);
    if ($trimmed !== '') $statements[] = $trimmed;
  }
  return $statements;
}

// MySQL error codes meaning "the thing this statement creates already
// exists" - expected and harmless when re-running a migration whose
// CREATE INDEX/ADD COLUMN/ADD CONSTRAINT statements have no native IF NOT
// EXISTS guard.
const RJ_TOLERABLE_MIGRATION_ERRORS = [1061, 1060, 1050, 1826];

// Runs every pending migration file in order. Stops at the first file that
// genuinely fails (a non-tolerable error) and does not mark it applied, so
// the next run retries it after the underlying problem is fixed. Returns
// one result per file that was attempted.
function rj_run_migrations(PDO $db): array {
  rj_ensure_migrations_table($db);
  $applied = rj_applied_migrations($db);
  $results = [];

  foreach (rj_list_migration_files() as $file) {
    if (in_array($file, $applied, true)) continue;

    $sql = file_get_contents(rj_migrations_dir() . '/' . $file);
    $statements = rj_split_sql_statements($sql);
    $warnings = [];
    $failed = null;

    foreach ($statements as $statement) {
      try {
        $db->exec($statement);
      } catch (PDOException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if (in_array($code, RJ_TOLERABLE_MIGRATION_ERRORS, true)) {
          $warnings[] = $e->getMessage();
          continue;
        }
        $failed = $e->getMessage();
        break;
      }
    }

    if ($failed !== null) {
      $results[] = ['file' => $file, 'status' => 'failed', 'error' => $failed];
      break; // don't attempt later migrations on top of a broken one
    }

    $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$file]);
    $results[] = ['file' => $file, 'status' => 'applied', 'warnings' => $warnings];
  }

  return $results;
}
