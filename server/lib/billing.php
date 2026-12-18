<?php
/* Stripe integration ("Werbefrei" subscription) and the VAT/invoice-number
 * bookkeeping that server/lib/invoice.php needs. No Stripe SDK - this is a
 * thin cURL wrapper around Stripe's plain REST API, consistent with the
 * rest of this backend's no-dependency style (the only real dependency
 * this project has is horstoeko/zugferd, pulled in via server/composer.json
 * purely for ZUGFeRD/XRechnung XML + PDF/A-3 generation).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/invoice.php';

const RJ_STRIPE_API_BASE = 'https://api.stripe.com/v1';

// ---- Stripe settings (DB-backed, superadmin-editable - see
//      server/api/admin/stripe-settings.php) ----

// '' means "not set", whether that's a genuinely empty value or the
// config.example.php placeholder - both count as unconfigured everywhere
// these settings are read.
function rj_stripe_legacy_value(string $value): string {
  return in_array($value, ['', 'change-me'], true) ? '' : $value;
}

// Pure (no rj_config()/DB side effects) so standalone tests can check the
// adoption decision with a fake $cfg array - see rj_stripe_settings() below
// for the one real caller.
function rj_stripe_legacy_settings_from_config(array $cfg): array {
  return [
    'secret_key' => rj_stripe_legacy_value($cfg['STRIPE_SECRET_KEY'] ?? ''),
    'webhook_secret' => rj_stripe_legacy_value($cfg['STRIPE_WEBHOOK_SECRET'] ?? ''),
    'price_id_adfree_yearly' => rj_stripe_legacy_value($cfg['STRIPE_PRICE_ID_ADFREE_YEARLY'] ?? ''),
  ];
}

// Stripe credentials live in billing_stripe_settings (singleton row, id=1)
// so a superadmin can enter/change them in Verwaltung > Stripe instead of
// needing FTP access to server/config.php. One-time auto-adoption: as long
// as that DB row is still completely empty, but server/config.php (the old
// way of setting these, before this feature existed) already has real
// values, those are imported into the DB once and used from then on -
// nothing already configured there gets lost or has to be retyped. Once
// the DB row holds anything at all (whether from that import or from the
// admin UI), server/config.php's STRIPE_* keys are never consulted again.
function rj_stripe_settings(PDO $db): array {
  rj_stripe_apply_import_file($db, rj_stripe_import_file_path());
  $row = $db->query(
    'SELECT stripe_secret_key, stripe_webhook_secret, stripe_price_id_adfree_yearly FROM billing_stripe_settings WHERE id = 1'
  )->fetch();
  $settings = [
    'secret_key' => $row['stripe_secret_key'] ?? '',
    'webhook_secret' => $row['stripe_webhook_secret'] ?? '',
    'price_id_adfree_yearly' => $row['stripe_price_id_adfree_yearly'] ?? '',
  ];

  if ($settings['secret_key'] === '' && $settings['webhook_secret'] === '' && $settings['price_id_adfree_yearly'] === '') {
    $legacy = rj_stripe_legacy_settings_from_config(rj_config());
    if ($legacy['secret_key'] !== '' || $legacy['webhook_secret'] !== '' || $legacy['price_id_adfree_yearly'] !== '') {
      rj_save_stripe_settings($db, $legacy);
      $settings = $legacy;
    }
  }

  return $settings;
}

// Optional one-time handover file (gitignored, same STRIPE_* keys as
// config.php): lets credentials ride along in a release upload without
// ever being committed. Only fills fields that are still empty in the DB
// (re-uploading an old release must never clobber a key entered in the
// admin UI since), then the file deletes itself.
function rj_stripe_import_file_path(): string {
  return __DIR__ . '/../stripe-import.php';
}

function rj_stripe_apply_import_file(PDO $db, string $path): void {
  if (!is_file($path)) return;
  $values = require $path;
  if (is_array($values)) {
    $row = $db->query('SELECT stripe_secret_key, stripe_webhook_secret, stripe_price_id_adfree_yearly FROM billing_stripe_settings WHERE id = 1')->fetch() ?: [];
    $current = [
      'secret_key' => $row['stripe_secret_key'] ?? '',
      'webhook_secret' => $row['stripe_webhook_secret'] ?? '',
      'price_id_adfree_yearly' => $row['stripe_price_id_adfree_yearly'] ?? '',
    ];
    $import = array_filter(
      rj_stripe_legacy_settings_from_config($values),
      fn($v, $k) => $v !== '' && ($current[$k] ?? '') === '',
      ARRAY_FILTER_USE_BOTH
    );
    if ($import) rj_save_stripe_settings($db, $import);
  }
  if (!@unlink($path)) {
    error_log('Random Jingle: server/stripe-import.php konnte nicht gelöscht werden - bitte per FTP entfernen.');
  }
}

// Partial update: a key absent from $values leaves that column untouched;
// present with '' clears it (NULL); present non-empty sets it. Used both by
// the admin endpoint (superadmin submits whichever fields changed) and by
// rj_stripe_settings()'s own one-time legacy import above.
function rj_save_stripe_settings(PDO $db, array $values): void {
  $columns = [
    'secret_key' => 'stripe_secret_key',
    'webhook_secret' => 'stripe_webhook_secret',
    'price_id_adfree_yearly' => 'stripe_price_id_adfree_yearly',
  ];
  $sets = [];
  $params = [];
  foreach ($columns as $key => $column) {
    if (!array_key_exists($key, $values)) continue;
    $sets[] = "{$column} = ?";
    $params[] = $values[$key] === '' ? null : $values[$key];
  }
  if (!$sets) return;
  $db->prepare('UPDATE billing_stripe_settings SET ' . implode(', ', $sets) . ' WHERE id = 1')->execute($params);
}

// Low-level Stripe API call. $params is form-encoded (Stripe's API accepts
// application/x-www-form-urlencoded with PHP-style bracketed array keys,
// which http_build_query() already produces for nested arrays). Returns the
// decoded JSON body. Throws RuntimeException on a transport error or a
// non-2xx response (message taken from Stripe's own error.message where
// present, so callers/logs see the real reason, e.g. "No such price").
function rj_stripe_request(string $method, string $path, array $params = []): array {
  $secretKey = rj_stripe_settings(rj_db())['secret_key'];
  if ($secretKey === '') {
    throw new RuntimeException('stripe_not_configured');
  }

  $url = RJ_STRIPE_API_BASE . $path;
  $body = null;
  if ($method === 'GET') {
    if ($params) $url .= '?' . http_build_query($params);
  } else {
    $body = http_build_query($params);
  }

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_USERPWD => $secretKey . ':',
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => $body !== null ? ['Content-Type: application/x-www-form-urlencoded'] : [],
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

  $responseBody = curl_exec($ch);
  if ($responseBody === false) {
    $error = curl_error($ch);
    curl_close($ch);
    throw new RuntimeException('stripe_request_failed: ' . $error);
  }
  $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $decoded = json_decode($responseBody, true);
  if (!is_array($decoded)) {
    throw new RuntimeException('stripe_invalid_response');
  }
  if ($status < 200 || $status >= 300) {
    $message = $decoded['error']['message'] ?? ('stripe_error_' . $status);
    throw new RuntimeException($message);
  }
  return $decoded;
}

// Creates a Stripe Checkout Session (mode=subscription) for the configured
// "Werbefrei" yearly price. $user is the row from rj_require_session().
// Reuses an existing Stripe customer (so repeat purchases/portal access
// stay on one customer record) or lets Stripe create one, tied back to our
// user via client_reference_id + metadata (belt-and-suspenders: the webhook
// handler can recover the user id from either).
function rj_stripe_create_checkout_session(array $user, string $successUrl, string $cancelUrl): string {
  $priceId = rj_stripe_settings(rj_db())['price_id_adfree_yearly'];
  if ($priceId === '') {
    throw new RuntimeException('stripe_price_not_configured');
  }

  $params = [
    'mode' => 'subscription',
    'line_items' => [['price' => $priceId, 'quantity' => 1]],
    'success_url' => $successUrl,
    'cancel_url' => $cancelUrl,
    'client_reference_id' => $user['id'],
    'metadata' => ['user_id' => $user['id']],
    'subscription_data' => ['metadata' => ['user_id' => $user['id']]],
    'allow_promotion_codes' => 'true',
    // Required so every invoice (including yearly renewals, which Stripe
    // generates straight from the Customer record with no further Checkout
    // involved) carries a full name/address - see server/lib/invoice.php
    // and rj_webhook_handle_invoice_paid() below for where that's read
    // back out.
    'billing_address_collection' => 'required',
  ];

  $existingCustomerId = rj_db()->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
  $existingCustomerId->execute([$user['id']]);
  $customerId = $existingCustomerId->fetchColumn();

  if ($customerId) {
    $params['customer'] = $customerId;
    // Without this, Checkout collects the address but never writes it back
    // onto an already-existing Customer, so a repeat purchase would ask
    // for the address again and still not persist it for the next renewal.
    $params['customer_update'] = ['name' => 'auto', 'address' => 'auto'];
  } else {
    $params['customer_email'] = $user['email'];
  }

  $session = rj_stripe_request('POST', '/checkout/sessions', $params);
  return $session['url'];
}

// Creates a Stripe Billing Portal session so a subscriber can update their
// payment method or cancel - self-service cancellation here is also what
// satisfies the German "Kündigungsbutton" requirement (§ 312k BGB) for
// continuously renewing contracts, rather than this app having to build
// its own cancellation flow.
function rj_stripe_create_portal_session(string $customerId, string $returnUrl): string {
  $session = rj_stripe_request('POST', '/billing_portal/sessions', [
    'customer' => $customerId,
    'return_url' => $returnUrl,
  ]);
  return $session['url'];
}

// Verifies a Stripe webhook's "Stripe-Signature" header against the raw
// request body, implementing Stripe's documented scheme by hand (HMAC-
// SHA256 of "{timestamp}.{payload}" using the webhook's signing secret) -
// see https://docs.stripe.com/webhooks#verify-manually. $toleranceSeconds
// guards against replay of an old, previously-valid payload.
function rj_stripe_verify_webhook_signature(string $payload, string $sigHeader, string $secret, int $toleranceSeconds = 300): bool {
  $timestamp = null;
  $signatures = [];
  foreach (explode(',', $sigHeader) as $part) {
    [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
    if ($key === 't') $timestamp = $value;
    if ($key === 'v1' && $value !== null) $signatures[] = $value;
  }
  if ($timestamp === null || !$signatures) return false;
  if (abs(time() - (int) $timestamp) > $toleranceSeconds) return false;

  $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
  foreach ($signatures as $signature) {
    if (hash_equals($expected, $signature)) return true;
  }
  return false;
}

// ---- VAT regime (Kleinunternehmer <-> Regelbesteuerung, time-scheduled) ----

// Returns the VAT setting that applies at $at (defaults to now): the row
// with the latest effective_from that is not in the future. Falls back to
// Kleinunternehmer/0% if the table is somehow empty (should never happen -
// the migration seeds one row - but an invoice must never be issued with
// an undefined VAT treatment).
function rj_current_vat_setting(PDO $db, ?DateTimeInterface $at = null): array {
  $atIso = ($at ?? new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
  $stmt = $db->prepare(
    'SELECT kleinunternehmer, vat_rate_percent FROM billing_vat_settings
     WHERE effective_from <= ? ORDER BY effective_from DESC LIMIT 1'
  );
  $stmt->execute([$atIso]);
  $row = $stmt->fetch();
  if (!$row) {
    return ['kleinunternehmer' => true, 'vat_rate_percent' => 0.0];
  }
  return [
    'kleinunternehmer' => (bool) $row['kleinunternehmer'],
    'vat_rate_percent' => (float) $row['vat_rate_percent'],
  ];
}

// Atomically reserves the next gapless invoice number for $year (format
// "RJ-2026-0001"). Uses MySQL's INSERT ... ON DUPLICATE KEY UPDATE ...
// LAST_INSERT_ID(expr) idiom: the row lock InnoDB takes on the UPDATE
// serializes concurrent callers for the same year, and LAST_INSERT_ID(expr)
// makes PDO::lastInsertId() return the counter value just used instead of
// an auto-increment id (there is none here - year is the primary key).
function rj_next_invoice_number(PDO $db, int $year): string {
  // LAST_INSERT_ID(1) in the VALUES clause (not just in ON DUPLICATE KEY
  // UPDATE) matters: without it, the very first invoice of a new year -
  // where the INSERT branch fires instead of the UPDATE branch - would
  // leave PDO::lastInsertId() at 0 (invoice_counters has no AUTO_INCREMENT
  // column for it to fall back to), handing out "RJ-<year>-0000".
  $stmt = $db->prepare(
    'INSERT INTO invoice_counters (year, last_number) VALUES (?, LAST_INSERT_ID(1))
     ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)'
  );
  $stmt->execute([$year]);
  $number = (int) $db->lastInsertId();
  return sprintf('RJ-%d-%04d', $year, $number);
}

// ---- Stripe webhook event handling (server/api/billing/webhook.php) ----
// Kept here (not in the endpoint file) so it can be unit-tested directly
// with a fabricated $event array, and reused if another entry point ever
// needs to apply a Stripe event.

// Dispatches one verified Stripe event to the matching handler. Unknown
// event types are silently ignored (still a 200 from the endpoint, so
// Stripe doesn't keep retrying something we deliberately don't act on).
function rj_apply_stripe_webhook_event(PDO $db, array $event): void {
  $type = $event['type'] ?? '';
  $obj = $event['data']['object'] ?? [];
  switch ($type) {
    case 'checkout.session.completed':
      rj_webhook_handle_checkout_completed($db, $obj);
      break;
    case 'customer.subscription.created':
    case 'customer.subscription.updated':
    case 'customer.subscription.deleted':
      rj_webhook_handle_subscription_change($db, $obj);
      break;
    case 'invoice.paid':
      rj_webhook_handle_invoice_paid($db, $obj);
      break;
  }
}

// checkout.session.completed: links the Stripe customer id to our user
// (client_reference_id/metadata.user_id was set in
// rj_stripe_create_checkout_session()) - this is the only place that
// connection is made, since the session object is the only one that
// carries both our user id and the new Stripe customer id together.
function rj_webhook_handle_checkout_completed(PDO $db, array $session): void {
  $userId = $session['metadata']['user_id'] ?? ($session['client_reference_id'] ?? null);
  $customerId = $session['customer'] ?? null;
  $subscriptionId = $session['subscription'] ?? null;
  if (!$userId || !$customerId) return;

  $db->prepare('UPDATE users SET stripe_customer_id = ?, stripe_subscription_id = ? WHERE id = ?')
    ->execute([$customerId, $subscriptionId, $userId]);
}

// customer.subscription.created/updated/deleted: keeps users.subscription_status
// and subscription_current_period_end in sync - this is what status.php and
// ad-gating actually read, never the Checkout Session itself. Matched by
// stripe_customer_id since that's always already set by the time a
// subscription event fires (checkout.session.completed fires first).
function rj_webhook_handle_subscription_change(PDO $db, array $subscription): void {
  $customerId = $subscription['customer'] ?? null;
  if (!$customerId) return;

  $status = $subscription['status'] ?? null; // active, trialing, past_due, canceled, ...
  $periodEndTs = rj_extract_subscription_period_end($subscription);
  $periodEnd = $periodEndTs !== null ? gmdate('Y-m-d H:i:s', $periodEndTs) : null;

  $userId = rj_webhook_resolve_user_id($db, $customerId, $subscription['metadata']['user_id'] ?? null);
  if ($userId === null) return;
  $db->prepare('UPDATE users SET subscription_status = ?, subscription_current_period_end = ?, stripe_subscription_id = ? WHERE id = ?')
    ->execute([$status, $periodEnd, $subscription['id'] ?? null, $userId]);
}

// Stripe doesn't guarantee event order: customer.subscription.created or
// invoice.paid can arrive before checkout.session.completed has stored the
// customer id. The user_id metadata (set in rj_stripe_create_checkout_
// session()) links them in that case. Returns null if neither matches
// (e.g. the account was deleted meanwhile) - the event is then ignored.
function rj_webhook_resolve_user_id(PDO $db, string $customerId, ?string $metadataUserId): ?string {
  $stmt = $db->prepare('SELECT id FROM users WHERE stripe_customer_id = ?');
  $stmt->execute([$customerId]);
  $id = $stmt->fetchColumn();
  if ($id) return $id;

  if (!$metadataUserId) return null;
  $stmt = $db->prepare('SELECT id FROM users WHERE id = ? AND (stripe_customer_id IS NULL OR stripe_customer_id = ?)');
  $stmt->execute([$metadataUserId, $customerId]);
  $id = $stmt->fetchColumn();
  if (!$id) return null;
  $db->prepare('UPDATE users SET stripe_customer_id = ? WHERE id = ?')->execute([$customerId, $id]);
  return $id;
}

// Stripe moved current_period_end from the subscription object to its
// first item (subscription.items.data[0].current_period_end) in newer API
// versions - try both so this keeps working regardless of which API
// version the connected Stripe account is pinned to.
function rj_extract_subscription_period_end(array $subscription): ?int {
  if (isset($subscription['current_period_end'])) {
    return (int) $subscription['current_period_end'];
  }
  $item = $subscription['items']['data'][0] ?? null;
  if ($item && isset($item['current_period_end'])) {
    return (int) $item['current_period_end'];
  }
  return null;
}

// invoice.paid: the actual billable charge, and the only point where one
// of our own invoices (PDF + ZUGFeRD + XRechnung) is generated.
// stripe_invoice_id is UNIQUE on the invoices table, so a Stripe webhook
// retry of the same event can never generate a duplicate invoice.
function rj_webhook_handle_invoice_paid(PDO $db, array $invoice): void {
  $customerId = $invoice['customer'] ?? null;
  $stripeInvoiceId = $invoice['id'] ?? null;
  if (!$customerId || !$stripeInvoiceId) return;

  // Subscription metadata is copied onto the invoice - where depends on the
  // account's API version (subscription_details pre-2025, parent.* after).
  $metadataUserId = $invoice['subscription_details']['metadata']['user_id']
    ?? $invoice['parent']['subscription_details']['metadata']['user_id']
    ?? null;
  $userId = rj_webhook_resolve_user_id($db, $customerId, $metadataUserId);
  if ($userId === null) return;
  $stmt = $db->prepare('SELECT id, email FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $user = $stmt->fetch();

  $existing = $db->prepare('SELECT id FROM invoices WHERE stripe_invoice_id = ?');
  $existing->execute([$stripeInvoiceId]);
  if ($existing->fetch()) return;

  $line = $invoice['lines']['data'][0] ?? null;
  $periodStartTs = $line['period']['start'] ?? null;
  $periodEndTs = $line['period']['end'] ?? null;

  // Stripe snapshots the Customer's name/address onto every invoice object
  // (including yearly renewals) at the moment it's finalized - collected
  // once via Checkout's billing_address_collection=required (see
  // rj_stripe_create_checkout_session() above), so this is always present
  // for invoices created after that was turned on. Older invoices/accounts
  // from before this existed simply fall back to null (rj_create_invoice()
  // handles that - see server/lib/invoice.php).
  $address = $invoice['customer_address'] ?? null;
  $billingAddress = $address ? [
    'name' => $invoice['customer_name'] ?? null,
    'line1' => $address['line1'] ?? null,
    'line2' => $address['line2'] ?? null,
    'zip' => $address['postal_code'] ?? null,
    'city' => $address['city'] ?? null,
    'country' => $address['country'] ?? null,
  ] : null;

  rj_create_invoice($db, $user['id'], $user['email'], [
    'amount_gross_cents' => (int) ($invoice['amount_paid'] ?? 0),
    'currency' => $invoice['currency'] ?? 'eur',
    'period_start' => $periodStartTs !== null ? new DateTime('@' . $periodStartTs) : null,
    'period_end' => $periodEndTs !== null ? new DateTime('@' . $periodEndTs) : null,
    'stripe_invoice_id' => $stripeInvoiceId,
    'stripe_payment_intent_id' => $invoice['payment_intent'] ?? null,
  ], $billingAddress);
}

// ---- Manuelles Freischalten + manuelle Rechnungen (unabhängig von Stripe) ----
// Für Betreiber, die die Stripe-API nicht selbst pflegen wollen/können:
// server/api/admin/{invoice-create,invoice-mark-paid,user-unlock}.php bauen
// hierauf auf, komplett ohne Stripe-Zugriff.

// Ist Werbefrei aktiv? Über Stripe (aktives/trialing-Abo) ODER über eine
// zeitlich befristete manuelle Freischaltung (users.manual_ad_free_until in
// der Zukunft) - beide Wege sind gleichwertig und schließen sich nicht aus.
// Einzige Stelle, die diese Berechnung macht (server/api/billing/status.php,
// admin/users.php und admin/invoices.php rufen sie alle auf), damit Stripe-
// und manueller Pfad nie auseinanderlaufen können.
function rj_user_ad_free(array $userRow): bool {
  $viaStripe = in_array($userRow['subscription_status'] ?? '', ['active', 'trialing'], true);
  $manualUntil = $userRow['manual_ad_free_until'] ?? null;
  $viaManual = $manualUntil !== null && strtotime($manualUntil . ' UTC') > time();
  return $viaStripe || $viaManual;
}

// Setzt/verlängert/widerruft die manuelle Freischaltung. $days === null
// widerruft sie sofort (Werbefrei gilt danach nur noch, wenn ein aktives
// Stripe-Abo vorliegt). $days <= 0 bedeutet "dauerhaft" (weit in der
// Zukunft, siehe RJ_PERMANENT_UNLOCK_YEARS) statt eines echten Enddatums,
// weil die Spalte selbst keinen eigenen "für immer"-Wert kennt.
const RJ_PERMANENT_UNLOCK_YEARS = 100;

function rj_set_manual_ad_free(PDO $db, string $userId, ?int $days): void {
  if ($days === null) {
    $until = null;
  } elseif ($days <= 0) {
    $until = (new DateTime('now', new DateTimeZone('UTC')))->modify('+' . RJ_PERMANENT_UNLOCK_YEARS . ' years')->format('Y-m-d H:i:s');
  } else {
    $until = (new DateTime('now', new DateTimeZone('UTC')))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
  }
  $db->prepare('UPDATE users SET manual_ad_free_until = ? WHERE id = ?')->execute([$until, $userId]);
}

// Verbucht den Zahlungseingang einer offenen (Überweisungs-)Rechnung: nur
// bei status='open' wirksam (idempotent - ein zweiter Aufruf auf eine schon
// bezahlte Rechnung ändert nichts und meldet false), setzt paid_at und
// schaltet bei Bedarf Werbefrei für die darin festgehaltene Dauer frei.
function rj_mark_invoice_paid(PDO $db, string $invoiceId): bool {
  $stmt = $db->prepare('SELECT user_id, grants_ad_free_days FROM invoices WHERE id = ? AND status = ?');
  $stmt->execute([$invoiceId, 'open']);
  $row = $stmt->fetch();
  if (!$row) return false;

  $now = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
  $db->prepare('UPDATE invoices SET status = ?, paid_at = ? WHERE id = ?')->execute(['paid', $now, $invoiceId]);

  if ($row['grants_ad_free_days'] !== null) {
    rj_set_manual_ad_free($db, $row['user_id'], (int) $row['grants_ad_free_days']);
  }
  return true;
}
