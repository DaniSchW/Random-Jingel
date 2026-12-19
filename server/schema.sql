-- Random Jingle - MySQL/MariaDB schema for the self-hosted (All-Inkl) backend
-- that replaces Supabase (Auth + Postgres + Storage + RLS).
--
-- Run this once against the All-Inkl database (e.g. via phpMyAdmin in KAS,
-- or `mysql -u <dbname> -p <dbname> < server/schema.sql`). Safe to re-run:
-- every statement uses IF NOT EXISTS / idempotent guards.
--
-- This file is the full, current, human-readable schema - useful for a
-- fresh install. An already-deployed database instead gets incremental
-- changes automatically via server/cron/migrate.php, which runs the
-- numbered files in server/migrations/ in order (that directory's
-- 0001_baseline.sql is this file's content as it was before migrations/
-- existed). Whenever a new server/migrations/NNNN_*.sql file is added, the
-- same change must be folded into this file too, so the two stay in sync
-- and a fresh install never ends up missing something an upgrade would
-- have applied.
--
-- Design notes (mirrors supabase/schema.sql where the concepts carry over):
-- - Ids are client-generated UUIDs (CHAR(36)) so the same id is used in
--   IndexedDB and here, keeping sync a simple upsert-by-id.
-- - updated_at is set and trusted client-side (device clock) on purpose:
--   it is the timestamp Last-Write-Wins compares against. No trigger here
--   overrides it (matches the Supabase schema's own comment on this).
-- - There is no Row Level Security here - MySQL has no equivalent. Every
--   PHP endpoint in server/api/ MUST filter explicitly on the
--   authenticated user_id from the session; that filtering IS the
--   security boundary now, not a database feature.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id CHAR(36) NOT NULL PRIMARY KEY,
  email VARCHAR(255) NOT NULL,
  role ENUM('user', 'admin', 'superadmin') NOT NULL DEFAULT 'user',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY users_email_uk (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Adds the 'superadmin' tier to installs created before it existed. Safe to
-- re-run (MODIFY COLUMN with the same definition is a no-op on MySQL/MariaDB).
-- 'admin' can view the Verwaltung (users + system status); only 'superadmin'
-- may change roles or delete accounts there - see server/lib/auth.php.
ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'superadmin') NOT NULL DEFAULT 'user';

-- Magic-link request tokens: single-use, short-lived. token_hash stores
-- SHA-256(token) - the raw token only ever exists in the emailed URL and
-- briefly in transit, never at rest, so a DB read alone can't be used to
-- sign in as someone.
CREATE TABLE IF NOT EXISTS auth_tokens (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  email VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  used TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Long-lived session tokens (the client's Authorization: Bearer value).
-- Same hashed-at-rest treatment as auth_tokens.
CREATE TABLE IF NOT EXISTS sessions (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  CONSTRAINT sessions_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX sessions_user_id_idx ON sessions (user_id);

-- Simple per-email/IP rate limiting for auth_tokens issuance, since PHP
-- mail() has no built-in throttling and this endpoint is unauthenticated
-- by nature (anyone can request a link for any email).
CREATE TABLE IF NOT EXISTS auth_rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bucket_key VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX auth_rate_limits_bucket_idx ON auth_rate_limits (bucket_key, created_at);

CREATE TABLE IF NOT EXISTS categories (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  color VARCHAR(32) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  deleted TINYINT(1) NOT NULL DEFAULT 0,
  playback_mode ENUM('random', 'sequential') NOT NULL DEFAULT 'random',
  sequential_index INT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  CONSTRAINT categories_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX categories_user_id_idx ON categories (user_id);

CREATE TABLE IF NOT EXISTS jingles (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  category_id CHAR(36) NOT NULL,
  name VARCHAR(255) NOT NULL,
  color VARCHAR(32) NULL,
  storage_path VARCHAR(500) NULL,
  mime_type VARCHAR(100) NULL,
  file_name VARCHAR(255) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  deleted TINYINT(1) NOT NULL DEFAULT 0,
  deleted_at DATETIME(3) NULL,
  trim_start DOUBLE NULL,
  trim_end DOUBLE NULL,
  hotkey VARCHAR(10) NULL,
  source_note TEXT NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  CONSTRAINT jingles_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT jingles_category_fk FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX jingles_user_id_idx ON jingles (user_id);
CREATE INDEX jingles_category_id_idx ON jingles (category_id);

-- One row per user: their preferred UI language. Same client-timestamp
-- Last-Write-Wins convention as categories/jingles.
CREATE TABLE IF NOT EXISTS user_settings (
  user_id CHAR(36) NOT NULL PRIMARY KEY,
  language VARCHAR(5) NOT NULL DEFAULT 'de',
  updated_at DATETIME(3) NOT NULL,
  CONSTRAINT user_settings_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Minimal, cookieless usage statistics (server/migrations/0003_stats_visits.sql).
CREATE TABLE IF NOT EXISTS stats_visits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  visited_at DATETIME NOT NULL,
  duration_seconds INT UNSIGNED NOT NULL,
  INDEX idx_visited_at (visited_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Stripe-Abo ("Werbefrei") + Rechnungsstellung (server/migrations/0004_billing.sql,
-- 0005_invoice_buyer_address.sql, 0006_manual_billing.sql). See
-- server/lib/billing.php und server/lib/invoice.php.
ALTER TABLE users
  ADD COLUMN stripe_customer_id VARCHAR(255) NULL,
  ADD COLUMN stripe_subscription_id VARCHAR(255) NULL,
  ADD COLUMN subscription_status VARCHAR(32) NULL,
  ADD COLUMN subscription_current_period_end DATETIME NULL,
  -- Zeitlich befristete Freischaltung unabhängig von Stripe - siehe
  -- rj_user_ad_free() in server/lib/billing.php.
  ADD COLUMN manual_ad_free_until DATETIME NULL;

CREATE INDEX users_stripe_customer_idx ON users (stripe_customer_id);

CREATE TABLE IF NOT EXISTS invoice_counters (
  year INT NOT NULL PRIMARY KEY,
  last_number INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS billing_vat_settings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  effective_from DATETIME NOT NULL,
  kleinunternehmer TINYINT(1) NOT NULL,
  vat_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 19.00,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX billing_vat_settings_effective_idx ON billing_vat_settings (effective_from);

-- Startzustand: Kleinunternehmer ab sofort (siehe rj_current_vat_setting() in
-- server/lib/billing.php für die Semantik von vat_rate_percent=0.00 hier).
INSERT INTO billing_vat_settings (effective_from, kleinunternehmer, vat_rate_percent)
SELECT '2000-01-01 00:00:00', 1, 0.00
WHERE NOT EXISTS (SELECT 1 FROM billing_vat_settings);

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
  customer_address_line1 VARCHAR(255) NULL,
  customer_address_line2 VARCHAR(255) NULL,
  customer_zip VARCHAR(32) NULL,
  customer_city VARCHAR(255) NULL,
  customer_country VARCHAR(8) NULL,
  pdf_path VARCHAR(512) NULL,
  zugferd_path VARCHAR(512) NULL,
  xrechnung_path VARCHAR(512) NULL,
  -- status/source/due_at/paid_at/grants_ad_free_days/line_description:
  -- manuelle Rechnungen (Überweisung oder freier Betrag) unabhängig von
  -- Stripe - siehe rj_create_invoice()/rj_mark_invoice_paid() in
  -- server/lib/billing.php und server/api/admin/invoice-create.php.
  status ENUM('paid', 'open') NOT NULL DEFAULT 'paid',
  source ENUM('stripe', 'manual') NOT NULL DEFAULT 'stripe',
  due_at DATE NULL,
  paid_at DATETIME NULL,
  grants_ad_free_days INT NULL,
  line_description VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT invoices_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY invoices_number_uk (invoice_number),
  UNIQUE KEY invoices_stripe_invoice_uk (stripe_invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX invoices_user_id_idx ON invoices (user_id);
CREATE INDEX invoices_status_idx ON invoices (status);

-- Stripe-Zugangsdaten ("Werbefrei"-Abo), in der Admin-Oberfläche pflegbar
-- statt nur per FTP in server/config.php - siehe server/lib/billing.php
-- (rj_stripe_settings()) und server/api/admin/stripe-settings.php.
-- Singleton-Zeile (id immer 1).
CREATE TABLE IF NOT EXISTS billing_stripe_settings (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  stripe_secret_key VARCHAR(255) NULL,
  stripe_webhook_secret VARCHAR(255) NULL,
  stripe_price_id_adfree_yearly VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO billing_stripe_settings (id)
SELECT 1
WHERE NOT EXISTS (SELECT 1 FROM billing_stripe_settings WHERE id = 1);

-- Eigene Jahresabrechnung "Werbefrei" (Migration 0008) - siehe
-- server/lib/adfree.php.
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

-- Werbefrei ohne automatische Verlängerung (Migration 0009).
ALTER TABLE users
  ADD COLUMN adfree_terms_accepted_at DATETIME NULL,
  ADD COLUMN adfree_ended_mail_for DATETIME NULL;

ALTER TABLE billing_payments
  ADD COLUMN withdrawn_at DATETIME NULL,
  ADD COLUMN refund_due_cents INT NULL;

ALTER TABLE billing_cancellations
  MODIFY COLUMN channel ENUM('app', 'public_form', 'withdrawal') NOT NULL;

-- Letzter Login + Land (Migration 0010; nur das Land, nie die IP).
ALTER TABLE users
  ADD COLUMN last_login_at DATETIME NULL,
  ADD COLUMN last_login_country CHAR(2) NULL;

-- One-time: promote a specific account to superadmin (full Verwaltung
-- access, including roles and account deletion) once they've signed in at
-- least once (this is a no-op / 0 rows affected until then - re-run after
-- their first login). Mirrors the same line at the bottom of
-- supabase/schema.sql.
UPDATE users SET role = 'superadmin' WHERE email = 'service@web-schwarz.de';
