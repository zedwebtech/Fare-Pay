# Staff IP restriction - testing notes

- Feature code: lib/staffip.php (IP detection + matching + rules), controllers/admin_staffip.php (Admin -> Users UI + POST /admin/users/{id}/ip/...), login check in controllers/admin.php admin_login(), per-request check in lib/helpers.php current_staff().
- Admin access: temporary session cookie `farepay_sess` (see /app/memory/test_credentials.md).
- Visitor IP on the preview is read from X-Forwarded-For behind Cloudflare + Google LB (client, cloudflare, lb). Forged X-Forwarded-For / CF-Connecting-IP values must NOT change the detected IP.
- Use 203.0.113.25 (documentation range) as a "not my office" IP to test blocking; use the "Use my current IP" button to allow the test browser.
- Clean up: delete every `qa_ip_` staff user afterwards; untick "Create the personal payment link(s)" when creating test users.
