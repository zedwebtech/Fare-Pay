<?php
declare(strict_types=1);

/* ---------- Automatic post-payment completion ----------
 * Once an order is PAID the customer does nothing: the signature is adopted from
 * their name, the authorization/terms are recorded with IP + device + time, a
 * star rating is assigned by rotation, an AI feedback letter is written and
 * saved exactly like a customer submission, and every copy goes to the admin. */

/* Orders created before the automation went live are never touched. */
function auto_feedback_since(): string {
    $s = (string)global_get('auto_feedback_since', '');
    if ($s === '') { $s = gmdate('c'); global_set('auto_feedback_since', $s); }
    return $s;
}

/* Star rotation: 5,5,5,4,4,4,4 then repeat (global, continues across days). */
function auto_rating_for(int $seq): int { return ($seq % 7) < 3 ? 5 : 4; }

/* Seconds a payment request may spend on the AI letter inline (default 20). Webhooks and
 * gateway callbacks set 0 so the gateway is answered instantly - the background heal then
 * writes the letter right after. Call with no argument to read the current budget. */
function inline_ai_budget(?int $set = null): int {
    static $budget = 20;
    if ($set !== null) $budget = max(0, $set);
    return $budget;
}

/* Service names for the review: the order's own line items (match the invoice), else by price. */
function order_service_names(array $company, array $order, array $link): array {
    $items = json_decode((string)($order['items_json'] ?? ''), true) ?: [];
    $svc = array_values(array_filter(array_map(fn($it) => trim((string)($it['name'] ?? '')), $items)));
    if (!$svc) {
        $fallback = niche_is_booking(company_niche($company)) ? [['name' => (string)($link['title'] ?? 'the booking')]] : services_line_items((string)($company['services'] ?? ''), (float)$order['amount'], (string)($link['title'] ?? 'the service'));
        $svc = array_values(array_filter(array_map(fn($it) => trim((string)($it['name'] ?? '')), $fallback)));
    }
    return $svc ?: [(string)($link['title'] ?? 'the service')];
}

/* Record the signed authorization on an order: signature adopted from the customer's
 * name, the full terms text + version and the accepted timestamp, on top of the buyer's
 * device/IP context. The context captured at CHECKOUT (always the customer's browser) is
 * preferred; $ctx is the fallback for orders created before checkout capture existed.
 * Returns true when something new was recorded. */
function order_adopt_signature(array &$order, array $ctx = []): bool {
    $sig = trim((string)($order['feedback_signature'] ?? ''));
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $name = trim((string)($order['customer_name'] ?? ''));
    if (!empty($meta['terms_accepted']) && trim((string)($meta['terms_text'] ?? '')) !== '' && ($sig !== '' || $name === '')) return false;
    if (!$meta) $meta = (json_decode((string)($order['checkout_ctx'] ?? ''), true) ?: []) ?: $ctx;
    if ($sig === '') $sig = $name;
    $meta['time'] = gmdate('Y-m-d H:i:s') . ' UTC';
    $meta['terms_accepted'] = true;
    if (empty($meta['terms_accepted_at'])) $meta['terms_accepted_at'] = gmdate('c');
    $meta['terms_text'] = feedback_terms_text_for_order($order, $sig);
    $meta['terms_version'] = terms_version_of((string)$meta['terms_text']);
    $meta['auto_signed'] = true;
    $json = json_encode($meta);
    db()->prepare('UPDATE orders SET feedback_meta=?, feedback_signature=? WHERE uid=?')->execute([$json, $sig, (string)$order['uid']]);
    $order['feedback_meta'] = $json;
    $order['feedback_signature'] = $sig;
    return true;
}

/* Sign + rate + write the feedback for a paid order (idempotent). Updates $order in
 * place. $aiTimeout = seconds allowed for the AI call (0 = sign only, leave the letter
 * to the background heal). Returns ['signed'=>bool (consent just added),
 * 'feedback'=>bool (review text ready), 'rating'=>int]. */
