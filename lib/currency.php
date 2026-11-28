<?php
declare(strict_types=1);

/* Currencies a link can be created in. USD is the default; every other one is paid through PayPal
 * (the card gateways take USD only). BRL / MYR / CNY are left out: PayPal accepts them only for
 * accounts registered in those countries. */
const PL_CURRENCIES = [
    'USD' => 'US Dollar', 'CAD' => 'Canadian Dollar', 'GBP' => 'British Pound', 'EUR' => 'Euro', 'AUD' => 'Australian Dollar',
    'NZD' => 'New Zealand Dollar', 'CHF' => 'Swiss Franc', 'SEK' => 'Swedish Krona', 'NOK' => 'Norwegian Krone', 'DKK' => 'Danish Krone',
    'PLN' => 'Polish Zloty', 'CZK' => 'Czech Koruna', 'HUF' => 'Hungarian Forint', 'JPY' => 'Japanese Yen', 'HKD' => 'Hong Kong Dollar',
    'SGD' => 'Singapore Dollar', 'MXN' => 'Mexican Peso', 'ILS' => 'Israeli New Shekel', 'PHP' => 'Philippine Peso', 'THB' => 'Thai Baht',
    'TWD' => 'New Taiwan Dollar',
];
const PL_ZERO_DECIMAL = ['HUF', 'JPY', 'TWD']; // PayPal accepts whole amounts only

function currency_valid(string $c): bool { return isset(PL_CURRENCIES[strtoupper(trim($c))]); }
function currency_norm(string $c): string { $c = strtoupper(trim($c)); return isset(PL_CURRENCIES[$c]) ? $c : DEFAULT_CURRENCY; }
function currency_is_usd(string $c): bool { return strtoupper(trim($c)) === '' || strtoupper(trim($c)) === 'USD'; }
function currency_decimals(string $c): int { return in_array(strtoupper($c), PL_ZERO_DECIMAL, true) ? 0 : 2; }
function currency_amount_str(float $a, string $c): string { return number_format($a, currency_decimals($c), '.', ''); }

