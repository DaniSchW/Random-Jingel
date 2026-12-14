<?php
/* Verwaltung > Nutzer > Account löschen. Superadmin-only, and only with
 * the account's email typed again (same confirm-by-typing pattern as the
 * rest of the app's destructive actions) - this is permanent and takes
 * every category/jingle/session of that user with it via ON DELETE
 * CASCADE, plus their uploaded audio files on disk.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';

rj_require_method('POST');
$actor = rj_require_superadmin();

$body = rj_json_body();
$userId = (string)($body['user_id'] ?? '');
$confirm = trim((string)($body['confirm'] ?? ''));

if (!preg_match('/^[0-9a-fA-F-]{36}$/', $userId)) {
  rj_json_error('invalid_user_id', 400);
}
if ($userId === $actor['id']) {
  rj_json_error('cannot_delete_self', 400, 'Du kannst dich nicht selbst löschen.');
}

$db = rj_db();
$stmt = $db->prepare('SELECT id, email FROM users WHERE id = ?');
$stmt->execute([$userId]);
$target = $stmt->fetch();
if (!$target) {
  rj_json_error('not_found', 404);
}
if (strcasecmp($confirm, $target['email']) !== 0) {
  rj_json_error('confirm_mismatch', 400, 'Die eingegebene E-Mail-Adresse stimmt nicht überein.');
}

$db->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);

function rj_rmdir_recursive(string $dir): void {
  if (!is_dir($dir)) return;
  foreach (scandir($dir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    $path = $dir . '/' . $entry;
    is_dir($path) ? rj_rmdir_recursive($path) : unlink($path);
  }
  rmdir($dir);
}
rj_rmdir_recursive(__DIR__ . '/../../uploads/' . $userId);

rj_json_response(['ok' => true]);
