<?php
/* Eigene Jahresabrechnung für "Werbefrei" - gleiches Prinzip wie VolleyOrga:
 *
 * - Den Preis legt der Superadmin in Verwaltung > Stripe fest (Cent, brutto).
 *   Bei Stripe gibt es dafür kein Produkt, keinen Preis und kein Abo.
 * - Erstkauf: Stripe Checkout (mode=payment) bucht das erste Jahr sofort
 *   und speichert dabei das Zahlungsmittel für spätere Verlängerungen
 *   (setup_future_usage=off_session).
 * - Verlängerung: rj_adfree_run() (stündlich über server/cron/migrate.php)
 *   bucht bei Fälligkeit selbst per PaymentIntent (off_session) ab, stellt
 *   die Rechnung aus und verschickt Erinnerung/Fehlschlag/Ende-Mails.
 * - Kündigung (§ 312k BGB): in der App (zweistufig) oder öffentlich über
 *   kuendigen.html, jeweils mit Bestätigung per E-Mail.
 *
 * Preisänderungen gelten für Neukunden sofort. Bestandskunden behalten den
 * beim Kauf festgehaltenen Preis (users.adfree_price_cents) - eine
 * einseitige Preiserhöhung laufender Verbraucherverträge ist rechtlich
 * nicht ohne Weiteres zulässig.
 *
 * Für Tests ersetzbar: $GLOBALS['RJ_STRIPE_TRANSPORT'] (siehe
 * rj_stripe_request_raw()), $GLOBALS['RJ_MAIL_TRANSPORT'] und
 * $GLOBALS['RJ_APP_BASE_URL'].
 */

require_once __DIR__ . '/billing.php';

const RJ_ADFREE_GRACE_DAYS = 14;
const RJ_ADFREE_RETRY_DAYS = 3;
const RJ_ADFREE_MAX_RENEWAL_ATTEMPTS = 3;
const RJ_ADFREE_REMINDER_DAYS = 14;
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

// [id, label, billing_details] eines (ggf. expandierten) PaymentMethod.
function rj_adfree_pm_info($pm): array {
  if (is_string($pm)) return [$pm, null, null];
  if (!is_array($pm) || empty($pm['id'])) return [null, null, null];
  $type = $pm['type'] ?? '';
  switch ($type) {
    case 'card':
      $label = ucfirst((string) ($pm['card']['brand'] ?? 'Karte')) . ' ···· ' . ($pm['card']['last4'] ?? '');
      break;
    case 'sepa_debit':
      $label = 'SEPA-Lastschrift ···· ' . ($pm['sepa_debit']['last4'] ?? '');
      break;
    case 'paypal':
      $label = 'PayPal';
      break;
    case 'link':
      $label = 'Link';
      break;
    default:
      $label = $type ?: null;
  }
  return [$pm['id'], $label, $pm['billing_details'] ?? null];
}

// billing_details (Charge oder PaymentMethod) -> Rechnungsanschrift.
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

// Webhook-Events liefern payment_method/latest_charge nur als IDs - für
// Zahlungsmittel-Anzeige und Rechnungsanschrift einmal expandiert nachladen.
// Fehler (z.B. fehlende Leserechte eines eingeschränkten Schlüssels) sind
// nicht fatal: dann wird mit den Daten aus dem Event weitergearbeitet.
function rj_adfree_expand_payment_intent(PDO $db, array $pi): array {
  if (is_array($pi['payment_method'] ?? null) && array_key_exists('latest_charge', $pi) && !is_string($pi['latest_charge'])) {
    return $pi;
  }
  try {
    return rj_stripe_request('GET', '/payment_intents/' . rawurlencode($pi['id']), [
      'expand' => ['payment_method', 'latest_charge'],
    ], $db);
  } catch (Throwable $e) {
    error_log('Random Jingle: PaymentIntent ' . $pi['id'] . ' konnte nicht nachgeladen werden: ' . $e->getMessage());
    return $pi;
  }
}