/* <select> of the link currencies, USD first. */
function currency_select_html(string $name, string $sel, string $tid, string $cls, string $first = ''): string {
    $o = '<select name="' . h($name) . '" data-testid="' . h($tid) . '" class="' . h($cls) . '">';
    if ($first !== '') $o .= '<option value="">' . h($first) . '</option>';
    foreach (PL_CURRENCIES as $code => $label) $o .= '<option value="' . $code . '"' . ($code === $sel ? ' selected' : '') . ' data-testid="' . h($tid) . '-' . strtolower($code) . '">' . $code . ' - ' . h($label) . '</option>';
    return $o . '</select>';
}
/* One line under a currency picker. */
function currency_hint_html(string $tid): string {
    return '<span class="block text-[11px] text-slate-400 mt-1" data-testid="' . h($tid) . '">USD links use any gateway. Other currencies are paid through PayPal only (PayPal checkout and card through PayPal), and count in your totals in USD at PayPal\'s rate.</span>';
}
/* Currencies this company's PayPal account already holds (from the cached balance, no network call), or null. */
function paypal_held_currencies(int $cid): ?array {
    try { $b = finance_cache_get($cid, 'pp:balance', 7 * 86400); } catch (Throwable $e) { $b = null; }
    if (!is_array($b) || empty($b['ok'])) return null;
    return array_values(array_unique(array_map(fn($x) => strtoupper((string)($x['currency'] ?? '')), (array)($b['balances'] ?? []))));
}
/* What the admin must check in PayPal before sharing a link in $cur ('' when nothing is needed). */
function paypal_currency_setup_note(string $cur, ?array $held): string {
    if (currency_is_usd($cur)) return '';
    if ($held !== null && in_array(strtoupper($cur), $held, true)) return 'This PayPal account already holds ' . strtoupper($cur) . ', so ' . strtoupper($cur) . ' payments complete automatically.';
    return 'Before sharing: in PayPal open Account Settings > Payment preferences > Block payments > Update and set "Allow payments sent to me in a currency I do not hold" to "Yes, accept and convert them to U.S. Dollars". Otherwise PayPal holds each ' . strtoupper($cur) . ' payment until you press Accept in PayPal Activity.';
}
/* Link-create forms: a non-USD pick leaves only the PayPal options in the gateway list. */
function currency_pick_js(?array $held = null): string {
    return '<script>window.PL_PP_HELD=' . json_encode($held) . ';function plCurPick(s){var pn=document.getElementById("linkCurPp");if(pn){var c=s.value,h=window.PL_PP_HELD;pn.classList.toggle("hidden",c==="USD");pn.textContent=c==="USD"?"":(h&&h.indexOf(c)>=0?"This PayPal account already holds "+c+", so "+c+" payments complete automatically.":"Before sharing: in PayPal open Account Settings > Payment preferences > Block payments > Update and set \"Allow payments sent to me in a currency I do not hold\" to \"Yes, accept and convert them to U.S. Dollars\". Otherwise PayPal holds each "+c+" payment until you press Accept in PayPal Activity.");}var usd=s.value==="USD";var pm=s.form.querySelector("select[name=pay_method]");var b=s.form.querySelector("button");if(b){var any=pm?[].some.call(pm.options,function(o){return usd||o.value.indexOf("paypal")===0;}):usd;b.disabled=!any;b.classList.toggle("opacity-50",!any);b.classList.toggle("cursor-not-allowed",!any);}if(pm){[].forEach.call(pm.options,function(o){var pp=o.value.indexOf("paypal")===0;o.disabled=!usd&&!pp;o.hidden=!usd&&!pp;});var so=pm.options[pm.selectedIndex];if(!usd&&so&&so.disabled){var f=pm.querySelector("option[value=paypal_express]")||pm.querySelector("option[value=paypal]");if(f)pm.value=f.value;}}var n=document.getElementById("linkCurNoPp");if(n)n.classList.toggle("hidden",usd);var a=document.getElementById("linkAmountCur");if(a)a.textContent="("+s.value+")";var i=document.getElementById("linkAmount");if(i){var z=' . json_encode(PL_ZERO_DECIMAL) . '.indexOf(s.value)>=0;i.step=z?"1":"0.01";i.min=z?"1":"0.5";}}window.addEventListener("pageshow",function(){document.querySelectorAll("select[name=currency][onchange]").forEach(plCurPick);});</script>';
}
/* Whole-unit line items for HUF / JPY / TWD (rounded, remainder on the last line); other currencies unchanged. */
function line_items_for_currency(array $items, float $total, string $cur): array {
    if (currency_decimals($cur) !== 0 || !$items) return $items;
    $items = array_values($items); $total = round($total); $sum = 0.0; $n = count($items);
    foreach ($items as $i => $it) { $a = $i === $n - 1 ? $total - $sum : max(1.0, round((float)($it['amount'] ?? 0))); $items[$i]['amount'] = $a; $sum += $a; }
    if ($items[$n - 1]['amount'] < 1) return [['name' => (string)($items[0]['name'] ?? 'Payment'), 'amount' => $total] + array_diff_key($items[0], ['name' => 1, 'amount' => 1])];
    return $items;
}
/* PayPal's reason for a PENDING capture (capture resource or a whole order). */
function paypal_pending_reason(array $raw): string {
    $r = (string)($raw['status_details']['reason'] ?? ($raw['purchase_units'][0]['payments']['captures'][0]['status_details']['reason'] ?? ''));
    return strtoupper($r);
}
/* error_message for a PayPal hold. Starts with "On hold" (hold detection relies on it). */
function paypal_hold_note(array $raw, string $cur): string {
    $why = paypal_pending_reason($raw);
    $cur = strtoupper($cur ?: 'USD');
    if ($why === 'RECEIVING_PREFERENCE_MANDATES_MANUAL_ACTION') return 'On hold - waiting for you to accept this ' . $cur . ' payment in PayPal (the PayPal account is set to ask before taking ' . $cur . '). The customer paid; do not ask them to pay again. In PayPal open Activity, find this payment and press Accept. To accept ' . $cur . ' automatically from now on: Account Settings > Payment preferences > Block payments > Update > "Allow payments sent to me in a currency I do not hold" = "Yes, accept and convert them to U.S. Dollars".';
    return 'On hold - PayPal is reviewing this payment (security review, usually cleared within 24 hours). Do not ask the customer to pay again.' . ($why !== '' ? ' PayPal reason: ' . $why . '.' : '');
}
/* A non-USD link must use PayPal: [pay_method, gw_account_id] to store, or null when PayPal is not set up. */
function currency_pay_method(int $cid, string $cur, string $pm, int $acct): ?array {
    if (currency_is_usd($cur)) return [$pm, $acct];
    if (!paypal_configured($cid)) return null;
    return in_array($pm, ['paypal', 'paypal_express'], true) ? [$pm, 0] : ['paypal', 0];
}

