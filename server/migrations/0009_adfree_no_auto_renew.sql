-- "Werbefrei" ohne automatische Verlängerung: jedes Jahr endet von selbst,
-- verlängert wird per Klick über den Stripe Checkout (siehe
-- server/lib/adfree.php). Wer unter 0008 mit automatischer Verlängerung
-- gekauft hat, wird ebenfalls nicht mehr automatisch belastet.
UPDATE users SET adfree_auto_renew = 0 WHERE adfree_auto_renew = 1;

-- adfree_terms_accepted_at: wann der Kunde vor dem (letzten) Kauf AGB,
-- sofortigen Beginn und Widerrufshinweis bestätigt hat.
-- adfree_ended_mail_for: Laufzeitende, zu dem die "abgelaufen"-Mail
-- verschickt wurde (wie adfree_reminder_sent_for für die Erinnerung).
ALTER TABLE users
  ADD COLUMN adfree_terms_accepted_at DATETIME NULL,
  ADD COLUMN adfree_ended_mail_for DATETIME NULL;

-- Widerruf über widerruf.html (Widerrufsfunktion): die widerrufene Zahlung
-- und der zu erstattende Betrag (Kaufpreis minus Wertersatz für die schon
-- genutzten Tage). Erstattet wird im Stripe-Dashboard.
ALTER TABLE billing_payments
  ADD COLUMN withdrawn_at DATETIME NULL,
  ADD COLUMN refund_due_cents INT NULL;

ALTER TABLE billing_cancellations
  MODIFY COLUMN channel ENUM('app', 'public_form', 'withdrawal') NOT NULL;
