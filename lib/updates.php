<?php
declare(strict_types=1);

/* Updates feed (/admin/updates): bank withdrawals (started + settled), money sent, PayPal Working Capital
 * repayments, new chargebacks + their results and new direct PayPal payments of every company, picked up in
 * the background. A company's first read is filed as history; anything older than a week when found is too. */

const UPD_SCAN_EVERY = 300;  // database sources, all companies
const UPD_PP_EVERY = 1200;   // re-read each company's PayPal books
const UPD_NEW_DAYS = 7;
const UPD_KINDS = [
    'withdrawal' => ['Bank withdrawals', '&#127974;', 'bg-sky-100 text-sky-700'],
    'sent' => ['Money sent', '&#128228;', 'bg-rose-100 text-rose-700'],
    'wc' => ['Working Capital', '&#128179;', 'bg-violet-100 text-violet-700'],
    'chargeback' => ['New chargebacks', '&#9888;&#65039;', 'bg-amber-100 text-amber-700'],
    'cb_result' => ['Chargeback results', '&#9878;&#65039;', 'bg-slate-200 text-slate-700'],
    'direct' => ['Direct PayPal payments', '&#128176;', 'bg-emerald-100 text-emerald-700'],
    'pp_status' => ['PayPal account status', '&#128308;', 'bg-orange-100 text-orange-700'],
];

function upd_existing(int $cid): array {
    $s = db()->prepare("SELECT kind, ref, state, title, detail FROM pl_updates WHERE company_id=? AND (happened_at > ? OR kind='chargeback')"); // a case opened long ago can still change
    $s->execute([$cid, gmdate('c', time() - 60 * 86400)]);
    $m = [];
    foreach ($s->fetchAll() as $r) $m[$r['kind'] . '|' . $r['ref']] = $r;
    return $m;
}

