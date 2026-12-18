<?php
/* Streams back a jingle's audio file after checking the caller actually
 * owns it. This is the only legitimate way to read anything under
 * server/uploads/ - that directory's own .htaccess denies direct HTTP
 * access entirely (see server/uploads/.htaccess).
 */
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/response.php';
require_once __DIR__ . '/../lib/auth.php';

rj_require_method('GET');
$user = rj_require_session();

$path = (string)($_GET['path'] ?? '');
if (!rj_valid_storage_path($user['id'], $path)) {
  rj_json_error('forbidden', 403);
}

$db = rj_db();
$stmt = $db->prepare('SELECT mime_type, file_name FROM jingles WHERE storage_path = ? AND user_id = ?');
$stmt->execute([$path, $user['id']]);
$row = $stmt->fetch();
if (!$row) {
  rj_json_error('not_found', 404);
}

$uploadsRoot = realpath(__DIR__ . '/../uploads');
$fullPath = realpath(__DIR__ . '/../uploads/' . $path);
if ($fullPath === false || $uploadsRoot === false || !str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR)) {
  rj_json_error('not_found', 404);
}

// mime_type comes from the uploading client - only pass through audio/video
// types so a stored file can never be served back as e.g. text/html.
$mime = (string) ($row['mime_type'] ?? '');
header('Content-Type: ' . (preg_match('#^(audio|video)/[a-z0-9.+-]+$#i', $mime) ? $mime : 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($fullPath));
header('Cache-Control: private, max-age=31536000, immutable'); // content at a given path never changes once uploaded
header('Content-Disposition: inline; filename="' . addslashes($row['file_name'] ?: 'audio') . '"');
readfile($fullPath);
