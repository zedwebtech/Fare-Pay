<?php
declare(strict_types=1);

/* Outgoing mail queue with retries, rate limiting and stats.
 * Emails are enqueued and drained by cron (/cron), the REST API, or
 * incrementally on each admin page load. Only the company / admin mailboxes are
 * ever emailed (receipts, invoices, reports) - customers receive nothing. */

function mail_max_attempts(): int {
    return max(1, (int)global_get('smtp_max_retries', '3'));
}
function mail_rate_per_min(): int {
    return max(1, (int)global_get('smtp_rate_per_min', '60'));
}

function mailer_enqueue(string $toEmail, string $toName, string $subject, string $html, array $attachments = [], string $fromName = '', string $threadKey = ''): int {
    $stmt = db()->prepare('INSERT INTO mail_queue (to_email,to_name,subject,body_html,attachments_json,status,attempts,max_attempts,next_attempt_at,created_at,from_name,thread_key) VALUES (?,?,?,?,?,?,0,?,?,?,?,?)');
    $now = gmdate('c');
    $stmt->execute([$toEmail, $toName, $subject, $html, json_encode($attachments), 'queued', mail_max_attempts(), $now, $now, $fromName, $threadKey]);
    return (int)db()->lastInsertId();
}

function mail_stats(): array {
    $rows = db()->query('SELECT status, COUNT(*) c FROM mail_queue GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    return [
        'sent' => (int)($rows['sent'] ?? 0),
        'queued' => (int)($rows['queued'] ?? 0),
        'retrying' => (int)($rows['retrying'] ?? 0),
        'failed' => (int)($rows['failed'] ?? 0),
        'bounced' => (int)($rows['bounced'] ?? 0),
    ];
}

/* Delete delivered ("sent") mail-log rows older than $days (default 12 months)
 * so the queue never grows without bound. Never touches queued/retrying/failed.
 * Returns the number of rows removed. */
function mail_queue_purge_old(int $days = 365): int {
    $cutoff = gmdate('c', time() - $days * 86400);
    $stmt = db()->prepare('DELETE FROM mail_queue WHERE status = "sent" AND COALESCE(sent_at, created_at) < ?');
    $stmt->execute([$cutoff]);
    return $stmt->rowCount();
}

/* Run the purge at most once per day across requests (cheap guard via settings). */
function mail_queue_purge_throttled(): void {
    try {
        $last = (int)global_get('mail_purge_last', '0');
        if (time() - $last < 86400) return;
        global_set('mail_purge_last', (string)time());
        mail_queue_purge_old(365);
    } catch (\Throwable $e) {}
}

/* Process due emails. Returns ['sent'=>n,'failed'=>n,'retry'=>n].
 * One drain at a time (file lock) and every email is claimed before it is sent, so two page loads,
 * the cron and a background run can never send the same email twice. */
