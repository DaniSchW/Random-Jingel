-- Eigene Jahresabrechnung für "Werbefrei" (Prinzip wie VolleyOrga): Stripe
-- speichert nur noch das Zahlungsmittel, Preis, Laufzeit, Verlängerung,
-- Kündigung und Rechnungen verwaltet die App selbst. Siehe
-- server/lib/billing.php (Abschnitt "Eigene Jahresabrechnung") und
-- server/cron/migrate.php (stündlicher Abrechnungslauf).
--
-- Die alten Stripe-Abo-Spalten (stripe_subscription_id, subscription_status,
-- subscription_current_period_end) bleiben bestehen, damit ein eventuell
-- schon über ein Stripe-Abo abgeschlossenes Werbefrei weiter erkannt wird.

ALTER TABLE users
  ADD COLUMN adfree_paid_until DATETIME NULL,
  ADD COLUMN adfree_auto_renew TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN adfree_price_cents INT NULL,
  ADD COLUMN adfree_cancelled_at DATETIME NULL,
  ADD COLUMN adfree_reminder_sent_for DATETIME NULL,
  ADD COLUMN stripe_payment_method_id VARCHAR(255) NULL,
  ADD COLUMN stripe_payment_method_label VARCHAR(64) NULL,
  ADD COLUMN billing_name VARCHAR(255) NULL,
  ADD COLUMN billing_line1 VARCHAR(255) NULL,
  ADD COLUMN billing_line2 VARCHAR(255) NULL,
  ADD COLUMN billing_zip VARCHAR(32) NULL,
  ADD COLUMN billing_city VARCHAR(255) NULL,
  ADD COLUMN billing_country VARCHAR(2) NULL;

CREATE INDEX users_adfree_renew_idx ON users (adfree_auto_renew, adfree_paid_until);

-- Preis für Neukunden (brutto, Cent). Bestandskunden behalten ihren beim
-- Kauf festgehaltenen Preis (users.adfree_price_cents).
ALTER TABLE billing_stripe_settings
  ADD COLUMN adfree_price_cents INT NOT NULL DEFAULT 149,
  ADD COLUMN billing_last_run_at DATETIME NULL;

-- Jeder Zahlungsversuch (Erstkauf oder Verlängerung). Rechnungen entstehen
-- erst, wenn eine Zahlung tatsächlich erfolgreich war (invoice_id).
-- stripe_payment_intent_id ist UNIQUE, damit doppelt zugestellte Webhooks
-- nie zweimal verbuchen.
CREATE TABLE IF NOT EXISTS billing_payments (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  kind ENUM('initial', 'renewal') NOT NULL,
  amount_cents INT NOT NULL,
  period_start DATETIME NULL,
  period_end DATETIME NULL,
  stripe_payment_intent_id VARCHAR(255) NULL,
  status ENUM('pending', 'processing', 'succeeded', 'failed') NOT NULL DEFAULT 'pending',
  failure_message VARCHAR(500) NULL,
  invoice_id CHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT billing_payments_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY billing_payments_pi_uk (stripe_payment_intent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX billing_payments_user_idx ON billing_payments (user_id, kind, status);

-- Kündigungen über die öffentliche Kündigungsseite (§ 312k BGB) werden
-- protokolliert - auch solche, zu denen kein Konto gefunden wurde.
CREATE TABLE IF NOT EXISTS billing_cancellations (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NULL,
  email VARCHAR(255) NOT NULL,
  name VARCHAR(255) NULL,
  channel ENUM('app', 'public_form') NOT NULL,
  effective_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
