# FARE PAY - PRD

## Original problem statement
1. Extract the uploaded FARE PAY zip and give a lasting zip URL (no changes).
2. Show the preview (PHP app), load the owner's uploaded database so the dashboard matches (11 paid, 92% approval, $2,764.72 this month).
3. Give an updated full-project zip with all data to upload on the owner's domain.
4. Staff IP restriction: while creating a user, and later on each user, add IPs (Add IP, many), toggle each on/off, delete; if no IPs the user can sign in anywhere; otherwise only from the listed IPs, else "User account restricted". Choice: already-signed-in users are signed out right away when their IP is no longer allowed.

## Architecture
- PHP 8.2 + SQLite app (`router.php` front controller), served in preview by `php -S 0.0.0.0:3000` via `frontend/package.json` -> `scripts/start_preview.sh` (supervisor `frontend`). PHP packages recorded in `.emergent/system_deps.txt`.
- Static Tailwind CSS: rebuild with `bash scripts/build_css.sh` after adding classes.
- Staff IP restriction: `lib/staffip.php` (trusted-proxy-aware IP detection, IP/CIDR matching), `controllers/admin_staffip.php` (UI + POST /admin/users/{id}/ip/...), checks in `admin_login()` and `current_staff()`. DB: `staff_ips` table, `staff_users.ip_restrict`, schema v40.

## Implemented
- 2026-11-28: Lasting public zip link; preview running; owner's .sql dump imported (dashboard verified); full-project zip with data at /download/fare-pay-full-with-data-20261128-1018-07d8ca25.zip (built before IP feature).
- 2026-11-28: Staff IP restriction (create form + per-user panel, per-IP on/off, delete, master switch, "Use my current IP", IP LOCKED badge, live-session sign-out, forged-header protection). Tested: 13/13 HTTP + 22/22 unit + UI flows.

- 2026-11-28: New "Account restricted" login screen (illustration /assets/restricted.webp, IP chip, attempt 1-3 bars); 3rd blocked attempt (correct password, unapproved IP, same IP within 24 h) e-mails the SMTP mailbox (admin_copy_email) + phone push with user, IP, location, device, attempts, approved IPs and "Password: correct" (never the password). Table login_blocks, schema v41.
- 2026-11-28: PayPal live status check (lib/ppstatus.php): every 3 h a $1 unapproved order per company (never charged); PAYEE_ACCOUNT_RESTRICTED etc. -> under review / locked-closed -> permanently limited; accepted again after a refusal -> restored automatically. Real checkout create/capture results feed it too. E-mails still classified by AI. Card shows "PayPal live check" line + "Check now". First real run: TRIPNRENTALS LLC restricted; others OK; NEXTAIR has no API keys. Tested iteration_2: all passed.

- 2026-11-28: "Sent outside" Specific links. A Specific link shared outside the panel (your own email/chat) moves on the customer's first payment attempt from the Specific tab to Links Sent to Customers, marked "Sent outside" with checkout name/email and status (Sent outside · Paid / Declined / Payment pending), own filter chip, Email it / Edit (gateway, name, email; no link swap) / Disable / trash (hides card, switches link off, returns it to Specific; comes back if the customer tries again). Paid on the outside link -> private copies emailed from the panel are switched off ("Paid on the link sent outside", no double payment). Copies paid straight in PayPal show "Paid in PayPal directly". lib/linksends.php link_send_sync_outside() (runs on link tabs + background sweep), link_sends.outside (1 = outside, 2 = removed), schema v43 (+ idx_orders_link). Owner's data: 9 outside cards created (7 paid, 1 declined, 1 pending). Tested: scripts/selftest_sent_outside.php 20/20, iteration_3 all flows.

- 2026-11-28: Links Sent to Customers shows only waiting links (not opened / opened / declined / pending / bounced); paid ones (in the portal, on a link sent outside, or straight in PayPal) leave at once and live under Portal Customers / PayPal Direct Customers. 10 per page with page-size select (10/50/100/200/300) + Prev/Next/numbers; stats Sent / Waiting / Paid -> Portal Customers / Collected. Portal Customers, All Customers and Recent Transactions show a per-sale badge "Sent from portal" or "Link sent outside" plus a "Link sent" filter (?via=portal|outside). Specific links paid from any source stay removed from the Specific tab. Zips: /download/fare-pay-update-20261128-190654-b8f2f38b.zip (code only) and /download/fare-pay-full-with-data-20261128-1907-345fba12.zip (8 companies, 11 paid / $2,764.72 Nov, 2,801 documents, secret.key identical). Test leftovers (QA companies 594/599 documents + doc counters) removed.

- 2026-11-28: Light / System / Dark theme switch (sun / laptop / moon pill) next to Logout in the admin top bar (2nd header row on phones), after Logout in the staff header (wraps on phones), and floating top-right on pages without a top bar (login). Saved per browser (localStorage pl-theme, default light), applied before first paint (no flash), System follows the device live, syncs across tabs. Dark = dim navy (page #131c31, cards #1a2540), soft glows instead of ink shadows, theme-aware charts. assets/dark.css generated by scripts/build_dark_css.py (run by scripts/build_css.sh) from app.css + inline <style> blocks + manual layer assets/theme-dark.src.css. Customer pages (public variant) always stay light. Tested iteration_4 (9/10, signature-preview contrast fixed after). Zips: /download/fare-pay-update-20261128-193449-cfeda152.zip and /download/fare-pay-full-with-data-20261128-1935-f16c2e82.zip.

## Notes
- AIRTRIP TXN LLC is hidden in the uploaded dump but active in the preview (changed after import, via Show/Hide in admin).

## Backlog
- P1: New update zip (code only) so farepaylink.com gets IP restriction, restricted screen + alerts, the PayPal live check and Sent-outside links without touching live data.
- P2: Login throttling for /admin/login; overlap warning for IP ranges; IP restriction for the admin account.