function mail_queue_process(?int $limit = null): array {
    if (!smtp_configured()) return ['sent' => 0, 'failed' => 0, 'retry' => 0];
    // A copy of the site (preview / old domain) never sends the live site's queued mail a second time.
    if (function_exists('pp_on_primary_host') && !pp_on_primary_host()) return ['sent' => 0, 'failed' => 0, 'retry' => 0];
    if ((int)global_get('smtp_down_until', '0') > time()) return ['sent' => 0, 'failed' => 0, 'retry' => 0]; // backing off
    $lock = @fopen(APP_ROOT . '/data/.mailqueue.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return ['sent' => 0, 'failed' => 0, 'retry' => 0]; }
    try { return mail_queue_process_locked($limit); }
    finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
}
/* Stable Message-ID part of a queued email (a retry keeps the same id). */
function mail_queue_message_key(array $j): string {
    return 'q' . $j['id'] . '-' . substr(hash('sha256', (string)$j['created_at'] . $j['to_email']), 0, 12);
}
function mail_queue_process_locked(?int $limit): array {
    $limit = $limit ?? mail_rate_per_min();
    $now = gmdate('c');
    // A run that died mid-send (claimed > 15 min ago) is retried with the same Message-ID.
    db()->prepare('UPDATE mail_queue SET status="retrying" WHERE status="sending" AND next_attempt_at < ?')->execute([$now]);
    $stmt = db()->prepare('SELECT * FROM mail_queue WHERE status IN ("queued","retrying") AND (next_attempt_at IS NULL OR next_attempt_at <= ?) ORDER BY id ASC LIMIT ?');
    $stmt->bindValue(1, $now);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $jobs = $stmt->fetchAll();
    $sent = $failed = $retry = 0;
    $claim = db()->prepare('UPDATE mail_queue SET status="sending", next_attempt_at=? WHERE id=? AND status IN ("queued","retrying")');
    foreach ($jobs as $j) {
        $claim->execute([gmdate('c', time() + 900), $j['id']]);
        if ($claim->rowCount() !== 1) continue;
        $atts = json_decode((string)($j['attachments_json'] ?? ''), true) ?: [];
        $tk = (string)($j['thread_key'] ?? '');
        $prev = null;
        if ($tk !== '') {
            $pq = db()->prepare("SELECT id, created_at, to_email FROM mail_queue WHERE thread_key=? AND id<? AND status='sent' ORDER BY id LIMIT 1");
            $pq->execute([$tk, (int)$j['id']]);
            $prev = ($p = $pq->fetch()) ? mail_queue_message_key($p) : '';
        }
        $res = mailer_send((string)$j['to_email'], (string)$j['to_name'], (string)$j['subject'], (string)$j['body_html'], $atts, (string)($j['from_name'] ?? ''), $tk, mail_queue_message_key($j), $prev);
        $attempts = (int)$j['attempts'] + 1;
        $connErr = !$res['ok'] && preg_match('/connect\(\)|connection (timed out|refused)|could not connect|unable to connect|timed out|network is unreachable|getaddrinfo|SMTP Error: Could not authenticate/i', (string)$res['error']) === 1;
        if ($connErr) {
            // SMTP host unreachable / rejecting us: do not retry this one job now and stop
            // the whole batch; back off for 10 minutes so page loads never queue behind
            // 20-second socket timeouts (common when a host blocks outbound SMTP).
            global_set('smtp_down_until', (string)(time() + 600));
            global_set('smtp_last_error', gmdate('c') . ' ' . (string)$res['error']);
            db()->prepare('UPDATE mail_queue SET status="retrying", last_error=?, next_attempt_at=? WHERE id=?')
                ->execute([$res['error'], gmdate('c', time() + 600), $j['id']]);
            $retry++;
            break;
        }
        // Mailbox over its sending quota (e.g. Gmail "Daily user sending limit exceeded"): not this
        // e-mail's fault - keep it (attempt not counted) and pause sending for an hour, for up to 2 days.
        $quota = !$res['ok'] && preg_match('/sending limit|limit exceeded|5\.4\.5|quota|too many (messages|emails|recipients)|try again later|4\.7\.[0-9]+/i', (string)$res['error']) === 1;
        if ($quota) {
            global_set('smtp_down_until', (string)(time() + 3600));
            global_set('smtp_last_error', gmdate('c') . ' ' . (string)$res['error']);
            $old = time() - (int)strtotime((string)$j['created_at']) > 2 * 86400;
            db()->prepare('UPDATE mail_queue SET status=?, last_error=?, next_attempt_at=? WHERE id=?')
                ->execute([$old ? 'failed' : 'retrying', $res['error'], gmdate('c', time() + 3600), $j['id']]);
            $old ? $failed++ : $retry++;
            break;
        }
        if ($res['ok'] && (int)global_get('smtp_down_until', '0') > 0) { global_set('smtp_down_until', '0'); }
        if ($res['ok']) {
            // Clear the (potentially large) HTML body once delivered so the mail
            // log keeps only the record, never bloating the database over time.
            db()->prepare('UPDATE mail_queue SET status="sent", attempts=?, sent_at=?, last_error=NULL, body_html=\'\', sent_via=? WHERE id=?')
                ->execute([$attempts, gmdate('c'), (string)($res['via'] ?? ''), $j['id']]);
            $sent++;
        } elseif ($attempts >= (int)$j['max_attempts']) {
            db()->prepare('UPDATE mail_queue SET status="failed", attempts=?, last_error=? WHERE id=?')
                ->execute([$attempts, $res['error'], $j['id']]);
            $failed++;
        } else {
            $backoff = min(3600, 60 * (2 ** ($attempts - 1))); // 60s,120s,240s...
            db()->prepare('UPDATE mail_queue SET status="retrying", attempts=?, last_error=?, next_attempt_at=? WHERE id=?')
                ->execute([$attempts, $res['error'], gmdate('c', time() + $backoff), $j['id']]);
            $retry++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'retry' => $retry];
}

/* Best-effort incremental drain (called on admin page loads). Throttled + guarded
 * so page loads never open an SMTP connection unless mail is actually due, and at
 * most once every 20s across requests. */
function mail_queue_drain_incremental(): void {
    try {
        if (!smtp_configured()) return;
        $last = (int)global_get('mail_drain_last', '0');
        $now = time();
        if ($now - $last < 20) return; // throttle across concurrent requests
        if ((int)global_get('smtp_down_until', '0') > $now) return; // SMTP unreachable: back off
        // Cheap guard: skip the SMTP handshake entirely when nothing is due.
        $stmt = db()->prepare('SELECT COUNT(*) FROM mail_queue WHERE status IN ("queued","retrying") AND (next_attempt_at IS NULL OR next_attempt_at <= ?)');
        $stmt->execute([gmdate('c')]);
        $due = (int)$stmt->fetchColumn();
        global_set('mail_drain_last', (string)$now);
        if ($due === 0) return;
        mail_queue_process(min(3, mail_rate_per_min()));
    } catch (\Throwable $e) {}
}

/* True when anything is due right now (cheap COUNT; no SMTP). */
function mail_queue_has_due(): bool {
    try {
        if (!smtp_configured()) return false;
        if (function_exists('pp_on_primary_host') && !pp_on_primary_host()) return false;
        if ((int)global_get('smtp_down_until', '0') > time()) return false;
        $stmt = db()->prepare('SELECT COUNT(*) FROM mail_queue WHERE status IN ("queued","retrying") AND (next_attempt_at IS NULL OR next_attempt_at <= ?)');
        $stmt->execute([gmdate('c')]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (\Throwable $e) { return false; }
}

/* Drain the mail queue AFTER the HTTP response is delivered, so no page load or
 * payment redirect ever waits on SMTP. The session lock is released first so the
 * visitor's next click is never blocked either. On PHP-FPM / LiteSpeed the response
 * is finished first; on other SAPIs (Apache mod_php, CGI) the work is handed to a
 * separate background request instead of running inside this page. */
function mail_queue_drain_deferred(): void {
    register_shutdown_function(function () {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        $last = (int)global_get('mail_drain_last', '0');
        if (time() - $last < 20) return;
        try {
            $healNeeded = (int)db()->query('SELECT COUNT(*) FROM orders WHERE status="paid" AND ((invoice_no IS NULL OR invoice_no="") OR docs_emailed=0)')->fetchColumn() > 0
                || auto_feedback_pending_count() > 0;
            if (!mail_queue_has_due() && !$healNeeded && !chargeback_mail_scan_due() && !pp_dispute_sync_due() && !finance_warm_due() && !ppd_work_due() && !ppbank_scan_due() && !upd_scan_due() && !ppst_scan_due()) { return; }
        } catch (\Throwable $e) { return; }
        if (request_finish_for_client()) {
            @ignore_user_abort(true);
            mail_background_job();
            global_set('mail_drain_last', (string)time());
            return;
        }
        global_set('mail_drain_last', (string)time());
        background_kick('/cron?job=mail&token=' . rawurlencode(mail_cron_token()));
    });
}

/* Background job endpoint body (/cron?job=mail): drain mail + heal unfinished orders. */
function mail_background_job(): array {
    @ignore_user_abort(true);
    @set_time_limit(120);
    $rep = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'healed' => 0];
    try { mail_queue_purge_throttled(); } catch (\Throwable $e) {}
    try { $rep = mail_queue_process(min(5, mail_rate_per_min())) + $rep; } catch (\Throwable $e) {}
    try {
        $n = (int)db()->query('SELECT COUNT(*) FROM orders WHERE status="paid" AND ((invoice_no IS NULL OR invoice_no="") OR docs_emailed=0)')->fetchColumn();
        if ($n > 0 && function_exists('fulfil_unfinished_orders')) { $rep['healed'] = (int)fulfil_unfinished_orders(5); }
    } catch (\Throwable $e) {}
    // Feedback that could not be written at payment time (AI hiccup): finish it now.
    try { if (auto_feedback_pending_count() > 0) { $rep['feedback_healed'] = auto_feedback_heal(3); } } catch (\Throwable $e) {}
    // Letters from the old writer are rewritten in the unique style, two per run.
    try { if (feedback_rewrite_pending_count() > 0) { $rep['feedback_rewritten'] = feedback_rewrite_run(2); } } catch (\Throwable $e) {}
    // Chargeback notices arrive by email for Authorize.Net / NMI: scan due inboxes.
    try { $rep['cb_mail'] = chargeback_mail_scan_all(); } catch (\Throwable $e) {}
    try { $rep['cb911'] = cb911_sync_due(); } catch (\Throwable $e) {}
    // Keep each checkout's PayPal SDK built on PayPal's CDN so card fields load at once.
    try { $rep['pp_sdk'] = pp_sdk_warm_due(); } catch (\Throwable $e) {}
    // PayPal chargebacks: read every company's dispute list (catches what a webhook missed).
    try { $rep['pp_disputes'] = pp_dispute_sync_all(2); } catch (\Throwable $e) {}
    // Bounce-backs for payment links emailed to customers.
    try { $rep['ls_bounces'] = link_send_bounce_scan(); } catch (\Throwable $e) {}
    try { $rep['specific_expired'] = specific_links_expire_sweep(); } catch (\Throwable $e) {}
    // Keep PayPal Finance figures fresh in the background so the Finance pages open instantly.
    try { $rep['fin_warm'] = finance_warm_run(2); } catch (\Throwable $e) {}
    // PayPal Direct Customers: new direct payments + their documents (continues in its own background run).
    try { if (ppd_work_due()) $rep['pp_direct'] = ppd_work(0, 25); } catch (\Throwable $e) {}
    // Finance > Withdrawn to bank: bank name + last 4 from PayPal's transfer e-mails (one inbox per run, hourly).
    try { if (ppbank_scan_due()) $rep['pp_bank'] = ppbank_scan_run(2); } catch (\Throwable $e) {}
    // Updates feed: new withdrawals / money sent / Working Capital / chargebacks / direct payments (PayPal re-read every 20 min).
    try { if (upd_scan_due()) $rep['updates'] = upd_scan_run(2); } catch (\Throwable $e) {}
    // PayPal account status (under review / permanently limited / restored) from PayPal's e-mails, read by AI.
    try { if (ppst_scan_due()) $rep['pp_status'] = ppst_scan_run(2); } catch (\Throwable $e) {}
    return $rep;
}

/* ---- DNS records helper for the SMTP page (inbox placement) ---- */
function mail_sending_domain(): string {
    $s = smtp_settings();
    $from = $s['from_email'] !== '' ? $s['from_email'] : $s['user'];
    $at = strpos($from, '@');
    return $at !== false ? substr($from, $at + 1) : (parse_url(base_url(), PHP_URL_HOST) ?: 'yourdomain.com');
}
function mail_dns_records(): array {
    $domain = mail_sending_domain();
    $host = strtolower(mail_settings_host());
    $inc = 'include:_spf.google.com';
    if (str_contains($host, 'sendgrid')) $inc = 'include:sendgrid.net';
    elseif (str_contains($host, 'office365') || str_contains($host, 'outlook')) $inc = 'include:spf.protection.outlook.com';
    elseif (str_contains($host, 'amazonaws')) $inc = 'include:amazonses.com';
    elseif (str_contains($host, 'zoho')) $inc = smtp_zoho_spf($host) ?: 'include:(copy from Zoho Admin Console > Domains > Email configuration > SPF)';
    elseif (in_array(smtp_provider(), ['cpanel', 'custom'], true)) $inc = 'a mx';
    if (smtp_fallback_settings() && !str_contains($inc, 'google')) $inc .= ' include:_spf.google.com';
    return [
        'SPF' => 'v=spf1 ' . $inc . ' ~all',
        'DMARC' => 'v=DMARC1; p=quarantine; rua=mailto:dmarc@' . $domain . '; pct=100',
        'DKIM' => 'Generated by your SMTP provider - copy the selector from the provider dashboard.',
    ];
}
function mail_settings_host(): string { $s = smtp_settings(); return (string)$s['host']; }

/* Tokens for cron + REST API (generated lazily, stored in settings). */
function mail_cron_token(): string {
    $t = (string)global_get('cron_token', '');
    if ($t === '') { $t = bin2hex(random_bytes(16)); global_set('cron_token', $t); }
    return $t;
}
function mail_rest_token(): string {
    $t = (string)global_get('rest_api_token', '');
    if ($t === '') { $t = bin2hex(random_bytes(16)); global_set('rest_api_token', $t); }
    return $t;
}
