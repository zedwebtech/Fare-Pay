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

## Notes
- AIRTRIP TXN LLC is hidden in the uploaded dump but active in the preview (changed after import, via Show/Hide in admin).

## Backlog
- P1: New update zip (code only) so the domain gets the IP restriction without touching live data.
- P2: Login throttling for /admin/login; overlap warning for IP ranges; IP restriction for the admin account.
