<?php
declare(strict_types=1);

/**
 * Chargeback alert protection (Chargebacks911 / Pinpoint Payments).
 * The providers receive Ethoca / Verifi (CDRN, RDR) pre-chargeback alerts, refund the sale straight in
 * the gateway and notify the merchant. FARE PAY pulls them from the Chargebacks911 API (lib/cb911.php) and/or
 * reads the alert e-mails from the company inbox, matches the sale and records the alert with the provider's
 * per-alert fee. Only refunds the provider made because of an alert are "auto-refunds"; refunds made by hand
 * (in FARE PAY or straight in PayPal / a gateway) stay normal refunds and are never listed here.
 * One phone alert + one e-mail per alert / refund. Fees are shown separately - they never change revenue.
 */

const CBA_PROVIDERS = [
    'cb911'    => ['name' => 'Chargebacks911', 'senders' => 'chargebacks911.com', 'fee' => 35.0],
    'pinpoint' => ['name' => 'Pinpoint Payments', 'senders' => 'pinpointpayments.com', 'fee' => 30.0],
];
const CBA_KINDS = ['refund' => 'Auto-refunded', 'alert' => 'Alert received'];

function cba_provider_name(string $p): string { return CBA_PROVIDERS[$p]['name'] ?? ''; }

function cba_cfg(int $cid, string $p): array {
    $d = CBA_PROVIDERS[$p];
    $senders = array_values(array_filter(array_map(fn($s) => strtolower(trim($s)), preg_split('/[\s,;]+/', (string)setting_get($cid, 'cba_' . $p . '_senders', $d['senders'])) ?: [])));
    return [
        'on' => (string)setting_get($cid, 'cba_' . $p . '_on', '0') === '1',
        'fee' => round((float)setting_get($cid, 'cba_' . $p . '_fee', (string)$d['fee']), 2),
        'senders' => $senders ?: [$d['senders']],
    ];
}

/* Provider that sent this e-mail ('' = not one of them). */
function cba_provider_for_sender(int $cid, string $fromEmail, string $fromName): string {
    $f = strtolower($fromEmail . ' ' . $fromName);
    foreach (array_keys(CBA_PROVIDERS) as $p) {
        foreach (cba_cfg($cid, $p)['senders'] as $s) if ($s !== '' && str_contains($f, $s)) return $p;
    }
    return '';
}

/* ---------- reading an alert e-mail ---------- */

function cba_email_text(string $html): string {
    $t = preg_replace('/<(br|\/p|\/div|\/tr|\/li|\/h\d)[^>]*>/i', "\n", $html);
    $t = html_entity_decode(strip_tags((string)$t), ENT_QUOTES, 'UTF-8');
    return trim((string)preg_replace("/[ \t]+/", ' ', (string)preg_replace("/\n\s*\n+/", "\n", $t)));
}

/* Alert e-mails talk about an alert / refund and carry a sale amount or transaction id;
 * provider newsletters, invoices and log-in mails do not. */
function cba_looks_like_alert(string $subject, string $text, array $p): bool {
    if (preg_match('/\b(invoice|statement|newsletter|webinar|welcome|password|verify your|log ?in|sign ?in|unsubscribe from)\b/i', $subject) === 1) return false;
    return preg_match('/\b(alert|ethoca|verifi|cdrn|rdr|dispute|chargeback|refund)/i', $subject . ' ' . $text) === 1
        && ($p['amounts'] || $p['txn_ids'] || $p['case_ref'] !== '');
}