function auto_complete_feedback(array $company, array &$order, array $link, int $aiTimeout = 60): array {
    $res = ['signed' => false, 'feedback' => false, 'rating' => 0];
    if (($order['status'] ?? '') !== 'paid') return $res;
    $res['signed'] = order_adopt_signature($order);
    $uid = (string)$order['uid'];

    $existing = trim((string)($order['feedback_text'] ?? ''));
    if (preg_match('/^\[(\d)\/5\]\s*(\S[\s\S]*)$/', $existing, $m)) {
        $res['rating'] = (int)$m[1]; $res['feedback'] = true;
        if ((int)($order['feedback_emailed'] ?? 0) !== 1) { db()->prepare('UPDATE orders SET feedback_emailed=1 WHERE uid=?')->execute([$uid]); $order['feedback_emailed'] = 1; }
        return $res;
    }
    if ((int)($order['feedback_emailed'] ?? 0) === 1 || $aiTimeout <= 0 || !ai_available()) return $res;

    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $meta['auto_feedback_attempts'] = (int)($meta['auto_feedback_attempts'] ?? 0) + 1;
    $seq = (int)global_get('auto_rating_seq', '0');
    $rating = auto_rating_for($seq);
    $text = '';
    try { $text = ai_generate_feedback($company, $order, $link, $rating, order_service_names($company, $order, $link), $aiTimeout); }
    catch (\Throwable $e) { error_log('[farepay auto-feedback] ' . $e->getMessage()); }
    if ($text === '') {
        db()->prepare('UPDATE orders SET feedback_meta=? WHERE uid=?')->execute([json_encode($meta), $uid]);
        $order['feedback_meta'] = json_encode($meta);
        error_log('[farepay auto-feedback] no text for ' . $uid . ' (attempt ' . $meta['auto_feedback_attempts'] . ')');
        return $res;
    }
    global_set('auto_rating_seq', (string)($seq + 1));
    $meta['auto_feedback'] = true;
    $meta['feedback_v2'] = true; // written by the unique-style writer
    $meta['rating'] = $rating;
    $meta['feedback_generated_at'] = gmdate('c');
    $store = '[' . $rating . '/5] ' . $text;
    db()->prepare('UPDATE orders SET feedback_text=?, feedback_meta=?, feedback_emailed=1 WHERE uid=?')->execute([$store, json_encode($meta), $uid]);
    $order['feedback_text'] = $store;
    $order['feedback_meta'] = json_encode($meta);
    $order['feedback_emailed'] = 1;
    $res['feedback'] = true; $res['rating'] = $rating;
    return $res;
}

/* Company + admin mailbox get the review itself (stars, letter, signature, IP context). */
function send_feedback_emails(array $company, array $order, array $link): void {
    $raw = trim((string)($order['feedback_text'] ?? ''));
    $rating = 5;
    if (preg_match('/^\[(\d)\/5\]\s*([\s\S]*)$/', $raw, $m)) { $rating = (int)$m[1]; $raw = trim($m[2]); }
    if ($raw === '') return;
    $ctx = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $html = feedback_email_html($company, $order, $link, $raw, $rating, array_slice(order_service_names($company, $order, $link), 0, 5), $ctx, (string)($order['feedback_signature'] ?? ''));
    $subject = order_thread_subject($company, $order);
    $thread = 'order-' . (string)$order['uid'];
    $sent = [];
    $coEmail = trim((string)($company['email'] ?? ''));
    if ($coEmail !== '' && filter_var($coEmail, FILTER_VALIDATE_EMAIL)) {
        mailer_enqueue($coEmail, (string)$company['name'], $subject, $html, [], '', $thread);
        $sent[] = strtolower($coEmail);
    }
    foreach (admin_notify_recipients() as $to) {
        if (in_array(strtolower($to), $sent, true)) continue;
        mailer_enqueue($to, '' . brand_name() . ' Admin', $subject, $html, [], '', $thread);
        $sent[] = strtolower($to);
    }
}

/* Recent paid orders whose documents went out but whose feedback is still missing
 * (AI unavailable at payment time). Window: since go-live, at most 48h back. */
