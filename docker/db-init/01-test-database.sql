-- Runs once, when the database volume is first created.
-- Gives the tests their own database so they never touch your local data.
CREATE DATABASE IF NOT EXISTS derevadesk_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON derevadesk_test.* TO 'derevadesk'@'%';
FLUSH PRIVILEGES;