/* New item (true when it rings the bell) or a quiet refresh of a changed one. */
function upd_put(int $cid, array &$have, string $kind, string $ref, array $d, bool $quiet, bool $insertOnly = false): bool {
    if ($ref === '') return false;
    $d += ['detail' => '', 'amount' => null, 'currency' => 'USD', 'state' => '', 'url' => ''];
    $k = $kind . '|' . $ref; $now = gmdate('c');
    if (isset($have[$k])) {
        $h = $have[$k];
        if ($insertOnly || ((string)$h['state'] === $d['state'] && (string)$h['title'] === $d['title'] && (string)$h['detail'] === $d['detail'])) return false;
        db()->prepare('UPDATE pl_updates SET title=?, detail=?, amount=?, currency=?, state=?, url=?, updated_at=? WHERE company_id=? AND kind=? AND ref=?')
            ->execute([$d['title'], $d['detail'], $d['amount'], $d['currency'], $d['state'], $d['url'], $now, $cid, $kind, $ref]);
        $have[$k] = ['state' => $d['state'], 'title' => $d['title'], 'detail' => $d['detail']];
        return false;
    }
    $ts = strtotime((string)$d['at']) ?: time();
    $silent = $quiet || $ts < time() - UPD_NEW_DAYS * 86400;
    $st = db()->prepare(sql_insert_ignore() . ' pl_updates (company_id, kind, ref, title, detail, amount, currency, state, url, happened_at, seen, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$cid, $kind, $ref, mb_substr($d['title'], 0, 250), mb_substr($d['detail'], 0, 500), $d['amount'], $d['currency'], $d['state'], $d['url'], gmdate('c', $ts), $silent ? 1 : 0, $now, $now]);
    $have[$k] = ['state' => $d['state'], 'title' => $d['title'], 'detail' => $d['detail']];
    return $st->rowCount() > 0 && !$silent;
}

/* Chargebacks, direct PayPal payments and PayPal transfer e-mails already in the database (cheap, every run). */
function upd_scan_db(int $cid): int {
    $quiet = setting_get($cid, 'upd_base_db', '') !== '1';
    $since = gmdate('c', time() - 45 * 86400);
    $have = upd_existing($cid); $new = 0; $co = '/admin/company/' . $cid;
    $s = db()->prepare("SELECT * FROM paypal_disputes WHERE company_id=? AND (COALESCE(opened_at,'') > ? OR COALESCE(updated_at,'') > ?)");
    $s->execute([$cid, $since, $since]);
    foreach ($s->fetchAll() as $d) {
        $amt = (float)($d['amount'] ?? 0); $cur = (string)(($d['currency'] ?? '') ?: 'USD'); $who = trim((string)($d['buyer_name'] ?? ''));
        $res = cb_result($d); $did = (string)$d['dispute_id'];
        $detail = implode(' · ', array_filter([$who, dispute_reason_label((string)($d['reason'] ?? '')), (string)($d['order_uid'] ?? '') !== '' ? 'Paid through {brand}' : 'Paid directly in PayPal', $did]));
        if ((string)($d['opened_at'] ?? '') !== '') $new += (int)upd_put($cid, $have, 'chargeback', $did, ['title' => 'New chargeback · ' . money($amt, $cur), 'detail' => $detail, 'amount' => $amt, 'currency' => $cur, 'state' => $res, 'url' => $co . '/chargebacks', 'at' => (string)$d['opened_at']], $quiet);
        if (in_array($res, ['won', 'lost', 'refunded'], true)) {
            $why = cb_decision_label((string)(($d['outcome_reason'] ?? '') ?: ($d['outcome_code'] ?? '')));
            $new += (int)upd_put($cid, $have, 'cb_result', $did, ['title' => ['won' => 'Chargeback won', 'lost' => 'Chargeback lost', 'refunded' => 'Chargeback refunded'][$res] . ' · ' . money($amt, $cur), 'detail' => implode(' · ', array_filter([$who, $why, $did])), 'amount' => $amt, 'currency' => $cur, 'state' => $res, 'url' => $co . '/chargebacks', 'at' => (string)(($d['updated_at'] ?? '') ?: ($d['synced_at'] ?? ''))], $quiet);
        }
    }
    // Chargebacks on card gateways (Authorize.Net / NMI ... notices) live on the order.
    $s = db()->prepare("SELECT uid, amount, currency, customer_name, gateway, dispute_opened_at FROM orders WHERE company_id=? AND gateway<>'paypal' AND COALESCE(dispute_opened_at,'') > ?");
    $s->execute([$cid, $since]);
    foreach ($s->fetchAll() as $o) {
        $cur = (string)(($o['currency'] ?? '') ?: 'USD');
        $new += (int)upd_put($cid, $have, 'chargeback', 'order:' . $o['uid'], ['title' => 'New chargeback · ' . money((float)$o['amount'], $cur), 'detail' => implode(' · ', array_filter([trim((string)$o['customer_name']), gateway_label((string)$o['gateway']), 'Paid through {brand}'])), 'amount' => (float)$o['amount'], 'currency' => $cur, 'state' => 'review', 'url' => $co . '/chargebacks', 'at' => (string)$o['dispute_opened_at']], $quiet, true);
    }
    $s = db()->prepare("SELECT txn_id, amount, currency, payer_name, payer_email, paid_at FROM pp_direct WHERE company_id=? AND hidden=0 AND COALESCE(paid_at,'') > ?");
    $s->execute([$cid, $since]);
    foreach ($s->fetchAll() as $p) {
        $cur = (string)(($p['currency'] ?? '') ?: 'USD');
        $new += (int)upd_put($cid, $have, 'direct', (string)$p['txn_id'], ['title' => 'New direct PayPal payment · ' . money((float)$p['amount'], $cur), 'detail' => implode(' · ', array_filter([trim((string)$p['payer_name']), (string)$p['payer_email'], 'not through {brand}'])), 'amount' => (float)$p['amount'], 'currency' => $cur, 'url' => $co . '/direct', 'at' => (string)$p['paid_at']], $quiet, true);
    }
    // PayPal's "Your transfer request is processing" e-mail arrives hours before the transfer is in PayPal's books.
    $s = db()->prepare('SELECT txn_id, bank, last4, amount, currency, mail_at FROM pp_bank_mail WHERE company_id=? AND mail_at > ? AND amount IS NOT NULL');
    $s->execute([$cid, $since]);
    foreach ($s->fetchAll() as $m) {
        $cur = (string)(($m['currency'] ?? '') ?: 'USD');
        $new += (int)upd_put($cid, $have, 'withdrawal', strtoupper((string)$m['txn_id']), ['title' => money((float)$m['amount'], $cur) . ' transfer to bank started', 'detail' => trim((string)$m['bank']) . ' x-' . $m['last4'], 'amount' => (float)$m['amount'], 'currency' => $cur, 'state' => 'on_the_way', 'url' => $co . '/finance?view=withdrawals', 'at' => (string)$m['mail_at']], $quiet, true);
    }
    if ($quiet) setting_set($cid, 'upd_base_db', '1');
    return $new;
}

/* Withdrawals, payments sent and Working Capital repayments from PayPal's books (last ~40 days, current month re-read). */
function upd_scan_pp(int $cid): array {
    $today = new DateTimeImmutable('today', ppm_tz());
    $rg = ['from' => $today->modify('-40 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')];
    $r = ppm_report($cid, $rg, true);
    if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '')];
    $quiet = setting_get($cid, 'upd_base_pp', '') !== '1';
    $have = upd_existing($cid); $new = 0; $co = '/admin/company/' . $cid;
    $banks = ppbank_map($cid); $auto = ppm_withdraw_bank($cid);
    $wd = ppm_rows_from($cid, $r, $rg, 'withdrawals');
    foreach ([['settled', $wd['rows']], ['on_the_way', $wd['pending']]] as [$state, $list]) {
        foreach ($list as $t) {
            $amt = -(float)$t['amount']; $cur = (string)($t['currency'] ?: 'USD'); $b = ppm_bank_of($t, $banks, $auto);
            if ($amt < 0) { $state2 = 'returned'; $title = money(abs($amt), $cur) . ' returned from the bank to PayPal'; }
            else { $state2 = $state; $title = money($amt, $cur) . ($state === 'settled' ? ' withdrawn to bank' : ' transfer to bank started'); }
            $how = (string)$t['code'] === 'T0400' ? 'Automatic transfer' : ((string)$t['code'] === 'T0403' ? 'You requested it' : '');
            $detail = implode(' · ', array_filter([$b ? $b['bank'] . ' x-' . $b['last4'] : 'Bank not named by PayPal', $how]));
            $new += (int)upd_put($cid, $have, 'withdrawal', strtoupper((string)$t['id']), ['title' => $title, 'detail' => $detail, 'amount' => abs($amt), 'currency' => $cur, 'state' => $state2, 'url' => $co . '/finance?view=withdrawals', 'at' => gmdate('c', (int)$t['ts'])], $quiet);
        }
    }
    foreach (ppm_rows_from($cid, $r, $rg, 'sent')['rows'] as $t) {
        $amt = abs((float)$t['amount']); $cur = (string)($t['currency'] ?: 'USD'); $wc = ppm_is_wc($t);
        $to = trim((string)$t['counterparty']) ?: 'a PayPal account';
        $note = mb_strimwidth(trim((string)($t['note'] ?? '') ?: (string)$t['subject']), 0, 120, '...');
        $detail = $wc ? 'PayPal loan repayment' : implode(' · ', array_filter([strcasecmp((string)($t['email'] ?? ''), $to) === 0 ? '' : (string)($t['email'] ?? ''), $note]));
        $new += (int)upd_put($cid, $have, $wc ? 'wc' : 'sent', (string)$t['id'], ['title' => money($amt, $cur) . ($wc ? ' paid to PayPal Working Capital' : ' sent to ' . $to), 'detail' => $detail, 'amount' => $amt, 'currency' => $cur, 'state' => 'done', 'url' => $co . '/finance?view=sent', 'at' => gmdate('c', (int)$t['ts'])], $quiet);
    }
    if ($quiet) setting_set($cid, 'upd_base_pp', '1');
    return ['ok' => true, 'new' => $new];
}

