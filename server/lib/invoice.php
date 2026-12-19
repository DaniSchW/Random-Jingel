<?php
/* Generates the three invoice artifacts for a "Werbefrei" subscription
 * charge: a plain human-readable PDF, a ZUGFeRD-compliant hybrid PDF/A-3
 * (the same layout, with the EN16931/Comfort-profile CII XML embedded),
 * and a standalone XRechnung XML (CII, XRechnung 3.x profile). Built with
 * horstoeko/zugferd + setasign/fpdf/fpdi (server/composer.json) - see
 * server/lib/billing.php for the Stripe side and the VAT/invoice-number
 * bookkeeping this relies on.
 *
 * Kleinbetragsrechnung (§ 33 UStDV): at 1,49 EUR gross this invoice would be
 * far under the 250 EUR threshold that requires a recipient name/address at
 * all - but a full buyer name/address is collected anyway (via Stripe
 * Checkout's billing_address_collection, see server/lib/billing.php) and
 * put on every invoice regardless, both because the XRechnung/ZUGFeRD
 * *schemas* have a mandatory BuyerTradeParty name (BT-44) independent of
 * invoice amount, and so every invoice looks like a complete, normal
 * invoice rather than relying on a small-amount exemption. $billingAddress
 * is null only for invoices created before this existed (or if Stripe
 * didn't return one for some reason) - those fall back to the email alone.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/mail.php';

require_once __DIR__ . '/../vendor/autoload.php';

use horstoeko\zugferd\codelists\ZugferdCountryCodes;
use horstoeko\zugferd\codelists\ZugferdCurrencyCodes;
use horstoeko\zugferd\codelists\ZugferdInvoiceType;
use horstoeko\zugferd\codelists\ZugferdUnitCodes;
use horstoeko\zugferd\codelists\ZugferdVatCategoryCodes;
use horstoeko\zugferd\codelists\ZugferdVatTypeCodes;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use horstoeko\zugferd\ZugferdProfiles;

// Fixed business facts (same as impressum.html) - this is a single-tenant
// app, not a multi-customer SaaS, so these are constants, not config. If
// the legal entity/address ever changes, update both places.
const RJ_SELLER_NAME = 'Daniel Schwarz - WEB Schwarz';
const RJ_SELLER_STREET = 'Meergässle 8';
const RJ_SELLER_ZIP = '89180';
const RJ_SELLER_CITY = 'Berghülen';
const RJ_SELLER_PHONE = '016096837183';
const RJ_SELLER_EMAIL = 'service@web-schwarz.de';
const RJ_SELLER_VAT_ID = 'DE447283655';

function rj_invoices_dir(): string {
  return __DIR__ . '/../invoices';
}

// Relative (to rj_invoices_dir()) paths for a given invoice number, e.g.
// "2026/RJ-2026-0001.pdf". Kept in one place so storage and the DB row
// always agree on the naming scheme.
function rj_invoice_file_paths(string $invoiceNumber, int $year): array {
  return [
    'pdf' => "{$year}/{$invoiceNumber}.pdf",
    'zugferd' => "{$year}/{$invoiceNumber}-zugferd.pdf",
    'xrechnung' => "{$year}/{$invoiceNumber}-xrechnung.xml",
  ];
}

function rj_format_cents(int $cents): string {
  return number_format($cents / 100, 2, ',', '.');
}

// Builds the plain, human-readable one-page invoice PDF (no embedded XML -
// that's added afterwards by rj_merge_zugferd_pdf()). FPDI/FPDF are already
// pulled in transitively via horstoeko/zugferd.
// FPDF's core fonts (Helvetica) only know Windows-1252 - UTF-8 text
// would print as "MeergÃ¤ssle". Characters outside Windows-1252 are
// transliterated (e.g. "ł" -> "l") instead of breaking the PDF.
function rj_pdf_text(string $text): string {
  $converted = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text) : false;
  if ($converted !== false) return $converted;
  // Fallback (iconv missing or refusing): mbstring maps what it can and
  // turns the rest into "?".
  return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
}

function rj_build_plain_invoice_pdf(
  string $invoiceNumber,
  DateTimeInterface $issuedAt,
  ?DateTimeInterface $periodStart,
  ?DateTimeInterface $periodEnd,
  string $customerEmail,
  ?array $billingAddress,
  string $description,
  int $grossCents,
  int $netCents,
  int $vatCents,
  float $vatRatePercent,
  bool $kleinunternehmer,
  string $outPath,
  ?string $paymentNote = null,
  ?string $previewNote = null
): void {
  $t = 'rj_pdf_text';
  $pdf = new \setasign\Fpdi\Fpdi();
  $pdf->SetMargins(20, 18, 20);
  $pdf->AddPage();

  if ($previewNote !== null) {
    $pdf->SetFont('Helvetica', 'B', 10);
    $pdf->SetTextColor(200, 30, 30);
    $pdf->MultiCell(0, 5, $t($previewNote));
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Ln(3);
  }

  $pdf->SetFont('Helvetica', '', 9);
  $pdf->Cell(0, 5, $t(RJ_SELLER_NAME . ' · ' . RJ_SELLER_STREET . ' · ' . RJ_SELLER_ZIP . ' ' . RJ_SELLER_CITY), 0, 1);
  $pdf->Ln(6);

  $pdf->SetFont('Helvetica', 'B', 16);
  $pdf->Cell(0, 8, $t('Rechnung ' . $invoiceNumber), 0, 1);
  $pdf->SetFont('Helvetica', '', 10);
  $pdf->Cell(0, 6, $t('Rechnungsdatum: ' . $issuedAt->format('d.m.Y')), 0, 1);
  if ($periodStart && $periodEnd) {
    $pdf->Cell(0, 6, $t('Leistungszeitraum: ' . $periodStart->format('d.m.Y') . ' – ' . $periodEnd->format('d.m.Y')), 0, 1);
  }
  $pdf->Ln(4);
  if ($billingAddress && ($billingAddress['name'] ?? null)) {
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(0, 5, $t($billingAddress['name']), 0, 1);
    if ($billingAddress['line1'] ?? null) $pdf->Cell(0, 5, $t($billingAddress['line1']), 0, 1);
    if ($billingAddress['line2'] ?? null) $pdf->Cell(0, 5, $t($billingAddress['line2']), 0, 1);
    $cityLine = trim(($billingAddress['zip'] ?? '') . ' ' . ($billingAddress['city'] ?? ''));
    if ($cityLine !== '') $pdf->Cell(0, 5, $t($cityLine), 0, 1);
    $country = strtoupper((string) ($billingAddress['country'] ?? ''));
    if ($country !== '' && $country !== 'DE') $pdf->Cell(0, 5, $t($country), 0, 1);
  }
  $pdf->Cell(0, 5, $t($customerEmail), 0, 1);
  $pdf->Ln(6);

  $pdf->SetFont('Helvetica', 'B', 10);
  $pdf->Cell(130, 7, $t('Beschreibung'), 0, 0);
  $pdf->Cell(0, 7, $t('Betrag'), 0, 1, 'R');
  $pdf->SetDrawColor(200, 200, 200);
  $pdf->Line($pdf->GetX(), $pdf->GetY(), 190, $pdf->GetY());
  $pdf->Ln(2);

  // Description may be longer than one line: wrap it in the left column,
  // amount aligned with its first line.
  $pdf->SetFont('Helvetica', '', 10);
  $y = $pdf->GetY();
  $pdf->MultiCell(130, 6, $t($description));
  $yAfter = $pdf->GetY();
  $pdf->SetXY(150, $y);
  $pdf->Cell(0, 6, $t(rj_format_cents($netCents) . ' EUR'), 0, 1, 'R');
  $pdf->SetY(max($yAfter, $pdf->GetY()));

  if (!$kleinunternehmer && $vatCents > 0) {
    $pdf->Cell(130, 7, $t(sprintf('zzgl. %s %% USt.', rtrim(rtrim(number_format($vatRatePercent, 2, ',', '.'), '0'), ','))), 0, 0);
    $pdf->Cell(0, 7, $t(rj_format_cents($vatCents) . ' EUR'), 0, 1, 'R');
  }

  $pdf->Ln(2);
  $pdf->Line($pdf->GetX(), $pdf->GetY(), 190, $pdf->GetY());
  $pdf->Ln(2);
  $pdf->SetFont('Helvetica', 'B', 11);
  $pdf->Cell(130, 8, $t('Gesamtbetrag'), 0, 0);
  $pdf->Cell(0, 8, $t(rj_format_cents($grossCents) . ' EUR'), 0, 1, 'R');

  $pdf->Ln(8);
  $pdf->SetFont('Helvetica', '', 9);
  if ($paymentNote !== null && $paymentNote !== '') {
    $pdf->MultiCell(0, 5, $t($paymentNote));
  }
  if ($kleinunternehmer) {
    $pdf->MultiCell(0, 5, $t('Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.'));
  }
  $pdf->Ln(4);
  $pdf->MultiCell(0, 5, $t(RJ_SELLER_NAME . "\n" . RJ_SELLER_STREET . "\n" . RJ_SELLER_ZIP . ' ' . RJ_SELLER_CITY
    . "\nTel. " . RJ_SELLER_PHONE . ' · ' . RJ_SELLER_EMAIL
    . "\nUSt-IdNr.: " . RJ_SELLER_VAT_ID));

  @mkdir(dirname($outPath), 0775, true);
  $pdf->Output('F', $outPath);
}

// Builds the ZUGFeRD/XRechnung XML document (shared between the ZUGFeRD
// hybrid PDF and the standalone XRechnung file - only the profile and the
// buyer-reference requirement differ, see rj_create_invoice() below).
function rj_build_invoice_xml(
  string $profile,
  string $invoiceNumber,
  DateTimeInterface $issuedAt,
  ?DateTimeInterface $periodStart,
  ?DateTimeInterface $periodEnd,
  string $customerEmail,
  ?array $billingAddress,
  string $description,
  int $grossCents,
  int $netCents,
  int $vatCents,
  float $vatRatePercent,
  bool $kleinunternehmer
): ZugferdDocumentBuilder {
  $gross = $grossCents / 100;
  $net = $netCents / 100;
  $vat = $vatCents / 100;

  $b = ZugferdDocumentBuilder::createNew($profile);
  $b->setDocumentInformation($invoiceNumber, ZugferdInvoiceType::INVOICE, DateTime::createFromInterface($issuedAt), ZugferdCurrencyCodes::EURO);
  if ($periodStart && $periodEnd) {
    $b->setDocumentBillingPeriod(
      DateTime::createFromInterface($periodStart),
      DateTime::createFromInterface($periodEnd),
      $periodStart->format('d.m.Y') . ' - ' . $periodEnd->format('d.m.Y')
    );
  }

  $b->setDocumentSeller(RJ_SELLER_NAME);
  $b->addDocumentSellerVATRegistrationNumber(RJ_SELLER_VAT_ID);
  $b->setDocumentSellerAddress(RJ_SELLER_STREET, '', '', RJ_SELLER_ZIP, RJ_SELLER_CITY, ZugferdCountryCodes::GERMANY);
  $b->setDocumentSellerContact('', '', RJ_SELLER_PHONE, '', RJ_SELLER_EMAIL);

  // Falls back to the email for the schema-mandatory buyer name (BT-44)
  // only for invoices that predate billing_address_collection (see file
  // header comment) - normally $billingAddress['name'] is the real name.
  $b->setDocumentBuyer($billingAddress['name'] ?? $customerEmail);
  if ($billingAddress && (($billingAddress['line1'] ?? null) || ($billingAddress['city'] ?? null))) {
    $b->setDocumentBuyerAddress(
      $billingAddress['line1'] ?? '',
      $billingAddress['line2'] ?? '',
      '',
      $billingAddress['zip'] ?? '',
      $billingAddress['city'] ?? '',
      $billingAddress['country'] ?? ''
    );
  }
  if ($profile === ZugferdProfiles::PROFILE_XRECHNUNG_3) {
    // BT-10 (Buyer reference): mandatory in XRechnung. There is no German
    // public-sector "Leitweg-ID" here (this is a private B2C sale), so the
    // customer's own email is used as a free-text reference instead.
    $b->setDocumentBuyerReference($customerEmail);
  }

  $categoryCode = $kleinunternehmer ? ZugferdVatCategoryCodes::EXEM_FROM_TAX : ZugferdVatCategoryCodes::STAN_RATE;
  $exemptionReason = $kleinunternehmer ? 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.' : null;

  $b->addNewPosition('1');
  $b->setDocumentPositionProductDetails($description);
  $b->setDocumentPositionNetPrice($net);
  $b->setDocumentPositionQuantity(1, ZugferdUnitCodes::REC20_PIECE);
  $b->addDocumentPositionTax($categoryCode, ZugferdVatTypeCodes::VALUE_ADDED_TAX, $vatRatePercent, null, $exemptionReason);
  $b->setDocumentPositionLineSummation($net);

  $b->addDocumentTax($categoryCode, ZugferdVatTypeCodes::VALUE_ADDED_TAX, $net, $vat, $vatRatePercent, $exemptionReason);
  $b->setDocumentSummation($gross, $gross, $net, 0.0, 0.0, $net, $vat);

  return $b;
}

// Full pipeline for one subscription charge: determines the VAT regime in
// effect right now, reserves the next invoice number, renders all three
// files to disk, and records the invoice row. Returns the inserted row
// (including the relative file paths) so callers (the Stripe webhook
// handler) can use it as-is.
// Gross -> net/VAT under the VAT regime valid at $issuedAt.
function rj_invoice_amounts(PDO $db, DateTimeInterface $issuedAt, int $grossCents): array {
  $vat = rj_current_vat_setting($db, DateTime::createFromInterface($issuedAt));
  $kleinunternehmer = $vat['kleinunternehmer'];
  $vatRatePercent = $vat['vat_rate_percent'];
  if ($kleinunternehmer) {
    $netCents = $grossCents;
    $vatCents = 0;
  } else {
    // The configured price is VAT-inclusive (what Stripe actually charges);
    // back out the net amount, round to the nearest cent, and let VAT be
    // the remainder so net+VAT always reconciles exactly to the gross
    // amount actually charged (no double-rounding mismatch).
    $netCents = (int) round($grossCents / (1 + $vatRatePercent / 100));
    $vatCents = $grossCents - $netCents;
  }
  return [$netCents, $vatCents, $vatRatePercent, $kleinunternehmer];
}

// Zahlungshinweis unter dem Gesamtbetrag (rein, testbar).
// $dueAt: DateTimeInterface (admin/invoice-create.php) or 'Y-m-d' string.
function rj_invoice_payment_note(string $status, string $source, DateTimeInterface $issuedAt, DateTimeInterface|string|null $dueAt): string {
  if ($status === 'paid') {
    return 'Der Rechnungsbetrag wurde am ' . $issuedAt->format('d.m.Y') . ($source === 'stripe' ? ' über Stripe' : '') . ' bezahlt. Vielen Dank!';
  }
  $due = $dueAt instanceof DateTimeInterface ? $dueAt
    : (is_string($dueAt) && $dueAt !== '' ? DateTime::createFromFormat('!Y-m-d', substr($dueAt, 0, 10)) : null);
  return $due ? 'Bitte zahlen Sie den Rechnungsbetrag bis zum ' . $due->format('d.m.Y') . '.' : '';
}

function rj_create_invoice(PDO $db, string $userId, string $customerEmail, array $charge, ?array $billingAddress = null): array {
  $issuedAt = new DateTime('now', new DateTimeZone('UTC'));
  $year = (int) $issuedAt->format('Y');
  $grossCents = (int) $charge['amount_gross_cents'];
  [$netCents, $vatCents, $vatRatePercent, $kleinunternehmer] = rj_invoice_amounts($db, $issuedAt, $grossCents);

  $invoiceNumber = rj_next_invoice_number($db, $year);
  $description = $charge['description'] ?? 'Random Jingle - Werbefrei (Jahresabo)';
  $periodStart = $charge['period_start'] ?? null;
  $periodEnd = $charge['period_end'] ?? null;

  $paths = rj_invoice_file_paths($invoiceNumber, $year);
  $dir = rj_invoices_dir();
  $plainPdfAbs = $dir . '/' . $paths['pdf'];
  $zugferdPdfAbs = $dir . '/' . $paths['zugferd'];
  $xrechnungXmlAbs = $dir . '/' . $paths['xrechnung'];

  rj_build_plain_invoice_pdf(
    $invoiceNumber, $issuedAt, $periodStart, $periodEnd, $customerEmail, $billingAddress, $description,
    $grossCents, $netCents, $vatCents, $vatRatePercent, $kleinunternehmer, $plainPdfAbs,
    rj_invoice_payment_note($charge['status'] ?? 'paid', $charge['source'] ?? 'stripe', $issuedAt, $charge['due_at'] ?? null)
  );

  $zugferdBuilder = rj_build_invoice_xml(
    ZugferdProfiles::PROFILE_EN16931, $invoiceNumber, $issuedAt, $periodStart, $periodEnd,
    $customerEmail, $billingAddress, $description, $grossCents, $netCents, $vatCents, $vatRatePercent, $kleinunternehmer
  );
  $pdfMerger = ZugferdDocumentPdfBuilder::fromPdfFile($zugferdBuilder, $plainPdfAbs);
  $pdfMerger->generateDocument();
  @mkdir(dirname($zugferdPdfAbs), 0775, true);
  $pdfMerger->saveDocument($zugferdPdfAbs);

  $xrechnungBuilder = rj_build_invoice_xml(
    ZugferdProfiles::PROFILE_XRECHNUNG_3, $invoiceNumber, $issuedAt, $periodStart, $periodEnd,
    $customerEmail, $billingAddress, $description, $grossCents, $netCents, $vatCents, $vatRatePercent, $kleinunternehmer
  );
  @mkdir(dirname($xrechnungXmlAbs), 0775, true);
  $xrechnungBuilder->writeFile($xrechnungXmlAbs);

  // Manual invoices (admin/invoice-create.php) pass 'status' => 'open' for
  // a bank-transfer invoice awaiting payment - everything else (Stripe's
  // invoice.paid webhook) only ever creates an invoice once Stripe has
  // already confirmed the charge, so 'paid' stays the default. paid_at
  // mirrors issued_at for anything created already-paid; an 'open' invoice
  // gets its paid_at only once rj_mark_invoice_paid() runs.
  $status = $charge['status'] ?? 'paid';
  $source = $charge['source'] ?? 'stripe';
  $dueAt = $charge['due_at'] ?? null;
  $grantsAdFreeDays = $charge['grants_ad_free_days'] ?? null;
  $paidAt = $status === 'paid' ? $issuedAt : null;

  $invoiceId = rj_uuid4();
  $stmt = $db->prepare(
    'INSERT INTO invoices (
      id, user_id, invoice_number, issued_at, stripe_invoice_id, stripe_payment_intent_id,
      period_start, period_end, currency, amount_gross_cents, amount_net_cents,
      vat_rate_percent, vat_amount_cents, kleinunternehmer, customer_name, customer_email,
      customer_address_line1, customer_address_line2, customer_zip, customer_city, customer_country,
      pdf_path, zugferd_path, xrechnung_path,
      status, source, due_at, paid_at, grants_ad_free_days, line_description
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
  );
  $stmt->execute([
    $invoiceId,
    $userId,
    $invoiceNumber,
    $issuedAt->format('Y-m-d H:i:s'),
    $charge['stripe_invoice_id'] ?? null,
    $charge['stripe_payment_intent_id'] ?? null,
    $periodStart ? $periodStart->format('Y-m-d H:i:s') : null,
    $periodEnd ? $periodEnd->format('Y-m-d H:i:s') : null,
    $charge['currency'] ?? 'eur',
    $grossCents,
    $netCents,
    $vatRatePercent,
    $vatCents,
    $kleinunternehmer ? 1 : 0,
    $billingAddress['name'] ?? null,
    $customerEmail,
    $billingAddress['line1'] ?? null,
    $billingAddress['line2'] ?? null,
    $billingAddress['zip'] ?? null,
    $billingAddress['city'] ?? null,
    $billingAddress['country'] ?? null,
    $paths['pdf'],
    $paths['zugferd'],
    $paths['xrechnung'],
    $status,
    $source,
    $dueAt instanceof DateTimeInterface ? $dueAt->format('Y-m-d') : $dueAt,
    $paidAt ? $paidAt->format('Y-m-d H:i:s') : null,
    $grantsAdFreeDays,
    $charge['description'] ?? null,
  ]);

  // A manual invoice created already-paid (e.g. cash/PayPal outside
  // Stripe) grants Werbefrei immediately; one created 'open' (bank
  // transfer) only grants it once rj_mark_invoice_paid() marks it paid.
  if ($status === 'paid' && $grantsAdFreeDays !== null) {
    rj_set_manual_ad_free($db, $userId, (int) $grantsAdFreeDays);
  }

  $result = [
    'id' => $invoiceId,
    'invoice_number' => $invoiceNumber,
    'issued_at' => $issuedAt->format(DateTime::ATOM),
    'amount_gross_cents' => $grossCents,
    'amount_net_cents' => $netCents,
    'vat_rate_percent' => $vatRatePercent,
    'vat_amount_cents' => $vatCents,
    'kleinunternehmer' => $kleinunternehmer,
    'pdf_path' => $paths['pdf'],
    'zugferd_path' => $paths['zugferd'],
    'xrechnung_path' => $paths['xrechnung'],
    'status' => $status,
  ];

  rj_notify_superadmins_of_invoice($db, $result);

  return $result;
}

// Pure (no rj_config()/mail() side effects, so standalone tests can check
// the subject/body/link formatting with a fake $cfg array) - see
// rj_notify_superadmins_of_invoice() below for the actual sending.
function rj_build_invoice_notification_email(array $cfg, array $invoice): array {
  $downloadUrl = rtrim($cfg['APP_BASE_URL'], '/')
    . '/server/api/admin/invoice-download.php?id=' . urlencode($invoice['id']) . '&format=zip';

  $subject = 'Neue Rechnung ' . $invoice['invoice_number'];
  $body = "Hallo,\n\n"
    . "es wurde eine neue Rechnung erstellt:\n\n"
    . "Rechnungsnummer: {$invoice['invoice_number']}\n"
    . 'Betrag (brutto): ' . rj_format_cents((int) $invoice['amount_gross_cents']) . " EUR\n"
    . "Status: {$invoice['status']}\n\n"
    . "Alle Rechnungsdateien (PDF, ZUGFeRD, XRechnung) als ZIP:\n"
    . $downloadUrl . "\n\n"
    . "Der Link funktioniert nur, wenn du im selben Browser bereits als Superadmin angemeldet bist.\n\n"
    . '— Random Jingle';

  return ['subject' => $subject, 'body' => $body];
}

// Every invoice - Stripe-paid or manually created, paid or still open -
// goes through here, since this is called right at the end of
// rj_create_invoice() above (the one choke point both creation paths
// share). This is Daniel's own paper trail, not a user-facing feature, so
// failures here must never break invoice creation itself: anything
// thrown is swallowed and logged rather than propagated.
function rj_notify_superadmins_of_invoice(PDO $db, array $invoice): void {
  try {
    // Checked before rj_config() (not after): standalone tests pass in
    // their own throwaway $db with no superadmin row, so this returns
    // before ever touching the real server/config.php / sending real mail.
    $emails = $db->query("SELECT email FROM users WHERE role = 'superadmin'")->fetchAll(PDO::FETCH_COLUMN);
    if (!$emails) return;

    $cfg = rj_config();
    $mail = rj_build_invoice_notification_email($cfg, $invoice);
    foreach ($emails as $email) {
      rj_send_mail($email, $mail['subject'], $mail['body']);
    }
  } catch (Throwable $e) {
    error_log('rj_notify_superadmins_of_invoice failed: ' . $e->getMessage());
  }
}

// Rechnungsvorschau für Verwaltung > Rechnungen: genau das PDF, das ein
// Kunde beim Kauf von Werbefrei bekäme (aktueller Preis, aktuelle
// Steuerregelung, Beschreibung wie in rj_adfree_issue_invoice()), aber
// ohne Rechnungsnummer zu verbrauchen und ohne etwas zu speichern.
// Deutlich als Vorschau markiert.
function rj_build_invoice_preview_pdf(PDO $db, int $grossCents, string $customerEmail, ?array $billingAddress, string $outPath): void {
  $issuedAt = new DateTime('now', new DateTimeZone('UTC'));
  $start = DateTimeImmutable::createFromMutable($issuedAt);
  $end = $start->modify('+1 year');
  [$netCents, $vatCents, $vatRatePercent, $kleinunternehmer] = rj_invoice_amounts($db, $issuedAt, $grossCents);
  rj_build_plain_invoice_pdf(
    'RJ-' . $issuedAt->format('Y') . '-XXXX', $issuedAt, $start, $end, $customerEmail, $billingAddress,
    'Random Jingle – Werbefrei, Laufzeit ' . $start->format('d.m.Y') . ' – ' . $end->format('d.m.Y'),
    $grossCents, $netCents, $vatCents, $vatRatePercent, $kleinunternehmer, $outPath,
    rj_invoice_payment_note('paid', 'stripe', $issuedAt, null),
    'VORSCHAU – keine gültige Rechnung. So sieht die Rechnung aus, die ein Kunde beim Kauf von Werbefrei erhält.'
  );
}
