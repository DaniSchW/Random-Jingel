<?php
/* Kündigung zurücknehmen, solange die bezahlte Laufzeit noch läuft. */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('POST');
$user = rj_require_session();

if (!rj_adfree_resume(rj_db(), $user['id'])) {
  rj_json_error('not_resumable', 409, 'Die Kündigung kann nicht mehr zurückgenommen werden.');
}
rj_json_response(['ok' => true]);
