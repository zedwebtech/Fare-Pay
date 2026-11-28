<?php
declare(strict_types=1);

/**
 * Finance: per-order fee / net (only when the gateway reports it), period summaries for
 * the company Finance dashboard, and PayPal's reporting API (balance, withdrawals, money
 * sent) with a small cache so the dashboard does not hammer PayPal.
 */

/* ---------- per-order fee info ---------- */
/* Standard card-processing rate used when a gateway does not report its fee (user choice):
 * 2.9 % + $0.30 per transaction, overridable per gateway account (settings a{id}:fee_est_pct / fee_est_fixed). */
const FEE_EST_PCT_DEFAULT = 2.9;
const FEE_EST_FIXED_DEFAULT = 0.30;
function fee_estimate_rates(int $cid, int $acct = 0): array {
    static $cache = [];
    $k = $cid . ':' . $acct;
    if (!isset($cache[$k])) {
        $pct = setting_get($cid, gws_key($acct, 'fee_est_pct'), '');
        $fix = setting_get($cid, gws_key($acct, 'fee_est_fixed'), '');
        $cache[$k] = ['pct' => is_numeric($pct) ? (float)$pct : FEE_EST_PCT_DEFAULT, 'fixed' => is_numeric($fix) ? (float)$fix : FEE_EST_FIXED_DEFAULT];
    }
    return $cache[$k];
}
function fee_estimate_label(array $r): string { return rtrim(rtrim(number_format($r['pct'], 2, '.', ''), '0'), '.') . '% + ' . money($r['fixed']); }
/* SQL: fee of a sale - the reported one, otherwise the standard estimate for its account. */
function sql_fee(string $o = 'o'): string {
    static $cases = null;
    if ($cases === null) {
        $cases = '';
        foreach (db()->query("SELECT company_id, skey FROM settings WHERE skey LIKE 'a%:fee_est_%' OR skey IN ('fee_est_pct','fee_est_fixed')")->fetchAll() as $r) {
            $acct = preg_match('/^a(\d+):/', (string)$r['skey'], $m) ? (int)$m[1] : 0;
            $k = (int)$r['company_id'] . ':' . $acct;
            $rates[$k] = fee_estimate_rates((int)$r['company_id'], $acct);
        }
        foreach ($rates ?? [] as $k => $rt) {
            [$c, $a] = explode(':', $k);
            $cases .= " WHEN $o.company_id=$c AND COALESCE($o.gw_account_id,0)=$a THEN ROUND($o.amount*" . ($rt['pct'] / 100) . "+" . $rt['fixed'] . ",2)";
        }
    }
    $def = "ROUND($o.amount*" . (FEE_EST_PCT_DEFAULT / 100) . "+" . FEE_EST_FIXED_DEFAULT . ",2)";
    return "(COALESCE(CASE WHEN $o.net_amount IS NOT NULL THEN $o.fee_amount END, " . ($cases !== '' ? "CASE$cases ELSE $def END" : $def) . ")*" . sql_fx($o) . ")";
}
/* ['gross','fee','net','reported','estimated'] - estimated=true when the standard rate was applied. */
function order_fee_info(array $o): array {
    $gross = round((float)($o['amount'] ?? 0), 2);
    $ok = in_array((string)($o['status'] ?? ''), ['paid', 'refunded', 'partially_refunded', 'disputed'], true);
    if (!$ok) return ['gross' => $gross, 'fee' => null, 'net' => null, 'reported' => false, 'estimated' => false];
    if (isset($o['net_amount']) && $o['net_amount'] !== null && $o['net_amount'] !== '') {
        return ['gross' => $gross, 'fee' => round((float)($o['fee_amount'] ?? 0), 2), 'net' => round((float)$o['net_amount'], 2), 'reported' => true, 'estimated' => false];
    }
    $r = fee_estimate_rates((int)($o['company_id'] ?? 0), (int)($o['gw_account_id'] ?? 0));
    $fee = round($gross * $r['pct'] / 100 + $r['fixed'], 2);
    return ['gross' => $gross, 'fee' => $fee, 'net' => round($gross - $fee, 2), 'reported' => false, 'estimated' => true, 'rates' => $r];
}
/* Gateways that tell us the fee per transaction. */
function gateway_reports_fees(string $g): bool { return in_array($g, ['paypal', 'stripe'], true); }
/* Amount cell: charged on top, "net $x · fee $y" under it ("fee $y est." when the standard rate was applied). */
function amount_cell_html(array $o): string {
    $cur = (string)($o['currency'] ?? DEFAULT_CURRENCY);
    $fi = order_fee_info($o);
    $h = '<span class="font-semibold" data-testid="amt-gross-' . h((string)($o['uid'] ?? '')) . '">' . h(money($fi['gross'], $cur)) . '</span>';
    if (!in_array((string)($o['status'] ?? ''), ['paid', 'refunded', 'partially_refunded', 'disputed'], true)) return $h;
    if (!currency_is_usd($cur)) $h .= '<span class="block text-[11px] font-semibold text-amber-700 whitespace-nowrap" data-testid="amt-usd-' . h((string)($o['uid'] ?? '')) . '">' . h(fx_usd_note($o)) . '</span>';
    if ($fi['reported']) {
        $h .= '<span class="block text-[11px] font-medium text-emerald-700 whitespace-nowrap" data-testid="amt-net-' . h((string)($o['uid'] ?? '')) . '">net ' . h(money((float)$fi['net'], $cur)) . ' <span class="text-slate-400">&middot; fee ' . h(money((float)$fi['fee'], $cur)) . '</span></span>';
    } else {
        $h .= '<span class="block text-[11px] font-medium text-emerald-700 whitespace-nowrap" title="' . h(gateway_display_name((string)($o['gateway'] ?? ''))) . ' does not report per-transaction fees - standard rate ' . h(fee_estimate_label($fi['rates'])) . ' applied" data-testid="amt-net-' . h((string)($o['uid'] ?? '')) . '">net ' . h(money((float)$fi['net'], $cur)) . ' <span class="text-slate-400">&middot; fee ' . h(money((float)$fi['fee'], $cur)) . ' <span class="text-[9px] uppercase">est.</span></span></span>';
    }
    return $h;
}
/* Stripe: latest_charge.balance_transaction {amount, fee, net} in cents. */
function stripe_breakdown_from_raw(?string $raw): ?array {
    if ($raw === null || strpos($raw, 'balance_transaction') === false) return null;
    $j = json_decode($raw, true);
    if (!is_array($j)) return null;
    $bt = $j['latest_charge']['balance_transaction'] ?? ($j['balance_transaction'] ?? null);
    if (!is_array($bt) || !isset($bt['fee'], $bt['net'])) return null;
    return ['gross' => round(((int)($bt['amount'] ?? 0)) / 100, 2), 'fee' => round(((int)$bt['fee']) / 100, 2), 'net' => round(((int)$bt['net']) / 100, 2), 'currency' => strtoupper((string)($bt['currency'] ?? 'usd'))];
}

