# Test credentials - FARE PAY (PHP app, preview)

Preview URL: https://1d107cba-9a6e-47e1-b764-8a973462f9a9.preview.emergentagent.com
Login page (admin + staff share it): /admin/login

## Admin
- The admin account (username `admin`) comes from the owner's own uploaded database; its password is NOT known to the agent and must not be changed.
- For automated testing the main agent creates a temporary admin session instead:
  cookie `farepay_sess` = value given in the testing brief, domain = preview host, path `/`, secure, httpOnly.
  (A PHP session file `/var/lib/php/sessions/sess_<value>` containing `admin_id|i:1;`.)

## Staff users
- Real staff users (anjali.gurung, Joseph.Stanford, Max.stone, Anna.brown) belong to the owner - never edit, disable or delete them.
- Test staff users must be created through Admin -> Users with a `qa_ip_` username prefix and deleted after testing.
