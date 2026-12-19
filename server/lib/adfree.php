<?php
/* Eigene Jahresabrechnung für "Werbefrei" - ohne Abo, ohne automatische
 * Verlängerung:
 *
 * - Den Preis legt der Superadmin in Verwaltung > Stripe fest (Cent, brutto).
 *   Bei Stripe gibt es dafür kein Produkt, keinen Preis und kein Abo.
 * - Kauf: Stripe Checkout (mode=payment) bucht ein Jahr. Vorher bestätigt
 *   der Kunde AGB, sofortigen Beginn und den Hinweis zum Widerrufsrecht
 *   (users.adfree_terms_accepted_at).
 * - Jedes Jahr endet von selbst. RJ_ADFREE_REMINDER_DAYS vor dem Ende und
 *   am Ende selbst kommt eine Mail mit Link zum Verlängern. Verlängern ist
 *   ein neuer Kauf über den Checkout zum dann gültigen Preis; die neue
 *   Laufzeit schließt nahtlos an (rj_adfree_payment_succeeded()).
 *   Preisänderungen sind damit unkritisch: niemand wird ohne eigenes Zutun
 *   zu einem neuen Preis belastet.
 * - Kündigen ist nicht nötig, wird aber angenommen (§ 312k BGB,
 *   kuendigen.html): bestätigt das Laufzeitende und stoppt die
 *   Erinnerungsmails.
 * - rj_adfree_run() (stündlich über server/cron/migrate.php) verschickt
 *   die Erinnerungen und holt fehlgeschlagene Rechnungen nach.
 *
 * Für Tests ersetzbar: $GLOBALS['RJ_STRIPE_TRANSPORT'] (siehe
 * rj_stripe_request_raw()), $GLOBALS['RJ_MAIL_TRANSPORT'] und
 * $GLOBALS['RJ_APP_BASE_URL'].
 */

require_once __DIR__ . '/billing.php';

const RJ_ADFREE_REMINDER_DAYS = 14;
const RJ_ADFREE_EXTEND_WINDOW_DAYS = 30; // ab so vielen Tagen vor Ablauf kann verlängert werden
const RJ_ADFREE_ENDED_MAIL_MAX_DAYS = 7;  // Ende-Mail nur, wenn das Ende höchstens so lange her ist
const RJ_ADFREE_RUN_INTERVAL_MINUTES = 60;
const RJ_ADFREE_DEFAULT_PRICE_CENTS = 149;
const RJ_ADFREE_MIN_PRICE_CENTS = 50; // Stripe-Minimum für EUR
const RJ_ADFREE_MAX_PRICE_CENTS = 100000;
const RJ_ADFREE_PRODUCT_NAME = 'Random Jingle – Werbefrei (1 Jahr)';

// ---- kleine Helfer ----