function cba_parse_regex(string $t): array {
    $type = '';
    foreach (['/\bethoca\b/i' => 'Ethoca', '/\bRDR\b|rapid dispute/i' => 'Verifi RDR', '/\bCDRN\b/i' => 'Verifi CDRN', '/order insight/i' => 'Order Insight', '/\bverifi\b/i' => 'Verifi'] as $re => $name) {
        if (preg_match($re, $t) === 1) { $type = $name; break; }
    }
    $notRefunded = preg_match('/\b(not (?:been )?refunded|could not be refunded|unable to refund|refund (?:failed|declined|was declined))\b/i', $t) === 1;
    $already = preg_match('/\b(already (?:been )?refunded|previously refunded|refunded (?:before|prior to) the alert)\b/i', $t) === 1;
    $refunded = !$already && preg_match('/\b(auto[- ]?refund(?:ed)?|refund(?:ed)? (?:has been |was )?(?:issued|processed|completed|successful|approved)|(?:has|have) been refunded|was refunded|refund issued|credit issued|refunded in full)\b/i', $t) === 1;
    // Sale amount: prefer "transaction / refund / sale amount: $x"; never the alert fee.
    $amounts = [];
    if (preg_match_all('/(?:transaction|refund|refunded|sale|order|purchase|dispute|disputed|alert)\s*amount\s*:?\s*(?:USD|US\$|\$)?\s*([0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}|[0-9]+\.[0-9]{2})/i', $t, $m)) $amounts = $m[1];
    if (preg_match_all('/(?<!fee)(?<!fee )(?<!fee:)(?<!fee: )(?:USD|US\$|\$)\s*([0-9]{1,3}(?:,[0-9]{3})*\.[0-9]{2}|[0-9]+\.[0-9]{2})/i', $t, $m2)) $amounts = array_merge($amounts, $m2[1]);
    $amounts = array_values(array_unique(array_filter(array_map(fn($a) => round((float)str_replace(',', '', $a), 2), $amounts), fn($a) => $a > 0)));
    preg_match_all('/(?:ending(?:\s+in)?|last\s*4|last\s+four|x{4}|\*{4}|\x{2022}{4})\s*:?\s*(\d{4})\b/iu', $t, $lm);
    preg_match_all('/\b(\d{9,13}|[0-9A-Z]{17}|(?:pi|ch|re)_[A-Za-z0-9]{10,})\b/', $t, $tm);
    preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $t, $em);
    $emails = array_values(array_unique(array_filter(array_map('strtolower', $em[0] ?? []), fn($e) => cba_provider_for_sender(0, $e, '') === '' && !preg_match('/chargebacks911|pinpoint|ethoca|verifi|noreply|no-reply/i', $e))));
    $case = preg_match('/(?:alert|case|dispute|reference)\s*(?:id|#|number|no\.?)\s*:?\s*([A-Z0-9][A-Z0-9-]{3,40})/i', $t, $cm) ? $cm[1] : '';
    return [
        'type' => $type, 'event' => $refunded && !$notRefunded ? 'refund' : 'alert', 'event_sure' => $refunded || $notRefunded || $already, 'already' => $already,
        'amounts' => $amounts, 'currency' => preg_match('/\b(EUR|GBP|CAD|AUD)\b/', $t, $cu) ? $cu[1] : 'USD',
        'last4' => array_values(array_unique($lm[1] ?? [])), 'txn_ids' => array_values(array_unique($tm[1] ?? [])),
        'emails' => $emails, 'case_ref' => $case, 'customer' => '',
    ];
}

