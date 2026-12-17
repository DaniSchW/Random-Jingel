-- Käufer-Anschrift auf Rechnungen. invoices.customer_name existierte schon
-- (Migration 0004), wurde aber nie befüllt - siehe server/lib/invoice.php.
-- Diese Felder werden pro Rechnung aus dem Stripe-Invoice-Objekt (customer_name
-- / customer_address, snapshotiert von Stripe zum Ausstellungszeitpunkt)
-- übernommen, nicht aus einer eigenen Tabelle gepflegt - Stripe Checkout
-- fragt die Anschrift über billing_address_collection=required direkt ab
-- (siehe rj_stripe_create_checkout_session() in server/lib/billing.php).

ALTER TABLE invoices
  ADD COLUMN customer_address_line1 VARCHAR(255) NULL,
  ADD COLUMN customer_address_line2 VARCHAR(255) NULL,
  ADD COLUMN customer_zip VARCHAR(32) NULL,
  ADD COLUMN customer_city VARCHAR(255) NULL,
  ADD COLUMN customer_country VARCHAR(8) NULL;
