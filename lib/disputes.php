<?php
declare(strict_types=1);

/**
 * PayPal chargeback monitor - the same set-up for every company.
 * Webhooks alone were not enough: a company whose PayPal webhook points at an old address, or
 * whose Webhook ID is missing, never got a chargeback alert. So every company's PayPal dispute
 * list is also read every 10 minutes; webhook and sync both run pp_dispute_apply(), which matches
 * the dispute to the sale, flags it and alerts (phone + email to admin and company) exactly once.
 * Disputes on PayPal payments not made through FARE PAY are stored in paypal_disputes and alerted too.
 */

const PP_DISPUTE_SYNC_INTERVAL = 600;      // seconds per company
const PP_WEBHOOK_CHECK_INTERVAL = 21600;   // re-check each company's PayPal webhook every 6h

/* ---------- host: the domain PayPal actually reaches (learned from verified webhooks) ---------- */
function pp_host_norm(string $h): string {
    $h = strtolower(trim($h));
    $h = (string)preg_replace('/:\d+$/', '', $h);
    return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
}
/* Domain of the current web request = the domain the site was uploaded to. */
function pp_request_host(): string { return pp_host_norm((string)(parse_url(base_url(), PHP_URL_HOST) ?: '')); }
/* Emergent preview / local copies never take over the live site's background work on their own. */
function pp_is_preview_host(string $h): bool {
    return $h === '' || $h === 'localhost' || str_starts_with($h, '127.') || str_ends_with($h, '.preview.emergentagent.com');
}
function pp_primary_host(): string {
    $h = pp_host_norm((string)global_get('pp_webhook_host', ''));
    return $h !== '' ? $h : pp_request_host();
}
/* Webhook URLs always use the domain this copy runs on (CLI / cron without a host: the live domain). */
function pp_site_host(): string {
    return PHP_SAPI === 'cli' || trim((string)($_SERVER['HTTP_HOST'] ?? '')) === '' ? pp_primary_host() : pp_request_host();
}
/* Automatic syncing runs only on the live domain, so a copy of the app (preview / old domain)
 * never sends duplicate alerts. Manual "Check now" and CLI runs always work. */
function pp_on_primary_host(): bool {
    if (PHP_SAPI === 'cli') return true;
    if (trim((string)global_get('pp_webhook_host', '')) === '') return true;
    return pp_request_host() === pp_primary_host();
}
/* The domain the admin signs in on (or PayPal notifies) becomes the live domain automatically - never a preview. */
function pp_remember_host(): void {
    $h = pp_request_host();
    if (pp_is_preview_host($h) || $h === pp_host_norm((string)global_get('pp_webhook_host', ''))) return;
    global_set('pp_webhook_host', $h);
    // New live domain: point every company's PayPal webhook at it (after the response, so the page is not slowed down).
    register_shutdown_function(static function (): void {
        foreach (db()->query('SELECT * FROM companies')->fetchAll() as $c) {
            if (paypal_configured((int)$c['id'])) { try { pp_webhook_fix($c); } catch (\Throwable $e) { error_log('[webhook move] ' . $e->getMessage()); } }
        }
    });
}
function pp_webhook_expected_url(array $company): string {
    return 'https://' . pp_site_host() . '/webhook/paypal/' . (string)$company['slug'];
}
/* Companies added from this moment on must have their own PayPal webhook URL; older ones may keep the shared /webhook/paypal. */
const PP_UNIQUE_WEBHOOK_SINCE = '2026-11-24T21:00:00+00:00';
function pp_webhook_must_be_unique(array $company): bool {
    return strcmp((string)($company['created_at'] ?? ''), PP_UNIQUE_WEBHOOK_SINCE) >= 0;
}
/* Another company that uses the same PayPal app (client ID) - its webhooks must not be taken over. */
function pp_app_shared_with(array $company, array $cfg): ?array {
    if (trim((string)$cfg['client_id']) === '') return null;
    $st = db()->prepare("SELECT company_id FROM settings WHERE skey=? AND company_id<>? AND company_id>0");
    $st->execute(['paypal_client_id_' . $cfg['mode'], (int)$company['id']]);
    foreach ($st->fetchAll() as $r) { $o = company_by_id((int)$r['company_id']); if ($o && trim((string)paypal_cfg((int)$o['id'])['client_id']) === trim((string)$cfg['client_id'])) return $o; }
    return null;
}
/* The company whose own webhook URL path this is (other than $company), if any. */
function pp_webhook_path_owner(string $path, array $company): ?array {
    if (!preg_match('#^/webhook/paypal/([^/]+)#', $path, $m) || $m[1] === (string)$company['slug']) return null;
    return company_by_slug(rawurldecode($m[1])) ?: null;
}

