<?php
declare(strict_types=1);

/* ============================================================================
 * PayPal Direct Customers - payments received straight into a company's PayPal account
 * (PayPal invoices, PayPal.me, Virtual Terminal, other websites...), NOT through FARE PAY.
 * Read from PayPal's Transaction Search, kept in their own table (pp_direct) so they never
 * reach revenue, totals, reports or the dashboard, each with its own document set.
 * ========================================================================== */

const PPD_SINCE = '2026-01-01';
const PPD_RUN_SECS = 100; // one background run builds documents this long, then hands over to the next run
const PPD_DOC_TYPES = ['invoice' => 'Invoice', 'receipt' => 'Receipt', 'supplier' => 'Proof of Supplier', 'txninfo' => 'Transaction Info', 'fulfillment' => 'Proof of Fulfillment', 'completion' => 'Service Completion Record', 'dispute' => 'Dispute Shield'];

function ppd_uid(int $cid, string $txn): string { return 'ppd' . substr(sha1($cid . '|' . $txn), 0, 13); }
function ppd_country_name(string $iso): string {
    static $m = null;
    if ($m === null) { $m = []; foreach (country_iso_map() as $n => $c) if (!isset($m[$c])) $m[$c] = $n; }
    $iso = strtoupper(trim($iso));
    return $m[$iso] ?? $iso;
}
function ppd_type_label(string $code): string {
    return ['T0000' => 'PayPal payment (invoice / PayPal.me / send money)', 'T0002' => 'Subscription payment', 'T0003' => 'Pre-approved payment', 'T0004' => 'eBay payment', 'T0005' => 'Direct card payment',
        'T0006' => 'PayPal Checkout', 'T0007' => 'Website payment', 'T0011' => 'Mobile payment', 'T0012' => 'Virtual Terminal (card)', 'T0013' => 'Donation', 'T0018' => 'PayPal Here'][$code] ?? 'PayPal payment';
}
function ppd_status_meta(string $s): array {
    return ['completed' => ['Completed', '#047857', '#d1fae5'], 'pending' => ['Pending at PayPal', '#92400e', '#fef3c7'], 'refunded' => ['Refunded', '#334155', '#e2e8f0'],
        'partially_refunded' => ['Partly refunded', '#334155', '#f1f5f9'], 'disputed' => ['Disputed', '#be123c', '#ffe4e6'], 'reversed' => ['Reversed', '#be123c', '#ffe4e6'], 'denied' => ['Denied', '#64748b', '#f1f5f9']][$s] ?? [ucfirst($s), '#475569', '#f1f5f9'];
}
/* "Credit Card · Visa", "PayPal Wallet", "Apple Pay · Debit Card-Visa", "Venmo Wallet". */
function ppd_instrument_label(array $r): string {
    [$t, $s] = array_pad(explode(' · ', (string)($r['instrument'] ?? ''), 2), 2, '');
    $t = trim($t); $s = trim($s);
    if ($t === 'PayPal') return $s !== '' && stripos($s, 'wallet') === false ? 'PayPal ' . $s : 'PayPal account (PayPal balance or linked funding)';
    if ($t === 'Local payment method') return $s !== '' ? $s : 'Local payment method';
    return trim($t . ($s !== '' ? ' · ' . $s : '')) ?: 'PayPal';
}
function ppd_is_card(array $r): bool { return (bool)preg_match('/card|apple pay|google pay/i', (string)($r['instrument'] ?? '')) || in_array((string)$r['event_code'], ['T0005', 'T0012'], true); }
/* Verified PayPal account / guest card payment - only what PayPal actually says. */
function ppd_account_label(array $r): string {
    if ($r['payer_verified'] !== null && (int)$r['payer_verified'] === 1) return 'Verified PayPal account';
    if ((string)$r['event_code'] === 'T0012') return 'Card payment entered in PayPal Virtual Terminal (no PayPal account)';
    if (ppd_is_card($r)) return 'Paid by card through PayPal (guest checkout, no PayPal account)';
    return $r['payer_verified'] === null ? '' : 'Unverified PayPal account';
}
function ppd_protection_label(string $p): string {
    return ['01' => 'Eligible for PayPal Seller Protection', '02' => 'Not eligible for PayPal Seller Protection', '03' => 'Partially eligible for PayPal Seller Protection'][$p] ?? '';
}
function ppd_row(int $cid, string $uid): ?array {
    $s = db()->prepare('SELECT * FROM pp_direct WHERE company_id=? AND uid=?'); $s->execute([$cid, $uid]);
    return $s->fetch() ?: null;
}

