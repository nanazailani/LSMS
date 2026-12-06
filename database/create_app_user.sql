-- Least-privilege MySQL account for the IPTB-LSMS pages (so the web pages do not connect as root).
-- Run once as root (phpMyAdmin > SQL tab) after importing iptb_lsms.sql. Change the password first.
-- Then put the same user name and password in includes/db.php (DB_USER, DB_PASS).
--
-- The pages only read and change rows. The triggers, the stored procedure and the views run with the
-- rights of their definer (root@localhost), so this account does not need EXECUTE, CREATE, ALTER or DROP.

CREATE USER IF NOT EXISTS 'lsms_app'@'localhost' IDENTIFIED BY 'change-this-password';
CREATE USER IF NOT EXISTS 'lsms_app'@'127.0.0.1' IDENTIFIED BY 'change-this-password';

GRANT SELECT, INSERT, UPDATE, DELETE ON iptb_lsms.* TO 'lsms_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON iptb_lsms.* TO 'lsms_app'@'127.0.0.1';

FLUSH PRIVILEGES;
