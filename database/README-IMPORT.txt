FARE PAY - database folder
=========================

The site runs on the bundled SQLite database (data/paylink.sqlite) out of the box - nothing to import.

Optional: run on MySQL / MariaDB (phpMyAdmin hosts)
----------------------------------------------------
1. In the admin panel open Backup -> "Download Database (.sql)" to get a complete MySQL dump of your live data.
2. cPanel -> MySQL Databases: create a database and a user, add the user to the database (ALL PRIVILEGES).
3. cPanel -> phpMyAdmin: select the new database, Import tab, choose the .sql file, press Go.
4. Copy db.config.php.example to data/db.config.php and fill in host, database name, user, password.
5. Keep data/secret.key next to it - it decrypts the saved gateway / SMTP secrets.
6. Open /admin - the Backup page now shows MySQL / MariaDB.

Background jobs (cPanel -> Cron Jobs)
------------------------------------
FARE PAY runs its housekeeping on every page view, but on a quiet host add the ONE cron shown on
/admin/settings (Background queue worker) so the mail queue, PayPal reconciliation and the
chargeback-notice inbox scan (Authorize.Net / NMI e-mail chargebacks) run even when nobody is logged in:
   * * * * *  curl -s "https://YOUR-DOMAIN/cron?token=YOUR_TOKEN" >/dev/null 2>&1