/* ---------- period selection ---------- */
/* ['key','from','to','label'] from ?period=&from=&to=; 'from'/'to' are Y-m-d or null (all time). */
function finance_period(array $g): array {
    $key = (string)($g['period'] ?? 'month');
    $today = gmdate('Y-m-d');
    switch ($key) {
        case 'today': return ['key' => 'today', 'from' => $today, 'to' => $today, 'label' => 'Today'];
        case '7d':    return ['key' => '7d', 'from' => gmdate('Y-m-d', strtotime('-6 days')), 'to' => $today, 'label' => 'Last 7 days'];
        case '30d':   return ['key' => '30d', 'from' => gmdate('Y-m-d', strtotime('-29 days')), 'to' => $today, 'label' => 'Last 30 days'];
        case 'all':   return ['key' => 'all', 'from' => null, 'to' => null, 'label' => 'All time'];
        case 'custom':
            $valid = function ($v): bool { $d = DateTime::createFromFormat('!Y-m-d', (string)$v); return $d !== false && $d->format('Y-m-d') === (string)$v; };
            $f = $valid($g['from'] ?? '') ? (string)$g['from'] : gmdate('Y-m-01');
            $t = $valid($g['to'] ?? '') ? (string)$g['to'] : $today;
            if ($t < $f) [$f, $t] = [$t, $f];
            return ['key' => 'custom', 'from' => $f, 'to' => $t, 'label' => date('M j, Y', strtotime($f)) . ' – ' . date('M j, Y', strtotime($t))];
        default:      return ['key' => 'month', 'from' => gmdate('Y-m-01'), 'to' => $today, 'label' => date('F Y')];
    }
}
function finance_range_sql(?string $from, ?string $to, string $col = 'o.created_at'): string {
    $w = [];
    if ($from) $w[] = "substr($col,1,10) >= '" . $from . "'";
    if ($to)   $w[] = "substr($col,1,10) <= '" . $to . "'";
    return $w ? ' AND ' . implode(' AND ', $w) : '';
}