function upd_scan_due(): bool { return time() - (int)global_get('upd_scan_at', '0') >= UPD_SCAN_EVERY; }
/* Every company's database sources; PayPal for up to $ppMax companies whose books are due ($force = all now). */
function upd_scan_run(int $ppMax = 2, bool $force = false): array {
    global_set('upd_scan_at', (string)time());
    $out = ['new' => 0, 'pp' => []];
    foreach (db()->query('SELECT id FROM companies ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $cid = (int)$cid;
        try { $out['new'] += upd_scan_db($cid); } catch (\Throwable $e) { error_log('[farepay updates] db ' . $cid . ': ' . $e->getMessage()); }
        if (count($out['pp']) >= $ppMax || !paypal_configured($cid) || finance_cache_get($cid, 'pp:denied', 180)) continue;
        if (!$force && time() - (int)setting_get($cid, 'upd_pp_at', '0') < UPD_PP_EVERY) continue;
        setting_set($cid, 'upd_pp_at', (string)time());
        try { $r = upd_scan_pp($cid); } catch (\Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
        $out['pp'][$cid] = $r; $out['new'] += (int)($r['new'] ?? 0);
    }
    return $out;
}

function upd_unseen_count(): int {
    return (int)db()->query('SELECT COUNT(*) FROM pl_updates WHERE seen=0')->fetchColumn();
}
