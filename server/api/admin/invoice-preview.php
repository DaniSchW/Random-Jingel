<?php
/* Verwaltung > Rechnungen > Vorschau: zeigt, was ein Kunde beim Kauf von
 * "Werbefrei" bekommt - ohne etwas zu speichern oder eine
 * Rechnungsnummer zu verbrauchen.
 *
 * format=pdf  (Standard) die Rechnung als PDF (aktueller Preis, aktuelle
 *             Steuerregelung), deutlich als Vorschau markiert.
 * format=mail alle E-Mails an den Kunden (Kauf, Erinnerung, Ablauf,
 *             Kündigung, Widerruf) mit Beispieldaten als JSON.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';
require_once __DIR__ . '/../../lib/invoice.php';

rj_require_method('GET');
rj_require_admin();
$db = rj_db();

$price = rj_adfree_price_cents($db);
$email = 'kundin@beispiel.de';
$address = ['name' => 'Erika Musterfrau', 'line1' => 'Musterstraße 1', 'line2' => null, 'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'DE'];
$format = (string) ($_GET['format'] ?? 'pdf');

if ($format === 'pdf') {
  $tmp = tempnam(sys_get_temp_dir(), 'rj-preview-');
  try {
    rj_build_invoice_preview_pdf($db, $price, $email, $address, $tmp);
    $pdf = file_get_contents($tmp);
  } catch (Throwable $e) {
    rj_json_error('preview_failed', 500, $e->getMessage());
  } finally {
    @unlink($tmp);
  }
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="Rechnungsvorschau.pdf"');
  header('Cache-Control: no-store');
  header('Content-Length: ' . strlen($pdf));
  echo $pdf;
  exit;
}

if ($format !== 'mail') {
  rj_json_error('invalid_request', 400);
}

$now = rj_utc_now();
$end = $now->modify('+1 year');
$baseUrl = rj_adfree_base_url();
$user = ['email' => $email, 'adfree_paid_until' => rj_dt_sql($end)];
$payment = ['kind' => 'initial', 'amount_cents' => $price, 'period_start' => rj_dt_sql($now), 'period_end' => rj_dt_sql($end), 'created_at' => rj_dt_sql($now)];
$invoice = ['invoice_number' => 'RJ-' . $now->format('Y') . '-XXXX'];
$received = $now->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i') . ' Uhr';
[$refund] = rj_adfree_withdrawal_terms($payment, $now->modify('+3 days'));

$mails = [
  ['key' => 'purchase', 'when' => 'Direkt nach dem Kauf (mit Rechnung)', 'mail' => rj_adfree_build_payment_mail($user, $payment, $invoice, $baseUrl)],
  ['key' => 'renewal', 'when' => 'Direkt nach einer Verlängerung (mit Rechnung)', 'mail' => rj_adfree_build_payment_mail($user, ['kind' => 'renewal'] + $payment, $invoice, $baseUrl)],
  ['key' => 'reminder', 'when' => RJ_ADFREE_REMINDER_DAYS . ' Tage vor Ablauf (Cron)', 'mail' => rj_adfree_build_reminder_mail($user, $price, $baseUrl)],
  ['key' => 'ended', 'when' => 'Am Ablauftag (Cron)', 'mail' => rj_adfree_build_ended_mail($user, $price, $baseUrl)],
  ['key' => 'cancel', 'when' => 'Nach einer Kündigung', 'mail' => rj_adfree_build_cancel_mail($user, 'cancelled', $now, $end, $baseUrl)],
  ['key' => 'withdrawal', 'when' => 'Nach einem Widerruf (Beispiel: 3 Tage nach dem Kauf)', 'mail' => rj_adfree_build_withdrawal_mail($email, 'Erika Musterfrau', null, $received, $payment, $refund, $baseUrl)],
];

rj_json_response([
  'price_cents' => $price,
  'mails' => array_map(fn($m) => ['key' => $m['key'], 'when' => $m['when'], 'subject' => $m['mail']['subject'], 'body' => $m['mail']['body']], $mails),
]);