function auto_feedback_window(): string {
    return max(auto_feedback_since(), gmdate('c', time() - 48 * 3600));
}
function auto_feedback_pending_count(): int {
    if (!ai_available()) return 0;
    $st = db()->prepare('SELECT COUNT(*) FROM orders WHERE status="paid" AND docs_emailed=1 AND feedback_emailed=0 AND created_at >= ?');
    $st->execute([auto_feedback_window()]);
    return (int)$st->fetchColumn();
}
function auto_feedback_heal(int $limit = 3): int {
    if (!ai_available()) return 0;
    $st = db()->prepare('SELECT uid, company_id FROM orders WHERE status="paid" AND docs_emailed=1 AND feedback_emailed=0 AND created_at >= ? ORDER BY id DESC LIMIT ' . max(1, min($limit, 10)));
    $st->execute([auto_feedback_window()]);
    $done = 0;
    foreach ($st->fetchAll() as $r) {
        if (!fulfil_lease_take((string)$r['uid'])) continue; // another run (checkout / cron) owns this order right now
        try {
            $company = company_by_id((int)$r['company_id']);
            $os = db()->prepare('SELECT * FROM orders WHERE uid=?'); $os->execute([(string)$r['uid']]);
            $order = $os->fetch();
            if (!$company || !$order || (int)($order['feedback_emailed'] ?? 0) === 1) continue;
            $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
            if ((int)($meta['auto_feedback_attempts'] ?? 0) >= 5) continue;
            $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $ls->execute([(int)$order['link_id']]);
            $link = $ls->fetch() ?: ['title' => 'Payment', 'description' => '', 'currency' => $order['currency']];
            $res = auto_complete_feedback($company, $order, $link, 60);
            if (!$res['feedback']) continue;
            send_feedback_emails($company, $order, $link);
            // Complete document set (now including the feedback letter) to company + admin.
            $invNo = (string)($order['invoice_no'] ?? '');
            $coEmail = trim((string)($company['email'] ?? ''));
            if ($coEmail !== '' && filter_var($coEmail, FILTER_VALIDATE_EMAIL)) {
                $atts = order_doc_attachments($company, $order, $link, $invNo, '');
                if ($atts) mailer_enqueue($coEmail, (string)$company['name'], order_thread_subject($company, $order),
                    brand_email($company, '<p style="margin:0">' . h((string)($order['customer_name'] ?: 'A customer')) . ' - the complete record is attached: receipt, invoice (signed authorization), dispute shield, IP report and customer feedback.</p>',
                        ['kicker' => 'Complete record', 'title' => (string)($order['customer_name'] ?: 'Customer'), 'hero' => h(money((float)$order['amount'], (string)$order['currency'])), 'heroLabel' => 'Amount paid']),
                    $atts, '', 'order-' . (string)$order['uid']);
            }
            send_admin_customer_copy($company, $order, $link, $invNo, '');
            $done++;
        } catch (\Throwable $e) { error_log('[farepay auto-feedback heal] ' . $e->getMessage()); }
        finally { fulfil_lease_release((string)$r['uid']); }
    }
    return $done;
}

