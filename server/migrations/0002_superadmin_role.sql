-- Adds the 'superadmin' role tier (Verwaltung: only superadmins may change
-- roles or delete accounts, see server/lib/auth.php). Safe to re-run -
-- MODIFY COLUMN with the same definition is a no-op on MySQL/MariaDB, and
-- the UPDATE below is a one-time promotion that's a no-op once applied.

ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'superadmin') NOT NULL DEFAULT 'user';

UPDATE users SET role = 'superadmin' WHERE email = 'service@web-schwarz.de';