/* ---------- company summary ---------- */
function finance_summary(int $cid, ?string $from, ?string $to): array {
    fx_backfill();
    $r = finance_range_sql($from, $to);
    $base = "FROM orders o WHERE o.company_id=$cid AND " . sql_visible_orders('o') . $r;
    $row = db()->query("SELECT
        COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_amt('o') . " ELSE 0 END),0) gross,
        SUM(CASE WHEN " . sql_sale('o') . " THEN 1 ELSE 0 END) payments,
        COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_fee('o') . " ELSE 0 END),0) fees,
        COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_amt('o') . " - " . sql_fee('o') . " ELSE 0 END),0) net_reported,
        COALESCE(SUM(CASE WHEN " . sql_sale('o') . " AND o.net_amount IS NOT NULL THEN " . sql_amt('o') . " ELSE 0 END),0) gross_reported,
        SUM(CASE WHEN " . sql_sale('o') . " AND o.net_amount IS NOT NULL THEN 1 ELSE 0 END) payments_reported,
        " . sql_refund_sum('o') . " refunds,
        " . sql_cb_sum('o') . " chargebacks,
        SUM(CASE WHEN o.status='failed' THEN 1 ELSE 0 END) failed,
        SUM(CASE WHEN o.status='pending' THEN 1 ELSE 0 END) pending,
        SUM(CASE WHEN " . sql_paid_on_retry('o') . " THEN 1 ELSE 0 END) retried
        $base")->fetch();
    $s = ['gross' => (float)$row['gross'], 'payments' => (int)$row['payments'], 'fees' => (float)$row['fees'], 'net_reported' => (float)$row['net_reported'],
        'gross_reported' => (float)$row['gross_reported'], 'payments_reported' => (int)$row['payments_reported'], 'refunds' => (float)$row['refunds'],
        'chargebacks' => (float)$row['chargebacks'], 'failed' => (int)$row['failed'], 'pending' => (int)$row['pending'], 'retried' => (int)$row['retried']];
    $s['gross_unreported'] = round($s['gross'] - $s['gross_reported'], 2); // sales whose fee is the standard estimate
    $s['net'] = $s['net_reported']; // every sale minus its (reported or estimated) fee
    $s['net_after'] = round($s['net'] - $s['refunds'] - $s['chargebacks'], 2); // what is left after fees, refunds & chargebacks
    $s['approval'] = ($s['payments'] + $s['failed']) > 0 ? (int)round($s['payments'] / ($s['payments'] + $s['failed']) * 100) : 0;
    // By gateway account
    $s['by_gateway'] = [];
    foreach (db()->query("SELECT o.gateway, COALESCE(o.gw_account_id,0) acct, COALESCE(o.gw_account_name,'') nm,
            SUM(CASE WHEN " . sql_sale('o') . " THEN 1 ELSE 0 END) n, COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_amt('o') . " ELSE 0 END),0) gross,
            COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_fee('o') . " ELSE 0 END),0) fees, COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_amt('o') . " - " . sql_fee('o') . " ELSE 0 END),0) net,
            SUM(CASE WHEN " . sql_sale('o') . " AND o.net_amount IS NOT NULL THEN 1 ELSE 0 END) n_rep,
            COALESCE(SUM(CASE WHEN " . sql_sale('o') . " AND o.net_amount IS NULL THEN " . sql_amt('o') . " ELSE 0 END),0) gross_unrep,
            " . sql_refund_sum('o') . " refunds, " . sql_cb_sum('o') . " chargebacks, SUM(CASE WHEN o.status='failed' THEN 1 ELSE 0 END) failed
            $base GROUP BY o.gateway, acct, nm ORDER BY gross DESC")->fetchAll() as $g) {
        if ((int)$g['n'] === 0 && (int)$g['failed'] === 0) continue;
        $label = gateway_display_name((string)$g['gateway']);
        $m = order_gateway_merchant_short(['gateway' => $g['gateway'], 'company_id' => $cid, 'gw_account_id' => (int)$g['acct'], 'gw_account_name' => $g['nm']]);
        $s['by_gateway'][] = ['gateway' => (string)$g['gateway'], 'label' => $label . ($m !== '' ? ' · ' . $m : ''), 'n' => (int)$g['n'], 'gross' => (float)$g['gross'],
            'fees' => (float)$g['fees'], 'net' => round((float)$g['net'], 2), 'reported' => (int)$g['n_rep'] > 0, 'n_unrep' => (int)$g['n'] - (int)$g['n_rep'], 'rates' => fee_estimate_rates($cid, (int)$g['acct']), 'refunds' => (float)$g['refunds'], 'chargebacks' => (float)$g['chargebacks'], 'failed' => (int)$g['failed']];
    }
    // Time series: daily up to 62 days, otherwise monthly
    $days = ($from && $to) ? (int)((strtotime($to) - strtotime($from)) / 86400) + 1 : 9999;
    $bucket = $days <= 62 ? 'substr(o.created_at,1,10)' : 'substr(o.created_at,1,7)';
    $s['series_unit'] = $days <= 62 ? 'day' : 'month';
    $s['series'] = [];
    foreach (db()->query("SELECT $bucket b, COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_amt('o') . " ELSE 0 END),0) gross,
            COALESCE(SUM(CASE WHEN " . sql_sale('o') . " THEN " . sql_fee('o') . " ELSE 0 END),0) fees,
            " . sql_refund_sum('o') . " refunds, " . sql_cb_sum('o') . " chargebacks, SUM(CASE WHEN " . sql_sale('o') . " THEN 1 ELSE 0 END) n
            $base GROUP BY b ORDER BY b")->fetchAll() as $p) {
        $s['series'][] = ['b' => (string)$p['b'], 'gross' => (float)$p['gross'], 'fees' => (float)$p['fees'], 'refunds' => (float)$p['refunds'], 'chargebacks' => (float)$p['chargebacks'], 'n' => (int)$p['n'],
            'net' => round((float)$p['gross'] - (float)$p['fees'] - (float)$p['refunds'] - (float)$p['chargebacks'], 2)];
    }
    // Fill empty days so the chart has a continuous axis
    if ($s['series_unit'] === 'day' && $from && $to) {
        $have = array_column($s['series'], null, 'b'); $filled = [];
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) { $k = gmdate('Y-m-d', $d); $filled[] = $have[$k] ?? ['b' => $k, 'gross' => 0.0, 'fees' => 0.0, 'refunds' => 0.0, 'chargebacks' => 0.0, 'n' => 0, 'net' => 0.0]; }
        $s['series'] = $filled;
    }
    return $s;
}

