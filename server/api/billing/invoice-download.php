<?php
/* Streams one of a user's own invoice files. Ownership is re-checked on
 * every request (never trust the id alone - same pattern as
 * sync/push.php/purge.php), and the resolved path is re-confirmed to
 * still live inside server/invoices/ before reading it (same realpath +
 * str_starts_with guard as sync/purge.php's unlink()).
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/invoice.php';

rj_require_method('GET');
$user = rj_require_session();
$db = rj_db();

$id = (string) ($_GET['id'] ?? '');
$format = (string) ($_GET['format'] ?? '');
$columns = ['pdf' => 'pdf_path', 'zugferd' => 'zugferd_path', 'xrechnung' => 'xrechnung_path'];
if ($id === '' || !isset($columns[$format])) {
  rj_json_error('invalid_request', 400);
}

$stmt = $db->prepare('SELECT invoice_number, ' . $columns[$format] . ' AS path FROM invoices WHERE id = ? AND user_id = ?');
$stmt->execute([$id, $user['id']]);
$row = $stmt->fetch();
if (!$row || !$row['path']) {
  rj_json_error('not_found', 404);
}

$invoicesRoot = realpath(rj_invoices_dir());
$absPath = realpath(rj_invoices_dir() . '/' . $row['path']);
if ($absPath === false || $invoicesRoot === false || !str_starts_with($absPath, $invoicesRoot . DIRECTORY_SEPARATOR)) {
  rj_json_error('not_found', 404);
}

$extensions = ['pdf' => 'pdf', 'zugferd' => 'pdf', 'xrechnung' => 'xml'];
$suffixes = ['pdf' => '', 'zugferd' => '-zugferd', 'xrechnung' => '-xrechnung'];
$mimeTypes = ['pdf' => 'application/pdf', 'zugferd' => 'application/pdf', 'xrechnung' => 'application/xml'];
$filename = $row['invoice_number'] . $suffixes[$format] . '.' . $extensions[$format];

header('Content-Type: ' . $mimeTypes[$format]);
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($absPath));
readfile($absPath);
exit;
