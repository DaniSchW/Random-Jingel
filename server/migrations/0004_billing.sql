-- Stripe-Abo ("Werbefrei") + Rechnungsstellung (PDF, ZUGFeRD, XRechnung).
-- Siehe server/lib/billing.php und server/lib/invoice.php.

ALTER TABLE users
  ADD COLUMN stripe_customer_id VARCHAR(255) NULL,
  ADD COLUMN stripe_subscription_id VARCHAR(255) NULL,
  ADD COLUMN subscription_status VARCHAR(32) NULL,
  ADD COLUMN subscription_current_period_end DATETIME NULL;

CREATE INDEX users_stripe_customer_idx ON users (stripe_customer_id);

-- Lückenlose, pro Kalenderjahr neu beginnende Rechnungsnummerierung
-- (Pflicht nach §14 UStG). Ein Zähler pro Jahr, atomar hochgezählt über
-- INSERT ... ON DUPLICATE KEY UPDATE ... LAST_INSERT_ID() in
-- rj_next_invoice_number() (server/lib/billing.php).
CREATE TABLE IF NOT EXISTS invoice_counters (
  year INT NOT NULL PRIMARY KEY,
  last_number INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Zeitgesteuerter Umschalter zwischen Kleinunternehmerregelung (§19 UStG,
-- keine USt ausgewiesen) und Regelbesteuerung. Die für eine Rechnung
-- geltende Regelung ist die Zeile mit dem größten effective_from, das
-- nicht in der Zukunft liegt (siehe rj_current_vat_setting()). Ein neuer
-- Eintrag mit zukünftigem effective_from plant einen Wechsel vor, ohne
-- bereits ausgestellte Rechnungen zu beeinflussen.
CREATE TABLE IF NOT EXISTS billing_vat_settings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  effective_from DATETIME NOT NULL,
  kleinunternehmer TINYINT(1) NOT NULL,
  vat_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 19.00,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX billing_vat_settings_effective_idx ON billing_vat_settings (effective_from);

-- Startzustand: Kleinunternehmer ab sofort (siehe Produktentscheidung).
-- vat_rate_percent ist hier bewusst 0.00, nicht 19 - die Spalte steht immer
-- für den tatsächlich auf Rechnungen anzuwendenden Satz, nie für einen nur
-- "konfigurierten" Satz, der bei kleinunternehmer=1 ignoriert würde (siehe
-- rj_current_vat_setting() in server/lib/billing.php). Ein Admin kann
-- später über die Verwaltung einen weiteren Eintrag mit zukünftigem Datum,
-- kleinunternehmer=0 und vat_rate_percent=19.00 anlegen, um auf
-- Regelbesteuerung umzustellen.
INSERT INTO billing_vat_settings (effective_from, kleinunternehmer, vat_rate_percent)
SELECT '2000-01-01 00:00:00', 1, 0.00
WHERE NOT EXISTS (SELECT 1 FROM billing_vat_settings);

-- Jede ausgestellte Rechnung: Beträge und VAT-Behandlung werden zum
-- Ausstellungszeitpunkt eingefroren (snapshot), damit eine spätere
-- Umstellung der VAT-Regelung oder eine E-Mail-/Namensänderung des
-- Nutzers bereits ausgestellte Rechnungen nicht rückwirkend verändert.
CREATE TABLE IF NOT EXISTS invoices (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  invoice_number VARCHAR(32) NOT NULL,
  issued_at DATETIME NOT NULL,
  stripe_invoice_id VARCHAR(255) NULL,
  stripe_payment_intent_id VARCHAR(255) NULL,
  period_start DATETIME NULL,
  period_end DATETIME NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'eur',
  amount_gross_cents INT NOT NULL,
  amount_net_cents INT NOT NULL,
  vat_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  vat_amount_cents INT NOT NULL DEFAULT 0,
  kleinunternehmer TINYINT(1) NOT NULL,
  customer_name VARCHAR(255) NULL,
  customer_email VARCHAR(255) NOT NULL,
  pdf_path VARCHAR(512) NULL,
  zugferd_path VARCHAR(512) NULL,
  xrechnung_path VARCHAR(512) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT invoices_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY invoices_number_uk (invoice_number),
  UNIQUE KEY invoices_stripe_invoice_uk (stripe_invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX invoices_user_id_idx ON invoices (user_id);
