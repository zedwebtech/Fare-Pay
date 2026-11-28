<?php
declare(strict_types=1);

require_once APP_ROOT . '/lib/PHPMailer/Exception.php';
require_once APP_ROOT . '/lib/PHPMailer/PHPMailer.php';
require_once APP_ROOT . '/lib/PHPMailer/SMTP.php';
require_once APP_ROOT . '/lib/smtpform.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

function smtp_settings(): array {
    return [
        'provider' => smtp_provider(),
        'host' => (string)global_get('smtp_host', 'smtp.gmail.com'),
        'port' => (int)global_get('smtp_port', '587'),
        'secure' => (string)global_get('smtp_secure', 'tls'),
        'user' => (string)global_get('smtp_user', ''),
        'pass' => (string)global_get('smtp_pass', ''),
        'from_email' => (string)global_get('smtp_from_email', ''),
        'from_name' => (string)global_get('smtp_from_name', '' . brand_name() . ''),
        'reply_to' => (string)global_get('smtp_reply_to', ''),
        'enabled' => (string)global_get('smtp_enabled', '1') === '1',
        'strict_tls' => (string)global_get('smtp_strict_tls', '1') === '1',
    ];
}

/* Saved preset; old installs without one are Gmail when the host is Gmail, otherwise custom. */
function smtp_provider(): string {
    $p = (string)global_get('smtp_provider', '');
    if (isset(smtp_presets()[$p])) return $p;
    return stripos((string)global_get('smtp_host', 'smtp.gmail.com'), 'gmail.com') !== false ? 'gmail' : 'custom';
}

/* Mail server presets: label, host, port, encryption. Zoho / Amazon SES hosts depend on the region picked in the form. */
function smtp_presets(): array {
    return [
        'cpanel'   => ['label' => 'cPanel / Plesk', 'host' => '', 'port' => 465, 'secure' => 'ssl'],
        'gmail'    => ['label' => 'Gmail', 'host' => 'smtp.gmail.com', 'port' => 587, 'secure' => 'tls'],
        'zoho'     => ['label' => 'Zoho Mail', 'host' => 'smtppro.zoho.com', 'port' => 465, 'secure' => 'ssl'],
        'office365'=> ['label' => 'Office 365', 'host' => 'smtp.office365.com', 'port' => 587, 'secure' => 'tls'],
        'sendgrid' => ['label' => 'SendGrid', 'host' => 'smtp.sendgrid.net', 'port' => 587, 'secure' => 'tls'],
        'ses'      => ['label' => 'Amazon SES', 'host' => 'email-smtp.us-east-1.amazonaws.com', 'port' => 587, 'secure' => 'tls'],
        'custom'   => ['label' => 'Custom', 'host' => '', 'port' => 587, 'secure' => 'tls'],
    ];
}

function smtp_provider_label(array $s): string {
    return (smtp_presets()[$s['provider'] ?? 'custom']['label'] ?? 'Mail server') . ' (' . $s['host'] . ')';
}

/* Backup Gmail used when the main (non-Gmail) server cannot send; null when not set up. */
function smtp_fallback_settings(): ?array {
    $s = smtp_settings();
    if ($s['provider'] === 'gmail') return null;
    $u = trim((string)global_get('smtp_fb_user', '')); $p = str_replace(' ', '', (string)global_get('smtp_fb_pass', ''));
    if ($u === '' || $p === '') return null;
    $main = trim($s['reply_to'] !== '' ? $s['reply_to'] : ($s['from_email'] !== '' ? $s['from_email'] : $s['user']));
    return ['provider' => 'gmail', 'host' => (string)global_get('smtp_fb_host', 'smtp.gmail.com'), 'port' => (int)global_get('smtp_fb_port', '587'), 'secure' => (string)global_get('smtp_fb_secure', 'tls'), 'user' => $u, 'pass' => $p,
        'from_email' => $u, 'from_name' => $s['from_name'], 'reply_to' => filter_var($main, FILTER_VALIDATE_EMAIL) ? $main : '', 'enabled' => true, 'strict_tls' => true];
}

function mail_err_recipient(string $e): bool {
    return preg_match('/5\.1\.[0-9]|recipient address rejected|user unknown|no such user|does not exist|invalid recipient/i', $e) === 1;
}
function mail_err_sender(string $e): bool {
    return preg_match('/\b553\b|relay|not allowed to send|sender address rejected|SendAsDenied|5\.7\.60|not owned by user|unauthori[sz]ed sender/i', $e) === 1;
}
function mail_err_no_retry(string $e): bool {
    return preg_match('/authenticate|\b53[45]\b|5\.7\.[0-9]|username and password|timed out|could not connect|connection refused|getaddrinfo|unreachable|limit|quota/i', $e) === 1;
}