/* AI read of an alert e-mail whose layout the patterns could not fully read. */
function cba_parse_ai(string $subject, string $text): array {
    if (!ai_available()) return [];
    $sys = 'You read chargeback-alert notification e-mails sent by chargeback protection companies (Chargebacks911, Pinpoint Payments) about Ethoca, Verifi CDRN, Verifi RDR or Order Insight alerts. Reply with ONE JSON object only.';
    $prompt = "Return JSON with these keys (\"\" when not present):\n"
        . "is_alert (true if this e-mail is about a specific alert / dispute / refund of a sale, false for newsletters, invoices, onboarding), "
        . "alert_type (Ethoca | Verifi CDRN | Verifi RDR | Order Insight | Other), "
        . "event (refund = the provider refunded / credited the sale because of this alert; already_refunded = the merchant had already refunded it before the alert; alert = alert received / action needed / not refunded), "
        . "transaction_amount (number, the SALE amount, never the alert fee), currency (ISO), card_last4, transaction_id (gateway / processor transaction id), "
        . "alert_id (the provider's alert or case id), customer_email, customer_name, transaction_date (YYYY-MM-DD).\n\n"
        . "Subject: " . $subject . "\n\nE-mail:\n" . mb_substr($text, 0, 6000);
    $out = ai_generate($prompt, $sys, 0.0, 30);
    if (!preg_match('/\{.*\}/s', $out, $m)) return [];
    $j = json_decode($m[0], true);
    if (!is_array($j)) return [];
    $s = fn($k) => trim((string)($j[$k] ?? ''));
    return [
        'is_alert' => !isset($j['is_alert']) || filter_var($j['is_alert'], FILTER_VALIDATE_BOOLEAN),
        'type' => $s('alert_type') === 'Other' ? '' : $s('alert_type'),
        'event' => strtolower($s('event')) === 'refund' ? 'refund' : 'alert', 'already' => strtolower($s('event')) === 'already_refunded',
        'amount' => round((float)preg_replace('/[^0-9.]/', '', $s('transaction_amount')), 2),
        'currency' => preg_match('/^[A-Z]{3}$/', strtoupper($s('currency'))) ? strtoupper($s('currency')) : '',
        'last4' => preg_match('/^\d{4}$/', $s('card_last4')) ? $s('card_last4') : '',
        'txn' => $s('transaction_id'), 'case_ref' => mb_substr($s('alert_id'), 0, 60),
        'email' => filter_var($s('customer_email'), FILTER_VALIDATE_EMAIL) ? strtolower($s('customer_email')) : '',
        'customer' => mb_substr($s('customer_name'), 0, 120),
    ];
}

function cba_merge_ai(array $p, array $ai): array {
    if (!$ai) return $p;
    if ($ai['type'] !== '') $p['type'] = $ai['type'];
    $p['event'] = $ai['event']; $p['already'] = $ai['already']; $p['event_sure'] = true;
    if ($ai['amount'] > 0) array_unshift($p['amounts'], $ai['amount']);
    if ($ai['currency'] !== '') $p['currency'] = $ai['currency'];
    if ($ai['last4'] !== '') array_unshift($p['last4'], $ai['last4']);
    if ($ai['txn'] !== '') array_unshift($p['txn_ids'], $ai['txn']);
    if ($ai['email'] !== '') array_unshift($p['emails'], $ai['email']);
    if ($ai['case_ref'] !== '') $p['case_ref'] = $ai['case_ref'];
    if ($ai['customer'] !== '') $p['customer'] = $ai['customer'];
    $p['amounts'] = array_values(array_unique($p['amounts'])); $p['last4'] = array_values(array_unique($p['last4']));
    $p['txn_ids'] = array_values(array_unique($p['txn_ids'])); $p['emails'] = array_values(array_unique($p['emails']));
    return $p;
}

/* Find the sale an alert is about: [order|null, how it matched, strong match?]. */
function cba_match_order(int $cid, array $p): array {
    $sale = "status IN ('paid','disputed','refunded','partially_refunded')";
    if ($p['txn_ids']) {
        $ph = implode(',', array_fill(0, count($p['txn_ids']), '?'));
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND txn_id IN ($ph) ORDER BY id DESC LIMIT 1");
        $st->execute(array_merge([$cid], $p['txn_ids']));
        if ($o = $st->fetch()) return [$o, 'transaction id ' . $o['txn_id'], true];
    }
    foreach ($p['emails'] as $e) {
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND lower(customer_email)=? ORDER BY id DESC LIMIT 10");
        $st->execute([$cid, $e]);
        $rows = $st->fetchAll();
        foreach ($rows as $o) foreach ($p['amounts'] as $a) if (abs((float)$o['amount'] - $a) < 0.005) return [$o, 'customer e-mail + amount', true];
        if (count($rows) === 1) return [$rows[0], 'customer e-mail', true];
    }
    foreach ($p['amounts'] as $a) {
        if ($p['last4']) {
            $ph = implode(',', array_fill(0, count($p['last4']), '?'));
            $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND abs(amount-?)<0.005 AND card_last4 IN ($ph) ORDER BY id DESC LIMIT 1");
            $st->execute(array_merge([$cid, $a], $p['last4']));
            if ($o = $st->fetch()) return [$o, 'amount + card ending ' . $o['card_last4'], true];
        }
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND abs(amount-?)<0.005 AND created_at>=? ORDER BY id DESC LIMIT 2");
        $st->execute([$cid, $a, gmdate('c', time() - 180 * 86400)]);
        $rows = $st->fetchAll();
        if (count($rows) === 1) return [$rows[0], 'only sale of ' . money($a), false];
    }
    return [null, '', false];
}