/* ---------- small cache for gateway reporting calls ---------- */
function finance_cache_get(int $cid, string $key, int $ttl): ?array {
    $st = db()->prepare('SELECT payload, fetched_at FROM finance_cache WHERE company_id=? AND ckey=?');
    $st->execute([$cid, $key]);
    $r = $st->fetch();
    if (!$r) return null;
    if (strtotime((string)$r['fetched_at']) < time() - $ttl) return null;
    $j = json_decode((string)$r['payload'], true);
    return is_array($j) ? $j : null;
}
function finance_cache_set(int $cid, string $key, array $payload): void {
    db()->prepare('DELETE FROM finance_cache WHERE company_id=? AND ckey=?')->execute([$cid, $key]);
    db()->prepare('INSERT INTO finance_cache (company_id, ckey, payload, fetched_at) VALUES (?,?,?,?)')->execute([$cid, $key, json_encode($payload), gmdate('c')]);
}
function finance_cache_clear(int $cid): void { db()->prepare('DELETE FROM finance_cache WHERE company_id=?')->execute([$cid]); }
/* "Refresh from PayPal": drop balance, permission marker and the current month - past months stay cached. */
function finance_cache_refresh(int $cid): void { db()->prepare("DELETE FROM finance_cache WHERE company_id=? AND (ckey NOT LIKE 'pp:m2:%' OR ckey=?)")->execute([$cid, 'pp:m2:' . gmdate('Y-m')]); }