/* ---------- USD value of a non-USD sale ---------- */
/* PayPal's own conversion from the capture (seller_receivable_breakdown.exchange_rate), USD per 1 unit. */
function fx_rate_from_paypal(?string $raw, string $cur): ?float {
    if ($raw === null || strpos($raw, 'exchange_rate') === false) return null;
    $j = json_decode($raw, true);
    if (!is_array($j)) return null;
    $brs = [];
    if (isset($j['seller_receivable_breakdown'])) $brs[] = $j['seller_receivable_breakdown'];
    if (isset($j['resource']['seller_receivable_breakdown'])) $brs[] = $j['resource']['seller_receivable_breakdown'];
    foreach (($j['purchase_units'] ?? []) as $pu) foreach (($pu['payments']['captures'] ?? []) as $cap) if (isset($cap['seller_receivable_breakdown'])) $brs[] = $cap['seller_receivable_breakdown'];
    foreach ($brs as $br) {
        $x = $br['exchange_rate'] ?? null;
        if (!$x || !isset($x['value'])) continue;
        $src = strtoupper((string)($x['source_currency'] ?? '')); $dst = strtoupper((string)($x['target_currency'] ?? ''));
        if ($src === strtoupper($cur) && $dst === 'USD' && (float)$x['value'] > 0) return (float)$x['value'];
        if ($src === 'USD' && $dst === strtoupper($cur) && (float)$x['value'] > 0) return 1 / (float)$x['value'];
    }
    return null;
}
/* Market rate (USD per 1 unit) when PayPal kept the money in that currency (no conversion happened). Cached per day. */
function fx_market_rate(string $cur): ?float {
    $cur = strtoupper($cur);
    $key = 'fx:' . gmdate('Y-m-d');
    try { $c = finance_cache_get(0, $key, 86400); if (is_array($c) && isset($c[$cur])) return (float)$c[$cur]; } catch (Throwable $e) {}
    foreach (['https://open.er-api.com/v6/latest/USD', 'https://api.frankfurter.app/latest?from=USD'] as $url) {
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
            $d = json_decode((string)curl_exec($ch), true); curl_close($ch);
            $rates = $d['rates'] ?? null;
            if (!is_array($rates) || empty($rates[$cur])) continue;
            $usdPer = [];
            foreach ($rates as $k => $v) if ((float)$v > 0) $usdPer[strtoupper((string)$k)] = 1 / (float)$v;
            try { finance_cache_set(0, $key, $usdPer); } catch (Throwable $e) {}
            return $usdPer[$cur] ?? null;
        } catch (Throwable $e) {}
    }
    return null;
}
/* Saves the USD rate on a paid non-USD order (PayPal's rate first, else the day's market rate). */
function order_fx_record(string $uid, ?string $raw = null): void {
    $st = db()->prepare('SELECT currency, fx_usd, fx_source, raw FROM orders WHERE uid=?'); $st->execute([$uid]);
    $o = $st->fetch();
    if (!$o || currency_is_usd((string)$o['currency'])) return;
    $pp = fx_rate_from_paypal($raw, (string)$o['currency']) ?? fx_rate_from_paypal((string)($o['raw'] ?? ''), (string)$o['currency']);
    if ($pp !== null) { db()->prepare('UPDATE orders SET fx_usd=?, fx_source=? WHERE uid=?')->execute([round($pp, 8), 'paypal', $uid]); return; }
    if ($o['fx_usd'] !== null && $o['fx_usd'] !== '') return;
    $m = fx_market_rate((string)$o['currency']);
    if ($m !== null) db()->prepare('UPDATE orders SET fx_usd=?, fx_source=? WHERE uid=?')->execute([round($m, 8), 'market', $uid]);
}
/* Paid non-USD sales still without a USD rate (rate service was down): retry a few, at most every 10 minutes. */
function fx_backfill(): void {
    static $done = false;
    if ($done) return; $done = true;
    try {
        $rows = db()->query("SELECT uid FROM orders WHERE fx_usd IS NULL AND COALESCE(currency,'USD') NOT IN ('USD','') AND status IN ('paid','refunded','partially_refunded','disputed') LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
        if (!$rows || (int)global_get('fx_backfill_at', '0') > time() - 600) return;
        global_set('fx_backfill_at', (string)time());
        foreach ($rows as $u) order_fx_record((string)$u);
    } catch (Throwable $e) { error_log('[farepay fx] ' . $e->getMessage()); }
}
/* "≈ $123.45 USD (PayPal rate)" under a non-USD amount ('' for USD). */
function fx_usd_note(array $o): string {
    if (currency_is_usd((string)($o['currency'] ?? ''))) return '';
    $r = (float)($o['fx_usd'] ?? 0);
    if ($r <= 0) return 'USD value is added once the payment completes';
    return '≈ ' . money((float)$o['amount'] * $r) . ' USD (' . ((string)($o['fx_source'] ?? '') === 'paypal' ? 'PayPal rate' : 'market rate') . ' ' . rtrim(rtrim(number_format($r, 6, '.', ''), '0'), '.') . ')';
}