/* One provider e-mail -> one alert row (or an update of the existing one). */
function cba_from_email(array $company, string $provider, array $it, array $msg, bool $notify): array {
    $cid = (int)$company['id'];
    $subject = (string)($it['subject'] ?? ($msg['subject'] ?? ''));
    $text = cba_email_text((string)($msg['content'] ?? ''));
    $p = cba_parse_regex($subject . "\n" . $text);
    [$o, $how, $strong] = cba_match_order($cid, $p);
    if (!$o || !$p['event_sure'] || $p['type'] === '') {
        $ai = cba_parse_ai($subject, $text);
        if ($ai && !$ai['is_alert']) return ['skipped' => 'not an alert e-mail'];
        $p = cba_merge_ai($p, $ai);
        if (!$o) [$o, $how, $strong] = cba_match_order($cid, $p);
    }
    if (!cba_looks_like_alert($subject, $text, $p)) return ['skipped' => 'not an alert e-mail'];
    $amount = $o ? (float)$o['amount'] : (float)($p['amounts'][0] ?? 0);
    $row = cba_upsert($company, [
        'provider' => $provider, 'kind' => $p['event'] === 'refund' ? 'refund' : 'alert', 'alert_type' => $p['type'],
        'order' => $o, 'strong' => $strong, 'match_note' => (!empty($p['already']) ? 'Already refunded before the alert - ' : '') . ($o ? 'Matched by ' . $how : 'Sale not found automatically'),
        'amount' => $amount, 'currency' => $o ? (string)$o['currency'] : $p['currency'], 'refund_amount' => $p['event'] === 'refund' ? $amount : null,
        'card_last4' => $o ? (string)($o['card_last4'] ?? '') : (string)($p['last4'][0] ?? ''),
        'customer' => $o ? (string)($o['customer_name'] ?? '') : $p['customer'], 'customer_email' => $o ? (string)($o['customer_email'] ?? '') : (string)($p['emails'][0] ?? ''),
        'case_ref' => $p['case_ref'], 'source' => 'email', 'mail_uid' => 'mail-' . (int)($it['uid'] ?? 0), 'subject' => mb_substr($subject, 0, 250),
        'detail' => mb_substr($text, 0, 600), 'received_at' => !empty($it['date']) ? gmdate('c', (int)$it['date']) : gmdate('c'),
    ], $notify);
    return ['id' => (int)$row['id'], 'kind' => (string)$row['kind'], 'matched' => $o !== null];
}

/* A refund reached FARE PAY from the gateway (webhook) that was not issued in FARE PAY. Refunds made by hand stay
 * normal refunds (never listed as alerts); if the sale already has a provider alert, just note the refund on it. */
function cba_gateway_refund(int $cid, array $order, string $gateway, string $refundId, float $amount): void {
    try {
        $st = db()->prepare('SELECT * FROM cb_alerts WHERE company_id=? AND order_uid=? ORDER BY id DESC LIMIT 1');
        $st->execute([$cid, (string)$order['uid']]);
        $r = $st->fetch();
        if (!$r || (string)($r['refund_txn'] ?? '') !== '') return;
        $note = $r['kind'] === 'refund' ? '' : ' - refunded by hand in ' . gateway_display_label($gateway);
        db()->prepare('UPDATE cb_alerts SET refund_txn=?, match_note=? WHERE id=?')->execute([$refundId, (string)$r['match_note'] . $note, (int)$r['id']]);
    } catch (\Throwable $e) { error_log('[farepay cba-refund] ' . $e->getMessage()); }
}

