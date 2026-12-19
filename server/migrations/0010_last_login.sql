-- Letzter Login pro Konto (Verwaltung > Nutzer). Aus der IP-Adresse wird
-- beim Login lokal nur das Land ermittelt (server/lib/geoip.php) und
-- gespeichert - die IP-Adresse selbst wird nicht gespeichert.
ALTER TABLE users
  ADD COLUMN last_login_at DATETIME NULL,
  ADD COLUMN last_login_country CHAR(2) NULL;