/* ---------------- reading PayPal ---------------- */
function ppd_fetch_window(int $cid, int $from, int $to): array {
    $rows = []; $page = 1;
    do {
        $q = '/v1/reporting/transactions?start_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $from)) . '&end_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $to)) . '&fields=all&page_size=500&page=' . $page;
        $r = paypal_reporting_get($cid, $q);
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? 'PayPal did not answer')];
        foreach (($r['data']['transaction_details'] ?? []) as $t) $rows[] = $t;
        $pages = (int)($r['data']['total_pages'] ?? 1); $page++;
    } while ($page <= $pages && $page <= 40);
    return ['ok' => true, 'rows' => $rows];
}
/* A customer's incoming payment (T00xx, money in). MassPay (T0001) is not a customer. */
function ppd_is_payment(array $i): bool {
    $code = (string)($i['transaction_event_code'] ?? '');
    return strncmp($code, 'T00', 3) === 0 && $code !== 'T0001' && (float)($i['transaction_amount']['value'] ?? 0) > 0;
}
/* Money moved by a bank (e.g. WebBank / bank transfer into or out of the PayPal account) - not a customer. */
function ppd_is_bank(string $name, string $email): bool {
    if (!preg_match('/web\s*bank|\bbank\b|\bbanco\b|\bbancorp\b|credit union|savings (and|&) loan|\bbank,?\s+N\.\s?A\.?$|working capital|business loan/i', trim($name))) return false;
    return $email === '' || (bool)preg_match('/@([a-z0-9-]+\.)*webbank\.com$/i', $email);
}
/* One-time per company: hide already-stored bank movements (a manual "show again" afterwards is kept). */
function ppd_hide_banks(int $cid): void {
    if ((string)setting_get($cid, 'ppd_bank_clean', '') === '1') return;
    $s = db()->prepare('SELECT id, payer_name, payer_email FROM pp_direct WHERE company_id=? AND hidden=0'); $s->execute([$cid]);
    $u = db()->prepare('UPDATE pp_direct SET hidden=1, is_new=0 WHERE id=?');
    foreach ($s->fetchAll() as $r) if (ppd_is_bank((string)$r['payer_name'], (string)$r['payer_email'])) $u->execute([(int)$r['id']]);
    setting_set($cid, 'ppd_bank_clean', '1');
}
/* Every transaction id FARE PAY already knows (any company: a PayPal account can be shared). */
function ppd_portal_txns(bool $reset = false): array {
    static $set = null;
    if ($set === null || $reset) $set = array_flip(array_filter(array_map('strval', db()->query("SELECT txn_id FROM orders WHERE txn_id IS NOT NULL AND txn_id<>''")->fetchAll(PDO::FETCH_COLUMN))));
    return $set;
}
/* Same payer + amount as a FARE PAY sale within an hour = that sale (its id was stored differently). */
function ppd_portal_like(int $cid, string $email, float $amount, string $at): bool {
    if ($email === '' || ($t = strtotime($at)) === false) return false;
    $s = db()->prepare("SELECT 1 FROM orders WHERE company_id=? AND gateway='paypal' AND status IN ('paid','refunded','partially_refunded','disputed') AND LOWER(customer_email)=? AND ABS(amount-?)<0.01 AND created_at BETWEEN ? AND ? LIMIT 1");
    $s->execute([$cid, strtolower($email), $amount, gmdate('c', $t - 3600), gmdate('c', $t + 3600)]);
    return (bool)$s->fetchColumn();
}
function ppd_record_from(int $cid, array $t): array {
    $i = $t['transaction_info'] ?? []; $p = $t['payer_info'] ?? []; $s = $t['shipping_info'] ?? []; $c = $t['cart_info'] ?? [];
    $txn = (string)($i['transaction_id'] ?? '');
    $pn = $p['payer_name'] ?? [];
    $name = trim((string)($pn['alternate_full_name'] ?? '')) ?: trim(((string)($pn['given_name'] ?? '')) . ' ' . ((string)($pn['surname'] ?? '')));
    if ($name === '') $name = trim((string)($s['name'] ?? ''));
    $a = $s['address'] ?? ($p['address'] ?? []);
    $country = strtoupper((string)(($a['country_code'] ?? '') ?: ($p['country_code'] ?? '')));
    $addr = array_filter(['address1' => (string)($a['line1'] ?? ''), 'address2' => (string)($a['line2'] ?? ''), 'city' => (string)($a['city'] ?? ''), 'state' => (string)($a['state'] ?? ''),
        'zip' => (string)($a['postal_code'] ?? ''), 'country' => $country !== '' && !empty($a) ? ppd_country_name($country) : '', 'ship_name' => ppd_clean_name((string)($s['name'] ?? ''))], fn($v) => trim($v) !== '');
    $ph = $p['phone_number'] ?? [];
    $phone = trim((!empty($ph['country_code']) ? '+' . $ph['country_code'] . ' ' : '') . (string)($ph['national_number'] ?? ''));
    $items = [];
    foreach (($c['item_details'] ?? []) as $it) {
        $qty = max(1.0, (float)($it['item_quantity'] ?? 1));
        $amt = (float)($it['total_item_amount']['value'] ?? ($it['item_amount']['value'] ?? 0));
        if ($amt <= 0) $amt = (float)($it['item_unit_price']['value'] ?? 0) * $qty;
        $nm = trim((string)($it['item_name'] ?? ''));
        if ($nm !== '' || $amt > 0) $items[] = ['name' => $nm !== '' ? $nm : 'Item', 'amount' => round($amt, 2), 'description' => trim((string)($it['item_description'] ?? '')), 'qty' => $qty];
    }
    $flag = fn($v) => $v === 'Y' ? 1 : ($v === 'N' ? 0 : null);
    return [
        'uid' => ppd_uid($cid, $txn), 'company_id' => $cid, 'txn_id' => $txn, 'event_code' => (string)($i['transaction_event_code'] ?? ''), 'pp_status' => (string)($i['transaction_status'] ?? ''),
        'amount' => round((float)($i['transaction_amount']['value'] ?? 0), 2), 'fee' => round(abs((float)($i['fee_amount']['value'] ?? 0)), 2), 'currency' => strtoupper((string)($i['transaction_amount']['currency_code'] ?? 'USD')),
        'paid_at' => gmdate('c', strtotime((string)($i['transaction_initiation_date'] ?? 'now')) ?: time()), 'pp_updated_at' => (string)($i['transaction_updated_date'] ?? ''),
        'payer_name' => $name, 'payer_email' => preg_match('/@dcc\d*\.paypal\.com$/i', (string)($p['email_address'] ?? '')) ? '' : strtolower(trim((string)($p['email_address'] ?? ''))), 'payer_id' => (string)($p['account_id'] ?? ''), // Virtual Terminal: PayPal's placeholder address, not the customer's
        'payer_verified' => $flag((string)($p['payer_status'] ?? '')), 'address_confirmed' => $flag((string)($p['address_status'] ?? '')), 'payer_country' => $country, 'phone' => $phone,
        'address_json' => $addr ? json_encode($addr) : '', 'subject' => trim((string)($i['transaction_subject'] ?? '')), 'note' => trim((string)($i['transaction_note'] ?? '')),
        'items_pp' => $items ? json_encode($items) : '', 'invoice_ref' => (string)($i['invoice_id'] ?? ''), 'protection' => (string)($i['protection_eligibility'] ?? ''),
        'instrument' => trim(((string)($i['instrument_type'] ?? '')) . ((string)($i['instrument_sub_type'] ?? '') !== '' ? ' · ' . $i['instrument_sub_type'] : '')), 'raw' => json_encode($t),
    ];
}
/* Payments first (so refunds / reversals can find them), then the money that moved back. */
function ppd_ingest(int $cid, array $rows, array &$stats): void {
    $portal = ppd_portal_txns();
    $baseline = (string)setting_get($cid, 'ppd_synced_at', '') === ''; // the first full read of 2026 is history, not "new"
    $sel = db()->prepare('SELECT * FROM pp_direct WHERE company_id=? AND txn_id=?');
    $pcols = ['event_code', 'pp_status', 'amount', 'fee', 'currency', 'paid_at', 'pp_updated_at', 'payer_name', 'payer_email', 'payer_id', 'payer_verified', 'address_confirmed', 'payer_country', 'phone', 'address_json', 'subject', 'note', 'items_pp', 'invoice_ref', 'protection', 'instrument', 'raw'];
    foreach ($rows as $t) {
        $i = $t['transaction_info'] ?? [];
        if (!ppd_is_payment($i)) continue;
        $rec = ppd_record_from($cid, $t);
        if ($rec['txn_id'] === '') continue;
        if (ppd_is_bank($rec['payer_name'], $rec['payer_email'])) { $sel->execute([$cid, $rec['txn_id']]); if (!$sel->fetch()) { $stats['bank'] = ($stats['bank'] ?? 0) + 1; continue; } }
        if (isset($portal[$rec['txn_id']]) || ppd_portal_like($cid, $rec['payer_email'], $rec['amount'], $rec['paid_at'])) { $stats['portal']++; continue; }
        $sel->execute([$cid, $rec['txn_id']]); $old = $sel->fetch();
        if (!$old) {
            $rec += ['status' => 'completed', 'is_new' => $baseline ? 0 : 1, 'created_at' => gmdate('c'), 'updated_at' => gmdate('c')];
            $k = array_keys($rec);
            try { db()->prepare('INSERT INTO pp_direct (' . implode(',', $k) . ') VALUES (' . implode(',', array_fill(0, count($k), '?')) . ')')->execute(array_values($rec)); $stats['new']++; }
            catch (Throwable $e) { continue; } // another sync stored it a moment ago
        } else {
            $chg = false; foreach (['pp_status', 'amount', 'currency', 'payer_name', 'payer_email', 'address_json', 'items_pp', 'subject'] as $f) if ((string)$old[$f] !== (string)$rec[$f]) $chg = true;
            if (!$chg) { if ($rec['pp_status'] === 'S') { try { specific_link_expire_for_direct($cid, $rec); } catch (\Throwable $e) {} } continue; }
            $set = implode(',', array_map(fn($c) => "$c=?", $pcols));
            db()->prepare("UPDATE pp_direct SET $set, updated_at=?" . (!empty($old['docs_at']) ? ', docs_stale=1' : '') . ' WHERE id=?')->execute(array_merge(array_map(fn($c) => $rec[$c], $pcols), [gmdate('c'), (int)$old['id']]));
            $stats['updated']++;
        }
        ppd_recompute($cid, $rec['txn_id']);
        if ($rec['pp_status'] === 'S') { try { specific_link_expire_for_direct($cid, $rec); } catch (\Throwable $e) { error_log('[farepay ppd specific] ' . $e->getMessage()); } }
    }
    foreach ($rows as $t) {
        $i = $t['transaction_info'] ?? [];
        $code = (string)($i['transaction_event_code'] ?? ''); $ref = (string)($i['paypal_reference_id'] ?? ''); $id = (string)($i['transaction_id'] ?? '');
        if ($ref === '' || $id === '' || (strncmp($code, 'T11', 3) !== 0 && strncmp($code, 'T12', 3) !== 0)) continue;
        $sel->execute([$cid, $ref]); $old = $sel->fetch();
        if (!$old) continue;
        $adj = json_decode((string)($old['adj_json'] ?? ''), true) ?: [];
        if (isset($adj[$id])) continue;
        $adj[$id] = ['code' => $code, 'amount' => (float)($i['transaction_amount']['value'] ?? 0), 'currency' => (string)($i['transaction_amount']['currency_code'] ?? ''), 'date' => (string)($i['transaction_initiation_date'] ?? '')];
        db()->prepare('UPDATE pp_direct SET adj_json=?, updated_at=?' . (!empty($old['docs_at']) ? ', docs_stale=1' : '') . ' WHERE id=?')->execute([json_encode($adj), gmdate('c'), (int)$old['id']]);
        ppd_recompute($cid, $ref);
        $stats['adjusted']++;
    }
}
/* Status from PayPal's own records: refunds / reversals (T11xx, T12xx) and the PayPal dispute list. */
function ppd_recompute(int $cid, string $txn): void {
    $s = db()->prepare('SELECT * FROM pp_direct WHERE company_id=? AND txn_id=?'); $s->execute([$cid, $txn]);
    if (!($r = $s->fetch())) return;
    $ref = 0.0; $refAt = ''; $disp = '';
    $adj = json_decode((string)($r['adj_json'] ?? ''), true) ?: [];
    uasort($adj, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']));
    foreach ($adj as $a) {
        $code = (string)$a['code']; $amt = (float)$a['amount'];
        if (in_array($code, ['T1106', 'T1110', 'T1201'], true)) $disp = 'open';
        elseif (in_array($code, ['T1111', 'T1202'], true)) $disp = 'won';
        elseif (strncmp($code, 'T11', 3) === 0 && $amt < 0) { $ref += abs($amt); $refAt = max($refAt, (string)$a['date']); }
    }
    try {
        $d = db()->prepare('SELECT status, outcome FROM paypal_disputes WHERE company_id=? AND txn_ids LIKE ? ORDER BY id DESC LIMIT 1');
        $d->execute([$cid, '%' . $txn . '%']);
        if ($dr = $d->fetch()) $disp = (string)$dr['outcome'] === 'won' ? 'won' : ((string)$dr['outcome'] === 'lost' ? 'lost' : (strtoupper((string)$dr['status']) === 'RESOLVED' ? ($dr['outcome'] ?: 'closed') : 'open'));
    } catch (Throwable $e) {}
    $amt = (float)$r['amount']; $ps = (string)$r['pp_status'];
    $st = in_array($disp, ['open', 'lost'], true) ? 'disputed'
        : ($ref >= $amt - 0.005 && $ref > 0 ? 'refunded' : ($ref > 0 ? 'partially_refunded'
        : ($ps === 'P' ? 'pending' : ($ps === 'D' ? 'denied' : ($ps === 'V' ? 'reversed' : ($ps === 'F' ? 'partially_refunded' : 'completed'))))));
    if ($st !== (string)$r['status'] || abs($ref - (float)$r['refunded_amount']) > 0.004 || $disp !== (string)($r['dispute_state'] ?? '')) {
        db()->prepare('UPDATE pp_direct SET status=?, refunded_amount=?, refunded_at=?, dispute_state=?, updated_at=?' . (!empty($r['docs_at']) ? ', docs_stale=1' : '') . ' WHERE id=?')
            ->execute([$st, round($ref, 2), $refAt !== '' ? gmdate('c', strtotime($refAt)) : null, $disp, gmdate('c'), (int)$r['id']]);
    }
}
/* Bring one company up to date. Closed months are read once; the current one again after 10 min. */
function ppd_sync(int $cid, bool $force = false, float $budget = 20.0): array {
    $stats = ['ok' => true, 'new' => 0, 'updated' => 0, 'adjusted' => 0, 'portal' => 0, 'months' => 0, 'more' => false];
    if (!paypal_configured($cid)) return ['ok' => false, 'error' => 'PayPal is not set up for this company'] + $stats;
    $deadline = microtime(true) + $budget;
    $state = json_decode((string)setting_get($cid, 'ppd_months', ''), true) ?: [];
    $now = time(); $m = strtotime(PPD_SINCE . 'T00:00:00Z');
    ppd_portal_txns(true);
    ppd_hide_banks($cid);
    while ($m <= $now) {
        $ym = gmdate('Y-m', $m); $mEnd = strtotime(gmdate('Y-m-t', $m) . 'T23:59:59Z');
        $last = (string)($state[$ym] ?? '');
        $closed = $last !== '' && strtotime($last) > $mEnd + 4 * 86400;
        $fresh = $last !== '' && strtotime($last) > $now - 600;
        if (!$closed && (!$fresh || $force)) {
            if (microtime(true) > $deadline) { $stats['more'] = true; break; }
            $r = ppd_fetch_window($cid, $m, min($mEnd, $now - 60));
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error']] + $stats;
            ppd_ingest($cid, $r['rows'], $stats);
            $state[$ym] = gmdate('c'); $stats['months']++;
            setting_set($cid, 'ppd_months', json_encode($state));
        }
        $m = strtotime(gmdate('Y-m-01', $m) . ' +1 month');
    }
    if (!$stats['more']) setting_set($cid, 'ppd_synced_at', gmdate('c'));
    return $stats;
}
/* Scheduled: companies whose direct list is older than 10 minutes. */
function ppd_sync_due(int $maxCompanies = 2): array {
    $out = ['synced' => 0, 'docs' => 0];
    foreach (db()->query('SELECT id FROM companies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $cid = (int)$cid;
        if ($out['synced'] >= $maxCompanies || !paypal_configured($cid)) continue;
        $at = (string)setting_get($cid, 'ppd_synced_at', '');
        if ($at !== '' && strtotime($at) > time() - 600) continue;
        try { ppd_sync($cid, false, 25); $out['synced']++; } catch (Throwable $e) { error_log('[farepay ppd] ' . $cid . ': ' . $e->getMessage()); }
    }
    return $out;
}

/* ---------------- documents ---------------- */
/* Shapes a direct payment like a FARE PAY order so the existing PDF designs render it. */
function ppd_virtual_order(array $r): array {
    $st = (string)$r['status'];
    $ost = in_array($st, ['refunded', 'partially_refunded', 'disputed'], true) ? $st : ($st === 'reversed' ? 'refunded' : 'paid');
    $prot = ['01' => 'ELIGIBLE', '02' => 'NOT_ELIGIBLE', '03' => 'PARTIALLY_ELIGIBLE'][(string)$r['protection']] ?? '';
    [$gn, $sn] = array_pad(explode(' ', trim((string)$r['payer_name']), 2), 2, '');
    $raw = ['id' => (string)$r['txn_id'], 'status' => 'COMPLETED', 'create_time' => (string)$r['paid_at'],
        'payer' => ['name' => ['given_name' => $gn, 'surname' => $sn], 'email_address' => (string)$r['payer_email'], 'payer_id' => (string)$r['payer_id'], 'address' => ['country_code' => (string)$r['payer_country']]],
        'payment_source' => ['paypal' => ['account_status' => $r['payer_verified'] === null ? '' : ((int)$r['payer_verified'] === 1 ? 'VERIFIED' : 'UNVERIFIED'), 'email_address' => (string)$r['payer_email'], 'account_id' => (string)$r['payer_id']]],
        'purchase_units' => [['payments' => ['captures' => [['id' => (string)$r['txn_id'], 'status' => 'COMPLETED', 'create_time' => (string)$r['paid_at'], 'seller_protection' => ['status' => $prot]]]]]]];
    return [
        'uid' => (string)$r['uid'], 'company_id' => (int)$r['company_id'], 'link_id' => 0, 'gateway' => 'paypal', 'gw_account_id' => 0, 'amount' => (float)$r['amount'], 'currency' => (string)$r['currency'],
        'status' => $ost, 'txn_id' => (string)$r['txn_id'], 'customer_name' => (string)$r['payer_name'], 'customer_email' => (string)$r['payer_email'], 'customer_phone' => (string)$r['phone'],
        'billing_json' => (string)$r['address_json'], 'created_at' => (string)$r['paid_at'], 'items_json' => (string)$r['items_json'], 'invoice_no' => (string)$r['invoice_no'], 'receipt_no' => (string)$r['receipt_no'],
        'fee_amount' => (float)$r['fee'], 'net_amount' => round((float)$r['amount'] - (float)$r['fee'], 2), 'refunded_amount' => (float)$r['refunded_amount'], 'refunded_at' => (string)($r['refunded_at'] ?? ''),
        'raw' => json_encode($raw), 'feedback_text' => '', 'feedback_signature' => '', 'feedback_meta' => '', 'checkout_ctx' => '', 'threeds_status' => '', 'card_brand' => '', 'card_last4' => '',
        'hold_released_at' => '', 'retry_group' => null, 'docs_emailed' => 1, 'alerted_at' => 'direct', 'ppd' => $r,
    ];
}
function ppd_link(array $r): array {
    $items = json_decode((string)($r['items_pp'] ?? ''), true) ?: [];
    $title = trim((string)$r['subject']) ?: (string)($items[0]['name'] ?? '') ?: 'PayPal payment';
    return ['id' => 0, 'title' => $title, 'description' => trim((string)$r['note']), 'currency' => (string)$r['currency'], 'created_at' => ''];
}
/* What was bought: PayPal's own item lines when they add up, else the subject line, else the company's services (as for portal sales). */
function ppd_items(array $company, array $r): array {
    if (($j = json_decode((string)($r['items_json'] ?? ''), true)) && is_array($j)) return $j;
    $amt = (float)$r['amount'];
    $pp = json_decode((string)($r['items_pp'] ?? ''), true) ?: [];
    $sum = array_sum(array_map(fn($i) => (float)$i['amount'], $pp));
    if ($pp && abs($sum - $amt) < 0.011) $items = $pp;
    elseif ($pp && $sum > 0 && $sum < $amt) $items = array_merge($pp, [['name' => 'Shipping, handling & other charges', 'amount' => round($amt - $sum, 2)]]);
    elseif (trim((string)$r['subject']) !== '') $items = [['name' => trim((string)$r['subject']), 'amount' => $amt] + (trim((string)$r['note']) !== '' ? ['description' => trim((string)$r['note'])] : [])];
    else $items = order_line_items($company, ppd_link($r), $amt);
    $items = line_items_for_currency($items, $amt, (string)$r['currency']);
    db()->prepare('UPDATE pp_direct SET items_json=? WHERE id=?')->execute([json_encode($items), (int)$r['id']]);
    return $items;
}
function ppd_doc_row(int $cid, string $uid, string $type): ?array {
    $s = db()->prepare('SELECT doc_number, pdf_path FROM documents WHERE order_uid=? AND company_id=? AND type=? LIMIT 1'); $s->execute([$uid, $cid, $type]);
    return $s->fetch() ?: null;
}
function ppd_doc_save(int $cid, string $uid, string $type, string $no, string $path): void {
    if (ppd_doc_row($cid, $uid, $type)) db()->prepare('UPDATE documents SET pdf_path=?, doc_number=? WHERE order_uid=? AND company_id=? AND type=?')->execute([$path, $no, $uid, $cid, $type]);
    else db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)')->execute([$uid, $cid, $type, $no, $path, gmdate('c')]);
}
/* PayPal's evidence about the payer and the payment - shared by the review pack and the dispute shield. */
function ppd_evidence_block(array $order): string {
    $r = $order['ppd'] ?? []; if (!$r) return '';
    $card = ppd_is_card($r) && (int)($r['payer_verified'] ?? 0) !== 1;
    $ac = $r['address_confirmed'] === null || $card ? '' : ((int)$r['address_confirmed'] === 1 ? 'Confirmed by PayPal' : 'Not confirmed by PayPal');
    $rows = ppdoc_row('Payment type (PayPal)', ppd_type_label((string)$r['event_code']) . ' - ' . (string)$r['event_code'])
        . ppdoc_row('PayPal transaction ID', (string)$r['txn_id']) . ppdoc_row('PayPal invoice ID', (string)$r['invoice_ref'])
        . ppdoc_row('Paid on (PayPal time)', ppdoc_fmt((string)$r['paid_at'], 'F j, Y g:i A'))
        . ppdoc_row('Paid with', ppd_instrument_label($r)) . ppdoc_row($card ? 'Card holder' : 'PayPal account holder', (string)$r['payer_name']) . ppdoc_row($card ? 'E-mail' : 'PayPal account e-mail', (string)$r['payer_email']) . ppdoc_row($card ? 'PayPal payer reference' : 'PayPal account ID', (string)$r['payer_id'])
        . ppdoc_row('Account', ppd_account_label($r)) . ppdoc_row('Address status', $ac) . ppdoc_row('Country', (string)$r['payer_country'] !== '' ? ppd_country_name((string)$r['payer_country']) : '')
        . ppdoc_row('Seller protection', ppd_protection_label((string)$r['protection']))
        . ppdoc_row('Note from the buyer', (string)$r['note']);
    $ok = (int)($r['payer_verified'] ?? 0) === 1 ? '<div class="ok" style="margin-top:8px">&#10003; PayPal identifies the payer as a verified PayPal account holder' . ((int)($r['address_confirmed'] ?? 0) === 1 ? ' with a PayPal-confirmed address' : '') . '.</div>' : '';
    return ppdoc_kv($rows) . $ok;
}
/* What PayPal recorded after the payment (refunds, reversals, disputes). */
function ppd_after_block(array $r): string {
    $adj = json_decode((string)($r['adj_json'] ?? ''), true) ?: [];
    if (!$adj && !in_array((string)$r['status'], ['disputed', 'reversed'], true)) return '<div class="ok">&#10003; No refund, reversal, chargeback or dispute recorded by PayPal for this payment (as of ' . h(date('F j, Y')) . ').</div>';
    $h = '<table class="tl">';
    foreach ($adj as $id => $a) {
        $c = (string)$a['code'];
        $what = in_array($c, ['T1106', 'T1201'], true) ? 'Chargeback / reversal' : ($c === 'T1110' ? 'Dispute hold' : (in_array($c, ['T1111', 'T1202'], true) ? 'Released back to the merchant' : 'Refund'));
        $h .= '<tr><td class="when">' . h(ppdoc_fmt((string)$a['date'], 'M j, Y g:i A')) . '</td><td class="what">' . h($what) . '</td><td>' . h(money(abs((float)$a['amount']), (string)($a['currency'] ?: $r['currency']))) . ' - PayPal ' . h($id) . ' (' . h($c) . ')</td></tr>';
    }
    return $h . '</table>' . ((string)$r['dispute_state'] !== '' ? '<div class="box muted" style="margin-top:6px">PayPal dispute status: ' . h((string)$r['dispute_state']) . '</div>' : '');
}
function ppd_dispute_html(array $company, array $order, array $link, string $docNo): string {
    $r = $order['ppd']; $c = ppdoc_context($company, $order, $link);
    $addr = json_decode((string)$r['address_json'], true) ?: [];
    $home = trim(implode(', ', array_filter([trim(($addr['address1'] ?? '') . ' ' . ($addr['address2'] ?? '')), $addr['city'] ?? '', trim(($addr['state'] ?? '') . ' ' . ($addr['zip'] ?? '')), $addr['country'] ?? ''])), ', ');
    $fi = order_fee_info($order);
    $txnRows = ppdoc_row('PayPal transaction ID', (string)$r['txn_id']) . ppdoc_row('Invoice No.', (string)$r['invoice_no']) . ppdoc_row('Receipt No.', (string)$r['receipt_no'])
        . ppdoc_row('Amount paid', money((float)$r['amount'], (string)$r['currency'])) . ($fi['fee'] !== null ? ppdoc_row('PayPal fee', money((float)$fi['fee'], (string)$r['currency'])) . ppdoc_row('Net received', money((float)$fi['net'], (string)$r['currency'])) : '')
        . ppdoc_row('Status at PayPal', ppd_status_meta((string)$r['status'])[0]);
    $custRows = ppdoc_row('Name', (string)$r['payer_name']) . ppdoc_row('E-mail', (string)$r['payer_email']) . ppdoc_row('Phone', (string)$r['phone']) . ppdoc_row('Address on the PayPal payment', $home) . ppdoc_row('Ship-to name', ppd_clean_name((string)($addr['ship_name'] ?? '')));
    $doc = [
        'type' => 'dispute', 'title' => 'Dispute Shield', 'kicker' => 'PayPal payment evidence', 'docNo' => $docNo, 'badge' => ppd_status_meta((string)$r['status'])[0],
        'facts' => [['Transaction', (string)$r['txn_id']], ['Amount', money((float)$r['amount'], (string)$r['currency'])], ['Paid on', date('M j, Y', strtotime((string)$r['paid_at']))]],
        'intro' => 'Evidence file for PayPal transaction <b>' . h((string)$r['txn_id']) . '</b> of ' . h(money((float)$r['amount'], (string)$r['currency'])) . ' received by <b>' . h((string)$company['name']) . '</b> on ' . h(date('F j, Y', strtotime((string)$r['paid_at']))) . '. Every detail below comes from PayPal\'s own records for the merchant account.',
        'sections' => [
            ['Transaction', ppdoc_kv($txnRows)],
            ['Payer & PayPal account', ppd_evidence_block($order)],
            ['Customer details on the payment', ppdoc_kv($custRows)],
            ['What was purchased', ppdoc_items_table($c['items'], $order, $company)],
            ['After the payment', ppd_after_block($r)],
            ['Supporting documents on file', ppdoc_kv(ppdoc_row('Invoice', (string)$r['invoice_no']) . ppdoc_row('Receipt', (string)$r['receipt_no']) . ppdoc_row('Proof of supplier, transaction information, proof of fulfillment', 'Available') . ppdoc_row('Service completion record', 'Available'))],
        ],
        'decl' => 'The information above is taken from PayPal\'s transaction records for ' . h((string)$company['name']) . '\'s PayPal account and from the merchant\'s own invoice and receipt for this payment.',
        'foot' => 'Dispute shield - PayPal evidence',
    ];
    return ppdoc_render($company, $order, $doc);
}
/* The merchant's own statement that the paid services were delivered (company-signed, written by AI from the payment record). */
function ppd_completion_text(array $company, array $r, array $items): string {
    if (trim((string)($r['completion_text'] ?? '')) !== '') return (string)$r['completion_text'];
    $names = implode(', ', array_map(fn($i) => (string)$i['name'], $items));
    $date = date('F j, Y', strtotime((string)$r['paid_at']));
    $txt = '';
    if (ai_available()) {
        $prompt = "Company: {$company['name']}\nServices offered: " . mb_substr((string)($company['services'] ?? ''), 0, 600) . "\nCustomer: {$r['payer_name']}\nPaid: " . money((float)$r['amount'], (string)$r['currency']) . " on $date by PayPal (transaction {$r['txn_id']})\nItems paid for: $names\n"
            . "Write the merchant's service completion statement for this payment: 3 short paragraphs, 110-160 words, first person plural (\"we\"), professional and factual. Say what was supplied, that it was delivered electronically to the customer after payment, and that the customer can contact us at " . ($company['email'] ?? '') . ". Do NOT quote or speak for the customer, do NOT claim the customer signed, rated or reviewed anything, and do not invent dates, numbers or facts beyond the ones above. Plain text only.";
        try { $txt = trim(ai_generate($prompt, 'You write concise, factual business records for a merchant. Never invent facts.', 0.4, 45)); } catch (Throwable $e) { $txt = ''; }
    }
    if ($txt === '') $txt = 'We confirm that ' . $company['name'] . ' supplied ' . ($names !== '' ? $names : 'the services paid for') . ' to ' . ($r['payer_name'] ?: 'the customer') . ' following their PayPal payment of ' . money((float)$r['amount'], (string)$r['currency']) . ' on ' . $date . ' (transaction ' . $r['txn_id'] . ").\n\nThe services were produced by our own team and delivered electronically to the customer after payment. No physical goods were shipped.\n\nFor any question about this order the customer can contact us at " . ($company['email'] ?? '') . '.';
    db()->prepare('UPDATE pp_direct SET completion_text=? WHERE id=?')->execute([$txt, (int)$r['id']]);
    return $txt;
}
function ppd_completion_html(array $company, array $order, array $link, string $docNo, string $text): string {
    $r = $order['ppd']; $c = ppdoc_context($company, $order, $link);
    $paras = ''; foreach (preg_split('/\n+/', $text) as $p) if (trim($p) !== '') $paras .= '<p>' . h(trim($p)) . '</p>';
    $doc = [
        'type' => 'completion', 'title' => 'Service Completion Record', 'kicker' => 'Merchant statement of delivery', 'docNo' => $docNo, 'badge' => 'Delivered',
        'facts' => [['Transaction', (string)$r['txn_id']], ['Amount', money((float)$r['amount'], (string)$r['currency'])], ['Paid on', date('M j, Y', strtotime((string)$r['paid_at']))]],
        'intro' => 'Statement by <b>' . h((string)$company['name']) . '</b> about the services supplied for PayPal transaction <b>' . h((string)$r['txn_id']) . '</b>.',
        'sections' => [
            ['Statement', '<div class="box">' . $paras . '</div>'],
            ['Services supplied', ppdoc_items_table($c['items'], $order, $company)],
            ['Customer', ppdoc_kv(ppdoc_row('Name', (string)$r['payer_name']) . ppdoc_row('E-mail', (string)$r['payer_email']) . ppdoc_row('Paid with', ppd_instrument_label($r)) . ppdoc_row('Account', ppd_account_label($r)))],
            ['After the payment', ppd_after_block($r)],
        ],
        'decl' => 'We confirm that the services listed above were delivered by ' . h((string)$company['name']) . ' to the customer named in this record. This statement is made by the merchant from its own records.',
        'foot' => 'Service completion record',
    ];
    return ppdoc_render($company, $order, $doc);
}
/* Build every document for one direct payment. Numbers are kept on rebuilds. */
function ppd_docs_build(array $company, array $r): array {
    $cid = (int)$company['id']; $uid = (string)$r['uid'];
    $lease = db()->prepare('UPDATE pp_direct SET lock_at=? WHERE id=? AND (lock_at IS NULL OR lock_at < ?)');
    $lease->execute([gmdate('c'), (int)$r['id'], gmdate('c', time() - 180)]);
    if ($lease->rowCount() !== 1) return ['ok' => false, 'error' => 'Documents are being created right now - refresh in a minute.', 'busy' => true];
    try {
        $items = ppd_items($company, $r); $r['items_json'] = json_encode($items);
        $link = ppd_link($r);
        $invNo = (string)(ppd_doc_row($cid, $uid, 'invoice')['doc_number'] ?? '') ?: next_doc_number($cid, 'invoice');
        $rcpNo = (string)(ppd_doc_row($cid, $uid, 'receipt')['doc_number'] ?? '') ?: next_doc_number($cid, 'receipt');
        db()->prepare('UPDATE pp_direct SET invoice_no=?, receipt_no=? WHERE id=?')->execute([$invNo, $rcpNo, (int)$r['id']]);
        $r['invoice_no'] = $invNo; $r['receipt_no'] = $rcpNo;
        $o = ppd_virtual_order($r);
        $dir = docs_dir();
        foreach (['invoice' => [$invNo, fn() => invoice_html($company, $o, $link, $invNo, $items)], 'receipt' => [$rcpNo, fn() => receipt_html($company, $o, $link, $rcpNo, $items, false)]] as $t => [$no, $fn]) {
            $path = $dir . '/' . $uid . '-' . $t . '.pdf';
            if (!render_pdf_to_file($fn(), $path)) throw new RuntimeException("could not render the $t");
            ppd_doc_save($cid, $uid, $t, $no, $path);
        }
        foreach (review_pack_types($o) as $t) if (!paypal_review_document($company, $o, $link, $t)) throw new RuntimeException("could not render the $t document");
        $text = ppd_completion_text($company, $r, $items);
        foreach (['completion' => fn($no) => ppd_completion_html($company, $o, $link, $no, $text), 'dispute' => fn($no) => ppd_dispute_html($company, $o, $link, $no)] as $t => $fn) {
            $no = (string)(ppd_doc_row($cid, $uid, $t)['doc_number'] ?? '') ?: next_doc_number($cid, $t);
            $path = $dir . '/' . $uid . '-' . $t . '.pdf';
            if (!render_pdf_to_file($fn($no), $path)) throw new RuntimeException("could not render the $t");
            ppd_doc_save($cid, $uid, $t, $no, $path);
        }
        db()->prepare('UPDATE pp_direct SET docs_at=?, docs_stale=0, docs_error=NULL WHERE id=?')->execute([gmdate('c'), (int)$r['id']]);
        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('[farepay ppd docs] ' . $uid . ': ' . $e->getMessage());
        db()->prepare('UPDATE pp_direct SET docs_error=?, docs_try_at=? WHERE id=?')->execute([mb_substr($e->getMessage(), 0, 300), gmdate('c'), (int)$r['id']]);
        return ['ok' => false, 'error' => $e->getMessage()];
    } finally {
        db()->prepare('UPDATE pp_direct SET lock_at=NULL WHERE id=?')->execute([(int)$r['id']]);
    }
}
/* Sync + documents after the page has been sent (or in a background request). */
function ppd_kick(int $cid): void {
    static $kicked = [];
    if (isset($kicked[$cid])) return; $kicked[$cid] = true;
    register_shutdown_function(function () use ($cid) {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        if (!request_finish_for_client() && background_kick('/cron?job=ppd&cid=' . $cid . '&token=' . rawurlencode(mail_cron_token()))) return;
        @ignore_user_abort(true); @set_time_limit(240);
        try { ppd_work($cid, PPD_RUN_SECS); } catch (Throwable $e) { error_log('[farepay ppd] ' . $cid . ': ' . $e->getMessage()); }
    });
}
/* Payments that can be documented: money actually received (not pending / denied). */
function ppd_documentable(array $r): bool { return !in_array((string)$r['status'], ['pending', 'denied'], true) && (int)$r['hidden'] === 0; }
/* Every received payment needs its full set; a failed build is retried after an hour. */
const PPD_PENDING_SQL = "(docs_at IS NULL OR docs_stale=1) AND hidden=0 AND status NOT IN ('pending','denied') AND (docs_error IS NULL OR docs_try_at IS NULL OR docs_try_at < ?)";
function ppd_pending_docs(int $cid = 0): int {
    $s = db()->prepare('SELECT COUNT(*) FROM pp_direct WHERE ' . PPD_PENDING_SQL . ($cid > 0 ? ' AND company_id=' . $cid : ''));
    $s->execute([gmdate('c', time() - 3600)]);
    return (int)$s->fetchColumn();
}
/* Build missing document sets, newest first ($cid's first), until the time budget is used. */
function ppd_docs_run(float $budget, int $cid = 0): int {
    $deadline = microtime(true) + $budget; $n = 0;
    $st = db()->prepare('SELECT * FROM pp_direct WHERE ' . PPD_PENDING_SQL . ' ORDER BY CASE WHEN company_id=? THEN 0 ELSE 1 END, paid_at DESC LIMIT 60');
    $st->execute([gmdate('c', time() - 3600), $cid]);
    foreach ($st->fetchAll() as $r) {
        if (microtime(true) > $deadline) break;
        $co = company_by_id((int)$r['company_id']);
        if ($co && ppd_docs_build($co, $r)['ok']) $n++;
    }
    return $n;
}
/* Background work: read PayPal for due companies, then build documents. One runner at a time;
 * while documents are still missing it hands over to a fresh background request. */
function ppd_work(int $cid = 0, float $budget = PPD_RUN_SECS): array {
    $t0 = microtime(true);
    if ((int)global_get('ppd_run_at', '0') > time() - 150) return ['busy' => true];
    global_set('ppd_run_at', (string)time());
    $out = ['synced' => 0, 'docs' => 0, 'more' => false];
    try {
        ppd_fix_ship_names();
        try { $out['synced'] = $cid > 0 ? (int)!empty(ppd_sync($cid, false, 30)['ok']) : ppd_sync_due(3)['synced']; } catch (Throwable $e) { error_log('[farepay ppd sync] ' . $e->getMessage()); }
        // Documents are built on the live site only (a preview copy must not spend AI credits on them).
        if (pp_on_primary_host()) $out['docs'] = ppd_docs_run(max(5.0, $budget - (microtime(true) - $t0)), $cid);
    } finally { global_set('ppd_run_at', '0'); }
    $out['more'] = ppd_pending_docs() > 0;
    if ($out['more'] && $out['docs'] > 0 && PHP_SAPI !== 'cli') background_kick('/cron?job=ppd&token=' . rawurlencode(mail_cron_token()));
    return $out;
}
/* Cheap check for the page-load background job. */
function ppd_work_due(): bool {
    if ((int)global_get('ppd_run_at', '0') > time() - 150) return false;
    if (pp_on_primary_host() && ppd_pending_docs() > 0) return true;
    foreach (db()->query('SELECT id FROM companies')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $at = (string)setting_get((int)$id, 'ppd_synced_at', '');
        if (($at === '' || strtotime($at) < time() - 600) && paypal_configured((int)$id)) return true;
    }
    return false;
}
const PPD_BELL_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>';
/* New direct customers the admin has not opened yet (red bell). */
function ppd_new_count(int $cid): int {
    try { $s = db()->prepare('SELECT COUNT(*) FROM pp_direct WHERE company_id=? AND is_new=1 AND hidden=0'); $s->execute([$cid]); return (int)$s->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}
/* PayPal sends some ship-to names as "First, Last". */
function ppd_clean_name(string $n): string { return trim((string)preg_replace('/\s+/', ' ', str_replace(',', ' ', $n))); }
function ppd_fix_ship_names(): void {
    if (global_get('ppd_ship_fix', '') === '1') return;
    foreach (db()->query("SELECT id, address_json, docs_at FROM pp_direct WHERE address_json LIKE '%ship_name%'")->fetchAll() as $x) {
        $a = json_decode((string)$x['address_json'], true);
        if (!is_array($a) || strpos((string)($a['ship_name'] ?? ''), ',') === false) continue;
        $a['ship_name'] = ppd_clean_name((string)$a['ship_name']);
        db()->prepare('UPDATE pp_direct SET address_json=?' . (!empty($x['docs_at']) ? ', docs_stale=1' : '') . ' WHERE id=?')->execute([json_encode($a), (int)$x['id']]);
    }
    global_set('ppd_ship_fix', '1');
}
/* Document types this payment gets (no Proof of Supplier for booking businesses, as for portal sales). */
function ppd_doc_types(array $r): array {
    $o = ppd_virtual_order($r);
    return array_values(array_filter(array_keys(PPD_DOC_TYPES), fn($t) => !in_array($t, ['supplier', 'txninfo', 'fulfillment'], true) || in_array($t, review_pack_types($o), true)));
}
/* Build now if missing (or wait for a build already running). */
function ppd_docs_ensure(array $company, array $r): array {
    $docs = ppd_docs($r);
    $files = !array_filter($docs, fn($d) => !is_file($d[1]));
    if ($docs && $files && (int)$r['docs_stale'] === 0 && count($docs) >= count(ppd_doc_types($r))) return $docs;
    for ($i = 0; $i < 25; $i++) {
        $res = ppd_docs_build($company, $r);
        if ($res['ok'] || empty($res['busy'])) break;
        sleep(1); $r = ppd_row((int)$company['id'], (string)$r['uid']) ?? $r;
        if (!empty($r['docs_at']) && (int)$r['docs_stale'] === 0) break;
    }
    return ppd_docs(ppd_row((int)$company['id'], (string)$r['uid']) ?? $r);
}
/* PDFs on file for one direct payment, in display order: type => [no, path]. */
function ppd_docs(array $r): array {
    $s = db()->prepare('SELECT type, doc_number, pdf_path FROM documents WHERE order_uid=? AND company_id=?'); $s->execute([(string)$r['uid'], (int)$r['company_id']]);
    $by = []; foreach ($s->fetchAll() as $d) $by[(string)$d['type']] = [(string)$d['doc_number'], (string)$d['pdf_path']];
    $out = [];
    foreach (array_keys(PPD_DOC_TYPES) as $t) {
        if (!isset($by[$t])) continue;
        // Site moved to another server/folder: the PDF lives in this install's docs folder.
        if (!is_file($by[$t][1]) && is_file($alt = docs_dir() . '/' . basename($by[$t][1]))) $by[$t][1] = $alt;
        $out[$t] = $by[$t];
    }
    return $out;
}
/* Failed tries on FARE PAY by the same person shortly before they paid directly. */
function ppd_portal_attempts(array $r): array {
    $t = strtotime((string)$r['paid_at']) ?: time();
    $s = db()->prepare("SELECT uid, amount, currency, status, created_at FROM orders WHERE company_id=? AND status NOT IN ('paid','refunded','partially_refunded','disputed') AND created_at BETWEEN ? AND ? AND ((? <> '' AND LOWER(customer_email)=?) OR (? <> '' AND LOWER(customer_name)=?)) ORDER BY created_at");
    $e = (string)$r['payer_email']; $n = strtolower(trim((string)$r['payer_name']));
    $s->execute([(int)$r['company_id'], gmdate('c', $t - 7 * 86400), gmdate('c', $t), $e, $e, $n, $n]);
    return $s->fetchAll();
}
/* E-mail the full document set to the company mailbox only (customers are never e-mailed). */
function ppd_send(array $company, array $r): array {
    $docs = ppd_docs($r); $sent = [];
    if (!$docs) return ['ok' => false, 'error' => 'Documents are not ready yet.'];
    $amt = money((float)$r['amount'], (string)$r['currency']); $date = date('F j, Y', strtotime((string)$r['paid_at']));
    $att = fn(array $types) => array_values(array_filter(array_map(fn($t) => isset($docs[$t]) && is_file($docs[$t][1]) ? ['path' => $docs[$t][1], 'name' => str_replace(' ', '', PPD_DOC_TYPES[$t]) . '-' . $docs[$t][0] . '.pdf'] : null, $types)));
    $wrap = fn(string $inner) => '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1f2937;line-height:1.6;max-width:560px">' . $inner . '<p style="color:#94a3b8;font-size:12px;margin-top:22px">' . h((string)$company['name']) . (!empty($company['email']) ? ' &middot; ' . h((string)$company['email']) : '') . '</p></div>';
    $ce = trim((string)($company['email'] ?? ''));
    if (filter_var($ce, FILTER_VALIDATE_EMAIL)) {
        $html = $wrap('<p><b>PayPal direct payment</b> (not through ' . brand_name() . ' - not counted in revenue).</p><p>' . h((string)$r['payer_name'] ?: 'A PayPal customer') . ((string)$r['payer_email'] !== '' ? ' &lt;' . h((string)$r['payer_email']) . '&gt;' : '') . ' paid <b>' . h($amt) . '</b> on ' . h($date) . ' - PayPal transaction ' . h((string)$r['txn_id']) . '.</p><p>All documents for this payment are attached.</p>');
        mailer_enqueue($ce, (string)$company['name'], (string)$r['payer_name'] . ' - ' . $amt . ' - ' . $company['name'] . ' [PayPal direct ' . $r['txn_id'] . ']', $html, $att(array_keys(PPD_DOC_TYPES)), '', 'ppd-' . $r['uid']);
        $sent[] = $ce;
    }
    if (!$sent) return ['ok' => false, 'error' => 'This company has no valid mailbox e-mail - add one in the company settings.'];
    db()->prepare('UPDATE pp_direct SET sent_at=?, sent_to=? WHERE id=?')->execute([gmdate('c'), implode(', ', $sent), (int)$r['id']]);
    try { mail_queue_drain_deferred(); } catch (Throwable $e) {}
    return ['ok' => true, 'sent' => $sent];
}