// Speichert Kunde, Zahlungsmittel und Anschrift am Nutzer (nur was bekannt ist).
function rj_adfree_store_customer_data(PDO $db, string $userId, ?string $customerId, $paymentMethod, ?array $chargeDetails = null): void {
  [$pmId, $pmLabel, $pmDetails] = rj_adfree_pm_info($paymentMethod);
  $address = rj_adfree_address_from_details($chargeDetails) ?? rj_adfree_address_from_details($pmDetails);

  $sets = [];
  $params = [];
  if ($customerId) { $sets[] = 'stripe_customer_id = ?'; $params[] = $customerId; }
  if ($pmId) {
    $sets[] = 'stripe_payment_method_id = ?'; $params[] = $pmId;
    if ($pmLabel !== null) { $sets[] = 'stripe_payment_method_label = ?'; $params[] = mb_substr($pmLabel, 0, 64); }
  }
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

function rj_adfree_find_payment(PDO $db, ?string $piId, ?string $paymentId, bool $forUpdate = false): ?array {
  $lock = $forUpdate ? ' FOR UPDATE' : '';
  if ($piId) {
    $stmt = $db->prepare('SELECT * FROM billing_payments WHERE stripe_payment_intent_id = ?' . $lock);
    $stmt->execute([$piId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;
  }
  if ($paymentId) {
    $stmt = $db->prepare('SELECT * FROM billing_payments WHERE id = ?' . $lock);
    $stmt->execute([$paymentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;
  }
  return null;
}

// Nur Zahlungen, die diese App selbst angestoßen hat (metadata.rj_kind).
// Zahlungen alter Stripe-Abos laufen weiter über invoice.paid.
function rj_adfree_pi_meta(array $pi): ?array {
  $meta = $pi['metadata'] ?? [];
  $kind = $meta['rj_kind'] ?? null;
  if (!in_array($kind, ['initial', 'renewal'], true) || empty($meta['user_id']) || empty($pi['id'])) return null;
  return $meta;
}

// Erfolgreiche Zahlung verbuchen: Laufzeit verlängern, Zahlungsmittel
// merken, Rechnung ausstellen. Idempotent (Webhook, Rückkehr aus dem
// Checkout und Cron können dieselbe Zahlung mehrfach melden).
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

    $payment = rj_adfree_find_payment($db, $pi['id'], $meta['rj_payment_id'] ?? null, true);
    if ($payment && $payment['status'] === 'succeeded') { $db->commit(); return; }

    $paidUntil = rj_dt($user['adfree_paid_until']);
    if ($payment && $payment['period_start'] !== null) {
      $start = rj_dt($payment['period_start']);
      $end = rj_dt($payment['period_end']);
    } else {
      $start = ($paidUntil && $paidUntil > $now) ? $paidUntil : $now;
      $end = $start->modify('+1 year');
    }

    if (!$payment) {
      $payment = ['id' => rj_uuid4()];
      $db->prepare(
        'INSERT INTO billing_payments (id, user_id, kind, amount_cents, period_start, period_end, stripe_payment_intent_id, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
      )->execute([$payment['id'], $userId, $meta['rj_kind'], $amount, rj_dt_sql($start), rj_dt_sql($end), $pi['id'], 'pending']);
    }
    $db->prepare(
      'UPDATE billing_payments SET status = ?, stripe_payment_intent_id = ?, amount_cents = ?, period_start = ?, period_end = ?, failure_message = NULL WHERE id = ?'
    )->execute(['succeeded', $pi['id'], $amount, rj_dt_sql($start), rj_dt_sql($end), $payment['id']]);

    $newUntil = ($paidUntil && $paidUntil > $end) ? $paidUntil : $end;
    if ($meta['rj_kind'] === 'initial') {
      $listPrice = (int) ($meta['rj_list_price_cents'] ?? $amount);
      $db->prepare(
        'UPDATE users SET adfree_paid_until = ?, adfree_auto_renew = 1, adfree_price_cents = ?, adfree_cancelled_at = NULL, adfree_reminder_sent_for = NULL WHERE id = ?'
      )->execute([rj_dt_sql($newUntil), $listPrice, $userId]);
    } else {
      $db->prepare('UPDATE users SET adfree_paid_until = ? WHERE id = ?')->execute([rj_dt_sql($newUntil), $userId]);
    }

    $charge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : null;
    rj_adfree_store_customer_data($db, $userId, is_string($pi['customer'] ?? null) ? $pi['customer'] : null, $pi['payment_method'] ?? null, $charge['billing_details'] ?? null);

    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }

  rj_adfree_issue_invoice($db, $payment['id']);
}

// SEPA-Lastschriften sind erst nach einigen Tagen endgültig - bis dahin
// "processing" (Kulanzfrist läuft weiter, kein Ablauf solange offen).
function rj_adfree_payment_processing(PDO $db, array $pi): void {
  $meta = rj_adfree_pi_meta($pi);
  if (!$meta) return;
  $payment = rj_adfree_find_payment($db, $pi['id'], $meta['rj_payment_id'] ?? null);
  if ($payment) {
    if (in_array($payment['status'], ['pending', 'failed'], true)) {
      $db->prepare('UPDATE billing_payments SET status = ?, stripe_payment_intent_id = ? WHERE id = ?')
        ->execute(['processing', $pi['id'], $payment['id']]);
    }
    return;
  }
  $db->prepare(
    'INSERT IGNORE INTO billing_payments (id, user_id, kind, amount_cents, stripe_payment_intent_id, status) VALUES (?, ?, ?, ?, ?, ?)'
  )->execute([rj_uuid4(), $meta['user_id'], $meta['rj_kind'], (int) ($pi['amount'] ?? 0), $pi['id'], 'processing']);
}

function rj_adfree_payment_failed(PDO $db, array $pi, ?DateTimeImmutable $now = null): void {
  $meta = rj_adfree_pi_meta($pi);
  if (!$meta) return;
  $message = $pi['last_payment_error']['message'] ?? ($pi['status'] ?? 'failed');
  $payment = rj_adfree_find_payment($db, $pi['id'], $meta['rj_payment_id'] ?? null);
  if (!$payment) {
    $db->prepare(
      'INSERT IGNORE INTO billing_payments (id, user_id, kind, amount_cents, stripe_payment_intent_id, status, failure_message) VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([rj_uuid4(), $meta['user_id'], $meta['rj_kind'], (int) ($pi['amount'] ?? 0), $pi['id'], 'failed', mb_substr($message, 0, 500)]);
    return;
  }
  if (in_array($payment['status'], ['succeeded', 'failed'], true)) return;
  rj_adfree_mark_failed($db, $payment['id'], $message, $pi['id']);
  if ($payment['kind'] === 'renewal') rj_adfree_send_failure_mail($db, $payment['user_id'], $message);
}

function rj_adfree_mark_failed(PDO $db, string $paymentId, string $message, ?string $piId = null): void {
  $db->prepare(
    "UPDATE billing_payments SET status = 'failed', failure_message = ?, stripe_payment_intent_id = COALESCE(?, stripe_payment_intent_id)
     WHERE id = ? AND status <> 'succeeded'"
  )->execute([mb_substr($message, 0, 500), $piId, $paymentId]);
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

// ---- Kauf, Zahlungsmittel ändern, Rückkehr aus dem Checkout ----

function rj_adfree_checkout_session_id_valid(string $sessionId): bool {
  return (bool) preg_match('/^cs_(live|test)_[A-Za-z0-9]{10,200}$/', $sessionId);
}

// Erstkauf: erstes Jahr sofort bezahlen, Zahlungsmittel für die
// automatische Verlängerung speichern.
function rj_adfree_create_checkout(PDO $db, array $user, string $baseUrl): string {
  $price = rj_adfree_price_cents($db);
  $stmt = $db->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
  $stmt->execute([$user['id']]);
  $customerId = $stmt->fetchColumn();

  $meta = ['user_id' => $user['id'], 'rj_kind' => 'initial', 'rj_list_price_cents' => (string) $price];
  $params = [
    'mode' => 'payment',
    'line_items' => [[
      'quantity' => 1,
      'price_data' => [
        'currency' => 'eur',
        'unit_amount' => $price,
        'product_data' => ['name' => RJ_ADFREE_PRODUCT_NAME],
      ],
    ]],
    'payment_intent_data' => [
      'setup_future_usage' => 'off_session',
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

// Zahlungsmittel ändern (oder nach fehlgeschlagener Verlängerung ein neues
// hinterlegen) - Stripe Checkout im Setup-Modus, ohne Zahlung.
function rj_adfree_create_setup_checkout(PDO $db, array $user, string $baseUrl): string {
  $stmt = $db->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
  $stmt->execute([$user['id']]);
  $customerId = $stmt->fetchColumn();
  if (!$customerId) throw new RuntimeException('no_customer');

  $meta = ['user_id' => $user['id'], 'rj_kind' => 'setup'];
  $session = rj_stripe_request('POST', '/checkout/sessions', [
    'mode' => 'setup',
    'customer' => $customerId,
    'currency' => 'eur',
    'metadata' => $meta,
    'setup_intent_data' => ['metadata' => $meta],
    'success_url' => $baseUrl . '/?billing=pm_updated&session_id={CHECKOUT_SESSION_ID}',
    'cancel_url' => $baseUrl . '/?billing=pm_cancel',
  ], $db);
  return $session['url'];
}

// checkout.session.completed (mode=setup): neues Zahlungsmittel übernehmen.
// Hängt gerade eine fehlgeschlagene Verlängerung, wird sofort neu versucht.
function rj_adfree_setup_completed(PDO $db, array $session, ?DateTimeImmutable $now = null): ?string {
  $meta = $session['metadata'] ?? [];
  if (($meta['rj_kind'] ?? null) !== 'setup' || empty($meta['user_id'])) return null;
  $userId = $meta['user_id'];

  $setupIntent = $session['setup_intent'] ?? null;
  if (is_string($setupIntent)) {
    try {
      $setupIntent = rj_stripe_request('GET', '/setup_intents/' . rawurlencode($setupIntent), ['expand' => ['payment_method']], $db);
    } catch (Throwable $e) {
      error_log('Random Jingle: SetupIntent konnte nicht geladen werden: ' . $e->getMessage());
      return null;
    }
  }
  if (!is_array($setupIntent) || ($setupIntent['status'] ?? '') !== 'succeeded') return null;

  rj_adfree_store_customer_data($db, $userId, is_string($session['customer'] ?? null) ? $session['customer'] : null, $setupIntent['payment_method'] ?? null);

  $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);
  $now = rj_utc_now($now);
  if ($user && $user['adfree_auto_renew'] && $user['adfree_paid_until'] !== null && rj_dt($user['adfree_paid_until']) <= $now) {
    return rj_adfree_renew_user($db, $user, $now, true);
  }
  return 'updated';
}

// Rückkehr aus dem Stripe Checkout (?session_id=...): verbucht den Kauf
// sofort, ohne auf den Webhook zu warten. Nur für den eigenen Nutzer.
function rj_adfree_confirm_checkout(PDO $db, array $user, string $sessionId): string {
  $session = rj_stripe_request('GET', '/checkout/sessions/' . rawurlencode($sessionId), [
    'expand' => ['payment_intent.payment_method', 'payment_intent.latest_charge', 'setup_intent.payment_method'],
  ], $db);
  if (($session['metadata']['user_id'] ?? null) !== $user['id']) {
    throw new RuntimeException('forbidden');
  }
  if (($session['mode'] ?? '') === 'setup') {
    return rj_adfree_setup_completed($db, $session) ?? 'pending';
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

// ---- Verlängerung ----

// Bucht die fällige Verlängerung eines Nutzers ab. $force ignoriert
// Wartezeit und Versuchslimit (neues Zahlungsmittel wurde hinterlegt).
// Rückgabe: 'succeeded' | 'processing' | 'failed' | null (nichts zu tun).
function rj_adfree_renew_user(PDO $db, array $user, DateTimeImmutable $now, bool $force = false): ?string {
  $start = rj_dt($user['adfree_paid_until']);
  if (!$start) return null;
  $end = $start->modify('+1 year');

  $stmt = $db->prepare("SELECT status, updated_at FROM billing_payments WHERE user_id = ? AND kind = 'renewal' AND period_start = ?");
  $stmt->execute([$user['id'], rj_dt_sql($start)]);
  $failed = 0;
  $lastFailed = null;
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $attempt) {
    if ($attempt['status'] !== 'failed') return null; // läuft schon/erledigt
    $failed++;
    $at = rj_dt($attempt['updated_at']);
    if (!$lastFailed || $at > $lastFailed) $lastFailed = $at;
  }
  if (!$force) {
    if ($failed >= RJ_ADFREE_MAX_RENEWAL_ATTEMPTS) return null;
    if ($lastFailed && $lastFailed > $now->modify('-' . RJ_ADFREE_RETRY_DAYS . ' days')) return null;
  }

  $price = $user['adfree_price_cents'] !== null ? (int) $user['adfree_price_cents'] : rj_adfree_price_cents($db);
  $paymentId = rj_uuid4();
  $db->prepare(
    "INSERT INTO billing_payments (id, user_id, kind, amount_cents, period_start, period_end, status, created_at, updated_at)
     VALUES (?, ?, 'renewal', ?, ?, ?, 'pending', ?, ?)"
  )->execute([$paymentId, $user['id'], $price, rj_dt_sql($start), rj_dt_sql($end), rj_dt_sql($now), rj_dt_sql($now)]);

  $failWith = function (string $message, ?string $piId = null) use ($db, $paymentId, $user, $now): string {
    rj_adfree_mark_failed($db, $paymentId, $message, $piId);
    $db->prepare('UPDATE billing_payments SET updated_at = ? WHERE id = ?')->execute([rj_dt_sql($now), $paymentId]);
    rj_adfree_send_failure_mail($db, $user['id'], $message);
    return 'failed';
  };

  if (empty($user['stripe_customer_id']) || empty($user['stripe_payment_method_id'])) {
    return $failWith('no_payment_method');
  }

  try {
    [$status, $body] = rj_stripe_request_raw('POST', '/payment_intents', [
      'amount' => $price,
      'currency' => 'eur',
      'customer' => $user['stripe_customer_id'],
      'payment_method' => $user['stripe_payment_method_id'],
      'off_session' => 'true',
      'confirm' => 'true',
      'return_url' => rj_adfree_base_url() . '/',
      'description' => 'Random Jingle – Werbefrei, Verlängerung ' . rj_adfree_date($start) . ' – ' . rj_adfree_date($end),
      'metadata' => [
        'user_id' => $user['id'],
        'rj_kind' => 'renewal',
        'rj_payment_id' => $paymentId,
        'rj_list_price_cents' => (string) $price,
      ],
    ], $db, 'rj-renewal-' . $paymentId);
  } catch (Throwable $e) {
    return $failWith($e->getMessage());
  }

  $ok = $status >= 200 && $status < 300;
  $pi = $ok ? $body : ($body['error']['payment_intent'] ?? null);
  $piId = is_array($pi) ? ($pi['id'] ?? null) : null;
  if ($piId) {
    $db->prepare('UPDATE billing_payments SET stripe_payment_intent_id = ? WHERE id = ? AND stripe_payment_intent_id IS NULL')->execute([$piId, $paymentId]);
  }

  if ($ok && ($pi['status'] ?? '') === 'succeeded') {
    rj_adfree_payment_succeeded($db, $pi, $now);
    return 'succeeded';
  }
  if ($ok && ($pi['status'] ?? '') === 'processing') {
    $db->prepare("UPDATE billing_payments SET status = 'processing' WHERE id = ? AND status = 'pending'")->execute([$paymentId]);
    return 'processing';
  }
  $message = $body['error']['message'] ?? ($pi['last_payment_error']['message'] ?? ($pi['status'] ?? ('stripe_error_' . $status)));
  return $failWith($message, $piId);
}

// Stündlicher Abrechnungslauf (server/cron/migrate.php, jede Minute
// aufgerufen - läuft aber höchstens alle RJ_ADFREE_RUN_INTERVAL_MINUTES).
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

  $summary = ['reminders' => 0, 'renewals' => [], 'expired' => 0, 'invoices' => 0];
  try {
    $db->prepare('UPDATE billing_stripe_settings SET billing_last_run_at = ? WHERE id = 1')->execute([rj_dt_sql($now)]);
    $nowSql = rj_dt_sql($now);
    $baseUrl = rj_adfree_base_url();

    // 0) Verwaiste "pending"-Versuche (Abbruch mitten im Lauf) freigeben,
    //    sonst würden sie Wiederholung und Ablauf für immer blockieren.
    $db->prepare("UPDATE billing_payments SET status = 'failed', failure_message = 'abgebrochen' WHERE status = 'pending' AND created_at < ?")
      ->execute([rj_dt_sql($now->modify('-1 day'))]);

    // 1) Erinnerung vor der Verlängerung (einmal pro Laufzeit).
    $stmt = $db->prepare(
      'SELECT * FROM users WHERE adfree_auto_renew = 1 AND adfree_paid_until > ? AND adfree_paid_until <= ?
       AND (adfree_reminder_sent_for IS NULL OR adfree_reminder_sent_for <> adfree_paid_until)'
    );
    $stmt->execute([$nowSql, rj_dt_sql($now->modify('+' . RJ_ADFREE_REMINDER_DAYS . ' days'))]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
      $mail = rj_adfree_build_reminder_mail($user, rj_adfree_price_cents($db), $baseUrl);
      rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
      $db->prepare('UPDATE users SET adfree_reminder_sent_for = adfree_paid_until WHERE id = ?')->execute([$user['id']]);
      $summary['reminders']++;
    }

    if (rj_adfree_purchasable($db)) {
      // 2) Fällige Verlängerungen (innerhalb der Kulanzfrist, mit Wiederholungen).
      $stmt = $db->prepare('SELECT * FROM users WHERE adfree_auto_renew = 1 AND adfree_paid_until <= ? AND adfree_paid_until > ?');
      $stmt->execute([$nowSql, rj_dt_sql($now->modify('-' . RJ_ADFREE_GRACE_DAYS . ' days'))]);
      foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
        $result = rj_adfree_renew_user($db, $user, $now);
        if ($result !== null) $summary['renewals'][] = $result;
      }

      // 3) Kulanzfrist abgelaufen, keine Zahlung mehr in Bearbeitung -> Ende.
      $stmt = $db->prepare(
        "SELECT * FROM users u WHERE u.adfree_auto_renew = 1 AND u.adfree_paid_until <= ?
         AND NOT EXISTS (SELECT 1 FROM billing_payments p WHERE p.user_id = u.id AND p.status IN ('pending', 'processing'))"
      );
      $stmt->execute([rj_dt_sql($now->modify('-' . RJ_ADFREE_GRACE_DAYS . ' days'))]);
      foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
        $db->prepare('UPDATE users SET adfree_auto_renew = 0 WHERE id = ?')->execute([$user['id']]);
        $mail = rj_adfree_build_ended_mail($user, $baseUrl);
        rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
        $summary['expired']++;
      }
    }

    // 4) Rechnungen nachholen, deren Erstellung fehlgeschlagen war.
    $ids = $db->query("SELECT id FROM billing_payments WHERE status = 'succeeded' AND invoice_id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
      if (rj_adfree_issue_invoice($db, $id)) $summary['invoices']++;
    }
  } finally {
    $db->query("SELECT RELEASE_LOCK('rj_adfree_run')");
  }
  return $summary;
}

// ---- Kündigen / Kündigung zurücknehmen ----

// Kündigung zum Ende der bezahlten Laufzeit. $channel: 'app' | 'public_form'.
// Rückgabe: ['status' => 'cancelled'|'already_cancelled'|'none', 'effective_at' => ?DateTimeImmutable]
function rj_adfree_cancel(PDO $db, string $userId, string $channel, ?string $name = null, ?DateTimeImmutable $now = null): array {
  $now = rj_utc_now($now);
  $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$user) return ['status' => 'none', 'effective_at' => null];

  $paidUntil = rj_dt($user['adfree_paid_until']);
  $legacyActive = !empty($user['stripe_subscription_id']) && in_array($user['subscription_status'], ['active', 'trialing', 'past_due'], true);
  if ($user['adfree_auto_renew']) {
    $db->prepare('UPDATE users SET adfree_auto_renew = 0, adfree_cancelled_at = ? WHERE id = ?')->execute([rj_dt_sql($now), $userId]);
    $status = 'cancelled';
  } elseif ($legacyActive) {
    // Altes Stripe-Abo (vor der Umstellung abgeschlossen): bei Stripe zum
    // Laufzeitende kündigen. Klappt das nicht, bekommt der Betreiber die
    // Kündigung per Mail (unten) und kann sie im Stripe-Dashboard erledigen.
    try {
      rj_stripe_request('POST', '/subscriptions/' . rawurlencode($user['stripe_subscription_id']), ['cancel_at_period_end' => 'true'], $db);
    } catch (Throwable $e) {
      error_log('Random Jingle: Altes Stripe-Abo konnte nicht gekündigt werden: ' . $e->getMessage());
    }
    $paidUntil = rj_dt($user['subscription_current_period_end']) ?? $paidUntil;
    $status = 'cancelled';
  } elseif ($paidUntil && $paidUntil > $now) {
    $status = 'already_cancelled';
  } else {
    $status = 'none';
  }
  $effective = ($status !== 'none' && $paidUntil && $paidUntil > $now) ? $paidUntil : ($status !== 'none' ? $now : null);

  $db->prepare('INSERT INTO billing_cancellations (id, user_id, email, name, channel, effective_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([rj_uuid4(), $userId, $user['email'], $name !== null ? mb_substr($name, 0, 255) : null, $channel, $effective ? rj_dt_sql($effective) : null, rj_dt_sql($now)]);

  $mail = rj_adfree_build_cancel_mail($user, $status, $now, $effective, rj_adfree_base_url());
  rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
  rj_adfree_notify_superadmins($db, 'Kündigung Werbefrei: ' . $user['email'],
    "Kündigung eingegangen ({$channel}) am " . $now->format('d.m.Y H:i') . " UTC.\n"
    . "Konto: {$user['email']}\nErgebnis: {$status}\nWirksam zum: " . rj_adfree_date($effective) . "\n\n— Random Jingle");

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

function rj_adfree_resume(PDO $db, string $userId, ?DateTimeImmutable $now = null): bool {
  $now = rj_utc_now($now);
  $stmt = $db->prepare(
    'UPDATE users SET adfree_auto_renew = 1, adfree_cancelled_at = NULL
     WHERE id = ? AND adfree_auto_renew = 0 AND adfree_paid_until > ? AND stripe_payment_method_id IS NOT NULL'
  );
  $stmt->execute([$userId, rj_dt_sql($now)]);
  return $stmt->rowCount() > 0;
}

// ---- Status für den Konto-Dialog ----

function rj_adfree_status_for_user(PDO $db, array $userRow, ?DateTimeImmutable $now = null): array {
  $now = rj_utc_now($now);
  $paidUntil = rj_dt($userRow['adfree_paid_until'] ?? null);
  $autoRenew = (bool) ($userRow['adfree_auto_renew'] ?? false);
  $renewalDue = $autoRenew && $paidUntil && $paidUntil <= $now;

  $renewalState = null;
  if ($renewalDue) {
    $stmt = $db->prepare("SELECT status FROM billing_payments WHERE user_id = ? AND kind = 'renewal' AND period_start = ? ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$userRow['id'], rj_dt_sql($paidUntil)]);
    $renewalState = $stmt->fetchColumn() ?: 'due';
  }
  $stmt = $db->prepare("SELECT 1 FROM billing_payments WHERE user_id = ? AND kind = 'initial' AND status = 'processing' LIMIT 1");
  $stmt->execute([$userRow['id']]);
  $initialProcessing = (bool) $stmt->fetchColumn();

  return [
    'paid_until' => $paidUntil ? $paidUntil->format(DateTime::ATOM) : null,
    'active' => $paidUntil !== null && $paidUntil > $now,
    'auto_renew' => $autoRenew,
    'price_cents' => $userRow['adfree_price_cents'] !== null ? (int) $userRow['adfree_price_cents'] : null,
    'cancelled_at' => rj_datetime_to_iso($userRow['adfree_cancelled_at'] ?? null),
    'payment_method_label' => $userRow['stripe_payment_method_label'] ?? null,
    'has_payment_method' => !empty($userRow['stripe_payment_method_id']),
    'renewal_state' => $renewalState, // null | due | pending | processing | failed
    'grace_until' => $renewalDue ? $paidUntil->modify('+' . RJ_ADFREE_GRACE_DAYS . ' days')->format(DateTime::ATOM) : null,
    'initial_processing' => $initialProcessing,
  ];
}

// ---- E-Mails (rein, ohne Seiteneffekte - testbar) ----

function rj_adfree_cancel_info(string $baseUrl): string {
  return "Kündigen kannst du jederzeit zum Ende der Laufzeit – in der App unter\n"
    . "„Konto“ oder ohne Anmeldung hier: {$baseUrl}/kuendigen.html";
}

function rj_adfree_build_payment_mail(array $user, array $payment, array $invoice, string $baseUrl): array {
  $start = rj_dt($payment['period_start']);
  $end = rj_dt($payment['period_end']);
  $isRenewal = $payment['kind'] === 'renewal';
  $subject = $isRenewal ? 'Werbefrei verlängert – Rechnung ' . $invoice['invoice_number'] : 'Danke! Werbefrei ist aktiv – Rechnung ' . $invoice['invoice_number'];
  $body = "Hallo,\n\n"
    . ($isRenewal ? "dein Werbefrei für Random Jingle wurde um ein Jahr verlängert.\n\n" : "vielen Dank für deinen Kauf – Random Jingle ist ab sofort werbefrei.\n\n")
    . 'Betrag: ' . rj_adfree_money((int) $payment['amount_cents']) . "\n"
    . 'Laufzeit: ' . rj_adfree_date($start) . ' – ' . rj_adfree_date($end) . "\n"
    . 'Rechnungsnummer: ' . $invoice['invoice_number'] . "\n\n"
    . "Die Rechnung (PDF, ZUGFeRD, XRechnung) findest du in der App unter „Konto“.\n\n"
    . 'Werbefrei verlängert sich am ' . rj_adfree_date($end) . " automatisch um ein weiteres Jahr.\n"
    . rj_adfree_cancel_info($baseUrl) . "\n\n"
    . '— Random Jingle';
  return ['subject' => $subject, 'body' => $body];
}

function rj_adfree_build_reminder_mail(array $user, int $currentPrice, string $baseUrl): array {
  $date = rj_adfree_date(rj_dt($user['adfree_paid_until']));
  $price = $user['adfree_price_cents'] !== null ? (int) $user['adfree_price_cents'] : $currentPrice;
  $method = $user['stripe_payment_method_label'] ? " ({$user['stripe_payment_method_label']})" : '';
  $body = "Hallo,\n\n"
    . "dein Werbefrei für Random Jingle verlängert sich am {$date} automatisch um ein Jahr.\n"
    . 'Dabei werden ' . rj_adfree_money($price) . " über dein hinterlegtes Zahlungsmittel{$method} abgebucht.\n\n"
    . "Du musst nichts tun, wenn du weiter werbefrei bleiben möchtest.\n"
    . rj_adfree_cancel_info($baseUrl) . "\n\n"
    . '— Random Jingle';
  return ['subject' => "Werbefrei verlängert sich am {$date}", 'body' => $body];
}

function rj_adfree_send_failure_mail(PDO $db, string $userId, string $reason): void {
  $stmt = $db->prepare('SELECT email, adfree_paid_until FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$user) return;
  $mail = rj_adfree_build_failure_mail($user, $reason, rj_adfree_base_url());
  rj_adfree_mail($user['email'], $mail['subject'], $mail['body']);
}

function rj_adfree_build_failure_mail(array $user, string $reason, string $baseUrl): array {
  $graceUntil = rj_dt($user['adfree_paid_until'])?->modify('+' . RJ_ADFREE_GRACE_DAYS . ' days');
  $reasonText = $reason === 'no_payment_method' ? 'Es ist kein Zahlungsmittel hinterlegt.' : "Grund laut Zahlungsanbieter: {$reason}";
  $body = "Hallo,\n\n"
    . "die automatische Verlängerung deines Werbefrei für Random Jingle konnte nicht abgebucht werden.\n"
    . $reasonText . "\n\n"
    . "Bitte hinterlege in der App unter „Konto“ → „Zahlungsmittel ändern“ ein gültiges Zahlungsmittel.\n"
    . "Die Abbuchung wird danach sofort erneut versucht.\n\n"
    . 'Bis zum ' . rj_adfree_date($graceUntil) . " bleibt die App für dich werbefrei. Klappt die Zahlung bis dahin nicht,\n"
    . "endet Werbefrei automatisch – es entstehen dir keine weiteren Kosten.\n\n"
    . "Möchtest du nicht verlängern, kannst du auch einfach kündigen: {$baseUrl}/kuendigen.html\n\n"
    . '— Random Jingle';
  return ['subject' => 'Werbefrei: Zahlung fehlgeschlagen', 'body' => $body];
}

function rj_adfree_build_ended_mail(array $user, string $baseUrl): array {
  $body = "Hallo,\n\n"
    . "da die Verlängerung nicht bezahlt werden konnte, ist dein Werbefrei für Random Jingle jetzt beendet.\n"
    . "Es wird nichts mehr abgebucht.\n\n"
    . "Du kannst Werbefrei jederzeit in der App unter „Konto“ neu abschließen: {$baseUrl}/\n\n"
    . '— Random Jingle';
  return ['subject' => 'Werbefrei ist beendet', 'body' => $body];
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
    . 'Wirksam zum: ' . rj_adfree_date($effective) . "\n\n"
    . "Bis dahin bleibt die App für dich werbefrei. Danach wird nichts mehr abgebucht.\n"
    . "Falls du es dir anders überlegst, kannst du die Kündigung bis dahin in der App unter „Konto“ zurücknehmen.\n\n"
    . '— Random Jingle';
  return ['subject' => 'Bestätigung deiner Kündigung', 'body' => $body];
}