/* Insert a new alert row or merge into the existing one for the same sale / case. */
function cba_upsert(array $company, array $d, bool $notify): array {
    $cid = (int)$company['id'];
    $o = $d['order'];
    if ($d['mail_uid'] !== '') {
        $dup = db()->prepare('SELECT * FROM cb_alerts WHERE company_id=? AND mail_uid=? LIMIT 1');
        $dup->execute([$cid, $d['mail_uid']]);
        if ($r = $dup->fetch()) return $r;
    }
    $ex = null;
    if ($o) { $st = db()->prepare('SELECT * FROM cb_alerts WHERE company_id=? AND order_uid=? ORDER BY id DESC LIMIT 1'); $st->execute([$cid, (string)$o['uid']]); $ex = $st->fetch() ?: null; }
    if (!$ex && $d['case_ref'] !== '' && $d['provider'] !== '') { $st = db()->prepare('SELECT * FROM cb_alerts WHERE company_id=? AND provider=? AND case_ref=? ORDER BY id DESC LIMIT 1'); $st->execute([$cid, $d['provider'], $d['case_ref']]); $ex = $st->fetch() ?: null; }
    $fee = $d['provider'] !== '' ? cba_cfg($cid, $d['provider'])['fee'] : null;
    if (!$ex) {
        db()->prepare('INSERT INTO cb_alerts (company_id, provider, kind, alert_type, order_uid, gateway, amount, currency, refund_amount, refund_txn, card_last4, customer, customer_email, case_ref, fee, source, mail_uid, subject, detail, match_note, received_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $d['provider'], $d['kind'], $d['alert_type'], $o ? (string)$o['uid'] : null, $o ? (string)$o['gateway'] : null, $d['amount'], $d['currency'], $d['refund_amount'], $d['refund_txn'] ?? null,
                $d['card_last4'], $d['customer'], $d['customer_email'], $d['case_ref'], $fee, $d['source'], $d['mail_uid'] ?: null, $d['subject'], $d['detail'], $d['match_note'], $d['received_at'], gmdate('c')]);
        $row = cba_row((int)db()->lastInsertId());
        // Quiet imports (Validate / first sync) are known, not news: never alert on them later.
        if (!$notify) { db()->prepare('UPDATE cb_alerts SET notified_kind=? WHERE id=?')->execute([$d['kind'], (int)$row['id']]); $row['notified_kind'] = $d['kind']; }
    } else {
        $kind = $ex['kind'] === 'refund' || $d['kind'] === 'refund' ? 'refund' : 'alert';
        $prov = (string)($ex['provider'] ?: $d['provider']);
        $src = implode('+', array_unique(array_filter(array_merge(explode('+', (string)$ex['source']), [$d['source']]))));
        db()->prepare('UPDATE cb_alerts SET provider=?, kind=?, alert_type=COALESCE(NULLIF(alert_type,\'\'),?), refund_amount=COALESCE(refund_amount,?), refund_txn=COALESCE(NULLIF(refund_txn,\'\'),?), case_ref=COALESCE(NULLIF(case_ref,\'\'),?), fee=COALESCE(fee,?), source=?, subject=COALESCE(NULLIF(subject,\'\'),?), detail=COALESCE(NULLIF(detail,\'\'),?), mail_uid=COALESCE(mail_uid,?), seen_at=CASE WHEN kind<>? THEN NULL ELSE seen_at END WHERE id=?')
            ->execute([$prov, $kind, $d['alert_type'], $d['refund_amount'], $d['refund_txn'] ?? null, $d['case_ref'], $prov !== '' ? cba_cfg($cid, $prov)['fee'] : null, $src, $d['subject'], $d['detail'], $d['mail_uid'] ?: null, $kind, (int)$ex['id']]);
        $row = cba_row((int)$ex['id']);
    }
    // The provider refunded the sale: record the refund on the order too (strong matches only).
    if ($o && in_array($d['source'], ['email', 'api'], true) && $row['kind'] === 'refund' && $d['strong'] && in_array((string)$o['status'], ['paid', 'disputed', 'partially_refunded'], true) && function_exists('order_record_refund')) {
        order_record_refund($o, (float)$o['amount'] - (float)($o['refunded_amount'] ?? 0), 'alert-' . (int)$row['id']);
    }
    // One phone alert + one e-mail per alert, and once more only when an alert turns into a refund.
    if ($notify && ((string)($row['notified_kind'] ?? '') === '' || ($row['kind'] === 'refund' && $row['notified_kind'] === 'alert'))) cba_notify($company, $row);
    return $row;
}

