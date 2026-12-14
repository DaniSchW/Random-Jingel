<?php
/* Verwaltung > Nutzer > Rolle ändern. Superadmin-only: changing who can
 * see/manage the Verwaltung is itself a Verwaltung action. A superadmin
 * can never change their own role here - that's the one guard against
 * accidentally locking every superadmin out at once.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';

rj_require_method('POST');
$actor = rj_require_superadmin();

$body = rj_json_body();
$userId = (string)($body['user_id'] ?? '');
$role = (string)($body['role'] ?? '');

if (!preg_match('/^[0-9a-fA-F-]{36}$/', $userId)) {
  rj_json_error('invalid_user_id', 400);
}
if (!in_array($role, ['user', 'admin', 'superadmin'], true)) {
  rj_json_error('invalid_role', 400);
}
if ($userId === $actor['id']) {
  rj_json_error('cannot_change_own_role', 400, 'Du kannst deine eigene Rolle nicht ändern.');
}

$db = rj_db();
$stmt = $db->prepare('UPDATE users SET role = ? WHERE id = ?');
$stmt->execute([$role, $userId]);
if ($stmt->rowCount() === 0) {
  // Either the user doesn't exist, or the role was already that value -
  // confirm which so the frontend can tell a real failure from a no-op.
  $check = $db->prepare('SELECT id FROM users WHERE id = ?');
  $check->execute([$userId]);
  if (!$check->fetch()) {
    rj_json_error('not_found', 404);
  }
}

rj_json_response(['ok' => true]);