/* ---------- PayPal reporting (needs "Transaction Search" ticked on the REST app) ---------- */
function paypal_reporting_get(int $cid, string $path): array {
    // A refused permission is remembered for 3 min (the Refresh button clears it) so that a page
    // load does not terminate the live checkout token again and again.
    if ($c = finance_cache_get($cid, 'pp:denied', 180)) return $c;
    $cfg = paypal_cfg($cid);
    $token = paypal_token($cfg);
    [$status, $raw] = gw_curl('GET', $cfg['base'] . $path, ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept-Language: en_US']);
    $data = json_decode($raw, true);
    $denied = fn($st, $d) => $st === 403 || (is_array($d) && in_array($d['name'] ?? '', ['NOT_AUTHORIZED', 'PERMISSION_DENIED'], true));
    if ($denied($status, $data)) {
        // PayPal hands out the same cached access token for up to 9 h, so a permission ticked in the
        // developer dashboard is missing from it until the token is terminated and re-issued.
        $token = paypal_token_fresh($cfg, $token);
        [$status, $raw] = gw_curl('GET', $cfg['base'] . $path, ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept-Language: en_US']);
        $data = json_decode($raw, true);
    }
    if ($denied($status, $data)) {
        $out = ['ok' => false, 'error' => 'not_authorized', 'scopes' => paypal_token_scopes($cfg), 'checked_at' => gmdate('c')];
        finance_cache_set($cid, 'pp:denied', $out);
        return $out;
    }
    if ($status < 200 || $status >= 300 || !is_array($data)) return ['ok' => false, 'error' => 'http_' . $status, 'message' => is_array($data) ? (string)($data['message'] ?? '') : substr($raw, 0, 200)];
    return ['ok' => true, 'data' => $data];
}
/* Terminate the cached token and get a new one (picks up permissions enabled after the old token was issued). */
function paypal_token_fresh(array $cfg, string $current): string {
    gw_curl('POST', $cfg['base'] . '/v1/oauth2/token/terminate', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], 'token=' . rawurlencode($current), $cfg['client_id'] . ':' . $cfg['secret']);
    return paypal_token($cfg, true);
}
/* Scopes PayPal currently grants this app (to tell "feature not enabled" from other 403s). */
function paypal_token_scopes(array $cfg): array {
    [$st, $raw] = gw_curl('POST', $cfg['base'] . '/v1/oauth2/token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], 'grant_type=client_credentials', $cfg['client_id'] . ':' . $cfg['secret']);
    $d = json_decode($raw, true);
    return $st === 200 && is_array($d) ? array_values(array_filter(explode(' ', (string)($d['scope'] ?? '')))) : [];
}
/* Current PayPal balance(s). Cached 30 minutes. */
function paypal_balance(int $cid, bool $force = false): array {
    if (!paypal_configured($cid)) return ['ok' => false, 'error' => 'not_configured'];
    if (!$force && ($c = finance_cache_get($cid, 'pp:balance', 1800))) return $c;
    $r = paypal_reporting_get($cid, '/v1/reporting/balances?currency_code=ALL');
    if ($r['ok']) {
        $out = ['ok' => true, 'balances' => [], 'as_of' => (string)($r['data']['as_of_time'] ?? gmdate('c'))];
        foreach (($r['data']['balances'] ?? []) as $b) $out['balances'][] = ['currency' => (string)($b['currency'] ?? ''), 'total' => (float)($b['total_balance']['value'] ?? 0), 'available' => (float)($b['available_balance']['value'] ?? 0), 'withheld' => (float)($b['withheld_balance']['value'] ?? 0), 'primary' => !empty($b['primary'])];
        finance_cache_set($cid, 'pp:balance', $out);
        return $out;
    }
    return $r;
}
/* PayPal's Reporting balance is a snapshot that runs up to ~3 h behind the live ledger (its as_of_time).
 * Everything FARE PAY captured, refunded, saw disputed or released from hold since that moment is known in
 * real time, so it is applied on top - that is the figure the PayPal dashboard shows. Never cached. */
function paypal_balance_live(int $cid, array $bal): array {
    if (empty($bal['ok']) || empty($bal['balances'])) return $bal;
    $asOf = strtotime((string)($bal['as_of'] ?? '')) ?: time();
    $bal['reported'] = $bal['balances'];
    $adj = ['as_of' => (string)($bal['as_of'] ?? ''), 'payments' => 0, 'incoming' => 0.0, 'refunds_n' => 0, 'refunds' => 0.0, 'disputes_n' => 0, 'disputes' => 0.0, 'holds_n' => 0, 'holds' => 0.0, 'released_n' => 0, 'released' => 0.0];
    $win = gmdate('c', $asOf - 86400);
    $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND gateway='paypal' AND (created_at > ? OR COALESCE(hold_released_at,'') > ? OR COALESCE(refunded_at,'') > ? OR COALESCE(dispute_opened_at,'') > ?)");
    $st->execute([$cid, $win, $win, $win, $win]);
    $after = fn($v) => trim((string)$v) !== '' && (strtotime((string)$v) ?: 0) > $asOf;
    $money = ['paid', 'refunded', 'partially_refunded', 'disputed'];
    foreach ($st->fetchAll() as $o) {
        $s = (string)$o['status']; $gross = (float)$o['amount']; $net = (float)order_fee_info($o)['net'];
        $d = ['available' => 0.0, 'withheld' => 0.0];
        if ($after($o['created_at'])) {
            if ($s === 'pending' && order_is_on_hold($o)) { $d['withheld'] += $gross; $adj['holds'] += $gross; $adj['holds_n']++; }
            elseif (in_array($s, $money, true)) { $d['available'] += $net; $adj['incoming'] += $net; $adj['payments']++; }
        } elseif (in_array($s, $money, true) && $after($o['hold_released_at'] ?? '')) { $d['withheld'] -= $gross; $d['available'] += $net; $adj['released'] += $net; $adj['released_n']++; }
        if (in_array($s, ['refunded', 'partially_refunded'], true) && $after($o['refunded_at'] ?? '')) { $amt = (float)(($o['refunded_amount'] ?? 0) ?: $gross); $d['available'] -= $amt; $adj['refunds'] += $amt; $adj['refunds_n']++; }
        if ($s === 'disputed' && $after($o['dispute_opened_at'] ?? '')) { $d['available'] -= $gross; $d['withheld'] += $gross; $adj['disputes'] += $gross; $adj['disputes_n']++; }
        if ($d['available'] == 0.0 && $d['withheld'] == 0.0) continue;
        $cur = strtoupper((string)(($o['currency'] ?? '') ?: 'USD')); $hit = null;
        foreach ($bal['balances'] as $i => $b) if (strtoupper((string)$b['currency']) === $cur) { $hit = $i; break; }
        if ($hit === null) foreach ($bal['balances'] as $i => $b) if (!empty($b['primary'])) { $hit = $i; break; }
        if ($hit === null) $hit = 0;
        $bal['balances'][$hit]['available'] = round($bal['balances'][$hit]['available'] + $d['available'], 2);
        $bal['balances'][$hit]['withheld'] = round(max(0.0, $bal['balances'][$hit]['withheld'] + $d['withheld']), 2);
        $bal['balances'][$hit]['total'] = round($bal['balances'][$hit]['available'] + $bal['balances'][$hit]['withheld'], 2);
    }
    $adj['n'] = $adj['payments'] + $adj['refunds_n'] + $adj['disputes_n'] + $adj['holds_n'] + $adj['released_n'];
    $bal['adjust'] = $adj;
    return $bal;
}
/* Human line for the adjustment: "+ $193.93 from 1 payment received since · - $50.00 refunded". */
function paypal_balance_adjust_text(array $adj, string $cur = 'USD'): string {
    $p = [];
    if ($adj['payments'] > 0) $p[] = '+ ' . money($adj['incoming'], $cur) . ' from ' . $adj['payments'] . ' payment' . ($adj['payments'] === 1 ? '' : 's') . ' received since';
    if ($adj['released_n'] > 0) $p[] = '+ ' . money($adj['released'], $cur) . ' released from hold';
    if ($adj['holds_n'] > 0) $p[] = money($adj['holds'], $cur) . ' newly on hold';
    if ($adj['refunds_n'] > 0) $p[] = '- ' . money($adj['refunds'], $cur) . ' refunded';
    if ($adj['disputes_n'] > 0) $p[] = '- ' . money($adj['disputes'], $cur) . ' disputed';
    return implode(' · ', $p);
}
/* Every PayPal account transaction between two dates (31-day chunks, all pages). Cached 1 h (6 h for closed periods). */
function paypal_report_transactions(int $cid, string $from, string $to, bool $force = false): array {
    if (!paypal_configured($cid)) return ['ok' => false, 'error' => 'not_configured'];
    // Fetched and cached per calendar month (PayPal allows <= 31 days per call): past months are
    // kept 7 days, the current month 1 hour, so switching periods or refreshing stays fast.
    $all = []; $fetched = ''; $lastRefreshed = '';
    $m = strtotime(substr($from, 0, 7) . '-01T00:00:00Z'); $last = strtotime(substr($to, 0, 7) . '-01T00:00:00Z');
    $fromTs = strtotime($from . 'T00:00:00Z'); $toTs = strtotime($to . 'T23:59:59Z');
    $calls = 0;
    while ($m <= $last && $calls < 40) {
        $ym = gmdate('Y-m', $m); $cur = $ym === gmdate('Y-m') || $ym === gmdate('Y-m', time() - 2 * 86400); // last month stays "current" 2 more days (PayPal books late)
        $key = 'pp:m2:' . $ym;
        $c = $force && $cur ? null : finance_cache_get($cid, $key, $cur ? 3600 : 7 * 86400);
        if ($c !== null && $cur && !array_key_exists('last_refreshed', $c)) $c = null; // cached before PayPal's cut-off time was recorded: refetch
        if ($c === null) {
            // Page time budget (all-companies Finance): the rest is fetched in the background.
            if (!empty($GLOBALS['pl_pp_deadline']) && microtime(true) > $GLOBALS['pl_pp_deadline']) return ['ok' => false, 'error' => 'loading'];
            $mStart = $m; $mEnd = min(strtotime(gmdate('Y-m-t', $m) . 'T23:59:59Z'), time());
            $rows = []; $page = 1; $lr = '';
            do {
                $q = '/v1/reporting/transactions?start_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $mStart)) . '&end_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $mEnd)) . '&fields=transaction_info,payer_info&page_size=500&page=' . $page;
                $r = paypal_reporting_get($cid, $q); $calls++;
                if (!$r['ok']) return $r;
                foreach (($r['data']['transaction_details'] ?? []) as $t) $rows[] = paypal_report_row($t);
                if (!empty($r['data']['last_refreshed_datetime'])) $lr = (string)$r['data']['last_refreshed_datetime'];
                $pages = (int)($r['data']['total_pages'] ?? 1);
                $page++;
            } while ($page <= $pages && $calls < 40);
            $c = ['rows' => $rows, 'fetched_at' => gmdate('c'), 'last_refreshed' => $lr];
            finance_cache_set($cid, $key, $c);
        }
        foreach ($c['rows'] as $t) { $ts = strtotime((string)$t['date']); if ($ts >= $fromTs && $ts <= $toTs) $all[] = $t; }
        if ($fetched === '' || $c['fetched_at'] > $fetched) $fetched = $c['fetched_at'];
        if (!empty($c['last_refreshed']) && $c['last_refreshed'] > $lastRefreshed) $lastRefreshed = (string)$c['last_refreshed'];
        $m = strtotime(gmdate('Y-m-01', $m) . ' +1 month');
    }
    return ['ok' => true, 'transactions' => $all, 'fetched_at' => $fetched, 'last_refreshed' => $lastRefreshed];
}
/* PayPal's Transaction Search runs up to ~3 h behind its ledger (last_refreshed_datetime). FARE PAY saw every
 * capture, refund and dispute of its own orders the moment it happened, so those that PayPal has not booked yet
 * are added as "live" rows (same shape as PayPal's) - never duplicating a transaction PayPal already lists. */