function cba_row(int $id): array {
    $st = db()->prepare('SELECT * FROM cb_alerts WHERE id=?'); $st->execute([$id]);
    return $st->fetch() ?: [];
}

function cba_title(array $r): string {
    return ['refund' => 'Alert refund', 'alert' => 'Chargeback pre-alert'][(string)$r['kind']] ?? 'Chargeback pre-alert';
}

function cba_notify(array $company, array $r): void {
    $cid = (int)$company['id'];
    $amt = money((float)($r['refund_amount'] ?? 0) > 0 ? (float)$r['refund_amount'] : (float)$r['amount'], (string)($r['currency'] ?: 'USD'));
    $prov = cba_provider_name((string)$r['provider']);
    $who = trim((string)$r['customer']) ?: (trim((string)$r['customer_email']) ?: 'Customer');
    $via = $prov . ((string)$r['alert_type'] !== '' ? ' (' . $r['alert_type'] . ')' : '');
    $fee = $r['fee'] !== null && (float)$r['fee'] > 0 ? money((float)$r['fee']) : '';
    $link = '/admin/company/' . $cid . '/chargebacks?view=respond#cba-' . (int)$r['id'];
    $title = cba_title($r);
    try {
        if (push_subs_get() || !empty($GLOBALS['PL_PUSH_DRYRUN'])) push_send_all("\u{1F6E1}\u{FE0F} " . strtoupper($title) . " \u{00B7} " . $amt, (string)$company['name'] . " \u{00B7} " . $who . "\n" . ($r['kind'] === 'alert' ? 'Alert via ' : 'Refunded via ') . $via . ($fee !== '' ? " \u{00B7} fee " . $fee : ''), $link, 'cba-' . (int)$r['id'], 'chargeback');
    } catch (\Throwable $e) { error_log('[farepay cba-push] ' . $e->getMessage()); }
    try {
        $dry = !empty($GLOBALS['PL_MAIL_DRYRUN']); // self-tests only
        if ($dry || smtp_configured()) {
            $intro = $r['kind'] === 'refund' ? h($prov) . ' received a chargeback alert and <b>auto-refunded this sale</b> to the cardholder, so it will not become a chargeback.'
                : h($prov) . ' received a <b>chargeback pre-alert</b> on this sale.';
            $rows = ['Customer' => h($who) . ((string)$r['customer_email'] !== '' && strcasecmp((string)$r['customer_email'], $who) !== 0 ? ' &lt;' . h((string)$r['customer_email']) . '&gt;' : ''), 'Amount' => h($amt),
                'Provider' => h($prov !== '' ? $prov : '-'), 'Alert type' => h((string)$r['alert_type'] ?: '-'), 'Gateway' => h(gateway_display_label((string)$r['gateway'])) . ((string)$r['refund_txn'] !== '' ? ' &middot; refund ' . h((string)$r['refund_txn']) : ''),
                'Provider fee' => h($fee !== '' ? $fee : '-'), 'Matched' => h((string)$r['match_note'])];
            $body = brand_email($company, brand_email_rows($company, $rows) . '<p style="margin-top:14px"><a href="' . h(rtrim(base_url(), '/') . $link) . '" style="color:#4f46e5;font-weight:bold">Open it in ' . brand_name() . ' &rarr;</a></p>',
                ['kicker' => 'Chargeback protection', 'title' => $title, 'accent' => $r['kind'] === 'alert' ? '#d97706' : '#4f46e5', 'hero' => h($amt), 'heroLabel' => CBA_KINDS[(string)$r['kind']] ?? '', 'intro' => $intro, 'preheader' => $title . ' - ' . $company['name'] . ' - ' . $amt]);
            $subject = $title . ' - ' . $company['name'] . ' - ' . $amt . ' [cba-' . (int)$r['id'] . ']';
            $recips = [];
            $co = trim((string)($company['email'] ?? ''));
            if (filter_var($co, FILTER_VALIDATE_EMAIL)) $recips[] = $co;
            $adm = admin_copy_email();
            if ($adm !== '' && !in_array(strtolower($adm), array_map('strtolower', $recips), true)) $recips[] = $adm;
            foreach ($recips as $to) {
                if ($dry) { $GLOBALS['PL_MAIL_LOG'][] = ['to' => $to, 'subject' => $subject, 'body' => $body]; continue; }
                mailer_enqueue($to, $company['name'] . ' Alerts', $subject, $body, [], (string)$company['name'], 'cba-' . (int)$r['id']);
            }
            if ($recips && !$dry) mail_queue_drain_deferred();
        }
    } catch (\Throwable $e) { error_log('[farepay cba-email] ' . $e->getMessage()); }
    db()->prepare('UPDATE cb_alerts SET notified_at=?, notified_kind=? WHERE id=?')->execute([gmdate('c'), (string)$r['kind'], (int)$r['id']]);
}