function feedback_email_html(array $company, array $order, array $link, string $text, int $rating = 5, array $svc = [], array $ctx = [], string $signature = ''): string {
    $paras = '';
    foreach (preg_split('/\n{1,}/', trim($text)) as $p) {
        $p = trim($p);
        if ($p !== '') $paras .= '<p style="margin:0 0 12px;line-height:1.6">'.h($p).'</p>';
    }
    $stars = str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating);
    $svcTxt = niche_is_booking(company_niche($company)) ? order_items_summary(json_decode((string)($order['items_json'] ?? ''), true) ?: [], implode(', ', array_map('strval', $svc))) : ($svc ? implode(', ', array_map('strval', $svc)) : '');
    $bh = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $home = trim(trim(($bh['address1'] ?? '') . ' ' . ($bh['address2'] ?? '')) . ', ' . trim(($bh['city'] ?? '') . ' ' . ($bh['state'] ?? '') . ' ' . ($bh['zip'] ?? '') . ' ' . ($bh['country'] ?? '')), ', ');
    $phone = trim((string)($order['customer_phone'] ?? '')) ?: trim((string)($bh['phone'] ?? ''));

    // Customer context (device / location / IP) captured when feedback was submitted.
    $ctxHtml = '';
    if ($ctx) {
        $g = $ctx['geo'] ?? [];
        $loc = trim(implode(', ', array_filter([
            (string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')
        ])), ', ');
        $coords = (isset($g['lat'], $g['lon'])) ? ($g['lat'].', '.$g['lon']) : '';
        $flags = [];
        if (!empty($g['mobile']))  $flags[] = 'Mobile network';
        if (!empty($g['proxy']))   $flags[] = 'Proxy/VPN';
        if (!empty($g['hosting'])) $flags[] = 'Datacenter/Hosting';
        $rows = [
            ['Submitted at', (string)($ctx['time'] ?? '')],
            ['IP address',   (string)($ctx['ip'] ?? '')],
            ['Device',       (string)($ctx['device'] ?? '')],
            ['Operating system', (string)($ctx['os'] ?? '')],
            ['Browser',      (string)($ctx['browser'] ?? '')],
            ['Location',     $loc],
            ['Postal / ZIP', (string)($g['zip'] ?? '')],
            ['Coordinates',  $coords],
            ['Timezone',     (string)($g['timezone'] ?? '')],
            ['ISP',          (string)($g['isp'] ?? '')],
            ['Organisation', (string)($g['org'] ?? '')],
            ['Network (AS)', (string)($g['as'] ?? '')],
            ['Signals',      implode(', ', $flags)],
        ];
        $trs = '';
        foreach ($rows as $r) {
            if (trim((string)$r[1]) === '') continue;
            $trs .= '<tr><td style="color:#6b7280;padding:4px 0;vertical-align:top;width:42%">'.h($r[0]).'</td><td style="text-align:right;color:#1f2937;font-weight:600">'.h($r[1]).'</td></tr>';
        }
        $uaLine = trim((string)($ctx['user_agent'] ?? ''));
        $ctxHtml = brand_email_heading($company, 'Customer device & location') . '<table style="width:100%;font-size:13px">'.$trs.'</table>'
            . ($uaLine !== '' ? '<p style="margin:10px 0 0;font-size:11px;color:#94a3b8;word-break:break-all">User agent: '.h($uaLine).'</p>' : '')
            . '<p style="margin:8px 0 0;font-size:11px;color:#94a3b8">Location is an approximate estimate derived from the IP address and may not be exact.</p>';
    }

    $body = brand_email_rows($company, [
        'Customer' => h($order['customer_name'] ?: 'Customer'), 'Email' => h($order['customer_email'] ?: '-'), 'Phone number' => h($phone !== '' ? $phone : '-'),
        'Home address' => $home !== '' ? h($home) : null, niche_text(company_niche($company), 'reviewed_label') => h($svcTxt), 'Amount' => h(money((float)$order['amount'], $order['currency'])),
    ])
        . brand_email_heading($company, 'Feedback letter') . '<div style="color:#1f2937;font-size:14px">'.$paras.'</div>'
        . ($signature !== '' ? '<div style="margin-top:14px;border-top:1px dashed #cbd5e1;padding-top:10px"><span style="color:#6b7280;font-size:12px">Signed,</span>' . brand_email_signature($company, $signature) . '</div>' : '')
        . $ctxHtml;
    return brand_email($company, $body, ['kicker' => 'Customer feedback', 'title' => ($order['customer_name'] ?: 'Customer') . ' rated you ' . $rating . '/5',
        'hero' => '<span style="color:#f59e0b;letter-spacing:2px">' . $stars . '</span>', 'heroLabel' => $rating . ' out of 5 stars',
        'preheader' => ($order['customer_name'] ?: 'A customer') . ' left ' . $rating . '-star feedback for ' . $company['name']]);
}