function rj_utc_now(?DateTimeImmutable $now = null): DateTimeImmutable {
  return $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function rj_dt(?string $value): ?DateTimeImmutable {
  return $value === null ? null : new DateTimeImmutable($value, new DateTimeZone('UTC'));
}

function rj_dt_sql(DateTimeInterface $d): string {
  return $d->format('Y-m-d H:i:s');
}

function rj_adfree_base_url(): string {
  return rtrim($GLOBALS['RJ_APP_BASE_URL'] ?? rj_config()['APP_BASE_URL'], '/');
}

function rj_adfree_mail(string $to, string $subject, string $body): void {
  try {
    if (isset($GLOBALS['RJ_MAIL_TRANSPORT']) && is_callable($GLOBALS['RJ_MAIL_TRANSPORT'])) {
      ($GLOBALS['RJ_MAIL_TRANSPORT'])($to, $subject, $body);
      return;
    }
    rj_send_mail($to, $subject, $body);
  } catch (Throwable $e) {
    error_log('Random Jingle: Mail an ' . $to . ' fehlgeschlagen: ' . $e->getMessage());
  }
}

function rj_adfree_notify_superadmins(PDO $db, string $subject, string $body): void {
  try {
    $emails = $db->query("SELECT email FROM users WHERE role = 'superadmin'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($emails as $email) rj_adfree_mail($email, $subject, $body);
  } catch (Throwable $e) {
    error_log('Random Jingle: Superadmin-Benachrichtigung fehlgeschlagen: ' . $e->getMessage());
  }
}

function rj_adfree_date(?DateTimeInterface $d): string {
  return $d ? $d->format('d.m.Y') : '–';
}

function rj_adfree_money(int $cents): string {
  return rj_format_cents($cents) . ' €';
}

// ---- Einstellungen ----

function rj_adfree_price_cents(PDO $db): int {
  $value = $db->query('SELECT adfree_price_cents FROM billing_stripe_settings WHERE id = 1')->fetchColumn();
  return ($value === false || $value === null) ? RJ_ADFREE_DEFAULT_PRICE_CENTS : (int) $value;
}

function rj_adfree_save_price_cents(PDO $db, int $cents): void {
  if ($cents < RJ_ADFREE_MIN_PRICE_CENTS || $cents > RJ_ADFREE_MAX_PRICE_CENTS) {
    throw new InvalidArgumentException('invalid_price');
  }
  $db->prepare('UPDATE billing_stripe_settings SET adfree_price_cents = ? WHERE id = 1')->execute([$cents]);
}

// Kaufen ist möglich, sobald ein Secret Key hinterlegt ist. Der Webhook ist
// für Karte/PayPal nicht zwingend (die Rückkehr aus dem Checkout bestätigt
// den Kauf direkt über billing/confirm.php), aber für SEPA-Lastschriften
// und als Absicherung dringend empfohlen.
function rj_adfree_purchasable(PDO $db): bool {
  return rj_stripe_settings($db)['secret_key'] !== '';
}

function rj_adfree_last_run(PDO $db): ?string {
  $value = $db->query('SELECT billing_last_run_at FROM billing_stripe_settings WHERE id = 1')->fetchColumn();
  return $value ?: null;
}

// ---- Stripe-Objekte auswerten ----

// billing_details (Charge) -> Rechnungsanschrift.
function rj_adfree_address_from_details(?array $details): ?array {
  if (!$details) return null;
  $address = $details['address'] ?? [];
  if (empty($details['name']) && empty($address['line1'])) return null;
  return [
    'name' => $details['name'] ?? null,
    'line1' => $address['line1'] ?? null,
    'line2' => $address['line2'] ?? null,
    'zip' => $address['postal_code'] ?? null,
    'city' => $address['city'] ?? null,
    'country' => $address['country'] ?? null,
  ];
}

// Webhook-Events liefern latest_charge nur als ID - für die
// Rechnungsanschrift einmal expandiert nachladen. Fehler (z.B. fehlende
// Leserechte eines eingeschränkten Schlüssels) sind nicht fatal.
function rj_adfree_expand_payment_intent(PDO $db, array $pi): array {
  if (array_key_exists('latest_charge', $pi) && !is_string($pi['latest_charge'])) {
    return $pi;
  }
  try {
    return rj_stripe_request('GET', '/payment_intents/' . rawurlencode($pi['id']), [
      'expand' => ['latest_charge'],
    ], $db);
  } catch (Throwable $e) {
    error_log('Random Jingle: PaymentIntent ' . $pi['id'] . ' konnte nicht nachgeladen werden: ' . $e->getMessage());
    return $pi;
  }
}

// Speichert Stripe-Kunde und Rechnungsanschrift am Nutzer (nur was bekannt ist).
function rj_adfree_store_customer_data(PDO $db, string $userId, ?string $customerId, ?array $chargeDetails = null): void {
  $address = rj_adfree_address_from_details($chargeDetails);
  $sets = [];
  $params = [];
  if ($customerId) { $sets[] = 'stripe_customer_id = ?'; $params[] = $customerId; }
  if ($address) {
    foreach (['name' => 'billing_name', 'line1' => 'billing_line1', 'line2' => 'billing_line2', 'zip' => 'billing_zip', 'city' => 'billing_city', 'country' => 'billing_country'] as $key => $column) {
      $sets[] = "{$column} = ?";
      $params[] = $address[$key];
    }
  }
  if (!$sets) return;
  $params[] = $userId;
  $db->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
}

// ---- Zahlungen ----

function rj_adfree_find_payment(PDO $db, ?string $piId, bool $forUpdate = false): ?array {
  if (!$piId) return null;
  $stmt = $db->prepare('SELECT * FROM billing_payments WHERE stripe_payment_intent_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
  $stmt->execute([$piId]);
  return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Nur Zahlungen, die diese App selbst angestoßen hat (metadata.rj_kind).
// 'renewal' = Verlängerung eines (bald) ablaufenden Werbefrei. Zahlungen
// alter Stripe-Abos laufen weiter über invoice.paid.
function rj_adfree_pi_meta(array $pi): ?array {
  $meta = $pi['metadata'] ?? [];
  $kind = $meta['rj_kind'] ?? null;
  if (!in_array($kind, ['initial', 'renewal'], true) || empty($meta['user_id']) || empty($pi['id'])) return null;
  return $meta;
}

// Erfolgreiche Zahlung verbuchen: ein Jahr ab Kauf bzw. nahtlos ab dem
// Ende der laufenden Laufzeit, Rechnung ausstellen. Idempotent (Webhook
// und Rückkehr aus dem Checkout melden dieselbe Zahlung).
function rj_adfree_payment_succeeded(PDO $db, array $pi, ?DateTimeImmutable $now = null): void {
  $meta = rj_adfree_pi_meta($pi);
  if (!$meta || ($pi['status'] ?? 'succeeded') !== 'succeeded') return;
  $pi = rj_adfree_expand_payment_intent($db, $pi);
  $now = rj_utc_now($now);
  $userId = $meta['user_id'];
  $amount = (int) ($pi['amount_received'] ?? $pi['amount'] ?? 0);

  $db->beginTransaction();
  try {
    $stmt = $db->prepare('SELECT id, adfree_paid_until FROM users WHERE id = ? FOR UPDATE');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) { $db->commit(); return; }

    $payment = rj_adfree_find_payment($db, $pi['id'], true);
    if ($payment && $payment['status'] === 'succeeded') { $db->commit(); return; }

    $paidUntil = rj_dt($user['adfree_paid_until']);
    $start = ($paidUntil && $paidUntil > $now) ? $paidUntil : $now;
    $end = $start->modify('+1 year');

    if (!$payment) {
      $payment = ['id' => rj_uuid4()];
      $db->prepare(
        'INSERT INTO billing_payments (id, user_id, kind, amount_cents, stripe_payment_intent_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
      )->execute([$payment['id'], $userId, $meta['rj_kind'], $amount, $pi['id'], 'pending', rj_dt_sql($now)]);
    }
    $db->prepare(
      'UPDATE billing_payments SET status = ?, amount_cents = ?, period_start = ?, period_end = ?, failure_message = NULL WHERE id = ?'
    )->execute(['succeeded', $amount, rj_dt_sql($start), rj_dt_sql($end), $payment['id']]);

    $db->prepare(
      'UPDATE users SET adfree_paid_until = ?, adfree_cancelled_at = NULL, adfree_reminder_sent_for = NULL, adfree_ended_mail_for = NULL WHERE id = ?'
    )->execute([rj_dt_sql($end), $userId]);

    $charge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : null;
    rj_adfree_store_customer_data($db, $userId, is_string($pi['customer'] ?? null) ? $pi['customer'] : null, $charge['billing_details'] ?? null);

    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }

  rj_adfree_issue_invoice($db, $payment['id']);
}

// SEPA-Lastschriften sind erst nach einigen Tagen endgültig - bis dahin
// "processing" (Anzeige im Konto, kein zweiter Kauf).
function rj_adfree_payment_processing(PDO $db, array $pi, ?DateTimeImmutable $now = null): void {
  $meta = rj_adfree_pi_meta($pi);
  if (!$meta) return;
  $payment = rj_adfree_find_payment($db, $pi['id']);
  if ($payment) {
    if (in_array($payment['status'], ['pending', 'failed'], true)) {
      $db->prepare('UPDATE billing_payments SET status = ? WHERE id = ?')->execute(['processing', $payment['id']]);
    }
    return;
  }
  $db->prepare(
    'INSERT IGNORE INTO billing_payments (id, user_id, kind, amount_cents, stripe_payment_intent_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
  )->execute([rj_uuid4(), $meta['user_id'], $meta['rj_kind'], (int) ($pi['amount'] ?? 0), $pi['id'], 'processing', rj_dt_sql(rj_utc_now($now))]);
}

// Fehlgeschlagene Zahlung (v.a. geplatzte SEPA-Lastschrift): nur
// protokollieren - es wurde nichts freigeschaltet.
function rj_adfree_payment_failed(PDO $db, array $pi, ?DateTimeImmutable $now = null): void {
  $meta = rj_adfree_pi_meta($pi);
  if (!$meta) return;
  $message = mb_substr($pi['last_payment_error']['message'] ?? ($pi['status'] ?? 'failed'), 0, 500);
  $payment = rj_adfree_find_payment($db, $pi['id']);
  if (!$payment) {
    $db->prepare(
      'INSERT IGNORE INTO billing_payments (id, user_id, kind, amount_cents, stripe_payment_intent_id, status, failure_message, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([rj_uuid4(), $meta['user_id'], $meta['rj_kind'], (int) ($pi['amount'] ?? 0), $pi['id'], 'failed', $message, rj_dt_sql(rj_utc_now($now))]);
    return;
  }
  $db->prepare("UPDATE billing_payments SET status = 'failed', failure_message = ? WHERE id = ? AND status <> 'succeeded'")
    ->execute([$message, $payment['id']]);
}

// Rechnung zu einer erfolgreichen Zahlung (einmalig - Zeilensperre auf der
// Zahlung verhindert Doppelrechnungen, auch wenn Cron und Webhook
// gleichzeitig laufen). Schlägt die Erstellung fehl, holt rj_adfree_run()
// sie beim nächsten Lauf nach.
function rj_adfree_issue_invoice(PDO $db, string $paymentId): ?array {
  $db->beginTransaction();
  try {
    $stmt = $db->prepare("SELECT * FROM billing_payments WHERE id = ? AND status = 'succeeded' AND invoice_id IS NULL FOR UPDATE");
    $stmt->execute([$paymentId]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$payment) { $db->commit(); return null; }

    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$payment['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) { $db->commit(); return null; }

    $start = rj_dt($payment['period_start']);
    $end = rj_dt($payment['period_end']);
    $address = ($user['billing_name'] || $user['billing_line1']) ? [
      'name' => $user['billing_name'],
      'line1' => $user['billing_line1'],
      'line2' => $user['billing_line2'],
      'zip' => $user['billing_zip'],
      'city' => $user['billing_city'],
      'country' => $user['billing_country'],
    ] : null;

    $invoice = rj_create_invoice($db, $user['id'], $user['email'], [
      'amount_gross_cents' => (int) $payment['amount_cents'],
      'currency' => 'eur',
      'period_start' => $start ? new DateTime(rj_dt_sql($start), new DateTimeZone('UTC')) : null,
      'period_end' => $end ? new DateTime(rj_dt_sql($end), new DateTimeZone('UTC')) : null,
      'stripe_payment_intent_id' => $payment['stripe_payment_intent_id'],
      'description' => 'Random Jingle – Werbefrei, Laufzeit ' . rj_adfree_date($start) . ' – ' . rj_adfree_date($end),
      'status' => 'paid',
      'source' => 'stripe',
    ], $address);

    $db->prepare('UPDATE billing_payments SET invoice_id = ? WHERE id = ?')->execute([$invoice['id'], $paymentId]);
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('Random Jingle: Rechnung zu Zahlung ' . $paymentId . ' fehlgeschlagen: ' . $e->getMessage());
    return null;
  }

  $mail = rj_adfree_build_payment_mail($user, $payment, $invoice, rj_adfree_base_url());
  rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
  return $invoice;
}

// ---- Kauf / Verlängerung ----

// Darf jetzt gekauft bzw. verlängert werden? Kauf, wenn nichts läuft;
// Verlängerung ab RJ_ADFREE_EXTEND_WINDOW_DAYS Tagen vor dem Ende.
function rj_adfree_can_extend(?DateTimeImmutable $paidUntil, DateTimeImmutable $now): bool {
  return !$paidUntil || $paidUntil <= $now->modify('+' . RJ_ADFREE_EXTEND_WINDOW_DAYS . ' days');
}

function rj_adfree_has_processing_payment(PDO $db, string $userId): bool {
  $stmt = $db->prepare("SELECT 1 FROM billing_payments WHERE user_id = ? AND status = 'processing' LIMIT 1");
  $stmt->execute([$userId]);
  return (bool) $stmt->fetchColumn();
}

function rj_adfree_checkout_session_id_valid(string $sessionId): bool {
  return (bool) preg_match('/^cs_(live|test)_[A-Za-z0-9]{10,200}$/', $sessionId);
}

// Stripe Checkout für ein Jahr Werbefrei (Erstkauf oder Verlängerung zum
// aktuellen Preis). $termsAcceptedAt: Zeitpunkt der Zustimmung (AGB,
// sofortiger Beginn, Widerrufshinweis) - landet auch in den Metadaten.
function rj_adfree_create_checkout(PDO $db, array $user, string $baseUrl, DateTimeImmutable $termsAcceptedAt): string {
  $price = rj_adfree_price_cents($db);
  $stmt = $db->prepare('SELECT stripe_customer_id, adfree_paid_until FROM users WHERE id = ?');
  $stmt->execute([$user['id']]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
  $customerId = $row['stripe_customer_id'] ?? null;

  $meta = [
    'user_id' => $user['id'],
    'rj_kind' => empty($row['adfree_paid_until']) ? 'initial' : 'renewal',
    'rj_terms_accepted_at' => $termsAcceptedAt->format(DateTime::ATOM),
  ];
  $params = [
    'mode' => 'payment',
    'submit_type' => 'pay',
    'line_items' => [[
      'quantity' => 1,
      'price_data' => [
        'currency' => 'eur',
        'unit_amount' => $price,
        'product_data' => ['name' => RJ_ADFREE_PRODUCT_NAME],
      ],
    ]],
    'payment_intent_data' => [
      'description' => RJ_ADFREE_PRODUCT_NAME,
      'metadata' => $meta,
    ],
    'metadata' => $meta,
    'client_reference_id' => $user['id'],
    'billing_address_collection' => 'required',
    'success_url' => $baseUrl . '/?billing=success&session_id={CHECKOUT_SESSION_ID}',
    'cancel_url' => $baseUrl . '/?billing=cancel',
  ];
  if ($customerId) {
    $params['customer'] = $customerId;
    $params['customer_update'] = ['name' => 'auto', 'address' => 'auto'];
  } else {
    $params['customer_creation'] = 'always';
    $params['customer_email'] = $user['email'];
  }

  $session = rj_stripe_request('POST', '/checkout/sessions', $params, $db);
  return $session['url'];
}

// Rückkehr aus dem Stripe Checkout (?session_id=...): verbucht den Kauf
// sofort, ohne auf den Webhook zu warten. Nur für den eigenen Nutzer.
function rj_adfree_confirm_checkout(PDO $db, array $user, string $sessionId): string {
  $session = rj_stripe_request('GET', '/checkout/sessions/' . rawurlencode($sessionId), [
    'expand' => ['payment_intent.latest_charge'],
  ], $db);
  if (($session['metadata']['user_id'] ?? null) !== $user['id']) {
    throw new RuntimeException('forbidden');
  }
  $pi = $session['payment_intent'] ?? null;
  if (!is_array($pi)) return 'pending';
  if (($pi['status'] ?? '') === 'succeeded') {
    rj_adfree_payment_succeeded($db, $pi);
    return 'succeeded';
  }
  if (($pi['status'] ?? '') === 'processing') {
    rj_adfree_payment_processing($db, $pi);
    return 'processing';
  }
  return 'pending';
}

// ---- Abrechnungslauf ----

// Stündlich (server/cron/migrate.php, jede Minute aufgerufen - läuft aber
// höchstens alle RJ_ADFREE_RUN_INTERVAL_MINUTES): Erinnerungen vor dem
// Ablauf, Hinweis nach dem Ablauf, fehlgeschlagene Rechnungen nachholen.
function rj_adfree_run(PDO $db, ?DateTimeImmutable $now = null, bool $force = false): array {
  $now = rj_utc_now($now);
  if (!$force) {
    $last = rj_dt(rj_adfree_last_run($db));
    if ($last && $last > $now->modify('-' . RJ_ADFREE_RUN_INTERVAL_MINUTES . ' minutes')) {
      return ['skipped' => true];
    }
  }
  if ((int) $db->query("SELECT GET_LOCK('rj_adfree_run', 0)")->fetchColumn() !== 1) {
    return ['skipped' => true];
  }

  $summary = ['reminders' => 0, 'ended' => 0, 'invoices' => 0];
  try {
    $db->prepare('UPDATE billing_stripe_settings SET billing_last_run_at = ? WHERE id = 1')->execute([rj_dt_sql($now)]);
    $nowSql = rj_dt_sql($now);
    $baseUrl = rj_adfree_base_url();
    $price = rj_adfree_price_cents($db);

    // 1) Erinnerung vor dem Ablauf (einmal pro Laufzeit, nicht nach Kündigung).
    $stmt = $db->prepare(
      'SELECT * FROM users WHERE adfree_cancelled_at IS NULL AND adfree_paid_until > ? AND adfree_paid_until <= ?
       AND (adfree_reminder_sent_for IS NULL OR adfree_reminder_sent_for <> adfree_paid_until)'
    );
    $stmt->execute([$nowSql, rj_dt_sql($now->modify('+' . RJ_ADFREE_REMINDER_DAYS . ' days'))]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
      $mail = rj_adfree_build_reminder_mail($user, $price, $baseUrl);
      rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
      $db->prepare('UPDATE users SET adfree_reminder_sent_for = adfree_paid_until WHERE id = ?')->execute([$user['id']]);
      $summary['reminders']++;
    }

    // 2) Gerade abgelaufen: Hinweis mit Link zum Verlängern (einmal).
    $stmt = $db->prepare(
      "SELECT * FROM users u WHERE u.adfree_cancelled_at IS NULL AND u.adfree_paid_until <= ? AND u.adfree_paid_until > ?
       AND (u.adfree_ended_mail_for IS NULL OR u.adfree_ended_mail_for <> u.adfree_paid_until)
       AND NOT EXISTS (SELECT 1 FROM billing_payments p WHERE p.user_id = u.id AND p.status = 'processing')"
    );
    $stmt->execute([$nowSql, rj_dt_sql($now->modify('-' . RJ_ADFREE_ENDED_MAIL_MAX_DAYS . ' days'))]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
      $mail = rj_adfree_build_ended_mail($user, $price, $baseUrl);
      rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
      $db->prepare('UPDATE users SET adfree_ended_mail_for = adfree_paid_until WHERE id = ?')->execute([$user['id']]);
      $summary['ended']++;
    }

    // 3) Rechnungen nachholen, deren Erstellung fehlgeschlagen war.
    $ids = $db->query("SELECT id FROM billing_payments WHERE status = 'succeeded' AND invoice_id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
      if (rj_adfree_issue_invoice($db, $id)) $summary['invoices']++;
    }
  } finally {
    $db->query("SELECT RELEASE_LOCK('rj_adfree_run')");
  }
  return $summary;
}

// ---- Kündigen ----

// Werbefrei verlängert sich nie automatisch - eine Kündigung bestätigt nur
// das Laufzeitende und stoppt die Erinnerungen. Alte Stripe-Abos (vor der
// Umstellung) werden bei Stripe zum Periodenende gekündigt.
// $channel: 'app' | 'public_form'.
// Rückgabe: ['status' => 'cancelled'|'already_cancelled'|'none', 'effective_at' => ?DateTimeImmutable]
function rj_adfree_cancel(PDO $db, string $userId, string $channel, ?string $name = null, ?DateTimeImmutable $now = null): array {
  $now = rj_utc_now($now);
  $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$user) return ['status' => 'none', 'effective_at' => null];

  $paidUntil = rj_dt($user['adfree_paid_until']);
  $ownActive = $paidUntil && $paidUntil > $now;
  $legacyActive = !empty($user['stripe_subscription_id']) && in_array($user['subscription_status'], ['active', 'trialing', 'past_due'], true);
  $effective = null;

  if ($legacyActive) {
    // Klappt das nicht, bekommt der Betreiber die Kündigung per Mail (unten)
    // und kann sie im Stripe-Dashboard erledigen.
    try {
      rj_stripe_request('POST', '/subscriptions/' . rawurlencode($user['stripe_subscription_id']), ['cancel_at_period_end' => 'true'], $db);
    } catch (Throwable $e) {
      error_log('Random Jingle: Altes Stripe-Abo konnte nicht gekündigt werden: ' . $e->getMessage());
    }
    $effective = rj_dt($user['subscription_current_period_end']);
    if ($ownActive && (!$effective || $paidUntil > $effective)) $effective = $paidUntil;
    $status = 'cancelled';
  } elseif ($ownActive) {
    $status = $user['adfree_cancelled_at'] === null ? 'cancelled' : 'already_cancelled';
    $effective = $paidUntil;
  } else {
    $status = 'none';
  }
  if ($status !== 'none' && $user['adfree_cancelled_at'] === null) {
    $db->prepare('UPDATE users SET adfree_cancelled_at = ? WHERE id = ?')->execute([rj_dt_sql($now), $userId]);
  }
  if ($status !== 'none' && (!$effective || $effective < $now)) $effective = $now;

  $db->prepare('INSERT INTO billing_cancellations (id, user_id, email, name, channel, effective_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([rj_uuid4(), $userId, $user['email'], $name !== null ? mb_substr($name, 0, 255) : null, $channel, $effective ? rj_dt_sql($effective) : null, rj_dt_sql($now)]);

  $mail = rj_adfree_build_cancel_mail($user, $status, $now, $effective, rj_adfree_base_url());
  rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
  rj_adfree_notify_superadmins($db, 'Kündigung Werbefrei: ' . $user['email'],
    "Kündigung eingegangen ({$channel}) am " . $now->format('d.m.Y H:i') . " UTC.\n"
    . "Konto: {$user['email']}\nErgebnis: {$status}\nEndet am: " . rj_adfree_date($effective) . "\n\n— Random Jingle");

  return ['status' => $status, 'effective_at' => $effective];
}

// Öffentliches Kündigungsformular: Konto per E-Mail suchen. Gibt es keins,
// wird die Kündigung trotzdem protokolliert und der Betreiber informiert.
function rj_adfree_cancel_by_email(PDO $db, string $email, ?string $name, ?DateTimeImmutable $now = null): void {
  $now = rj_utc_now($now);
  $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
  $stmt->execute([mb_strtolower(trim($email))]);
  $userId = $stmt->fetchColumn();
  if ($userId) {
    rj_adfree_cancel($db, $userId, 'public_form', $name, $now);
    return;
  }
  $db->prepare('INSERT INTO billing_cancellations (id, user_id, email, name, channel, created_at) VALUES (?, NULL, ?, ?, ?, ?)')
    ->execute([rj_uuid4(), mb_substr($email, 0, 255), $name !== null ? mb_substr($name, 0, 255) : null, 'public_form', rj_dt_sql($now)]);
  rj_adfree_notify_superadmins($db, 'Kündigung Werbefrei ohne passendes Konto',
    "Über das Kündigungsformular ist am " . $now->format('d.m.Y H:i') . " UTC eine Kündigung eingegangen,\n"
    . "zu der kein Konto gefunden wurde.\n\nE-Mail: {$email}\nName: " . ($name ?: '–') . "\n\n"
    . "Bitte prüfen und der Person ggf. antworten.\n\n— Random Jingle");
}

// ---- Widerruf (§ 355 BGB, Widerrufsfunktion nach § 356a BGB) ----

const RJ_ADFREE_WITHDRAWAL_DAYS = 14;

// Wertersatz bei Widerruf (rein, testbar): Wer den sofortigen Beginn
// verlangt hat, zahlt den schon genutzten Anteil der Laufzeit (§ 357a
// Abs. 2 BGB). Hat die Laufzeit noch nicht begonnen (Verlängerung vor
// Ablauf), wird alles erstattet. Rückgabe: [Erstattung in Cent, Ende der
// genutzten Zeit].
function rj_adfree_withdrawal_terms(array $payment, DateTimeImmutable $now): array {
  $amount = (int) $payment['amount_cents'];
  $start = rj_dt($payment['period_start']);
  $end = rj_dt($payment['period_end']);
  if (!$start || !$end || $start >= $now) return [$amount, $start ?? $now];
  $total = max(1, $end->getTimestamp() - $start->getTimestamp());
  $used = min($total, $now->getTimestamp() - $start->getTimestamp());
  $valueCents = (int) round($amount * $used / $total);
  return [max(0, $amount - $valueCents), $now];
}

// Widerruf über widerruf.html (ohne Anmeldung): letzte Zahlung der
// letzten RJ_ADFREE_WITHDRAWAL_DAYS Tage suchen, deren ungenutzten Teil
// sofort beenden, Eingangsbestätigung an den Kunden, Erstattungsauftrag
// mit Betrag an den Betreiber (Erstattung im Stripe-Dashboard - der
// API-Schlüssel braucht dafür keine Schreibrechte auf Refunds).
// Rückgabe für Tests: ['payment_id' => ?string, 'refund_cents' => ?int].
function rj_adfree_withdraw_by_email(PDO $db, string $email, ?string $name, ?string $orderNote, ?DateTimeImmutable $now = null): array {
  $now = rj_utc_now($now);
  $email = mb_strtolower(trim($email));
  $name = $name !== null && $name !== '' ? mb_substr($name, 0, 255) : null;
  $orderNote = $orderNote !== null && $orderNote !== '' ? mb_substr($orderNote, 0, 255) : null;
  $received = $now->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i') . ' Uhr';
  $baseUrl = rj_adfree_base_url();

  $stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
  $stmt->execute([$email]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

  $payment = null;
  $refund = null;
  if ($user) {
    $db->beginTransaction();
    try {
      $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$user['id']]);
      $stmt = $db->prepare(
        "SELECT * FROM billing_payments WHERE user_id = ? AND status = 'succeeded' AND withdrawn_at IS NULL AND created_at >= ?
         ORDER BY created_at DESC LIMIT 1 FOR UPDATE"
      );
      $stmt->execute([$user['id'], rj_dt_sql($now->modify('-' . RJ_ADFREE_WITHDRAWAL_DAYS . ' days'))]);
      $payment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
      if ($payment) {
        [$refund, $cutFrom] = rj_adfree_withdrawal_terms($payment, $now);
        // Den nicht genutzten Rest dieser Laufzeit aus der Gesamtlaufzeit
        // nehmen (funktioniert auch, wenn schon eine weitere Verlängerung
        // dahinter hängt).
        $end = rj_dt($payment['period_end']);
        $removeSeconds = max(0, $end->getTimestamp() - $cutFrom->getTimestamp());
        $stmt = $db->prepare('SELECT adfree_paid_until FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $paidUntil = rj_dt($stmt->fetchColumn() ?: null);
        if ($paidUntil) {
          $newUntil = $paidUntil->modify('-' . $removeSeconds . ' seconds');
          if ($newUntil < $now) $newUntil = $now;
          $db->prepare('UPDATE users SET adfree_paid_until = ?, adfree_cancelled_at = COALESCE(adfree_cancelled_at, ?) WHERE id = ?')
            ->execute([rj_dt_sql($newUntil), rj_dt_sql($now), $user['id']]);
        }
        $db->prepare('UPDATE billing_payments SET withdrawn_at = ?, refund_due_cents = ? WHERE id = ?')
          ->execute([rj_dt_sql($now), $refund, $payment['id']]);
      }
      $db->commit();
    } catch (Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      throw $e;
    }
  }

  $db->prepare('INSERT INTO billing_cancellations (id, user_id, email, name, channel, effective_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([rj_uuid4(), $user['id'] ?? null, mb_substr($email, 0, 255), $name, 'withdrawal', rj_dt_sql($now), rj_dt_sql($now)]);

  $mail = rj_adfree_build_withdrawal_mail($email, $name, $orderNote, $received, $payment, $refund, $baseUrl);
  rj_adfree_mail($user['email'] ?? $email, $mail['subject'], $mail['body']);

  $adminBody = "Über widerruf.html ist am {$received} ein Widerruf eingegangen.\n\n"
    . "E-Mail: {$email}\nName: " . ($name ?? '–') . "\nAngabe zur Bestellung: " . ($orderNote ?? '–') . "\n\n";
  if ($payment) {
    $adminBody .= "Widerrufene Zahlung: " . rj_adfree_money((int) $payment['amount_cents']) . ' vom '
      . rj_adfree_date(rj_dt($payment['created_at'])) . "\nStripe-Zahlung: " . ($payment['stripe_payment_intent_id'] ?? '–') . "\n"
      . 'Werbefrei wurde entsprechend gekürzt. Bitte im Stripe-Dashboard (Zahlungen → Zahlung → Erstatten) '
      . rj_adfree_money((int) $refund) . " erstatten – spätestens 14 Tage nach Eingang des Widerrufs.\n"
      . "(Erstattung = Kaufpreis minus Wertersatz für die bereits genutzten Tage.)\n\n— Random Jingle";
  } else {
    $adminBody .= ($user ? 'Zum Konto gibt es keinen Kauf aus den letzten ' . RJ_ADFREE_WITHDRAWAL_DAYS . ' Tagen.' : 'Zu dieser E-Mail-Adresse gibt es kein Konto.')
      . "\nBitte prüfen und der Person antworten.\n\n— Random Jingle";
  }
  rj_adfree_notify_superadmins($db, 'Widerruf Werbefrei: ' . $email, $adminBody);

  return ['payment_id' => $payment['id'] ?? null, 'refund_cents' => $refund];
}

// ---- Status für den Konto-Dialog ----

function rj_adfree_status_for_user(PDO $db, array $userRow, ?DateTimeImmutable $now = null): array {
  $now = rj_utc_now($now);
  $paidUntil = rj_dt($userRow['adfree_paid_until'] ?? null);
  return [
    'paid_until' => $paidUntil ? $paidUntil->format(DateTime::ATOM) : null,
    'active' => $paidUntil !== null && $paidUntil > $now,
    'can_extend' => rj_adfree_can_extend($paidUntil, $now),
    'cancelled_at' => rj_datetime_to_iso($userRow['adfree_cancelled_at'] ?? null),
    'processing' => rj_adfree_has_processing_payment($db, $userRow['id']),
  ];
}

// ---- E-Mails (rein, ohne Seiteneffekte - testbar) ----

function rj_adfree_legal_links(string $baseUrl): string {
  return "AGB: {$baseUrl}/agb.html\n"
    . "Widerrufsbelehrung und Muster-Widerrufsformular: {$baseUrl}/widerruf.html";
}

function rj_adfree_build_payment_mail(array $user, array $payment, array $invoice, string $baseUrl): array {
  $start = rj_dt($payment['period_start']);
  $end = rj_dt($payment['period_end']);
  $isRenewal = $payment['kind'] === 'renewal';
  $subject = $isRenewal ? 'Werbefrei verlängert – Rechnung ' . $invoice['invoice_number'] : 'Danke! Werbefrei ist aktiv – Rechnung ' . $invoice['invoice_number'];
  $body = "Hallo,\n\n"
    . ($isRenewal ? "vielen Dank – dein Werbefrei für Random Jingle ist um ein Jahr verlängert.\n\n" : "vielen Dank für deinen Kauf – Random Jingle ist ab sofort werbefrei.\n\n")
    . 'Betrag: ' . rj_adfree_money((int) $payment['amount_cents']) . "\n"
    . 'Laufzeit: ' . rj_adfree_date($start) . ' – ' . rj_adfree_date($end) . "\n"
    . 'Rechnungsnummer: ' . $invoice['invoice_number'] . "\n\n"
    . "Die Rechnung (PDF, ZUGFeRD, XRechnung) findest du in der App unter „Konto“.\n\n"
    . 'Werbefrei endet am ' . rj_adfree_date($end) . " automatisch – es verlängert sich nicht und es wird\n"
    . "nichts weiter abgebucht. Vor dem Ablauf erinnern wir dich per E-Mail; verlängern kannst du dann\n"
    . "mit wenigen Klicks in der App.\n\n"
    . "Du hast verlangt, dass Werbefrei sofort beginnt, und bestätigt, dass du bei einem Widerruf\n"
    . "Wertersatz für den bis dahin genutzten Zeitraum leistest.\n"
    . rj_adfree_legal_links($baseUrl) . "\n\n"
    . '— Random Jingle';
  return ['subject' => $subject, 'body' => $body];
}

function rj_adfree_build_reminder_mail(array $user, int $price, string $baseUrl): array {
  $date = rj_adfree_date(rj_dt($user['adfree_paid_until']));
  $body = "Hallo,\n\n"
    . "dein Werbefrei für Random Jingle endet am {$date}. Es verlängert sich nicht automatisch.\n\n"
    . 'Möchtest du weiter werbefrei bleiben, kannst du es jetzt für ' . rj_adfree_money($price) . " um ein Jahr verlängern –\n"
    . "die neue Laufzeit schließt nahtlos an:\n"
    . "{$baseUrl}/?billing=extend\n\n"
    . "Wenn du nichts tust, endet Werbefrei einfach – es entstehen keine Kosten.\n"
    . "Keine Erinnerungen mehr? Dann hier kündigen: {$baseUrl}/kuendigen.html\n\n"
    . '— Random Jingle';
  return ['subject' => "Dein Werbefrei endet am {$date}", 'body' => $body];
}

function rj_adfree_build_ended_mail(array $user, int $price, string $baseUrl): array {
  $body = "Hallo,\n\n"
    . "dein Werbefrei für Random Jingle ist abgelaufen. Es wurde nichts abgebucht.\n\n"
    . 'Du kannst Werbefrei jederzeit für ' . rj_adfree_money($price) . " für ein weiteres Jahr kaufen:\n"
    . "{$baseUrl}/?billing=extend\n\n"
    . '— Random Jingle';
  return ['subject' => 'Dein Werbefrei ist abgelaufen', 'body' => $body];
}

function rj_adfree_build_withdrawal_mail(string $email, ?string $name, ?string $orderNote, string $received, ?array $payment, ?int $refund, string $baseUrl): array {
  $body = "Hallo,\n\n"
    . "hiermit bestätigen wir den Eingang deines Widerrufs.\n\n"
    . "Eingegangen am: {$received}\n"
    . "Erklärung: Widerruf des Vertrags über „Werbefrei“ für Random Jingle\n"
    . "E-Mail-Adresse: {$email}\n"
    . 'Name: ' . ($name ?? '–') . "\n"
    . 'Angabe zur Bestellung: ' . ($orderNote ?? '–') . "\n\n";
  if ($payment) {
    $body .= 'Widerrufen: Kauf vom ' . rj_adfree_date(rj_dt($payment['created_at'])) . ' über ' . rj_adfree_money((int) $payment['amount_cents']) . ".\n"
      . "Werbefrei für diesen Kauf ist damit beendet.\n\n"
      . 'Wir erstatten dir ' . rj_adfree_money((int) $refund) . " über dein ursprüngliches Zahlungsmittel,\n"
      . "spätestens 14 Tage nach Eingang deines Widerrufs.\n";
    if ((int) $refund < (int) $payment['amount_cents']) {
      $body .= "Da Werbefrei auf deinen Wunsch sofort begonnen hat, ziehen wir den Wert der bereits genutzten Tage ab.\n";
    }
  } else {
    $body .= "Zu dieser E-Mail-Adresse haben wir keinen Kauf aus den letzten " . RJ_ADFREE_WITHDRAWAL_DAYS . " Tagen gefunden.\n"
      . "Wir prüfen deinen Widerruf und melden uns bei dir. Hast du mit einer anderen E-Mail-Adresse gekauft,\n"
      . "antworte bitte einfach auf diese E-Mail.\n";
  }
  $body .= "\nWiderrufsbelehrung: {$baseUrl}/widerruf.html\n\n— Random Jingle";
  return ['subject' => 'Eingangsbestätigung deines Widerrufs', 'body' => $body];
}

function rj_adfree_build_cancel_mail(array $user, string $status, DateTimeImmutable $receivedAt, ?DateTimeImmutable $effective, string $baseUrl): array {
  $received = $receivedAt->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i') . ' Uhr';
  if ($status === 'none') {
    $body = "Hallo,\n\n"
      . "deine Kündigung ist am {$received} bei uns eingegangen.\n"
      . "Zu deinem Konto ({$user['email']}) gibt es aktuell kein laufendes Werbefrei – es wird also nichts abgebucht.\n\n"
      . "Falls du Werbefrei mit einer anderen E-Mail-Adresse gekauft hast, kündige bitte mit dieser Adresse\n"
      . "oder antworte auf diese E-Mail.\n\n"
      . '— Random Jingle';
    return ['subject' => 'Eingangsbestätigung deiner Kündigung', 'body' => $body];
  }
  $body = "Hallo,\n\n"
    . "hiermit bestätigen wir den Eingang deiner Kündigung von „Werbefrei“ für Random Jingle.\n\n"
    . "Eingegangen am: {$received}\n"
    . "Konto: {$user['email']}\n"
    . 'Endet am: ' . rj_adfree_date($effective) . "\n\n"
    . "Bis dahin bleibt die App für dich werbefrei. Danach wird nichts abgebucht und wir schicken dir\n"
    . "keine Erinnerungen zum Verlängern mehr.\n\n"
    . '— Random Jingle';
  return ['subject' => 'Bestätigung deiner Kündigung', 'body' => $body];
}
