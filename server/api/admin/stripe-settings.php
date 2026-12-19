<?php
/* Verwaltung > Stripe: current state of the "Werbefrei"-Abo's Stripe
 * credentials (billing_stripe_settings, see server/lib/billing.php's
 * rj_stripe_settings()). Superadmin-only, like every other write-adjacent
 * thing in Verwaltung that affects money.
 *
 * secret_key/webhook_secret are only ever returned masked (prefix + last 4,
 * see rj_stripe_mask_secret()). The "Werbefrei" price itself is kept here
 * too (own yearly billing, see server/lib/adfree.php) - no Stripe product
 * or price id is needed any more.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
rj_require_superadmin();

$db = rj_db();
$settings = rj_stripe_settings($db);

// Prefix + last 4 characters only (the way Stripe's own dashboard shows
// keys) - enough to recognise which key is stored, useless to an attacker.
function rj_stripe_mask_secret(string $value): ?string {
  if ($value === '') return null;
  preg_match('/^[a-z]+_(?:live_|test_)?/', $value, $m);
  return ($m[0] ?? '') . '…' . substr($value, -4);
}

$activeCustomers = (int) $db->query('SELECT COUNT(*) FROM users WHERE adfree_paid_until > UTC_TIMESTAMP()')->fetchColumn();
$cfg = rj_config();

rj_json_response([
  'adfree_price_cents' => rj_adfree_price_cents($db),
  'billing_last_run_at' => rj_datetime_to_iso(rj_adfree_last_run($db)),
  'active_customers' => $activeCustomers,
  'webhook_url' => rtrim($cfg['APP_BASE_URL'], '/') . '/server/api/billing/webhook.php',
  'secret_key_set' => $settings['secret_key'] !== '',
  'secret_key_hint' => rj_stripe_mask_secret($settings['secret_key']),
  'webhook_secret_set' => $settings['webhook_secret'] !== '',
  'webhook_secret_hint' => rj_stripe_mask_secret($settings['webhook_secret']),
]);
