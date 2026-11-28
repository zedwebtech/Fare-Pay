<?php
// Self-test: SMTP presets (Zoho regions, SES, SendGrid, cPanel), sender fix, one retry and the backup Gmail. Needs /root/fakesmtp.py on 2525/2526.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$keys = ['smtp_provider', 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass', 'smtp_from_email', 'smtp_reply_to', 'smtp_enabled', 'smtp_strict_tls', 'smtp_fb_user', 'smtp_fb_pass', 'smtp_fb_host', 'smtp_fb_port', 'smtp_fb_secure', 'smtp_zoho_region', 'smtp_zoho_org', 'smtp_ses_region', 'smtp_down_until', 'smtp_fb_last', 'smtp_main_skip_until', 'smtp_main_skip_why'];
$keep = []; foreach ($keys as $k) $keep[$k] = global_get($k, null);
$mode = fn(string $m) => file_put_contents('/tmp/fake_main_mode', $m);
$log = fn(string $n) => (string)@file_get_contents('/tmp/fake_' . $n . '.log');
$clear = function () { @unlink('/tmp/fake_main.log'); @unlink('/tmp/fake_backup.log'); };
$zoho = function () {
    foreach (['smtp_provider' => 'zoho', 'smtp_host' => '127.0.0.1', 'smtp_port' => '2525', 'smtp_secure' => 'none', 'smtp_user' => 'main@zoho.test', 'smtp_pass' => 'zpw',
        'smtp_from_email' => 'main@zoho.test', 'smtp_reply_to' => '', 'smtp_enabled' => '1', 'smtp_fb_user' => 'backup@gmail.test', 'smtp_fb_pass' => 'gpw',
        'smtp_fb_host' => '127.0.0.1', 'smtp_fb_port' => '2526', 'smtp_fb_secure' => 'none', 'smtp_down_until' => '0', 'smtp_main_skip_until' => '0'] as $k => $v) global_set($k, $v);
};
try {
    // ---- sending ----
    $zoho(); $mode('ok'); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'Pay link', '<p>Hi</p>');
    ok($r['ok'] && str_contains($r['via'], 'Zoho Mail') && str_contains($log('main'), 'TO=cust@example.com') && $log('backup') === '', 'Zoho main server sends the e-mail, log says sent via Zoho Mail');
    global_set('smtp_from_email', 'sales@zoho.test'); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'Alias', '<p>Hi</p>');
    ok($r['ok'] && str_contains($log('main'), 'FROM=main@zoho.test') && str_contains($log('main'), 'Reply-To: sales@zoho.test') && $log('backup') === '', 'Zoho refuses a From that is not the login: resent from the login, replies still go to the From address');
    global_set('smtp_from_email', 'main@zoho.test'); $mode('quota'); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'Quota', '<p>Hi</p>');
    ok($r['ok'] && str_starts_with($r['via'], 'Backup Gmail (backup@gmail.test)') && str_contains($r['via'], '5.4.5') && str_contains($log('backup'), 'FROM=backup@gmail.test') && str_contains($log('backup'), 'Reply-To: main@zoho.test'), 'Zoho daily limit reached: sent through the backup Gmail, replies go to the Zoho address');
    ok(is_array($j = json_decode((string)global_get('smtp_fb_last'), true)) && $j['ok'] === true, 'Backup use is recorded for the SMTP page');
    ok((int)global_get('smtp_main_skip_until') > time() + 3000, 'Daily limit: main server paused for an hour, backup used meanwhile');
    global_set('smtp_main_skip_until', '0');
    $mode('busy'); $clear(); $t = microtime(true);
    $r = mailer_send('cust@example.com', 'Cust', 'Busy', '<p>Hi</p>');
    ok($r['ok'] && str_starts_with($r['via'], 'Backup Gmail') && microtime(true) - $t >= 2, 'Temporary 451 error: retried once on Zoho, then the backup Gmail sends it');
    $mode('ok'); global_set('smtp_pass', 'wrong'); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'Bad pw', '<p>Hi</p>');
    ok($r['ok'] && str_starts_with($r['via'], 'Backup Gmail') && $log('main') === '', 'Wrong Zoho password: no pointless retry, the backup Gmail sends it');
    ok((int)global_get('smtp_main_skip_until') > time() + 500, 'Login refused: main server paused for 10 minutes');
    global_set('smtp_pass', 'zpw'); $clear(); $t = microtime(true);
    $r = mailer_send('cust@example.com', 'Cust', 'Paused', '<p>Hi</p>');
    ok($r['ok'] && str_starts_with($r['via'], 'Backup Gmail') && $log('main') === '' && microtime(true) - $t < 2, 'While paused, mail goes straight to the backup without waiting on the main server');
    ok(!str_contains($r['via'], "\n") && !str_contains((string)json_decode((string)global_get('smtp_fb_last'), true)['error'], 'SMTP code'), 'Backup reason is one clean line');
    ok(mail_err_clean("The following From address failed: a : MAIL FROM command failed,Daily user sending limit exceeded\n,550,5.4.5SMTP server error: MAIL FROM command failed Detail: Daily user sending limit exceeded\n SMTP code: 550 Additional SMTP info: 5.4.5") === '550 5.4.5 Daily user sending limit exceeded', 'Raw PHPMailer error cleaned to code + detail');
    global_set('smtp_main_skip_until', '0'); global_set('smtp_pass', 'wrong');
    global_set('smtp_pass', 'zpw'); global_set('smtp_main_skip_until', '0'); global_set('smtp_from_email', 'bad@@x'); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'Bad from', '<p>Hi</p>');
    ok($r['ok'] && str_starts_with($r['via'], 'Backup Gmail'), 'A broken From address on the main server still goes out through the backup Gmail');
    global_set('smtp_from_email', 'main@zoho.test'); global_set('smtp_main_skip_until', '0'); global_set('smtp_pass', 'wrong');
    global_set('smtp_fb_user', ''); $clear();
    $r = mailer_send('cust@example.com', 'Cust', 'No backup', '<p>Hi</p>');
    ok(!$r['ok'] && $r['error'] !== '' && $log('backup') === '', 'No backup set: the error is returned so the queue retries it');
    global_set('smtp_fb_user', 'backup@gmail.test'); global_set('smtp_pass', 'zpw');
    // queue records the server
    $id = mailer_enqueue('queue@example.com', 'Q', 'Queued', '<p>Q</p>');
    db()->prepare("UPDATE mail_queue SET status='failed' WHERE status IN ('queued','retrying') AND id<>?")->execute([$id]);
    mail_queue_process(5);
    $row = db()->query('SELECT status, sent_via FROM mail_queue WHERE id=' . $id)->fetch();
    ok($row['status'] === 'sent' && str_contains((string)$row['sent_via'], 'Zoho Mail'), 'Queued e-mail stores which server sent it (shown on the link timeline)');
    db()->prepare('DELETE FROM mail_queue WHERE id=?')->execute([$id]);
    global_set('smtp_provider', 'gmail');
    ok(smtp_fallback_settings() === null, 'Gmail as the main server has no backup of itself');

    // ---- saving presets ----
    $base = ['smtp_user' => 'pay@acme-travel.com', 'smtp_pass' => 'p1', 'smtp_from_email' => 'pay@acme-travel.com', 'smtp_port' => '465', 'smtp_secure' => 'ssl', 'smtp_strict_tls_shown' => '1', 'smtp_strict_tls' => '1'];
    global_set('smtp_provider', 'gmail'); global_set('smtp_host', 'smtp.gmail.com'); global_set('smtp_user', 'old@gmail.com'); global_set('smtp_pass', 'oldgpw'); global_set('smtp_fb_user', ''); global_set('smtp_fb_pass', '');
    $e = smtp_server_save(['smtp_provider' => 'zoho', 'smtp_host' => 'smtp.zoho.com', 'smtp_zoho_region' => 'in', 'smtp_zoho_org' => '1', 'smtp_pass' => ''] + $base);
    ok($e !== '' && global_get('smtp_provider') === 'gmail', 'Switching to Zoho without its password is refused (the Gmail password is not reused)');
    $e = smtp_server_save(['smtp_provider' => 'zoho', 'smtp_host' => 'smtp.zoho.com', 'smtp_zoho_region' => 'in', 'smtp_zoho_org' => '1', 'smtp_fb_user' => '', 'smtp_fb_pass' => ''] + $base);
    $s = smtp_settings();
    ok($e === '' && $s['provider'] === 'zoho' && $s['host'] === 'smtp.zoho.com' && $s['port'] === 465 && $s['secure'] === 'ssl' && $s['pass'] === 'p1', 'Zoho saved with the host / port / SSL from the form');
    ok(global_get('smtp_fb_user') === 'old@gmail.com' && global_get('smtp_fb_pass') === 'oldgpw', 'The old Gmail automatically becomes the backup Gmail');
    $e = smtp_server_save(['smtp_provider' => 'zoho', 'smtp_host' => 'mail.wrong.com', 'smtp_zoho_region' => 'eu', 'smtp_zoho_org' => '1', 'smtp_pass' => ''] + $base);
    ok($e === '' && global_get('smtp_host') === 'smtppro.zoho.eu' && global_get('smtp_pass') === 'p1' && global_get('smtp_fb_user') === 'old@gmail.com', 'A non-Zoho host under Zoho is replaced by the region host (smtppro.zoho.eu); backup and password kept');
    ok(smtp_zoho_host('com', false) === 'smtp.zoho.com' && smtp_zoho_host('in', true) === 'smtppro.zoho.in' && smtp_zoho_host('ca', true) === 'smtppro.zohocloud.ca', 'Zoho hosts per region and account type');
    $hb = global_get('smtp_host');
    $e = smtp_server_save(['smtp_provider' => 'custom', 'smtp_host' => 'mail.other.com', 'smtp_pass' => 'x', 'smtp_fb_user' => 'not-an-email'] + $base);
    ok($e !== '' && global_get('smtp_host') === $hb && global_get('smtp_provider') === 'zoho', 'Invalid backup address: nothing at all is saved');
    $e = smtp_server_save(['smtp_provider' => 'zoho', 'smtp_host' => 'smtppro.zoho.in', 'smtp_secure' => 'none', 'smtp_port' => '25', 'smtp_zoho_region' => 'in', 'smtp_pass' => ''] + $base);
    ok($e === '' && global_get('smtp_secure') === 'ssl' && (int)global_get('smtp_port') === 465, 'Zoho with encryption None becomes SSL on 465');
    smtp_server_save(['smtp_provider' => 'zoho', 'smtp_host' => 'smtppro.zoho.in', 'smtp_secure' => 'tls', 'smtp_port' => '465', 'smtp_zoho_region' => 'in', 'smtp_pass' => ''] + $base);
    ok(global_get('smtp_secure') === 'tls' && (int)global_get('smtp_port') === 587, 'Zoho port always follows the encryption (TLS = 587, SSL = 465)');
    $e = smtp_server_save(['smtp_provider' => 'custom', 'smtp_host' => 'mail.acme.com:2465', 'smtp_pass' => 'c'] + $base);
    ok($e === '' && global_get('smtp_host') === 'mail.acme.com' && (int)global_get('smtp_port') === 2465, 'Host pasted with :port is split into host and port');
    ok(str_starts_with(mail_dns_records()['SPF'], 'v=spf1 a mx'), 'Custom server SPF uses a mx');
    ok(smtp_zoho_spf('smtppro.zohocloud.ca') === 'include:zohocloud.ca' && smtp_zoho_spf('smtp.zoho.com') === 'include:zohomail.com' && smtp_zoho_spf('smtppro.zoho.uk') === '', 'Zoho SPF per region (Canada zohocloud.ca, unknown regions copied from Zoho)');
    ok(smtp_imap_hosts(['host' => 'smtppro.zoho.in', 'user' => 'a@b.com']) === ['imappro.zoho.in'] && smtp_imap_hosts(['host' => 'smtp.zoho.com', 'user' => 'a@zoho.com']) === ['imap.zoho.com'] && smtp_imap_hosts(['host' => 'smtp.sendgrid.net', 'user' => 'apikey']) === [] && smtp_imap_hosts(['host' => 'smtp.office365.com', 'user' => 'a@b.com']) === ['outlook.office365.com'], 'Bounce inbox: Zoho imappro/imap, Office 365, none for SendGrid');
    $e = smtp_server_save(['smtp_provider' => 'sendgrid', 'smtp_host' => '', 'smtp_user' => '', 'smtp_pass' => 'SG.x', 'smtp_from_email' => '', 'smtp_port' => '587', 'smtp_secure' => 'tls']);
    ok($e !== '' && str_contains($e, 'From Email'), 'SendGrid needs a verified From Email');
    $e = smtp_server_save(['smtp_provider' => 'sendgrid', 'smtp_host' => '', 'smtp_user' => '', 'smtp_pass' => 'SG.x', 'smtp_from_email' => 'pay@acme-travel.com', 'smtp_port' => '587', 'smtp_secure' => 'tls']);
    ok($e === '' && global_get('smtp_host') === 'smtp.sendgrid.net' && global_get('smtp_user') === 'apikey', 'SendGrid saved with host smtp.sendgrid.net and user apikey');
    $e = smtp_server_save(['smtp_provider' => 'ses', 'smtp_host' => '', 'smtp_ses_region' => 'eu-west-1', 'smtp_user' => 'AKIAXX', 'smtp_pass' => 'sespw', 'smtp_from_email' => 'pay@acme-travel.com', 'smtp_port' => '587', 'smtp_secure' => 'tls']);
    ok($e === '' && global_get('smtp_host') === 'email-smtp.eu-west-1.amazonaws.com', 'Amazon SES host follows the region');
    $e = smtp_server_save(['smtp_provider' => 'cpanel', 'smtp_host' => 'https://mail.acme-travel.com/', 'smtp_pass' => 'cp'] + $base);
    ok($e === '' && global_get('smtp_host') === 'mail.acme-travel.com' && global_get('smtp_secure') === 'ssl', 'cPanel host is cleaned (no https:// or slash)');
    $e = smtp_server_save(['smtp_provider' => 'office365', 'smtp_host' => 'smtp.office365.com', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_pass' => 'o3'] + $base);
    ok($e === '' && global_get('smtp_host') === 'smtp.office365.com' && (int)global_get('smtp_port') === 587, 'Office 365 saved');
    $e = smtp_server_save(['smtp_provider' => 'gmail', 'smtp_host' => 'x', 'smtp_user' => 'me@gmail.com', 'smtp_pass' => 'abcd efgh ijkl mnop'] + $base);
    ok($e === '' && global_get('smtp_host') === 'smtp.gmail.com' && global_get('smtp_secure') === 'tls' && global_get('smtp_pass') === 'abcdefghijklmnop', 'Gmail is always smtp.gmail.com:587 TLS; spaces removed from the app password');
    global_set('smtp_provider', 'zoho'); global_set('smtp_host', 'smtppro.zoho.in');
    ok(str_contains(mail_dns_records()['SPF'], 'include:zohomail.in') && str_contains(mail_dns_records()['SPF'], '_spf.google.com'), 'SPF record for Zoho (India) plus the backup Gmail');
    $html = smtp_server_form_html(smtp_settings());
    foreach (['cpanel', 'gmail', 'zoho', 'office365', 'sendgrid', 'ses', 'custom'] as $p) if (!str_contains($html, 'data-testid="smtp-preset-' . $p . '"')) ok(false, "preset $p shown");
    ok(str_contains($html, 'smtp-zoho-region') && str_contains($html, 'zoho.in (India)'), 'Form shows all presets and the Zoho region picker');
} finally {
    foreach ($keep as $k => $v) global_set($k, $v);
    $mode('ok');
}
echo $fail ? "FAILED $fail\n" : "ALL PASSED\n";