function paypal_live_rows(int $cid, string $from, string $to, int $sinceTs, array $seen): array {
    $rows = [];
    $since = gmdate('c', $sinceTs);
    $fromTs = strtotime($from . 'T00:00:00Z'); $toTs = strtotime($to . 'T23:59:59Z');
    $st = db()->prepare("SELECT o.*, l.title AS link_title FROM orders o LEFT JOIN payment_links l ON l.id=o.link_id WHERE o.company_id=? AND o.gateway='paypal' AND o.status IN ('paid','pending','refunded','partially_refunded','disputed') AND (o.created_at > ? OR COALESCE(o.refunded_at,'') > ? OR COALESCE(o.dispute_opened_at,'') > ?) ORDER BY o.created_at");
    $st->execute([$cid, $since, $since, $since]);
    $in = fn(int $ts) => $ts > $sinceTs && $ts >= $fromTs && $ts <= $toTs;
    foreach ($st->fetchAll() as $o) {
        $s = (string)$o['status']; $txn = (string)($o['txn_id'] ?? ''); $cur = strtoupper((string)(($o['currency'] ?? '') ?: 'USD'));
        if ($s === 'pending' && !order_is_on_hold($o)) continue; // abandoned checkout - nothing was captured
        $who = trim((string)($o['customer_name'] ?? '')) ?: (string)($o['customer_email'] ?? '');
        $base = ['currency' => $cur, 'balance' => null, 'counterparty' => $who, 'live' => true, 'order_uid' => (string)$o['uid']];
        $ts = strtotime((string)$o['created_at']) ?: 0;
        if ($in($ts) && ($txn === '' || !isset($seen[$txn]))) {
            $fi = order_fee_info($o);
            $rows[] = $base + ['id' => $txn, 'code' => 'T0006', 'status' => $s === 'pending' ? 'P' : 'S', 'amount' => (float)$o['amount'], 'fee' => -(float)($fi['fee'] ?? 0), 'date' => gmdate('c', $ts), 'subject' => (string)($o['link_title'] ?? '')];
        }
        if (in_array($s, ['refunded', 'partially_refunded'], true) && ($rt = strtotime((string)($o['refunded_at'] ?? '')) ?: 0) && $in($rt)) {
            $rows[] = $base + ['id' => $txn !== '' ? $txn . '-RF' : '', 'code' => 'T1107', 'status' => 'S', 'amount' => -(float)((($o['refunded_amount'] ?? 0) ?: $o['amount'])), 'fee' => 0.0, 'date' => gmdate('c', $rt), 'subject' => 'Refund'];
        }
        if ($s === 'disputed' && ($dt = strtotime((string)($o['dispute_opened_at'] ?? '')) ?: 0) && $in($dt)) {
            $rows[] = $base + ['id' => $txn !== '' ? $txn . '-CB' : '', 'code' => 'T1201', 'status' => 'S', 'amount' => -(float)$o['amount'], 'fee' => 0.0, 'date' => gmdate('c', $dt), 'subject' => 'Chargeback / dispute'];
        }
    }
    return $rows;
}
/* Compact row from a Transaction Search entry. */
function paypal_report_row(array $t): array {
    $i = $t['transaction_info'] ?? [];
    $p = $t['payer_info'] ?? [];
    return ['id' => (string)($i['transaction_id'] ?? ''), 'code' => (string)($i['transaction_event_code'] ?? ''), 'status' => (string)($i['transaction_status'] ?? ''),
        'amount' => (float)($i['transaction_amount']['value'] ?? 0), 'fee' => (float)($i['fee_amount']['value'] ?? 0), 'currency' => (string)($i['transaction_amount']['currency_code'] ?? 'USD'),
        'date' => (string)($i['transaction_initiation_date'] ?? ''), 'balance' => isset($i['ending_balance']['value']) ? (float)$i['ending_balance']['value'] : null,
        'subject' => preg_match('/^[A-Z]:\d/', (string)($i['transaction_subject'] ?? '')) ? '' : (string)($i['transaction_subject'] ?? ($i['transaction_note'] ?? '')), 'counterparty' => trim((string)($p['payer_name']['alternate_full_name'] ?? ($p['email_address'] ?? ''))),
        'email' => (string)($p['email_address'] ?? ''), 'bank_ref' => (string)($i['bank_reference_id'] ?? ''), 'updated' => (string)($i['transaction_updated_date'] ?? ''), 'note' => (string)($i['transaction_note'] ?? '')];
}
/* Bucket for a T-code + sign: received | sent | withdrawal | bank_in | refund | chargeback | fee | hold | other. */
function paypal_report_bucket(string $code, float $amount): string {
    $fam = substr($code, 0, 3);
    if ($fam === 'T04') return 'withdrawal';                   // to bank / card
    if ($fam === 'T03') return 'bank_in';                      // funding from bank
    if ($fam === 'T11') return $amount < 0 ? 'refund' : 'refund_in';
    if ($fam === 'T12') return 'chargeback';
    if ($fam === 'T01') return 'fee';
    if ($fam === 'T15' || $fam === 'T21') return 'hold';       // holds / reserves / adjustments
    if ($fam === 'T00' || $fam === 'T05' || $fam === 'T07' || $fam === 'T10' || $fam === 'T19' || $fam === 'T20') return $amount < 0 ? 'sent' : 'received';
    return $amount < 0 ? 'other_out' : 'other_in';
}
/* Totals for the Finance tab from PayPal's own books. */
function paypal_report_summary(int $cid, string $from, string $to, bool $force = false): array {
    $r = paypal_report_transactions($cid, $from, $to, $force);
    if (!$r['ok']) return $r;
    $s = ['ok' => true, 'received' => 0.0, 'received_n' => 0, 'fees' => 0.0, 'sent' => 0.0, 'sent_n' => 0, 'withdrawn' => 0.0, 'withdrawn_n' => 0, 'bank_in' => 0.0,
        'refunds' => 0.0, 'refunds_n' => 0, 'chargebacks' => 0.0, 'chargebacks_n' => 0, 'other_out' => 0.0, 'other_in' => 0.0, 'holds' => 0.0, 'rows' => [], 'fetched_at' => $r['fetched_at'] ?? '',
        'last_refreshed' => (string)($r['last_refreshed'] ?? ''), 'live_n' => 0, 'live_received' => 0.0];
    $lrTs = $s['last_refreshed'] !== '' ? (strtotime($s['last_refreshed']) ?: time()) : time();
    $seen = array_fill_keys(array_filter(array_column($r['transactions'], 'id')), true);
    $live = paypal_live_rows($cid, $from, $to, $lrTs, $seen);
    foreach ($live as $t) { $s['live_n']++; if ($t['amount'] > 0) $s['live_received'] += $t['amount']; }
    foreach (array_merge($r['transactions'], $live) as $t) {
        if (in_array($t['status'], ['D', 'F', 'V'], true)) continue; // denied / failed / reversed
        $b = paypal_report_bucket($t['code'], $t['amount']);
        $t['bucket'] = $b;
        if ($t['code'] === 'T0106') $t['subject'] = 'Chargeback / dispute fee';
        switch ($b) {
            case 'received':   $s['received'] += $t['amount']; $s['received_n']++; $s['fees'] += abs($t['fee']); break;
            case 'sent':       $s['sent'] += abs($t['amount']); $s['sent_n']++; $s['fees'] += abs($t['fee']); break;
            case 'withdrawal': $s['withdrawn'] += abs($t['amount']); $s['withdrawn_n']++; break;
            case 'bank_in':    $s['bank_in'] += abs($t['amount']); break;
            case 'refund':     $s['refunds'] += abs($t['amount']); $s['refunds_n']++; $s['fees'] += $t['fee']; break; // fee is negative (returned) on refunds
            case 'refund_in':  $s['other_in'] += $t['amount']; break;
            case 'chargeback': $s['chargebacks'] += abs($t['amount']); $s['chargebacks_n']++; $s['fees'] += abs($t['fee']); break;
            case 'fee':        $s['fees'] += abs($t['amount']); break;
            case 'hold':       $s['holds'] += $t['amount']; break;
            case 'other_out':  $s['other_out'] += abs($t['amount']); break;
            default:           $s['other_in'] += $t['amount'];
        }
        $s['rows'][] = $t;
    }
    foreach (['received', 'fees', 'sent', 'withdrawn', 'bank_in', 'refunds', 'chargebacks', 'other_out', 'other_in', 'holds'] as $k) $s[$k] = round($s[$k], 2);
    $s['net_received'] = round($s['received'] - $s['fees'], 2);
    $s['incoming'] = round($s['received'] + $s['bank_in'] + $s['other_in'], 2);
    $s['outgoing'] = round($s['sent'] + $s['withdrawn'] + $s['refunds'] + $s['chargebacks'] + $s['other_out'] + $s['fees'], 2);
    usort($s['rows'], fn($a, $b) => strcmp($b['date'], $a['date']));
    return $s;
}

