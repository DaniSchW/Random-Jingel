<?php
/* Template for server/config.php - copy this file to server/config.php and
 * fill in real values. server/config.php is gitignored on purpose: unlike
 * js/config.js (which only ever holds public-safe keys protected by
 * Supabase Row Level Security), DB_PASS here is a real MySQL password with
 * no such protection - it must never be committed or reach the browser.
 *
 * All-Inkl convention: DB_HOST is usually "localhost" from within their own
 * PHP hosting, and DB_USER is usually identical to DB_NAME. Confirm both in
 * KAS (Kunden-Administrations-System) if unsure.
 */

return [
  'DB_HOST' => 'localhost',
  'DB_NAME' => 'd047e762',
  'DB_USER' => 'd047e762',
  'DB_PASS' => 'change-me',

  // Used to build the magic-link URL emailed to users, e.g.
  // "https://app.random-jingle.com". No trailing slash.
  'APP_BASE_URL' => 'https://app.random-jingle.com',

  // From-address for magic-link emails (plain PHP mail(), no SMTP
  // credentials configured - see server/lib/mail.php for the tradeoffs).
  'MAIL_FROM' => 'service@web-schwarz.de',
  'MAIL_FROM_NAME' => 'Random Jingle',

  // Owner account: gets the 'superadmin' role (Steuer, Stripe, Rollen,
  // manuelle Rechnungen) automatically on its next login/app start.
  // Optional - defaults to service@web-schwarz.de if omitted.
  'SUPERADMIN_EMAIL' => 'service@web-schwarz.de',

  'AUTH_TOKEN_TTL_MINUTES' => 30,
  'SESSION_TTL_DAYS' => 90,

  // When true, request-link.php includes the raw magic-link token in its
  // JSON response instead of only emailing it. NEVER enable this in
  // production - it exists purely so the login flow can be tested end to
  // end (including by automated tests) without a working mail transport.
  'DEBUG_EXPOSE_TOKEN' => false,

  // Secret for server/cron/migrate.php - generate your own with e.g.
  // `php -r "echo bin2hex(random_bytes(32));"` and set up All-Inkl's KAS
  // cron to call https://.../server/cron/migrate.php?token=<this value>
  // every few hours. Leaving this as 'change-me' (or empty) keeps that
  // endpoint refusing every request, since anyone can reach its URL.
  'CRON_TOKEN' => 'change-me',

  // Stripe ("Werbefrei"-Abo, server/lib/billing.php) - OPTIONAL and, as of
  // the billing_stripe_settings DB table, no longer the normal way to set
  // these: enter them in Verwaltung > Stripe (superadmin) instead, which
  // saves straight to the database and needs no FTP/file access. The three
  // keys below exist purely as a one-time migration path - the first time
  // anything reads Stripe settings after that DB table is still completely
  // empty, whatever real values are found here get imported into it
  // automatically and are used from then on; this file's copy is never
  // looked at again afterward (editing it later does nothing). There is no
  // client-side Stripe key anywhere either way - Checkout/Billing Portal
  // are plain server-side redirects, nothing Stripe.js-based runs in the
  // browser. Verwaltung > Status (any admin) shows whether Stripe is
  // configured, without ever exposing the actual values.
  //
  // Setup in the Stripe Dashboard:
  //  1. Products -> add a recurring yearly price (e.g. "Random Jingle -
  //     Werbefrei", 1,49 EUR / Jahr) -> copy its Price ID (price_...) into
  //     STRIPE_PRICE_ID_ADFREE_YEARLY below.
  //  2. Developers -> Webhooks -> add endpoint, URL
  //     https://.../server/api/billing/webhook.php, events: checkout.session.completed,
  //     customer.subscription.created, customer.subscription.updated,
  //     customer.subscription.deleted, invoice.paid -> copy the signing
  //     secret (whsec_...) into STRIPE_WEBHOOK_SECRET below.
  //  3. Developers -> API keys -> copy the secret key (sk_... in test
  //     mode, sk_live_... once ready) into STRIPE_SECRET_KEY below.
  //  4. Settings -> Billing -> Customer portal: make sure it's activated
  //     (lets subscribers cancel/update payment method themselves).
  // Checkout itself always asks for the buyer's full name and address
  // (billing_address_collection=required, set in rj_stripe_create_checkout_session())
  // so every invoice carries a complete address, not just an email - no
  // separate setup needed for that.
  'STRIPE_SECRET_KEY' => 'change-me',
  'STRIPE_WEBHOOK_SECRET' => 'change-me',
  'STRIPE_PRICE_ID_ADFREE_YEARLY' => 'change-me',
];