/* ---------- helpers ---------- */
function pp_dispute_companies(): array {
    return array_values(array_filter(db()->query('SELECT * FROM companies WHERE enabled=1 ORDER BY id')->fetchAll(), fn($c) => paypal_configured((int)$c['id'])));
}
function pp_ts(string $iso): string { return substr(trim($iso), 0, 19); }
function pp_dispute_row(int $cid, string $did): ?array {
    $st = db()->prepare('SELECT * FROM paypal_disputes WHERE company_id=? AND dispute_id=? LIMIT 1');
    $st->execute([$cid, $did]);
    return $st->fetch() ?: null;
}
/* PayPal outcome_code -> won / lost / refunded ('' when not stated). */
function pp_dispute_outcome(string $code): string {
    $code = strtoupper($code);
    if (str_contains($code, 'SELLER_FAVOUR') || str_contains($code, 'SELLER_FAVOR') || str_contains($code, 'CANCELED_BY_BUYER') || str_contains($code, 'WITH_PAYOUT') || $code === 'DENIED') return 'won';
    if (str_contains($code, 'BUYER_FAVOUR') || str_contains($code, 'BUYER_FAVOR')) return 'lost';
    return $code === 'ACCEPTED' ? 'refunded' : '';
}
function pp_api(array $cfg, string $tok, string $method, string $path, ?string $body = null): array {
    $url = str_starts_with($path, 'http') ? $path : $cfg['base'] . $path;
    [$st, $raw] = gw_curl($method, $url, ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'], $body);
    return [(int)$st, json_decode((string)$raw, true) ?: []];
}
function pp_api_error(int $st, array $d): string {
    $n = (string)($d['name'] ?? ''); $m = (string)($d['message'] ?? '');
    if ($st === 403 || $n === 'NOT_AUTHORIZED') return 'PayPal refused access to disputes - enable "Customer disputes" for this app in the PayPal Developer dashboard';
    return 'PayPal API error ' . $st . ($n !== '' ? ' ' . $n : '') . ($m !== '' ? ': ' . $m : '');
}

/* ---------- the single place a PayPal dispute is applied (webhook + sync) ---------- */
function pp_dispute_apply(array $company, array $d, bool $quiet, string $via = 'webhook'): array {
    $cid = (int)$company['id'];
    $did = trim((string)($d['dispute_id'] ?? ''));
    if ($did === '') return ['note' => 'dispute without an id', 'kind' => 'skipped'];
    $txns = []; $buyer = ''; $merchant = '';
    foreach (($d['disputed_transactions'] ?? []) as $t) {
        $s = trim((string)($t['seller_transaction_id'] ?? '')); if ($s !== '') $txns[] = $s;
        if ($buyer === '') $buyer = trim((string)($t['buyer']['name'] ?? ''));
        if ($merchant === '') $merchant = trim((string)($t['seller']['merchant_id'] ?? ''));
    }
    if ($merchant !== '' && (string)setting_get($cid, 'paypal_merchant_id', '') !== $merchant) setting_set($cid, 'paypal_merchant_id', $merchant);
    $status = strtoupper(trim((string)($d['status'] ?? '')));
    $stage = (string)($d['dispute_life_cycle_stage'] ?? '');
    $reason = (string)($d['reason'] ?? 'chargeback');
    $due = (string)($d['seller_response_due_date'] ?? '');
    $amtV = (string)($d['dispute_amount']['value'] ?? '');
    $amtC = (string)($d['dispute_amount']['currency_code'] ?? 'USD');
    $code = (string)($d['dispute_outcome']['outcome_code'] ?? '');
    $resolved = $status === 'RESOLVED';
    $outcome = $resolved ? pp_dispute_outcome($code) : '';
    $opened = (string)($d['create_time'] ?? gmdate('c'));
    $upd = pp_ts((string)($d['update_time'] ?? gmdate('c')));
    $prev = pp_dispute_row($cid, $did);
    if ($prev && (string)$prev['updated_at'] !== '' && $upd < (string)$prev['updated_at']) return ['note' => 'older dispute update ignored (' . $did . ')', 'kind' => 'skipped'];

    $order = null;
    if ($txns) {
        $ph = implode(',', array_fill(0, count($txns), '?'));
        $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND txn_id IN (' . $ph . ') ORDER BY created_at DESC LIMIT 1');
        $st->execute(array_merge([$cid], $txns));
        $order = $st->fetch() ?: null;
    }
    $kind = 'flagged'; $alerted = false;
    if ($order && in_array((string)$order['status'], ['paid', 'disputed', 'partially_refunded'], true)) {
        $uid = (string)$order['uid'];
        $was = (string)$order['status'] === 'disputed';
        $note = '';
        if (!$resolved || !$was) {
            flag_order_disputed($company, $order, [
                'reason' => $reason, 'stage' => $stage, 'status' => $status, 'opened' => $opened, 'due' => $due,
                'dispute_id' => $did, 'amount_str' => $amtV !== '' ? trim($amtV . ' ' . $amtC) : '', 'notify' => !$quiet && !$resolved,
            ]);
            $dec = $GLOBALS['__pl_last_dispute_decision'] ?? ['kind' => 'silent', 'alert' => false];
            $alerted = !$quiet && !$resolved && !empty($dec['alert']);
            if ($quiet && !$was) {
                // Historical import: no banner entry, and no deadline nagging unless PayPal still waits on us.
                chargeback_ack($uid);
                if (!in_array($status, ['WAITING_FOR_SELLER_RESPONSE', 'NEEDS_RESPONSE'], true)) {
                    db()->prepare("UPDATE orders SET dispute_responded_at=COALESCE(NULLIF(dispute_responded_at,''),?) WHERE uid=?")->execute([$upd . 'Z', $uid]);
                }
            }
            $note = !$was ? 'chargeback/dispute flagged' . ($alerted ? ' + merchant alerted' : ' (no alert - ' . ($quiet ? 'historical import' : 'already resolved') . ')')
                : ($dec['kind'] === 'silent' ? 'dispute update applied silently (status ' . $status . ')' : 'dispute ' . $dec['kind'] . ($alerted ? ' - merchant re-alerted' : ''));
        }
        if ($resolved) {
            $st = db()->prepare('SELECT * FROM orders WHERE uid=?'); $st->execute([$uid]); $fresh = $st->fetch() ?: $order;
            $note = resolve_order_dispute($company, $fresh, $outcome, $status, 'Chargeback/dispute ' . $did . ' RESOLVED (' . ($code ?: $status) . ', ' . $reason . ')', !$quiet);
            $kind = 'resolved';
        }
    } elseif ($order) {
        $uid = (string)$order['uid'];
        $note = 'dispute ' . $did . ' on order ' . $uid . ' (already ' . $order['status'] . ') - recorded only';
        $kind = 'recorded';
    } else {
        $uid = '';
        $kind = 'unmatched';
        $note = 'dispute ' . $did . ' for a PayPal payment not made through ' . brand_name() . '' . ($txns ? ' (txn ' . implode(', ', $txns) . ')' : '');
    }

    $row = [
        'order_uid' => $uid, 'txn_ids' => implode(',', $txns), 'buyer_name' => $buyer, 'reason' => $reason, 'status' => $status,
        'stage' => $stage, 'amount' => $amtV !== '' ? (float)$amtV : null, 'currency' => $amtC, 'due' => $due, 'outcome' => $outcome,
        'opened_at' => $opened, 'updated_at' => $upd, 'synced_at' => gmdate('c'), 'note' => mb_substr($via . ': ' . $note, 0, 400),
    ] + pp_dispute_evidence($d);
    if ($prev) {
        $sets = implode(', ', array_map(fn($k) => "$k=?", array_keys($row)));
        db()->prepare("UPDATE paypal_disputes SET $sets WHERE company_id=? AND dispute_id=?")->execute(array_merge(array_values($row), [$cid, $did]));
    } else {
        $cols = array_merge(['company_id', 'dispute_id'], array_keys($row));
        try {
            db()->prepare('INSERT INTO paypal_disputes (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_merge([$cid, $did], array_values($row)));
        } catch (\Throwable $e) {
            $sets = implode(', ', array_map(fn($k) => "$k=?", array_keys($row)));
            db()->prepare("UPDATE paypal_disputes SET $sets WHERE company_id=? AND dispute_id=?")->execute(array_merge(array_values($row), [$cid, $did]));
        }
    }
    if ($kind === 'unmatched' && !$quiet) {
        $x = ['dispute_id' => $did, 'buyer' => $buyer, 'amount' => $amtV !== '' ? money((float)$amtV, $amtC) : '', 'reason' => $reason, 'stage' => $stage, 'status' => $status, 'due' => $due, 'txn' => implode(', ', $txns), 'outcome' => $outcome];
        if (!$resolved) {
            $claim = db()->prepare("UPDATE paypal_disputes SET alerted_at=? WHERE company_id=? AND dispute_id=? AND COALESCE(alerted_at,'')=''");
            $claim->execute([gmdate('c'), $cid, $did]);
            if ($claim->rowCount() === 1) { pp_unmatched_alert($company, 'unmatched', $x); $alerted = true; }
        } elseif ($prev && (string)($prev['alerted_at'] ?? '') !== '' && (string)($prev['outcome'] ?? '') === '' && in_array($outcome, ['won', 'lost'], true)) {
            pp_unmatched_alert($company, 'unmatched_' . $outcome, $x); $alerted = true;
        }
        if ($alerted) $note .= ' - merchant alerted';
    }
    if ($quiet && $kind === 'unmatched') db()->prepare("UPDATE paypal_disputes SET alerted_at=COALESCE(NULLIF(alerted_at,''),'quiet') WHERE company_id=? AND dispute_id=?")->execute([$cid, $did]);
    return ['note' => $note, 'kind' => $kind, 'alerted' => $alerted, 'order_uid' => $uid];
}

/* What the seller sent PayPal for this dispute (each submission: date, type, note, files) + PayPal's decision. */
function pp_dispute_evidence(array $d): array {
    $n = 0; $at = ''; $list = [];
    foreach (($d['evidences'] ?? []) as $e) {
        $src = strtoupper((string)($e['source'] ?? ''));
        if (str_starts_with($src, 'REQUESTED') || (!str_contains($src, 'SELLER') && !str_contains($src, 'PARTNER'))) continue;
        $docs = [];
        foreach (($e['documents'] ?? []) as $x) {
            $nm = trim((string)($x['name'] ?? '')); $u = trim((string)($x['url'] ?? ''));
            if ($nm !== '' || $u !== '') $docs[] = ['name' => $nm !== '' ? $nm : 'Document', 'url' => $u];
        }
        $n += max(1, count($docs));
        $dt = pp_ts((string)($e['date'] ?? ''));
        if ($dt > $at) $at = $dt;
        $list[] = ['date' => $dt, 'type' => (string)($e['evidence_type'] ?? ''), 'notes' => mb_substr(trim((string)($e['notes'] ?? '')), 0, 4000), 'docs' => $docs];
    }
    return ['evidence_count' => $n, 'evidence_at' => $at, 'evidence_checked' => gmdate('c'), 'evidence_json' => json_encode($list),
        'outcome_code' => (string)($d['dispute_outcome']['outcome_code'] ?? ''), 'outcome_reason' => (string)($d['dispute_outcome']['outcome_reason'] ?? ''), 'channel' => (string)($d['dispute_channel'] ?? '')];
}
function pp_dispute_evidence_save(int $cid, string $did, array $d): void {
    $ev = pp_dispute_evidence($d);
    $sets = implode(', ', array_map(fn($k) => "$k=?", array_keys($ev)));
    db()->prepare("UPDATE paypal_disputes SET $sets WHERE company_id=? AND dispute_id=?")->execute(array_merge(array_values($ev), [$cid, $did]));
}

/* Phone + email alert for a PayPal dispute that has no FARE PAY sale behind it. */
function pp_unmatched_alert(array $company, string $kind, array $x): void {
    $cid = (int)$company['id'];
    $amt = (string)($x['amount'] ?? '');
    $who = trim((string)($x['buyer'] ?? '')) ?: 'Customer';
    $dueTxt = !empty($x['due']) && strtotime((string)$x['due']) ? date('M j', strtotime((string)$x['due'])) : '';
    $link = '/admin/company/' . $cid . '/chargebacks?view=respond&ppd=all#ppd-' . (string)$x['dispute_id'];
    try {
        if (push_subs_get()) {
            if ($kind === 'unmatched') {
                $title = "\u{26A0}\u{FE0F} CHARGEBACK \u{00B7} " . ($amt !== '' ? $amt : (string)$company['name']);
                $body = (string)$company['name'] . " \u{00B7} " . $who . "\nPayPal " . strtolower(str_replace('_', ' ', (string)($x['stage'] ?: 'dispute'))) . " \u{00B7} " . (string)$x['reason'] . "\nPayment not made through " . brand_name() . "" . ($dueTxt !== '' ? " \u{00B7} respond by " . $dueTxt : '');
            } else {
                $won = $kind === 'unmatched_won';
                $title = ($won ? "\u{2705} DISPUTE WON \u{00B7} " : "\u{274C} DISPUTE LOST \u{00B7} ") . $amt;
                $body = (string)$company['name'] . " \u{00B7} " . $who . "\n" . ($won ? 'The funds stay with you.' : 'The funds were returned to the buyer.') . "\nPayPal payment not made through " . brand_name() . "";
            }
            push_send_all($title, $body, $link, 'ppd-' . (string)$x['dispute_id'] . '-' . $kind, 'chargeback');
        }
    } catch (\Throwable $e) { error_log('[farepay ppd-push] ' . $e->getMessage()); }
    chargeback_email_alert($company, [], $kind, $x + ['link' => $link]);
}

/* Email copy of every chargeback alert - same recipients as hold alerts (company + admin). */
function chargeback_email_alert(array $company, array $order, string $kind, array $x = []): array {
    try {
        if (!smtp_configured()) return ['sent' => false, 'why' => 'smtp off'];
        $cid = (int)$company['id'];
        $uid = (string)($order['uid'] ?? '');
        $cur = (string)($order['currency'] ?? 'USD');
        $amt = $uid !== '' ? money((float)($order['amount'] ?? 0), $cur) : (string)($x['amount'] ?? '');
        $who = $uid !== '' ? (trim((string)($order['customer_name'] ?? '')) ?: (string)($order['customer_email'] ?? 'Customer')) : (trim((string)($x['buyer'] ?? '')) ?: 'Customer');
        $email = trim((string)($order['customer_email'] ?? ''));
        $gw = $uid !== '' ? gateway_display_label((string)($order['gateway'] ?? '')) : 'PayPal';
        $txn = $uid !== '' ? (string)($order['txn_id'] ?? '') : (string)($x['txn'] ?? '');
        $due = trim((string)($x['due'] ?? ($order['dispute_due'] ?? '')));
        $dueTs = $due !== '' ? strtotime($due) : false;
        $copy = [
            'opened'          => ['Chargeback opened', 'Chargeback alert', '#e11d48', 'Disputed', 'A customer opened a <b>chargeback / dispute</b> with ' . h($gw) . ' on a payment to <b>' . h($company['name']) . '</b>. Review it and respond before the deadline so you do not lose the funds.'],
            'escalated'       => ['Dispute escalated', 'Chargeback alert', '#e11d48', 'Disputed', 'The ' . h($gw) . ' dispute on this payment to <b>' . h($company['name']) . '</b> was <b>escalated</b>. Please review it and respond again.'],
            'more_info'       => ['More information requested', 'Chargeback alert', '#d97706', 'Disputed', h($gw) . ' needs <b>more information</b> about this disputed payment to <b>' . h($company['name']) . '</b> - there is a new response deadline.'],
            'won'             => ['Dispute won', 'Chargeback update', '#059669', 'Kept', 'Good news - the dispute on this payment to <b>' . h($company['name']) . '</b> was decided in your favour. The funds stay with you.'],
            'lost'            => ['Dispute lost', 'Chargeback update', '#e11d48', 'Returned to buyer', 'The dispute on this payment to <b>' . h($company['name']) . '</b> was decided in the buyer\'s favour. The funds were returned and revenue has been adjusted.'],
            'unmatched'       => ['Chargeback opened', 'Chargeback alert', '#e11d48', 'Disputed', 'A customer opened a <b>PayPal chargeback / dispute</b> on <b>' . h($company['name']) . '</b>\'s PayPal account for a payment that was <b>not made through ' . brand_name() . '</b>. Review it in PayPal and respond before the deadline.'],
            'unmatched_won'   => ['Dispute won', 'Chargeback update', '#059669', 'Kept', 'The PayPal dispute on <b>' . h($company['name']) . '</b> (payment not made through ' . brand_name() . ') was decided in your favour.'],
            'unmatched_lost'  => ['Dispute lost', 'Chargeback update', '#e11d48', 'Returned to buyer', 'The PayPal dispute on <b>' . h($company['name']) . '</b> (payment not made through ' . brand_name() . ') was decided in the buyer\'s favour.'],
            'notice'          => ['Chargeback notice received', 'Chargeback alert', '#e11d48', 'Needs review', 'A chargeback notice email arrived in <b>' . h($company['name']) . '</b>\'s inbox but could not be matched to a sale automatically. Open the inbox and mark the transaction as a chargeback.'],
        ][$kind] ?? null;
        if (!$copy) return ['sent' => false, 'why' => 'unknown kind'];
        [$title, $kicker, $accent, $heroLabel, $intro] = $copy;
        $rows = [
            'Customer' => h($who) . ($email !== '' && strcasecmp($email, $who) !== 0 ? ' &lt;' . h($email) . '&gt;' : ''),
            'Amount' => h($amt),
            'Gateway' => h($gw) . ($txn !== '' ? ' &middot; txn ' . h($txn) : ''),
            'Reason' => h(ucwords(strtolower(str_replace('_', ' ', (string)($x['reason'] ?? ($order['dispute_reason'] ?? '')))))),
            'Stage' => h(ucwords(strtolower(str_replace('_', ' ', (string)($x['stage'] ?? ($order['dispute_stage'] ?? '')))))),
            'Dispute ID' => h((string)($x['dispute_id'] ?? ($order['dispute_id'] ?? ''))),
            'Subject' => h((string)($x['subject'] ?? '')),
        ];
        if ($dueTs && !in_array($kind, ['won', 'lost', 'unmatched_won', 'unmatched_lost'], true)) $rows['Respond by'] = '<b style="color:#e11d48">' . h(date('M j, Y', $dueTs)) . '</b>';
        $link = (string)($x['link'] ?? ($uid !== '' ? '/admin/chargeback/open/' . $uid : '/admin/chargebacks'));
        $body = brand_email($company, brand_email_rows($company, $rows) . '<p style="margin-top:14px"><a href="' . h(rtrim(base_url(), '/') . $link) . '" style="color:' . $accent . ';font-weight:bold">Open it in ' . brand_name() . ' &rarr;</a></p>',
            ['kicker' => $kicker, 'title' => $title, 'accent' => $accent, 'hero' => h($amt !== '' ? $amt : '-'), 'heroLabel' => $heroLabel, 'intro' => $intro, 'preheader' => $title . ' - ' . $company['name'] . ($amt !== '' ? ' - ' . $amt : '')]);
        $subject = $title . ' - ' . ($uid !== '' ? order_thread_subject($company, $order) : $company['name'] . ($amt !== '' ? ' - ' . $amt : '') . (!empty($x['dispute_id']) ? ' [' . $x['dispute_id'] . ']' : ''));
        $recips = [];
        $co = trim((string)($company['email'] ?? ''));
        if (filter_var($co, FILTER_VALIDATE_EMAIL)) $recips[] = $co;
        $adm = admin_copy_email();
        if ($adm !== '' && !in_array(strtolower($adm), array_map('strtolower', $recips), true)) $recips[] = $adm;
        $thread = $uid !== '' ? 'order-' . $uid : 'ppd-' . (string)($x['dispute_id'] ?? $kind);
        foreach ($recips as $to) mailer_enqueue($to, $company['name'] . ' Alerts', $subject, $body, [], $company['name'], $thread);
        if ($recips) {
            webhook_log($cid, $uid !== '' ? (string)($order['gateway'] ?? 'paypal') : 'paypal', 'alert.chargeback.' . $kind, $uid !== '' ? $uid : (string)($x['dispute_id'] ?? ''), 'ok', $title . ' - email sent to ' . implode(', ', $recips));
            mail_queue_drain_deferred();
        }
        return ['sent' => (bool)$recips, 'recipients' => $recips, 'subject' => $subject];
    } catch (\Throwable $e) { error_log('[farepay cb-email] ' . $e->getMessage()); return ['sent' => false, 'why' => $e->getMessage()]; }
}
function gateway_display_label(string $g): string {
    return ['paypal' => 'PayPal', 'stripe' => 'Stripe', 'nmi' => 'NMI', 'authnet' => 'Authorize.Net', 'card' => 'Card'][strtolower($g)] ?? ($g !== '' ? strtoupper($g) : 'the gateway');
}

/* ---------- sync: read each company's PayPal dispute list ---------- */
function pp_dispute_sync_due(): bool {
    if (!pp_on_primary_host()) return false;
    try {
        foreach (pp_dispute_companies() as $c) {
            if (time() - (int)setting_get((int)$c['id'], 'ppd_sync_last', '0') >= PP_DISPUTE_SYNC_INTERVAL) return true;
        }
    } catch (\Throwable $e) {}
    return false;
}
function pp_dispute_sync_all(int $max = 2, bool $force = false): array {
    $out = [];
    if (!$force && !pp_on_primary_host()) return $out;
    try {
        foreach (pp_dispute_companies() as $c) {
            if (count($out) >= $max) break;
            $cid = (int)$c['id'];
            if (!$force && time() - (int)setting_get($cid, 'ppd_sync_last', '0') < PP_DISPUTE_SYNC_INTERVAL) continue;
            setting_set($cid, 'ppd_sync_last', (string)time());
            $out[$cid] = pp_dispute_sync_company($c);
        }
    } catch (\Throwable $e) { error_log('[farepay ppd-sync] ' . $e->getMessage()); }
    return $out;
}

/* First pass per company = quiet historical import (180 days); afterwards only disputes
 * updated since the last pass are read and anything new or changed is applied + alerted. */
function pp_dispute_sync_company(array $company, ?bool $quiet = null, int $maxDetail = 30): array {
    $cid = (int)$company['id'];
    $rep = ['seen' => 0, 'applied' => 0, 'flagged' => 0, 'resolved' => 0, 'unmatched' => 0, 'alerts' => 0];
    try {
        $cfg = paypal_cfg($cid);
        $tok = paypal_token($cfg);
        $baseline = (string)setting_get($cid, 'ppd_baseline_done', '') !== '1';
        $quiet = $quiet ?? $baseline;
        $cursor = (string)setting_get($cid, 'ppd_sync_cursor', '');
        $started = gmdate('Y-m-d\TH:i:s.000\Z');
        $q = ($baseline || $cursor === '' || !strtotime($cursor))
            ? 'start_time=' . rawurlencode(gmdate('Y-m-d\TH:i:s.000\Z', time() - 175 * 86400))
            : 'update_time_after=' . rawurlencode(gmdate('Y-m-d\TH:i:s.000\Z', (int)strtotime($cursor) - 3600));
        $url = '/v1/customer/disputes?page_size=50&' . $q;
        $complete = true; $details = 0;
        for ($page = 0; $url !== ''; $page++) {
            if ($page >= 10) { $complete = false; break; }
            [$st, $d] = pp_api($cfg, $tok, 'GET', $url);
            if ($st !== 200) throw new RuntimeException(pp_api_error($st, $d));
            foreach (($d['items'] ?? []) as $it) {
                $rep['seen']++;
                $did = (string)($it['dispute_id'] ?? '');
                if ($did === '') continue;
                $prev = pp_dispute_row($cid, $did);
                if ($prev && (string)$prev['updated_at'] === pp_ts((string)($it['update_time'] ?? ''))) continue;
                if ($details >= $maxDetail) { $complete = false; continue; }
                [$s2, $full] = pp_api($cfg, $tok, 'GET', '/v1/customer/disputes/' . rawurlencode($did));
                $details++;
                if ($s2 !== 200 || !$full) { $complete = false; continue; }
                $res = pp_dispute_apply($company, $full, $quiet, 'sync');
                $rep['applied']++;
                if (isset($rep[$res['kind']])) $rep[$res['kind']]++;
                if (!empty($res['alerted'])) $rep['alerts']++;
            }
            $url = '';
            foreach (($d['links'] ?? []) as $l) { if (($l['rel'] ?? '') === 'next' && !empty($l['href'])) $url = (string)$l['href']; }
        }
        // One-time backfill: the files sent + PayPal's decision for disputes stored before that was kept.
        $bf = db()->prepare("SELECT dispute_id FROM paypal_disputes WHERE company_id=? AND (COALESCE(evidence_checked,'')='' OR evidence_json IS NULL) AND COALESCE(evidence_checked,'')<>'unavailable' ORDER BY opened_at DESC LIMIT " . max(0, min(15, $maxDetail - $details)));
        $bf->execute([$cid]);
        foreach ($bf->fetchAll(PDO::FETCH_COLUMN) as $bdid) {
            [$s3, $full] = pp_api($cfg, $tok, 'GET', '/v1/customer/disputes/' . rawurlencode((string)$bdid));
            if ($s3 === 200 && $full) pp_dispute_evidence_save($cid, (string)$bdid, $full);
            elseif ($s3 === 404) db()->prepare("UPDATE paypal_disputes SET evidence_checked='unavailable' WHERE company_id=? AND dispute_id=?")->execute([$cid, (string)$bdid]);
        }
        // Cases older than PayPal's 6-month dispute list (up to 12 months back), found through the money PayPal held.
        try { $rep['history'] = cb_history_step($company, $cfg, $tok, 12); } catch (\Throwable $e) { error_log('[farepay cb history] ' . $cid . ': ' . $e->getMessage()); }
        if ($complete) {
            setting_set($cid, 'ppd_sync_cursor', $started);
            if ($baseline) setting_set($cid, 'ppd_baseline_done', '1');
        }
        $rep['complete'] = $complete;
        setting_set($cid, 'ppd_sync_error', '');
        if (time() - (int)(json_decode((string)setting_get($cid, 'ppd_webhook_check', ''), true)['ts'] ?? 0) >= PP_WEBHOOK_CHECK_INTERVAL) pp_webhook_check($company, $cfg, $tok);
    } catch (\Throwable $e) {
        setting_set($cid, 'ppd_sync_error', gmdate('c') . ' ' . $e->getMessage());
        $rep['error'] = $e->getMessage();
    }
    setting_set($cid, 'ppd_sync_last', (string)time());
    setting_set($cid, 'ppd_sync_report', (string)json_encode(['at' => gmdate('c')] + $rep));
    return $rep;
}

/* ---------- webhook health: is this company's PayPal webhook pointed at us? ---------- */
function pp_webhook_check(array $company, ?array $cfg = null, ?string $tok = null): array {
    $cid = (int)$company['id'];
    $exp = pp_webhook_expected_url($company);
    $res = ['ts' => time(), 'state' => 'error', 'msg' => '', 'urls' => [], 'expected' => $exp];
    try {
        $cfg = $cfg ?? paypal_cfg($cid);
        $tok = $tok ?? paypal_token($cfg);
        [$st, $d] = pp_api($cfg, $tok, 'GET', '/v1/notifications/webhooks');
        if ($st !== 200) throw new RuntimeException(pp_api_error($st, $d));
        $saved = array_values(array_filter([trim((string)$cfg['webhook_id'])]));
        $hooks = $d['webhooks'] ?? [];
        $good = null; $ours = null; $sharedUrl = '';
        $unique = pp_webhook_must_be_unique($company);
        foreach ($hooks as $w) {
            $u = (string)($w['url'] ?? '');
            $res['urls'][] = $u;
            $path = rtrim((string)(parse_url($u, PHP_URL_PATH) ?: ''), '/');
            $hostOk = pp_host_norm((string)(parse_url($u, PHP_URL_HOST) ?: '')) === pp_site_host();
            $pathOk = $path === '/webhook/paypal/' . $company['slug'] || (!$unique && $path === '/webhook/paypal');
            if ($unique && $hostOk && ($path === '/webhook/paypal' || pp_webhook_path_owner($path, $company))) $sharedUrl = $u;
            $ev = array_map(fn($e) => (string)($e['name'] ?? ''), $w['event_types'] ?? []);
            $evOk = in_array('*', $ev, true) || !array_diff(['CUSTOMER.DISPUTE.CREATED', 'CUSTOMER.DISPUTE.UPDATED', 'CUSTOMER.DISPUTE.RESOLVED'], $ev);
            if ($hostOk && $pathOk) { $ours = $w + ['_evok' => $evOk]; if ($evOk && in_array((string)$w['id'], $saved, true)) $good = $w; }
        }
        if ($good) { $res['state'] = 'ok'; $res['msg'] = 'Webhook points to ' . $good['url'] . ($unique ? ' (unique to this company)' : ''); }
        elseif ($unique && $sharedUrl !== '' && !$ours) { $res['state'] = 'shared'; $res['msg'] = 'Webhook uses a shared URL (' . $sharedUrl . '). This company needs its own: ' . $exp . ' - press Fix webhook'; }
        elseif ($ours && !$ours['_evok']) { $res['state'] = 'events'; $res['msg'] = 'Webhook is not subscribed to dispute events'; }
        elseif ($ours) { $res['state'] = 'id'; $res['msg'] = 'Webhook ID saved in ' . brand_name() . ' does not match PayPal (' . $ours['id'] . ') - notifications are rejected'; }
        elseif ($hooks) { $res['state'] = 'url'; $res['msg'] = 'Webhook points to ' . implode(', ', $res['urls']) . ' instead of ' . pp_site_host(); }
        else { $res['state'] = 'missing'; $res['msg'] = 'No webhook set up in this PayPal app'; }
    } catch (\Throwable $e) { $res['msg'] = $e->getMessage(); }
    setting_set($cid, 'ppd_webhook_check', (string)json_encode($res));
    return $res;
}
function pp_webhook_state(int $cid): array {
    $j = json_decode((string)setting_get($cid, 'ppd_webhook_check', ''), true);
    return is_array($j) ? $j : ['state' => 'unknown', 'msg' => 'Not checked yet', 'ts' => 0];
}

/* Point the company's PayPal webhook at this site (all events), and save its ID. */
function pp_webhook_fix(array $company): array {
    $cid = (int)$company['id'];
    if (PHP_SAPI !== 'cli' && pp_is_preview_host(pp_request_host())) return ['ok' => false, 'msg' => 'This is a preview copy - the webhook stays on your live site. Use Fix webhook from the live domain.'];
    $cfg = paypal_cfg($cid);
    if ($cfg['client_id'] === '' || $cfg['secret'] === '') return ['ok' => false, 'msg' => 'PayPal is not connected for this company'];
    $exp = pp_webhook_expected_url($company);
    try {
        $tok = paypal_token($cfg);
        [$st, $d] = pp_api($cfg, $tok, 'GET', '/v1/notifications/webhooks');
        if ($st !== 200) return ['ok' => false, 'msg' => pp_api_error($st, $d)];
        $pick = null;
        foreach (($d['webhooks'] ?? []) as $w) { if ((string)$w['url'] === $exp) $pick = $w; }
        // A new company never takes over a webhook another company relies on (shared PayPal app or another company's URL):
        // it gets its own webhook instead.
        $mayReuse = function (array $w) use ($company, $cfg): bool {
            if (!pp_webhook_must_be_unique($company)) return true;
            $path = rtrim((string)(parse_url((string)$w['url'], PHP_URL_PATH) ?: ''), '/');
            if (pp_webhook_path_owner($path, $company)) return false;
            return !($path === '/webhook/paypal' && pp_app_shared_with($company, $cfg));
        };
        if (!$pick) foreach (($d['webhooks'] ?? []) as $w) { if ((string)$w['id'] === $cfg['webhook_id'] && $mayReuse($w)) $pick = $w; }
        if (!$pick) foreach (($d['webhooks'] ?? []) as $w) { if (str_starts_with((string)(parse_url((string)$w['url'], PHP_URL_PATH) ?: ''), '/webhook/paypal') && $mayReuse($w)) { $pick = $w; break; } }
        if ($pick) {
            $evs = array_map(fn($e) => (string)($e['name'] ?? ''), $pick['event_types'] ?? []);
            if ((string)$pick['url'] !== $exp || $evs !== ['*']) {
                [$s2, $r2] = pp_api($cfg, $tok, 'PATCH', '/v1/notifications/webhooks/' . rawurlencode((string)$pick['id']), (string)json_encode([
                    ['op' => 'replace', 'path' => '/url', 'value' => $exp],
                    ['op' => 'replace', 'path' => '/event_types', 'value' => [['name' => '*']]],
                ]));
                if ($s2 !== 200 && (string)($r2['name'] ?? '') !== 'WEBHOOK_PATCH_REQUEST_NO_CHANGE') return ['ok' => false, 'msg' => pp_api_error($s2, $r2)];
            }
            $id = (string)$pick['id'];
        } else {
            [$s2, $r2] = pp_api($cfg, $tok, 'POST', '/v1/notifications/webhooks', (string)json_encode(['url' => $exp, 'event_types' => [['name' => '*']]]));
            if ($s2 !== 201 && $s2 !== 200) return ['ok' => false, 'msg' => pp_api_error($s2, $r2)];
            $id = (string)($r2['id'] ?? '');
        }
        if ($id !== '') setting_set($cid, 'paypal_webhook_id_' . $cfg['mode'], $id);
        $chk = pp_webhook_check($company);
        return ['ok' => $chk['state'] === 'ok', 'msg' => $chk['state'] === 'ok' ? 'PayPal webhook now points to ' . $exp . ' (ID ' . $id . ' saved)' : $chk['msg'], 'id' => $id];
    } catch (\Throwable $e) { return ['ok' => false, 'msg' => $e->getMessage()]; }
}

/* Resolve the company of a PayPal webhook sent to the shared URL (no slug) when the sale is unknown. */
function pp_webhook_resolve_company(array $resource, string $raw, array $headers): ?array {
    $mid = '';
    foreach (($resource['disputed_transactions'] ?? []) as $t) { $mid = trim((string)($t['seller']['merchant_id'] ?? '')); if ($mid !== '') break; }
    if ($mid !== '') {
        $st = db()->prepare("SELECT company_id FROM settings WHERE skey='paypal_merchant_id' AND svalue=? AND company_id>0 LIMIT 1");
        $st->execute([$mid]);
        $c = (int)($st->fetchColumn() ?: 0);
        if ($c && ($co = company_by_id($c))) return $co;
    }
    foreach (pp_dispute_companies() as $c) {
        if (trim((string)paypal_cfg((int)$c['id'])['webhook_id']) === '') continue;
        if (paypal_verify_webhook((int)$c['id'], $raw, $headers)) { $GLOBALS['__pl_pp_verified'] = (int)$c['id']; return $c; }
    }
    return null;
}

/* ---------- admin UI pieces ---------- */
function pp_monitor_chip(array $c): string {
    $cid = (int)$c['id'];
    $last = (int)setting_get($cid, 'ppd_sync_last', '0');
    $err = trim((string)setting_get($cid, 'ppd_sync_error', ''));
    $wh = pp_webhook_state($cid);
    $whOk = ($wh['state'] ?? '') === 'ok';
    $ago = $last > 0 ? max(0, (int)round((time() - $last) / 60)) . ' min ago' : 'not yet';
    $cls = $err !== '' ? 'bg-rose-50 text-rose-700 border-rose-200' : ($whOk ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200');
    $o = '<div class="rounded-xl border px-3 py-2 text-[11px] ' . $cls . '" data-testid="pp-monitor-' . $cid . '">';
    $o .= '<div class="font-bold">' . h($c['name']) . '</div>';
    $o .= '<div>' . ($err !== '' ? '&#10007; ' . h(mb_substr(preg_replace('/^\S+\s/', '', $err), 0, 120)) : ($last > 0 ? '&#10003; PayPal checked ' . h($ago) : '&#8987; PayPal not checked yet - press "Check PayPal now"')) . '</div>';
    $o .= '<div data-testid="pp-webhook-state-' . $cid . '">' . ($whOk ? '&#10003; Webhook live' : '&#9888; ' . h(mb_substr((string)($wh['msg'] ?? ''), 0, 140))) . '</div>';
    if (!$whOk && ($wh['state'] ?? '') !== 'unknown') {
        $o .= '<form method="post" action="/admin/company/' . $cid . '/gateway/paypal/webhook-fix" class="mt-1">' . csrf_field() . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? '/admin/chargebacks') . '"><button class="underline font-semibold" data-testid="pp-webhook-fix-' . $cid . '">Fix webhook</button></form>';
    }
    return $o . '</div>';
}
function pp_monitor_panel(?int $onlyCid = null): string {
    $cos = array_values(array_filter(pp_dispute_companies(), fn($c) => $onlyCid === null || (int)$c['id'] === $onlyCid));
    if (!$cos) return '';
    $back = h($_SERVER['REQUEST_URI'] ?? '/admin/chargebacks');
    $o = '<div class="rounded-xl border border-slate-200 bg-white px-4 py-3 mb-5 text-xs text-slate-600" data-testid="pp-monitor">';
    $o .= '<div class="flex items-start justify-between gap-3 flex-wrap"><div><b>PayPal chargeback monitor:</b> every company\'s PayPal disputes are checked every 10 minutes (plus instant webhooks), matched to the sale and alerted by phone and email to you and the company.</div>';
    $o .= '<form method="post" action="/admin/chargebacks/sync">' . csrf_field() . '<input type="hidden" name="back" value="' . $back . '">' . ($onlyCid !== null ? '<input type="hidden" name="cid" value="' . $onlyCid . '">' : '') . '<button class="rounded-lg bg-slate-800 text-white px-3 py-1.5 font-semibold hover:bg-slate-700" data-testid="pp-sync-now-btn">Check PayPal now</button></form></div>';
    $o .= '<div class="mt-2 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">';
    foreach ($cos as $c) $o .= pp_monitor_chip($c);
    return $o . '</div></div>';
}

/* Disputes on PayPal payments that were not made through FARE PAY (listed separately). */
function pp_unmatched_list_html(?int $onlyCid = null): string {
    $sql = "SELECT d.*, c.name AS company_name FROM paypal_disputes d JOIN companies c ON c.id=d.company_id WHERE COALESCE(d.order_uid,'')=''";
    if ($onlyCid !== null) $sql .= ' AND d.company_id=' . (int)$onlyCid;
    $rows = db()->query($sql . ' ORDER BY d.opened_at DESC')->fetchAll();
    if (!$rows) return '';
    $all = isset($_GET['ppd']) && $_GET['ppd'] === 'all';
    $open = 0; $sum = 0.0;
    foreach ($rows as $r) { if ((string)$r['status'] !== 'RESOLVED') { $open++; $sum += (float)$r['amount']; } }
    $o = '<div class="mt-8" data-testid="pp-unmatched"><style>#pp-unmatched-table tr:target{background:#fff1f2;box-shadow:inset 4px 0 0 #e11d48}#pp-unmatched-table tr{scroll-margin-top:150px}</style>';
    $o .= '<h2 class="text-sm font-extrabold text-slate-800">' . ($onlyCid !== null ? '2. ' : '') . 'Chargebacks on direct PayPal payments <span class="font-semibold text-slate-400">(not paid through ' . brand_name() . ')</span> <span class="ml-1 text-[11px] font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-700" data-testid="pp-unmatched-open-count">' . $open . ' open &middot; ' . h(money($sum)) . '</span></h2>';
    $o .= '<p class="text-xs text-slate-400 mt-0.5 mb-3">The customer paid the company directly in PayPal, not through a ' . brand_name() . ' payment page, so these are <b>not</b> deducted from ' . brand_name() . ' revenue. Respond to them in PayPal (Resolution Center).</p>';
    $o .= '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-x-auto"><table class="w-full text-xs pl-cards" id="pp-unmatched-table"><thead class="bg-slate-50 text-slate-500 text-left"><tr>'
        . '<th class="px-3 py-2">Opened</th>' . ($onlyCid === null ? '<th class="px-3 py-2">Company</th>' : '') . '<th class="px-3 py-2">Buyer</th><th class="px-3 py-2 text-right">Amount</th><th class="px-3 py-2">Reason / stage</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Files sent to PayPal</th><th class="px-3 py-2">PayPal txn / dispute</th></tr></thead><tbody>';
    foreach (array_slice($rows, 0, $all ? 1000 : 15) as $r) {
        $st = (string)$r['status'];
        $oc = (string)$r['outcome'];
        $badge = $st === 'RESOLVED'
            ? (cb_result($r) === 'refunded' ? '<span class="font-bold text-slate-600">Refunded</span>' : ($oc === 'won' ? '<span class="font-bold text-emerald-700">&#10003; Won</span>' : ($oc === 'lost' ? '<span class="font-bold text-rose-700">&#10007; Lost</span>' : '<span class="text-slate-500">Resolved</span>'))) . ((string)($r['outcome_reason'] ?? '') !== '' ? '<div class="text-[10px] text-slate-400">' . h(cb_decision_label((string)$r['outcome_reason'])) . '</div>' : '')
            : '<span class="font-bold text-rose-600">' . h(ucwords(strtolower(str_replace('_', ' ', $st)))) . '</span>' . (!empty($r['due']) && strtotime((string)$r['due']) ? '<div class="text-[10px] text-rose-500">respond by ' . h(date('M j', strtotime((string)$r['due']))) . '</div>' : '');
        $o .= '<tr class="border-t border-slate-100" id="ppd-' . h($r['dispute_id']) . '" data-testid="pp-unmatched-row-' . h($r['dispute_id']) . '">'
            . '<td class="px-3 py-2 whitespace-nowrap">' . h(date('M j, Y', strtotime((string)$r['opened_at']) ?: time())) . '</td>'
            . ($onlyCid === null ? '<td class="px-3 py-2"><a class="font-semibold text-brand-600 hover:underline" href="/admin/company/' . (int)$r['company_id'] . '/chargebacks">' . h($r['company_name']) . '</a></td>' : '')
            . '<td class="px-3 py-2 pl-full">' . h((string)$r['buyer_name'] ?: '-') . '</td>'
            . '<td class="px-3 py-2 text-right font-bold text-slate-800 pl-amt">' . h(money((float)$r['amount'], (string)($r['currency'] ?: 'USD'))) . '</td>'
            . '<td class="px-3 py-2">' . h(ucwords(strtolower(str_replace('_', ' ', (string)$r['reason'])))) . '<div class="text-[10px] text-slate-400">' . h(ucwords(strtolower(str_replace('_', ' ', (string)$r['stage'])))) . '</div></td>'
            . '<td class="px-3 py-2">' . $badge . '</td>'
            . '<td class="px-3 py-2 pl-full" data-testid="pp-unmatched-files-' . h($r['dispute_id']) . '">' . (($ev = json_decode((string)($r['evidence_json'] ?? ''), true)) ? cb_sent_files_html((int)$r['company_id'], (string)$r['dispute_id'], $ev, true, 'ppu-' . preg_replace('/[^A-Za-z0-9_-]/', '-', (string)$r['dispute_id'])) : '<span class="text-[10px] text-slate-400">' . ($r['evidence_json'] === null ? 'Reading&hellip;' : 'Nothing sent') . '</span>') . '</td>'
            . '<td class="px-3 py-2 font-mono text-[10px] text-slate-500 pl-full">' . h((string)$r['txn_ids']) . '<div>' . h($r['dispute_id']) . '</div></td></tr>';
    }
    $o .= '</tbody></table></div>';
    if (!$all && count($rows) > 15) {
        $q = $_GET; $q['ppd'] = 'all';
        $o .= '<a href="?' . h(http_build_query($q)) . '#pp-unmatched" class="inline-block mt-2 text-xs font-semibold text-brand-600 hover:underline" data-testid="pp-unmatched-show-all">Show all ' . count($rows) . ' &rarr;</a>';
    }
    return $o . '</div>';
}
