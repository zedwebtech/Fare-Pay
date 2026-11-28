# FARE PAY — Deployment Guide

Multi-tenant payment link admin panel. Runs on **PHP 8.2** with either the
built-in **SQLite** database (default, zero-config) **or MySQL/MariaDB**
(phpMyAdmin hosts like Namecheap / GoDaddy / BigRock). The whole app is
self-contained in this folder; `router.php` is the single front controller and
`vendor/` (Dompdf) is already bundled.

---

## Backups & moving hosts (Admin → Backup)

- **Download Full Project (with live data):** one click gives you a ZIP of the
  entire site **including the current SQLite database + encryption key**. If the
  domain ever breaks, re-upload this ZIP anywhere and everything is back — zero
  data loss. (Needs the PHP `zip` extension or the `zip` CLI.)
- **Download Database (.sql):** a phpMyAdmin-ready MySQL dump (schema + all data)
  for backups or migrating your data onto a MySQL database.

## Deploying the "Full Project" ZIP onto your domain (no phpMyAdmin needed)

The ZIP from **Admin → Backup → Download Full Project** is the complete, ready-to-run
site **with your live data** (`data/paylink.sqlite` + `data/secret.key`; generated PDFs are re-created on demand).

1. cPanel → **File Manager** → open your domain's document root (usually `public_html`).
   Delete/rename the old site files if you are replacing an older version.
2. **Upload** the ZIP and click **Extract** (everything lands in the root: `router.php`,
   `index.php`, `.htaccess`, `lib/`, `controllers/`, `data/`, `vendor/`, `assets/`…).
   Make sure `.htaccess` is present (enable "Show hidden files" in File Manager).
3. Right-click the `data/` folder → **Change Permissions** → `775` (or `755` if the web
   server runs as your user). Nothing else needs to be writable.
4. Open `https://yourdomain.com/admin` — log in with your existing admin account. All
   companies, links, orders and gateway keys are already there. Done.

You do **not** have to import anything into phpMyAdmin: the site runs on the bundled
SQLite database out of the box. MySQL is optional (next section).

If you have used MySQL before on that domain, keep (or re-create) `data/db.config.php`
— it is not part of the ZIP. Without it the site uses the bundled SQLite file.

---

## Using MySQL instead of SQLite (phpMyAdmin hosts)

1. In cPanel create a MySQL database + user; note **host, db name, user, password**.
2. Admin → Backup → **Download Database (.sql)**, then in **phpMyAdmin → Import**
   upload that `.sql` (creates all tables + your data).
3. In the project create **`data/db.config.php`**:
   ```php
   <?php return ['driver'=>'mysql','host'=>'localhost','port'=>'3306','name'=>'YOUR_DB','user'=>'YOUR_USER','pass'=>'YOUR_PASS'];
   ```
   (Or set env vars `DB_DRIVER=mysql`, `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_DB`, `MYSQL_USER`, `MYSQL_PASS`.)
4. Keep **`data/secret.key`** (in the Full Project ZIP) — it decrypts saved gateway
   secrets. Reload `/admin`; the Backup page will show **MySQL / MariaDB**.

To use MySQL from a fresh install (no existing data), just do step 1 + 3 — the app
auto-creates all tables on first load.

---


## 1. Requirements

- **PHP 8.2+** with extensions: `pdo_sqlite` (default) or `pdo_mysql` (MySQL mode), plus `curl`, `openssl`, `mbstring`, `dom`, `json`, `fileinfo`. For the "Download Full Project" button, `zip` (extension or CLI) is recommended.
- A web server: Apache (mod_rewrite) **or** Nginx + PHP-FPM **or** the PHP built-in server
- Write permission on the `data/` directory (SQLite DB, encryption key, generated PDFs)
- AI features (customer feedback + logo generation) work over HTTPS using only the `curl` PHP extension — **no Python required**.

No `composer install` is required — dependencies are bundled in `vendor/`. If you
prefer to rebuild them, run `composer install` (uses the included `composer.json`).

---

## 2. First-run setup

1. Upload the whole folder to your server.
2. Make `data/` writable by the web server user:
   ```bash
   chmod -R 775 data
   ```
3. Point your domain's document root at this folder (see server configs below).
4. Visit `https://yourdomain.com/` — it redirects to `/admin`.
   The database, schema and a default admin are created automatically on first boot.

