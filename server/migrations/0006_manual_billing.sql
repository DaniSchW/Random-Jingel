-- Manuelles Freischalten (Werbefrei ohne Stripe) + manuelle Rechnungen
-- (Überweisung oder freier Betrag), unabhängig von der Stripe-API nutzbar.
-- Siehe server/lib/billing.php (rj_user_ad_free(), rj_set_manual_ad_free(),
-- rj_mark_invoice_paid()) und server/api/admin/{invoice-create,
-- invoice-mark-paid,user-unlock}.php.

-- Zeitlich befristete Freischaltung, komplett unabhängig vom Stripe-Abo:
-- ad_free gilt, solange subscription_status active/trialing ODER
-- manual_ad_free_until in der Zukunft liegt (siehe rj_user_ad_free()).
-- NULL = keine manuelle Freischaltung aktiv.
ALTER TABLE users
  ADD COLUMN manual_ad_free_until DATETIME NULL;

-- status: 'paid' (sofort bezahlt/per Stripe) oder 'open' (Überweisung,
-- Zahlungseingang steht noch aus). source unterscheidet, wie die Rechnung
-- entstanden ist, rein informativ für die Übersicht/den CSV-Export.
-- due_at: Zahlungsziel bei offenen Überweisungs-Rechnungen. paid_at: wann
-- der Zahlungseingang verbucht wurde (bei source=stripe = issued_at, da
-- der Stripe-Webhook nur bei tatsächlich bezahlten invoice.paid-Events
-- eine Rechnung anlegt). grants_ad_free_days: Anzahl Tage, die diese
-- Rechnung bei Bezahlung freischaltet (NULL = schaltet nichts frei, z.B.
-- eine rein freie Rechnung ohne Werbefrei-Bezug). line_description: frei
-- wählbarer Positionstext für manuelle Rechnungen (Standard-Stripe-Rechnungen
-- lassen diese Spalte leer und verwenden weiterhin die Standardbeschreibung
-- aus rj_create_invoice()).
ALTER TABLE invoices
  ADD COLUMN status ENUM('paid', 'open') NOT NULL DEFAULT 'paid',
  ADD COLUMN source ENUM('stripe', 'manual') NOT NULL DEFAULT 'stripe',
  ADD COLUMN due_at DATE NULL,
  ADD COLUMN paid_at DATETIME NULL,
  ADD COLUMN grants_ad_free_days INT NULL,
  ADD COLUMN line_description VARCHAR(255) NULL;

-- Bestehende (ausschließlich Stripe-)Rechnungen waren schon immer bezahlt,
-- sobald sie existieren (siehe rj_webhook_handle_invoice_paid()) - das
-- DEFAULT 'paid'/'stripe' oben deckt das für neue Zeilen ab, hier nur noch
-- paid_at für bereits vorhandene Zeilen nachtragen.
UPDATE invoices SET paid_at = issued_at WHERE paid_at IS NULL AND status = 'paid';

CREATE INDEX invoices_status_idx ON invoices (status);
