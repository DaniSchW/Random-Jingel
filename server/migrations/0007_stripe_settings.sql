-- Stripe-Zugangsdaten ("Werbefrei"-Abo) jetzt in der Admin-Oberfläche
-- pflegbar statt nur per FTP in server/config.php - siehe
-- rj_stripe_settings()/rj_save_stripe_settings() in server/lib/billing.php
-- und server/api/admin/stripe-settings.php (superadmin-only). Singleton-
-- Zeile (id immer 1), wie invoice_counters schon als Muster vorgibt.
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
