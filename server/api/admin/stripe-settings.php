<?php
/* Verwaltung > Stripe: current state of the "Werbefrei"-Abo's Stripe
 * credentials (billing_stripe_settings, see server/lib/billing.php's
 * rj_stripe_settings()). Superadmin-only, like every other write-adjacent
 * thing in Verwaltung that affects money.
 *
 * secret_key/webhook_secret are never returned in any form, not even
 * masked/partial - only whether each is set. price_id_adfree_yearly isn't a
 * secret (it's a plain Stripe object id, already visible in Checkout
 * Session URLs/the Stripe Dashboard to anyone with less access than this
 * endpoint requires), so it's returned in full - lets a superadmin confirm
 * what's configured without having to blindly retype it to change it.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
rj_require_superadmin();

$db = rj_db();
$settings = rj_stripe_settings($db);

rj_json_response([
  'secret_key_set' => $settings['secret_key'] !== '',
  'webhook_secret_set' => $settings['webhook_secret'] !== '',
  'price_id_adfree_yearly' => $settings['price_id_adfree_yearly'],
]);