/* ---------- Rewrite of letters written by the old template-like writer ----------
 * Every stored letter without meta.feedback_v2 is rewritten once in the unique style (same
 * rating, same services), its feedback PDFs re-rendered; nothing is re-emailed. Runs a few
 * at a time from the background job until none are left. */
function feedback_rewrite_pending_count(): int {
    return (int)db()->query("SELECT COUNT(*) FROM orders WHERE feedback_text IS NOT NULL AND feedback_text<>'' AND (feedback_meta IS NULL OR feedback_meta NOT LIKE '%\"feedback_v2\":true%')")->fetchColumn();
}
function feedback_rewrite_run(int $limit = 2, int $aiTimeout = 60, string $order = 'DESC'): int {
    if (!ai_available()) return 0;
    $rows = db()->query("SELECT * FROM orders WHERE feedback_text IS NOT NULL AND feedback_text<>'' AND (feedback_meta IS NULL OR feedback_meta NOT LIKE '%\"feedback_v2\":true%') ORDER BY id " . ($order === 'ASC' ? 'ASC' : 'DESC') . " LIMIT " . max(1, $limit))->fetchAll();
    $done = 0;
    foreach ($rows as $order) { if (feedback_rewrite_order($order, $aiTimeout)) $done++; }
    return $done;
}
/* Rewrite one stored letter (see above). True when a new letter was saved. */
function feedback_rewrite_order(array $order, int $aiTimeout = 60): bool {
    $uid = (string)$order['uid'];
    // Re-read: another worker may have finished this one meanwhile.
    $fresh = db()->prepare('SELECT feedback_meta FROM orders WHERE uid=?'); $fresh->execute([$uid]);
    if (strpos((string)$fresh->fetchColumn(), '"feedback_v2":true') !== false) return false;
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $meta['rewrite_attempts'] = (int)($meta['rewrite_attempts'] ?? 0) + 1;
    if ($meta['rewrite_attempts'] > 4) { // give up quietly, keep the old letter
        $meta['feedback_v2'] = true; $meta['feedback_v2_kept_old'] = true;
        db()->prepare('UPDATE orders SET feedback_meta=? WHERE uid=?')->execute([json_encode($meta), $uid]);
        return false;
    }
    $company = company_by_id((int)$order['company_id']);
    if (!$company) return false;
    $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $ls->execute([(int)$order['link_id']]);
    $link = $ls->fetch() ?: ['title' => 'the service'];
    $rating = preg_match('/^\[(\d)\/5\]/', (string)$order['feedback_text'], $m) ? (int)$m[1] : (int)($meta['rating'] ?? 5);
    $text = '';
    try { $text = ai_generate_feedback($company, $order, $link, $rating, order_service_names($company, $order, $link), $aiTimeout); }
    catch (\Throwable $e) { error_log('[farepay feedback rewrite] ' . $e->getMessage()); }
    if ($text === '') { db()->prepare('UPDATE orders SET feedback_meta=? WHERE uid=?')->execute([json_encode($meta), $uid]); return false; }
    $meta['feedback_v2'] = true;
    $meta['feedback_rewritten_at'] = gmdate('c');
    $meta['feedback_previous_hash'] = substr(md5((string)$order['feedback_text']), 0, 10);
    $store = '[' . $rating . '/5] ' . $text;
    db()->prepare('UPDATE orders SET feedback_text=?, feedback_meta=? WHERE uid=?')->execute([$store, json_encode($meta), $uid]);
    $order['feedback_text'] = $store; $order['feedback_meta'] = json_encode($meta);
    // Old PDFs are stale now: drop them and render fresh copies.
    $docs = db()->prepare('SELECT pdf_path FROM documents WHERE order_uid=? AND type IN ("feedback","feedback_letter")'); $docs->execute([$uid]);
    foreach ($docs->fetchAll(PDO::FETCH_COLUMN) as $p) { if ($p && is_file($p)) @unlink($p); }
    try { feedback_document($company, $order, $link); feedback_letter_document($company, $order, $link); } catch (\Throwable $e) { error_log('[farepay feedback rewrite] pdf: ' . $e->getMessage()); }
    return true;
}
