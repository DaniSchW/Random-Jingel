<?php
/* Verwaltung > Rechnungen: lets an admin download any invoice's files
 * (not just their own) - same resolve + path-containment logic as
 * server/api/billing/invoice-download.php, just without the user_id
 * ownership restriction, gated on rj_require_admin() instead.
 *
 * format=zip bundles all three generated files (plain PDF, ZUGFeRD PDF,
 * XRechnung XML) into one archive - this is the same URL
 * rj_notify_superadmins_of_invoice() (see lib/invoice.php) emails to every
 * superadmin whenever a new invoice is created, so opening it just needs
 * an existing admin session, no separate link token to manage.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/invoice.php';

rj_require_method('GET');
rj_require_admin();
$db = rj_db();

$id = (string) ($_GET['id'] ?? '');
$format = (string) ($_GET['format'] ?? '');

if ($id === '') {
  rj_json_error('invalid_request', 400);
}

if ($format === 'zip') {
  $stmt = $db->prepare('SELECT invoice_number, pdf_path, zugferd_path, xrechnung_path FROM invoices WHERE id = ?');
  $stmt->execute([$id]);
  $row = $stmt->fetch();
  if (!$row) {
    rj_json_error('not_found', 404);
  }

  $invoicesRoot = realpath(rj_invoices_dir());
  $entries = [
    $row['invoice_number'] . '.pdf' => $row['pdf_path'],
    $row['invoice_number'] . '-zugferd.pdf' => $row['zugferd_path'],
    $row['invoice_number'] . '-xrechnung.xml' => $row['xrechnung_path'],
  ];

  $zipPath = tempnam(sys_get_temp_dir(), 'rj_invoice_');
  $zip = new ZipArchive();
  $zip->open($zipPath, ZipArchive::OVERWRITE);
  foreach ($entries as $entryName => $relPath) {
    if (!$relPath) continue;
    $absPath = realpath($invoicesRoot . '/' . $relPath);
    if ($absPath === false || $invoicesRoot === false || !str_starts_with($absPath, $invoicesRoot . DIRECTORY_SEPARATOR)) {
      continue;
    }
    $zip->addFile($absPath, $entryName);
  }
  $zip->close();

  header('Content-Type: application/zip');
  header('Content-Disposition: attachment; filename="' . $row['invoice_number'] . '.zip"');
  header('Content-Length: ' . filesize($zipPath));
  readfile($zipPath);
  unlink($zipPath);
  exit;
}

$columns = ['pdf' => 'pdf_path', 'zugferd' => 'zugferd_path', 'xrechnung' => 'xrechnung_path'];
if (!isset($columns[$format])) {
  rj_json_error('invalid_request', 400);
}

$stmt = $db->prepare('SELECT invoice_number, ' . $columns[$format] . ' AS path FROM invoices WHERE id = ?');
$stmt->execute([$id]);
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