/* One readable line from a PHPMailer error: "553 5.7.1 Sender is not allowed to relay emails". */
function mail_err_clean(string $e): string {
    $code = preg_match('/SMTP code: (\d{3})/', $e, $m) ? $m[1] : '';
    $ext = preg_match('/Additional SMTP info: ([0-9]\.[0-9]{1,3}\.[0-9]{1,3})/', $e, $m) ? $m[1] : '';
    $det = preg_match('/Detail: ([^\r\n]+)/', $e, $m) ? trim($m[1]) : '';
    if ($det !== '') return trim($code . ' ' . $ext . ' ' . $det);
    $l = trim((string)strtok($e, "\r\n"));
    return mb_strlen($l) > 200 ? (string)preg_replace('/\s+\S*$/u', '', mb_substr($l, 0, 200)) . '…' : $l;
}
function mail_err_server_down(string $e): bool {
    return preg_match('/could not connect|connection (timed out|refused)|timed out|unreachable|getaddrinfo|Could not authenticate|\b535\b/i', $e) === 1;
}

function smtp_enabled(): bool {
    return (string)global_get('smtp_enabled', '1') === '1';
}

/* The mailbox that should also receive a copy of every payment (invoice+receipt)
   and feedback - i.e. the Gmail configured in SMTP Settings. */
function admin_copy_email(): string {
    $s = smtp_settings();
    $addr = trim($s['from_email'] !== '' ? $s['from_email'] : $s['user']);
    return filter_var($addr, FILTER_VALIDATE_EMAIL) ? $addr : '';
}

function smtp_configured(): bool {
    $s = smtp_settings();
    return $s['enabled'] && trim($s['host']) !== '' && trim($s['user']) !== '' && trim($s['pass']) !== '';
}

/**
 * Send an HTML email with optional PDF attachments.
 * $attachments = [['path'=>..,'name'=>..], ...]
 * Returns ['ok'=>bool, 'error'=>string].
 */