/* ---------- setup validation ---------- */

/* Check one provider for a company and import the alert e-mails already in the inbox (quietly). */
function cba_validate(array $company, string $p): array {
    $cid = (int)$company['id'];
    $c = cba_cfg($cid, $p);
    $name = cba_provider_name($p);
    $checks = [];
    $checks[] = ['Protection switched on', $c['on'] ? 'pass' : 'fail', $c['on'] ? $name . ' alerts are tracked for this company.' : 'Tick "Protection active" and save.'];
    $checks[] = ['Fee per alert', $c['fee'] > 0 ? 'pass' : 'warn', $c['fee'] > 0 ? money($c['fee']) . ' is recorded on every new alert (editable per alert).' : 'No fee set - alerts will show $0.00.'];
    $imported = 0;
    $api = false;
    if ($p === 'cb911') {
        if (!cb911_configured($cid)) {
            $checks[] = ['Chargebacks911 API', 'warn', 'No API login yet. Ask your Chargebacks911 account manager for the API (v2) username and password - ' . brand_name() . ' then pulls every alert and its outcome directly. Until then their alert e-mails are read.'];
        } else {
            try {
                $client = cb911_client_id($cid);
                $r = $c['on'] ? cb911_sync_company($company, 90, false) : ['alerts' => 0];
                $imported += (int)$r['alerts'];
                $api = true;
                $checks[] = ['Chargebacks911 API', 'pass', 'Connected (client #' . $client . (($n = (string)setting_get($cid, 'cba_cb911_client_name', '')) !== '' ? ' ' . $n : '') . '). ' . (int)$r['alerts'] . ' alert(s) from the last 90 days on the list; new alerts and outcomes are pulled every 10 minutes on your live site.'];
            } catch (\Throwable $e) {
                $checks[] = ['Chargebacks911 API', 'fail', $e->getMessage()];
            }
        }
    }
    if (!company_imap_configured($cid)) {
        $checks[] = ['Company inbox connected', $api ? 'warn' : 'fail', $api ? 'No mailbox connected - not needed while the API is connected (e-mails are only a backup).' : 'Connect this company\'s mailbox (Overview tab) - ' . $name . ' sends its alert and refund e-mails there.'];
    } else {
        try {
            $cl = $GLOBALS['PL_IMAP_MOCK'] ?? imap_connect_for_company($cid, 12);
            $inbox = (string)setting_get($cid, 'imap_user', '');
            $checks[] = ['Company inbox connected', 'pass', 'Signed in to ' . $inbox . '. Alert e-mails are read automatically every 10 minutes (on your live site).'];
            $found = [];
            foreach ($c['senders'] as $s) foreach ($cl->listFrom($s, 40) as $it) $found[(int)$it['uid']] = $it;
            krsort($found);
            if (!$found) {
                $checks[] = ['Alert e-mails from ' . implode(', ', $c['senders']), $api ? 'pass' : 'warn', $api ? 'None in the inbox - fine, alerts come through the API.' : 'None in the inbox yet. Ask ' . $name . ' to send alert / refund notifications to ' . $inbox . ' and tell you the address they send from (add it above).'];
            } else {
                foreach (array_slice($found, 0, 15, true) as $it) {
                    if (!$c['on']) break;
                    $r = cba_from_email($company, $p, $it, $cl->fetchMessage((int)$it['seq'], 'INBOX', false), false);
                    if (!empty($r['id'])) $imported++;
                }
                $last = reset($found);
                $checks[] = ['Alert e-mails from ' . implode(', ', $c['senders']), 'pass', count($found) . ' found - latest "' . mb_substr((string)$last['subject'], 0, 80) . '" (' . date('M j, Y', (int)$last['date']) . '). ' . $imported . ' alert(s) on the list.'];
            }
            $cl->close();
        } catch (\Throwable $e) {
            $checks[] = ['Company inbox connected', 'fail', 'Could not sign in to the mailbox: ' . $e->getMessage()];
        }
    }
    $ok = !array_filter($checks, fn($x) => $x[1] === 'fail');
    setting_set($cid, 'cba_' . $p . '_check', json_encode(['at' => gmdate('c'), 'ok' => $ok, 'checks' => $checks, 'imported' => $imported]));
    return ['ok' => $ok, 'checks' => $checks, 'imported' => $imported];
}

