<?php
/* Verwaltung > Nutzer > Details: alles, was zu einem Konto gespeichert ist
 * (Konto, letzter Login mit Land, Nutzung, Rechnungsanschrift, Werbefrei,
 * Zahlungen, Rechnungen, Kündigungen/Widerrufe). Eigene Datei, damit die
 * Tests die Logik direkt mit einer Test-DB aufrufen können (der Endpunkt
 * server/api/admin/user-detail.php erledigt nur Login-Prüfung + Ausgabe).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/billing.php';

function rj_admin_dir_size(string $dir): int {
  if (!is_dir($dir)) return 0;
  $total = 0;
  foreach (scandir($dir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    $path = $dir . '/' . $entry;
    if (is_file($path)) $total += filesize($path);
  }
  return $total;
}

// null = kein Konto mit dieser ID.
function rj_admin_user_detail(PDO $db, string $userId, string $uploadsRoot): ?array {
  $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$userId]);
  $u = $stmt->fetch();
  if (!$u) return null;

  $count = function (string $sql) use ($db, $userId): int {
    $s = $db->prepare($sql);
    $s->execute([$userId]);
    return (int) $s->fetchColumn();
  };

  // Rechnungsanschrift: was Stripe beim letzten Kauf übermittelt hat
  // (users.billing_*); sonst die Anschrift der letzten Rechnung (z.B. eine
  // manuelle Rechnung oder eine aus der Zeit vor der eigenen Abrechnung).
  $address = null;
  if (($u['billing_name'] ?? null) || ($u['billing_line1'] ?? null) || ($u['billing_city'] ?? null)) {
    $address = [
      'source' => 'stripe',
      'name' => $u['billing_name'],
      'line1' => $u['billing_line1'],
      'line2' => $u['billing_line2'],
      'zip' => $u['billing_zip'],
      'city' => $u['billing_city'],
      'country' => $u['billing_country'],
    ];
  } else {
    $s = $db->prepare(
      'SELECT customer_name, customer_address_line1, customer_address_line2, customer_zip, customer_city, customer_country
       FROM invoices WHERE user_id = ? AND (customer_name IS NOT NULL OR customer_address_line1 IS NOT NULL)
       ORDER BY issued_at DESC LIMIT 1'
    );
    $s->execute([$userId]);
    if ($inv = $s->fetch()) {
      $address = [
        'source' => 'invoice',
        'name' => $inv['customer_name'],
        'line1' => $inv['customer_address_line1'],
        'line2' => $inv['customer_address_line2'],
        'zip' => $inv['customer_zip'],
        'city' => $inv['customer_city'],
        'country' => $inv['customer_country'],
      ];
    }
  }

  $s = $db->prepare(
    'SELECT kind, amount_cents, period_start, period_end, stripe_payment_intent_id, status, failure_message,
            created_at, withdrawn_at, refund_due_cents
     FROM billing_payments WHERE user_id = ? ORDER BY created_at DESC'
  );
  $s->execute([$userId]);
  $payments = array_map(fn(array $p): array => [
    'kind' => $p['kind'],
    'amount_cents' => (int) $p['amount_cents'],
    'period_start' => rj_datetime_to_iso($p['period_start']),
    'period_end' => rj_datetime_to_iso($p['period_end']),
    'stripe_payment_intent_id' => $p['stripe_payment_intent_id'],
    'status' => $p['status'],
    'failure_message' => $p['failure_message'],
    'created_at' => rj_datetime_to_iso($p['created_at']),
    'withdrawn_at' => rj_datetime_to_iso($p['withdrawn_at']),
    'refund_due_cents' => $p['refund_due_cents'] !== null ? (int) $p['refund_due_cents'] : null,
  ], $s->fetchAll());

  $s = $db->prepare(
    'SELECT id, invoice_number, issued_at, amount_gross_cents, currency, status, source, period_start, period_end
     FROM invoices WHERE user_id = ? ORDER BY issued_at DESC'
  );
  $s->execute([$userId]);
  $invoices = array_map(fn(array $i): array => [
    'id' => $i['id'],
    'invoice_number' => $i['invoice_number'],
    'issued_at' => rj_datetime_to_iso($i['issued_at']),
    'amount_gross_cents' => (int) $i['amount_gross_cents'],
    'currency' => $i['currency'],
    'status' => $i['status'],
    'source' => $i['source'],
    'period_start' => rj_datetime_to_iso($i['period_start']),
    'period_end' => rj_datetime_to_iso($i['period_end']),
  ], $s->fetchAll());

  // Auch Einträge über die öffentlichen Formulare, die nur per E-Mail
  // zugeordnet wurden.
  $s = $db->prepare(
    'SELECT channel, name, effective_at, created_at FROM billing_cancellations
     WHERE user_id = ? OR (user_id IS NULL AND LOWER(email) = LOWER(?)) ORDER BY created_at DESC'
  );
  $s->execute([$userId, $u['email']]);
  $cancellations = array_map(fn(array $c): array => [
    'channel' => $c['channel'],
    'name' => $c['name'],
    'effective_at' => rj_datetime_to_iso($c['effective_at']),
    'created_at' => rj_datetime_to_iso($c['created_at']),
  ], $s->fetchAll());

  return [
    'user_id' => $u['id'],
    'email' => $u['email'],
    'role' => $u['role'],
    'created_at' => rj_datetime_to_iso($u['created_at']),
    'last_login_at' => rj_datetime_to_iso($u['last_login_at'] ?? null),
    'last_login_country' => $u['last_login_country'] ?? null,
    'active_sessions' => $count('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()'),
    'category_count' => $count('SELECT COUNT(*) FROM categories WHERE user_id = ? AND deleted = 0'),
    'jingle_count' => $count('SELECT COUNT(*) FROM jingles WHERE user_id = ? AND deleted = 0'),
    'storage_bytes' => rj_admin_dir_size($uploadsRoot . '/' . $u['id']),
    'billing_address' => $address,
    'adfree' => [
      'active' => rj_user_ad_free($u),
      'paid_until' => rj_datetime_to_iso($u['adfree_paid_until'] ?? null),
      'price_cents' => isset($u['adfree_price_cents']) ? (int) $u['adfree_price_cents'] : null,
      'cancelled_at' => rj_datetime_to_iso($u['adfree_cancelled_at'] ?? null),
      'terms_accepted_at' => rj_datetime_to_iso($u['adfree_terms_accepted_at'] ?? null),
      'reminder_sent_for' => rj_datetime_to_iso($u['adfree_reminder_sent_for'] ?? null),
      'manual_until' => rj_datetime_to_iso($u['manual_ad_free_until'] ?? null),
      'subscription_status' => $u['subscription_status'] ?? null,
      'subscription_current_period_end' => rj_datetime_to_iso($u['subscription_current_period_end'] ?? null),
      'stripe_customer_id' => $u['stripe_customer_id'] ?? null,
    ],
    'payments' => $payments,
    'invoices' => $invoices,
    'cancellations' => $cancellations,
  ];
}