/* Plain-text part of an HTML email: readable text with links written out (no CSS, no hidden preheader). */
function mail_html_to_text(string $html): string {
    $t = (string)(preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1>#is', '', $html) ?? $html);
    $t = (string)(preg_replace('#<(div|span)\b[^>]*display\s*:\s*none[^>]*>.*?</\1>#is', '', $t) ?? $t);
    $t = (string)(preg_replace_callback('#<a\b[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', function ($m) {
        $txt = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $u = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return ($txt === '' || $txt === $u || 'https://' . $txt === $u || 'http://' . $txt === $u) ? $u : $txt . ': ' . $u;
    }, $t) ?? $t);
    $t = (string)preg_replace(['#<img\b[^>]*>#i', '#<br\s*/?>#i', '#</(p|div|tr|h[1-6]|li|table)>#i', '#</t[dh]>#i'], ['', "\n", "\n", '  '], $t);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = (string)preg_replace(["/[ \t\x{00A0}]+/u", "/ *\n */", "/\n{3,}/"], [' ', "\n", "\n\n"], $t);
    return trim($t);
}

/* Main server; a sender-address refusal is resent from the login address, other passing errors are
   retried once, then the backup Gmail sends it. 'via' = the server that really sent it. */
function mailer_send(string $toEmail, string $toName, string $subject, string $html, array $attachments = [], string $fromName = '', string $threadKey = '', string $messageKey = '', ?string $replyToKey = null): array {
    if (!smtp_configured()) return ['ok' => false, 'error' => 'SMTP is not configured.'];
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Invalid recipient email.'];
    $s = smtp_settings();
    $fb = smtp_fallback_settings();
    $args = [$toEmail, $toName, $subject, $html, $attachments, $fromName, $threadKey, $messageKey, $replyToKey];
    $label = smtp_provider_label($s);
    $skip = $fb && (int)global_get('smtp_main_skip_until', '0') > time();
    if (!$skip) {
        $r = mailer_send_via($s, $fb ? 20 : 30, ...$args);
        if (!$r['ok'] && mail_err_sender($r['error']) && strcasecmp(trim($s['from_email']), trim($s['user'])) !== 0 && filter_var($s['user'], FILTER_VALIDATE_EMAIL)) {
            $s['reply_to'] = $s['reply_to'] !== '' ? $s['reply_to'] : $s['from_email']; $s['from_email'] = $s['user'];
            $r = mailer_send_via($s, 20, ...$args);
        }
        if (!$r['ok'] && !mail_err_recipient($r['error']) && !mail_err_no_retry($r['error'])) {
            sleep(2);
            $r = mailer_send_via($s, 20, ...$args);
        }
        if ($r['ok']) { if ((int)global_get('smtp_main_skip_until', '0') > 0) global_set('smtp_main_skip_until', '0'); return $r + ['via' => $label]; }
        $why = mail_err_clean($r['error']);
        // Main server unreachable or refusing the login: go straight to the backup for 10 minutes.
        $pause = mail_err_server_down($r['error']) ? 600 : (preg_match('/sending limit|limit exceeded|quota|5\.4\.5/i', $r['error']) ? 3600 : 0);
        if ($fb && $pause) { global_set('smtp_main_skip_until', (string)(time() + $pause)); global_set('smtp_main_skip_why', $why); }
    } else {
        $r = ['ok' => false, 'error' => (string)global_get('smtp_main_skip_why', 'main server down')];
        $why = $r['error'] . ' (main server paused for a few minutes)';
    }
    if ($fb && !mail_err_recipient($r['error'])) {
        $r2 = mailer_send_via($fb, 30, ...$args);
        global_set('smtp_fb_last', json_encode(['at' => gmdate('c'), 'ok' => $r2['ok'], 'error' => $why, 'to' => $toEmail]));
        if ($r2['ok']) return $r2 + ['via' => 'Backup Gmail (' . $fb['user'] . ') - main server failed: ' . $why];
        return ['ok' => false, 'error' => $label . ': ' . $why . ' | Backup Gmail: ' . mail_err_clean($r2['error'])];
    }
    return $r;
}

function mailer_send_via(array $s, int $timeout, string $toEmail, string $toName, string $subject, string $html, array $attachments = [], string $fromName = '', string $threadKey = '', string $messageKey = '', ?string $replyToKey = null): array {
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $mail->XMailer = ' ';
        $mail->Host = $s['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $s['user'];
        $mail->Password = $s['pass'];
        if ($s['secure'] === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $mail->Port = $s['port'] ?: 465;
        } elseif ($s['secure'] === 'none') {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
            $mail->Port = $s['port'] ?: 25;
        } else {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = $s['port'] ?: 587;
        }
        $mail->Timeout = $timeout;
        if (!$s['strict_tls']) {
            $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }
        $fromEmail = $s['from_email'] !== '' ? $s['from_email'] : $s['user'];
        $displayName = trim($fromName) !== '' ? $fromName : ($s['from_name'] ?: '' . brand_name() . '');
        $mail->setFrom($fromEmail, $displayName);
        if (trim($s['reply_to']) !== '' && filter_var($s['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo($s['reply_to']);
        }
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        // Group all emails belonging to the same customer/order into ONE mail
        // thread: every message references a stable per-thread anchor id, so mail
        // clients (Gmail/Outlook) collapse them together. Different order = new thread.
        $at = strpos($fromEmail, '@');
        $domain = $at !== false ? substr($fromEmail, $at + 1) : 'farepay.local';
        // A retry of the same queued email keeps the same Message-ID, so the customer's mailbox shows it once.
        if (trim($messageKey) !== '') $mail->MessageID = '<fp-' . preg_replace('/[^A-Za-z0-9._-]/', '', $messageKey) . '@' . $domain . '>';
        // Queued mail: reply headers point to the earlier email of the same thread the customer really
        // received ('' = first email of the thread, so no reply headers at all).
        if ($replyToKey !== null && trim($threadKey) !== '') {
            if ($replyToKey !== '') {
                $prev = '<fp-' . preg_replace('/[^A-Za-z0-9._-]/', '', $replyToKey) . '@' . $domain . '>';
                $mail->addCustomHeader('References', $prev);
                $mail->addCustomHeader('In-Reply-To', $prev);
            }
        } elseif (trim($threadKey) !== '') {
            $anchor = '<farepay-' . preg_replace('/[^A-Za-z0-9._-]/', '', $threadKey) . '@' . $domain . '>';
            if (trim($messageKey) === '') $mail->MessageID = '<farepay-' . bin2hex(random_bytes(8)) . '@' . $domain . '>';
            $mail->addCustomHeader('References', $anchor);
            $mail->addCustomHeader('In-Reply-To', $anchor);
        }
        $mail->Subject = $subject;
        // Inline data-URI images (company logo, signature) -> CID attachments: Gmail/Outlook drop data: URIs.
        $n = 0;
        $html = preg_replace_callback('/src="data:(image\/[a-z0-9.+-]+);base64,([A-Za-z0-9+\/=\s]+)"/i', function ($m) use ($mail, &$n) {
            $bin = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
            if ($bin === false || $bin === '') return $m[0];
            $n++; $cid = 'img' . $n . '@farepay';
            $ext = explode('/', $m[1])[1] ?? 'png'; if ($ext === 'svg+xml') $ext = 'svg'; if ($ext === 'jpeg') $ext = 'jpg';
            $mail->addStringEmbeddedImage($bin, $cid, 'image' . $n . '.' . $ext, PHPMailer::ENCODING_BASE64, $m[1]);
            return 'src="cid:' . $cid . '"';
        }, $html) ?? $html;
        $mail->Body = $html;
        $mail->AltBody = mail_html_to_text($html);
        foreach ($attachments as $a) {
            if (!empty($a['path']) && is_file($a['path'])) {
                $mail->addAttachment($a['path'], $a['name'] ?? basename($a['path']));
            }
        }
        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (\Throwable $e) {
        $err = $mail->ErrorInfo ?: $e->getMessage();
        error_log('[farepay mail] ' . $err);
        return ['ok' => false, 'error' => $err];
    }
}