/* ---------- listing ---------- */

function cba_rows(?int $cid, array $f = []): array {
    $w = ['1=1']; $a = [];
    if ($cid) { $w[] = 'a.company_id=?'; $a[] = $cid; }
    if (!empty($f['company'])) { $w[] = 'a.company_id=?'; $a[] = (int)$f['company']; }
    if (($f['provider'] ?? '') !== '') { $w[] = 'a.provider=?'; $a[] = $f['provider']; }
    if (($f['kind'] ?? '') !== '') { $w[] = 'a.kind=?'; $a[] = $f['kind']; }
    $st = db()->prepare('SELECT a.*, c.name AS company_name, c.slug AS company_slug, o.status AS order_status, o.txn_id AS order_txn FROM cb_alerts a JOIN companies c ON c.id=a.company_id LEFT JOIN orders o ON o.uid=a.order_uid AND o.company_id=a.company_id WHERE ' . implode(' AND ', $w) . ' ORDER BY COALESCE(a.received_at, a.created_at) DESC, a.id DESC');
    $st->execute($a);
    return $st->fetchAll();
}

function cba_totals(array $rows): array {
    $m = gmdate('Y-m');
    $t = ['n' => 0, 'm_n' => 0, 'refunded' => 0.0, 'm_refunded' => 0.0, 'fees' => 0.0, 'm_fees' => 0.0, 'new' => 0, 'by' => []];
    foreach ($rows as $r) {
        $inM = substr((string)($r['received_at'] ?: $r['created_at']), 0, 7) === $m;
        $ref = $r['kind'] === 'alert' ? 0.0 : (float)($r['refund_amount'] ?? $r['amount']);
        $fee = (float)($r['fee'] ?? 0);
        $t['n']++; $t['refunded'] += $ref; $t['fees'] += $fee;
        if ($inM) { $t['m_n']++; $t['m_refunded'] += $ref; $t['m_fees'] += $fee; }
        if (empty($r['seen_at'])) $t['new']++;
        $p = (string)$r['provider'];
        $t['by'][$p] = ['n' => ($t['by'][$p]['n'] ?? 0) + 1, 'fees' => ($t['by'][$p]['fees'] ?? 0) + $fee, 'refunded' => ($t['by'][$p]['refunded'] ?? 0) + $ref];
    }
    return $t;
}

function cba_new_count(): int {
    try { return (int)db()->query("SELECT COUNT(*) FROM cb_alerts WHERE COALESCE(seen_at,'')=''")->fetchColumn(); } catch (\Throwable $e) { return 0; }
}

/* order uid => provider name for sales a provider auto-refunded (badge on transaction lists). */
function cba_auto_refunded(string $uid): string {
    static $map = null;
    if ($map === null) {
        $map = [];
        try { foreach (db()->query("SELECT order_uid, provider FROM cb_alerts WHERE kind='refund' AND COALESCE(order_uid,'')<>''")->fetchAll() as $r) $map[(string)$r['order_uid']] = cba_provider_name((string)$r['provider']); }
        catch (\Throwable $e) {}
    }
    return $map[$uid] ?? '';
}