**Default admin login:** `admin` / `Admin@123` — change the password after first login.

The app auto-detects your domain from the request host, so payment/checkout/webhook
URLs will use `yourdomain.com` automatically. Nothing is hardcoded.

---

## 3. Web server configuration

### Apache (shared hosting / cPanel)
An `.htaccess` is already included. Just set the document root to this folder and
ensure `mod_rewrite` and `AllowOverride All` are enabled.

### Nginx + PHP-FPM
```nginx
server {
    listen 443 ssl;
    server_name yourdomain.com;
    root /var/www/farepay;      # this folder
    index router.php;

    # Serve real files, otherwise hand off to the front controller.
    location / {
        try_files $uri $uri/ /router.php$is_args$args;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root/router.php;
    }

    # Never expose the data directory.
    location ^~ /data/ { deny all; return 404; }
    location ~* \.(sqlite|key|env)$ { deny all; return 404; }
}
```

### PHP built-in server (quick test / dev)
```bash
php -S 0.0.0.0:3000 -t . router.php
```

---

## 4. Configuration inside the app (no code editing needed)

- **Companies** — add companies in `/admin`; each gets a checkout URL `yourdomain.com/{slug}`.
- **Payment gateways** — per company, enter Authorize.Net / NMI / PayPal keys under
  `/admin/company/{id}/gateway`. Use the **Validate** buttons to test keys before saving.
- **Email (SMTP)** — set Gmail SMTP + App Password under `/admin/settings` to email
  receipts, invoices and feedback.
- **AI feedback & logo generation** — set your Emergent Universal Key under
  `/admin/apikeys` (or copy `data/secrets.env.example` to `data/secrets.env` and set
  `EMERGENT_LLM_KEY`). The app calls the Emergent LLM proxy directly over HTTPS using
  the PHP `curl` extension — **no Python, no pip, no extra packages needed**. Just make
  sure the `curl` PHP extension is enabled (it is on virtually all hosts). Use the
  **Test key** button on `/admin/apikeys` to confirm it works. If no key is set, the
  rest of the app works normally; only the AI widgets are hidden.
- **Phone & desktop alerts (Web Push)** — on each device open `/admin`, tap
  **🔔 Enable alerts** and allow notifications. iPhone/iPad: first *Share → Add to Home
  Screen*, then enable alerts from the home-screen app (iOS 16.4+). `/admin/settings`
  → **Phone & Desktop Alerts** lists every registered device, the result of the last
  alert sent to it, and a **Send test to all devices** button.
- **Background mail (recommended on cPanel)** — page loads never wait on SMTP: due
  mail is handed to a background request automatically. For fully independent
  delivery add a cPanel cron every 5 minutes with the URL shown on `/admin/settings`
  (**Cron URL**), appending `&job=mail`:
  `curl -s "https://yourdomain.com/cron?token=TOKEN&job=mail" >/dev/null 2>&1`

---

## 5. Security notes

- Change the default admin password immediately.
- Gateway secrets are encrypted at rest with `data/secret.key` (generated on first run —
  keep it safe and back it up; losing it makes stored secrets unreadable).
- The included `.htaccess` blocks HTTP access to `data/`, `*.sqlite`, `*.key`, `*.env`.
  On Nginx, the config above does the same — make sure it's applied.
- Always serve over HTTPS (session cookies are set `secure`).
- **Staff IP restriction** (Admin → Users): the visitor IP is the direct connection address, or the
  Cloudflare `CF-Connecting-IP` when the request comes from Cloudflare. Only when PHP sits behind your own
  reverse proxy (private address) is `X-Forwarded-For` read, right to left - that proxy must append
  the real client address (nginx: `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`).

---

## 6. What is in the Full Project ZIP

- The complete application (`router.php`, `index.php`, `.htaccess`, `lib/`, `controllers/`,
  `views/`, `assets/`, `vendor/`, `scripts/`).
- `data/paylink.sqlite` (all live data), `data/secret.key` (decrypts stored gateway secrets)
  and `data/docs/` (generated invoice/receipt PDFs).
- `database/farepay-database-<date>.sql` — the same data as a phpMyAdmin-ready MySQL dump
  (only needed if you choose MySQL).
- Not included: `data/db.config.php` (MySQL connection, host-specific) and
  `data/secrets.env` (optional AI key) — re-create them on the new host if you used them.