/* Background pre-warm of the PayPal Finance figures so the Finance pages open instantly: refreshes the
 * current month (and any of the last 12 months about to expire) + balance shortly before the cache runs out.
 * Only for accounts PayPal already answered for - never for ones with a refused permission. */
function finance_warm_due(): array {
    $keys = []; for ($i = 0; $i < 12; $i++) $keys[] = 'pp:m2:' . gmdate('Y-m', strtotime(gmdate('Y-m-01') . " -$i month"));
    $now = time(); $due = [];
    $rows = db()->query("SELECT company_id, ckey, fetched_at FROM finance_cache WHERE ckey LIKE 'pp:%'")->fetchAll();
    $by = []; foreach ($rows as $r) $by[(int)$r['company_id']][(string)$r['ckey']] = strtotime((string)$r['fetched_at']) ?: 0;
    foreach ($by as $cid => $k) {
        if (isset($k['pp:denied']) || !array_intersect_key($k, array_flip($keys)) || !paypal_configured($cid)) continue;
        $age = fn(string $key) => isset($k[$key]) ? $now - $k[$key] : PHP_INT_MAX;
        $stale = $age($keys[0]) > 2700 || $age('pp:balance') > 1500;
        foreach (array_slice($keys, 1) as $key) if (isset($k[$key]) && $age($key) > 7 * 86400 - 3600) $stale = true;
        if ($stale) $due[] = $cid;
    }
    return $due;
}
function finance_warm_run(int $max = 2): int {
    $n = 0;
    foreach (array_slice(finance_warm_due(), 0, $max) as $cid) {
        $to = gmdate('Y-m-d');
        $k = db()->prepare("SELECT ckey FROM finance_cache WHERE company_id=? AND ckey LIKE 'pp:m2:%' ORDER BY ckey LIMIT 1"); $k->execute([$cid]);
        $from = max(substr((string)$k->fetchColumn(), 5) . '-01', gmdate('Y-m-d', strtotime($to . ' -366 days')));
        try { paypal_report_transactions($cid, $from, $to, true); paypal_balance($cid, true); $n++; } catch (\Throwable $e) {}
    }
    return $n;
}

/* Fetch the last 12 months of PayPal figures for every connected company (no time budget).
 * Runs after the all-companies Finance page was answered, when it could not fetch everything in time. */
function finance_fill_run(): int {
    @ignore_user_abort(true); @set_time_limit(300);
    $n = 0; $to = gmdate('Y-m-d'); $from = gmdate('Y-m-d', strtotime($to . ' -366 days'));
    foreach (db()->query('SELECT id FROM companies ORDER BY id')->fetchAll() as $c) {
        $cid = (int)$c['id'];
        if (!paypal_configured($cid) || finance_cache_get($cid, 'pp:denied', 180)) continue;
        try { if (!empty(paypal_report_transactions($cid, $from, $to)['ok'])) $n++; paypal_balance($cid); } catch (\Throwable $e) {}
    }
    return $n;
}
function finance_fill_background(): void {
    register_shutdown_function(function () {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        if ((int)global_get('fin_fill_last', '0') > time() - 120) return;
        global_set('fin_fill_last', (string)time());
        if (request_finish_for_client()) { finance_fill_run(); return; }
        background_kick('/cron?job=finfill&token=' . rawurlencode(mail_cron_token()));
    });
}
