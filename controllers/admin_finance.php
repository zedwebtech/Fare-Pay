<?php
declare(strict_types=1);

/* ================= Company Finance dashboard ================= */
function admin_company_finance(array $company): void {
    $cid = (int)$company['id'];
    $p = finance_period($_GET);
    $s = finance_summary($cid, $p['from'], $p['to']);
    $qs = fn(string $key) => '/admin/company/' . $cid . '/finance?period=' . $key;
    $curQs = http_build_query(array_intersect_key($_GET, ['period' => 1, 'from' => 1, 'to' => 1, 'pp_range' => 1, 'pp_per' => 1]));

    // PayPal's own books (needs Transaction Search on the REST app). Capped to the last 12 months of the period.
    $pp = null; $ppBal = null; $ppFrom = null; $ppTo = null; $ppAuto = '';
    $ppRanges = ['month' => ['This month', 'first day of this month'], '3m' => ['3 months', '-3 months'], '6m' => ['6 months', '-6 months'], '12m' => ['12 months', '-12 months']];
    $ppRange = isset($ppRanges[(string)($_GET['pp_range'] ?? '')]) ? (string)$_GET['pp_range'] : '';
    if (paypal_configured($cid)) {
        $ppTo = $p['to'] ?? gmdate('Y-m-d');
        // "All time" = PayPal's own last 12 months, whether or not any sale went through FARE PAY yet.
        $ppFrom = $p['from'] ?? gmdate('Y-m-d', strtotime($ppTo . ' -366 days'));
        if ($ppRange !== '') { $ppTo = gmdate('Y-m-d'); $ppFrom = gmdate('Y-m-d', strtotime($ppRanges[$ppRange][1])); }
        if (strtotime($ppFrom) < strtotime($ppTo . ' -366 days')) $ppFrom = gmdate('Y-m-d', strtotime($ppTo . ' -366 days'));
        try { $pp = paypal_report_summary($cid, $ppFrom, $ppTo); } catch (\Throwable $e) { $pp = ['ok' => false, 'error' => 'exception', 'message' => $e->getMessage()]; }
        // Nothing in the selected period (e.g. a newly connected account): show PayPal's last 12 months so its latest activity is visible.
        if ($ppRange === '' && !in_array($p['key'], ['custom', 'all'], true) && !empty($pp['ok']) && !$pp['rows']) {
            $wFrom = gmdate('Y-m-d', strtotime('-366 days')); $wTo = gmdate('Y-m-d');
            try { $wide = paypal_report_summary($cid, $wFrom, $wTo); } catch (\Throwable $e) { $wide = null; }
            if (!empty($wide['ok']) && $wide['rows']) { $pp = $wide; $ppFrom = $wFrom; $ppTo = $wTo; $ppAuto = (string)$wide['rows'][0]['date']; }
        }
        try { $ppBal = paypal_balance_live($cid, paypal_balance($cid)); } catch (\Throwable $e) { $ppBal = ['ok' => false, 'error' => 'exception', 'message' => $e->getMessage()]; }
    }

    layout_head($company['name'] . ' - Finance'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-3 sm:px-4 py-6 sm:py-8" data-testid="finance-page">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'finance');
    echo finance_view_switch($cid, '');

    // ---- period picker
    echo '<div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 mb-5">';
    echo '<div><h2 class="text-lg font-extrabold text-slate-800 flex items-center gap-2">&#128200; Finance</h2><p class="text-sm text-slate-500">Money in, fees, refunds and what is left - for <b>' . h($company['name']) . '</b> only. Showing <b data-testid="finance-period-label">' . h($p['label']) . '</b>.</p></div>';
    echo '<div class="flex flex-wrap items-center gap-1.5" data-testid="finance-period-picker">';
    foreach (['today' => 'Today', '7d' => '7 days', 'month' => 'This month', '30d' => '30 days', 'all' => 'All time'] as $k => $l) {
        echo '<a href="' . $qs($k) . '" data-testid="finance-period-' . $k . '" class="px-3 py-1.5 rounded-full text-xs font-semibold border ' . ($p['key'] === $k ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400') . '">' . $l . '</a>';
    }
    echo '<form method="get" class="flex items-center gap-1.5 ml-0 sm:ml-2" data-testid="finance-custom-form"><input type="hidden" name="period" value="custom">';
    echo '<input type="date" name="from" value="' . h($p['key'] === 'custom' ? (string)$p['from'] : '') . '" data-testid="finance-from" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">';
    echo '<input type="date" name="to" value="' . h($p['key'] === 'custom' ? (string)$p['to'] : '') . '" data-testid="finance-to" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">';
    echo '<button data-testid="finance-custom-go" class="px-3 py-1.5 rounded-full text-xs font-semibold ' . ($p['key'] === 'custom' ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200') . '">Go</button></form>';
    echo '</div></div>';

    // ---- KPIs
    $kpi = function (string $label, string $value, string $sub, string $tid, string $cls = 'text-slate-800') {
        return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3 sm:p-5 min-w-0"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">' . $label . '</p><p class="mt-1 text-xl sm:text-2xl font-extrabold leading-tight break-words ' . $cls . '" data-testid="' . $tid . '">' . $value . '</p><p class="text-[11px] text-slate-400 mt-1 leading-snug">' . $sub . '</p></div>';
    };
    $netReceived = $s['net'];
    $nEst = $s['payments'] - $s['payments_reported'];
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-3" data-testid="finance-kpis">';
    echo $kpi('Charged to customers', h(money($s['gross'])), $s['payments'] . ' successful payment' . ($s['payments'] === 1 ? '' : 's'), 'fin-gross');
    echo $kpi('Processing fees', '&minus; ' . h(money($s['fees'])), $nEst > 0 ? ($s['payments_reported'] > 0 ? 'reported by PayPal/Stripe · ' : '') . $nEst . ' card payment' . ($nEst === 1 ? '' : 's') . ' at the standard rate (' . h(fee_estimate_label(fee_estimate_rates($cid))) . ', est.)' : 'as reported by the gateways', 'fin-fees', 'text-rose-600');
    echo $kpi('Net received', h(money($netReceived)), 'paid out by the gateways after their fees', 'fin-net', 'text-emerald-700');
    echo $kpi('Left after refunds &amp; chargebacks', h(money($s['net_after'])), '&minus; ' . h(money($s['refunds'])) . ' refunds · &minus; ' . h(money($s['chargebacks'])) . ' chargebacks', 'fin-net-after', 'text-brand-600');
    echo '</div>';
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6">';
    echo $kpi('Declined attempts', (string)$s['failed'], $s['retried'] . ' customer' . ($s['retried'] === 1 ? '' : 's') . ' paid after retries', 'fin-failed', 'text-slate-700');
    echo $kpi('Approval rate', $s['approval'] . '%', 'successful vs declined', 'fin-approval', 'text-slate-700');
    echo $kpi('Pending / on hold', (string)$s['pending'], 'checkouts not completed yet', 'fin-pending', 'text-amber-600');
    echo $kpi('Gateway accounts used', (string)count($s['by_gateway']), implode(' · ', array_map(fn($g) => h($g['label']), array_slice($s['by_gateway'], 0, 3))), 'fin-gateways', 'text-slate-700');
    echo '</div>';

    // ---- charts
    $labels = array_map(fn($r) => $s['series_unit'] === 'day' ? date('M j', strtotime($r['b'])) : date('M Y', strtotime($r['b'] . '-01')), $s['series']);
    $chart = ['labels' => $labels, 'gross' => array_column($s['series'], 'gross'), 'net' => array_column($s['series'], 'net'), 'fees' => array_column($s['series'], 'fees'),
        'ded' => array_map(fn($r) => round($r['refunds'] + $r['chargebacks'], 2), $s['series']),
        'gw_labels' => array_column($s['by_gateway'], 'label'), 'gw_gross' => array_column($s['by_gateway'], 'gross')];
    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">';
    echo '<div class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 shadow-sm p-4 sm:p-5 min-w-0" data-testid="fin-chart-flow-card"><h4 class="font-bold text-slate-800 text-sm">Charged vs. net</h4><p class="text-xs text-slate-400 mb-3">Per ' . $s['series_unit'] . ' - bars: charged; line: left after fees, refunds &amp; chargebacks</p><div class="relative h-56 sm:h-72"><canvas id="finFlow" aria-label="Charged vs net chart"></canvas></div></div>';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 sm:p-5 min-w-0" data-testid="fin-chart-gw-card"><h4 class="font-bold text-slate-800 text-sm">By gateway account</h4><p class="text-xs text-slate-400 mb-3">Share of the amount charged</p><div class="relative h-56 sm:h-72"><canvas id="finGw" aria-label="By gateway chart"></canvas></div>' . (!$s['by_gateway'] ? '<p class="text-center text-xs text-slate-400 -mt-32">No payments in this period</p>' : '') . '</div>';
    echo '</div>';

    // ---- by gateway table
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm mb-6 overflow-hidden" data-testid="fin-by-gateway">';
    echo '<div class="px-4 sm:px-5 py-3 border-b border-slate-100 flex items-center justify-between"><h4 class="font-bold text-slate-800 text-sm">Per gateway account</h4><span class="text-[11px] text-slate-400">' . h($p['label']) . '</span></div>';
    echo '<div class="overflow-x-auto"><table class="w-full text-sm min-w-[720px] pl-cards"><thead class="text-[11px] text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-4 py-2.5">Account</th><th class="text-right px-3">Payments</th><th class="text-right px-3">Charged</th><th class="text-right px-3">Fees</th><th class="text-right px-3">Net received</th><th class="text-right px-3">Refunds + CB</th><th class="text-right px-4">Declined</th></tr></thead><tbody>';
    if (!$s['by_gateway']) echo '<tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">No payments in this period.</td></tr>';
    foreach ($s['by_gateway'] as $g) {
        $net = $g['net'];
        echo '<tr class="border-t border-slate-50" data-testid="fin-gw-row"><td class="px-4 py-2.5 pl-full"><span class="font-semibold text-slate-800">' . h($g['label']) . '</span>' . ($g['n_unrep'] > 0 ? ' <span class="text-[10px] text-slate-400" title="This gateway does not report per-transaction fees - the standard rate is applied">' . ($g['reported'] ? $g['n_unrep'] . ' at ' : 'fees est. ') . h(fee_estimate_label($g['rates'])) . '</span>' : '') . '</td>';
        echo '<td class="px-3 text-right"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Payments</span>' . $g['n'] . '</td>';
        echo '<td class="px-3 text-right font-semibold"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Charged</span>' . h(money($g['gross'])) . '</td>';
        echo '<td class="px-3 text-right text-rose-600"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Fees</span>&minus; ' . h(money($g['fees'])) . (!$g['reported'] ? ' <span class="text-[9px] uppercase text-slate-400">est.</span>' : '') . '</td>';
        echo '<td class="px-3 text-right text-emerald-700 font-semibold"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Net</span>' . h(money($net)) . '</td>';
        echo '<td class="px-3 text-right text-amber-600"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Refunds+CB</span>' . (($g['refunds'] + $g['chargebacks']) > 0 ? '&minus; ' . h(money($g['refunds'] + $g['chargebacks'])) : '&mdash;') . '</td>';
        echo '<td class="px-4 text-right text-slate-500"><span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">Declined</span>' . $g['failed'] . '</td></tr>';
    }
    echo '</tbody></table></div></div>';

    // ---- PayPal account (from PayPal's own reporting API)
    if (paypal_configured($cid)) {
        echo '<div class="bg-white rounded-2xl border border-sky-100 shadow-sm mb-6 overflow-hidden" data-testid="fin-paypal">';
        $lrTxt = $pp && !empty($pp['last_refreshed']) ? date('M j, H:i', strtotime((string)$pp['last_refreshed'])) . ' UTC' : '';
        echo '<div class="px-4 sm:px-5 py-3 border-b border-sky-100 bg-sky-50/50 flex flex-wrap items-center justify-between gap-2"><div><h4 class="font-bold text-slate-800 text-sm">PayPal account - money movement</h4><p class="text-[11px] text-slate-500" data-testid="fin-pp-subtitle">PayPal\'s books for ' . h(date('M j, Y', strtotime((string)$ppFrom))) . ' – ' . h(date('M j, Y', strtotime((string)$ppTo))) . ($lrTxt !== '' ? ' · PayPal\'s books as of ' . h($lrTxt) : ($pp && !empty($pp['fetched_at']) ? ' · fetched ' . h(date('M j, H:i', strtotime((string)$pp['fetched_at']))) . ' UTC' : '')) . ($pp && !empty($pp['live_n']) ? ' · <b class="text-sky-700">+ ' . (int)$pp['live_n'] . ' live</b> ' . ($pp['live_n'] === 1 ? 'movement' : 'movements') . ' ' . brand_name() . ' recorded since (PayPal books them a few hours later)' : '') . '</p></div>';
        echo '<form method="post" action="/admin/company/' . $cid . '/finance/refresh' . ($curQs !== '' ? '?' . h($curQs) : '') . '">' . csrf_field() . '<button data-testid="fin-paypal-refresh" class="text-xs font-semibold text-sky-700 bg-white border border-sky-200 rounded-lg px-3 py-1.5 hover:bg-sky-100">&#8635; Refresh from PayPal</button></form></div>';
        if ($ppAuto !== '') echo '<div class="px-4 sm:px-5 py-2 bg-amber-50 border-b border-amber-100 text-xs text-amber-900" data-testid="fin-pp-auto-range">No PayPal activity in <b>' . h($p['label']) . '</b>, so PayPal\'s last 12 months are shown - the latest movement was on <b data-testid="fin-pp-latest-date">' . h(date('M j, Y', strtotime($ppAuto))) . '</b>. Pick a range under "PayPal account activity" to narrow it.</div>';
        if (!$pp || !$pp['ok']) {
            $err = (string)($pp['error'] ?? 'unknown');
            echo '<div class="p-4 sm:p-5" data-testid="fin-paypal-unavailable">';
            if ($err === 'not_authorized') {
                $cfgPp = paypal_cfg($cid);
                $scopes = (array)($pp['scopes'] ?? []);
                $hasScope = (bool)array_filter($scopes, fn($sc) => str_contains((string)$sc, 'reporting/search/read'));
                $feat = ['Transaction search' => $hasScope, 'Vault (save payment methods)' => (bool)array_filter($scopes, fn($sc) => str_contains((string)$sc, 'vault/payment-tokens')), 'Customer disputes' => (bool)array_filter($scopes, fn($sc) => str_contains((string)$sc, 'disputes/read-seller')), 'Invoicing' => (bool)array_filter($scopes, fn($sc) => str_contains((string)$sc, 'services/invoicing')), 'Payouts' => (bool)array_filter($scopes, fn($sc) => str_contains((string)$sc, 'payments/payouts'))];
                $cidHint = (string)$cfgPp['client_id']; $cidHint = $cidHint !== '' ? substr($cidHint, 0, 12) . '…' . substr($cidHint, -4) : '(none)';
                echo '<p class="text-sm font-semibold text-slate-800">PayPal has not allowed this app to read the account activity yet.</p>';
                echo '<p class="text-sm text-slate-600 mt-1">Balance, bank withdrawals and money sent come from PayPal\'s <b>Transaction Search</b> API, which must be switched on for the exact REST app whose Client ID is saved under this company\'s PayPal gateway.</p>';
                echo '<div class="mt-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-xs" data-testid="fin-paypal-app-check"><p class="font-semibold text-slate-700">App this company charges with: <span class="font-mono" data-testid="fin-paypal-client-hint">' . h(strtoupper((string)$cfgPp['mode'])) . ' · Client ID ' . h($cidHint) . '</span></p>';
                echo '<p class="text-slate-500 mt-0.5">Permissions PayPal grants it right now (fresh token, checked ' . h(date('M j, H:i', strtotime((string)($pp['checked_at'] ?? 'now')))) . ' UTC):</p><ul class="mt-1 flex flex-wrap gap-1.5">';
                foreach ($feat as $fn => $on) echo '<li class="px-2 py-0.5 rounded-full border ' . ($on ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-rose-50 border-rose-200 text-rose-700 font-semibold') . '">' . ($on ? '&#10003; ' : '&#10007; ') . h($fn) . '</li>';
                echo '</ul></div>';
                if ($hasScope) {
                    echo '<p class="text-xs mt-3 text-amber-700" data-testid="fin-paypal-scope-hint">The app does have the Transaction Search permission, but PayPal still refused the request - this usually clears within a few hours; if not, contact PayPal support.</p>';
                } else {
                    echo '<p class="text-xs mt-3 text-slate-600" data-testid="fin-paypal-scope-hint">PayPal has not added the Transaction Search permission to this app\'s access yet (' . count($scopes) . ' permissions granted, none for reporting). ' . ($feat['Vault (save payment methods)'] ? 'Other features you ticked (e.g. Vault) did arrive, so the app is the right one - ' : '') . 'in <a href="https://developer.paypal.com/dashboard/applications/live" target="_blank" rel="noopener" class="text-sky-700 underline">developer.paypal.com &rarr; Apps &amp; Credentials (Live)</a> open the app whose Client ID starts with <b class="font-mono">' . h(substr((string)$cfgPp['client_id'], 0, 12)) . '</b>, tick <b>Transaction search</b> under Features, wait for PayPal\'s "saved" confirmation, then press <b>Refresh from PayPal</b> here. Each company has its own PayPal app, so this has to be done once per company.</p>';
                }
                echo '<p class="text-xs text-slate-400 mt-2">Payments, fees and net received above already come from the captures ' . brand_name() . ' recorded - only the balance / outgoing side needs this permission.</p>';
            } elseif ($err === 'not_configured') {
                echo '<p class="text-sm text-slate-600">PayPal is not configured for this company.</p>';
            } else {
                echo '<p class="text-sm font-semibold text-rose-700">PayPal reporting could not be read (' . h($err) . ').</p><p class="text-xs text-slate-500 mt-1">' . h((string)($pp['message'] ?? '')) . '</p>';
            }
            echo '</div>';
        } else {
            $tile = function (string $label, string $value, string $sub, string $tid, string $cls = 'text-slate-800') {
                return '<div class="rounded-xl border border-slate-100 bg-slate-50/60 px-3 py-2.5 min-w-0"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">' . $label . '</p><p class="text-base sm:text-lg font-extrabold leading-tight break-words ' . $cls . '" data-testid="' . $tid . '">' . $value . '</p><p class="text-[10px] text-slate-400">' . $sub . '</p></div>';
            };
            echo '<div class="p-4 sm:p-5 space-y-4">';
            // balance
            echo '<div class="flex flex-wrap items-center gap-3" data-testid="fin-paypal-balance">';
            if ($ppBal && $ppBal['ok']) {
                $adj = $ppBal['adjust'] ?? null; $asOfTxt = !empty($ppBal['as_of']) ? date('M j, H:i', strtotime((string)$ppBal['as_of'])) . ' UTC' : '';
                foreach ($ppBal['balances'] as $i => $b) {
                    if (empty($b['primary']) && abs($b['total']) < 0.005 && abs($b['available']) < 0.005) continue;
                    $rep = $ppBal['reported'][$i] ?? $b; $moved = $adj && $adj['n'] > 0 && abs($rep['available'] - $b['available']) + abs($rep['withheld'] - $b['withheld']) > 0.004;
                    echo '<div class="rounded-xl bg-sky-600 text-white px-4 py-3 min-w-[180px] max-w-full"><p class="text-[10px] font-semibold uppercase tracking-wide text-sky-100">Current PayPal balance (' . h($b['currency']) . ')' . ($moved ? ' <span class="ml-1 px-1.5 py-px rounded-full bg-white/20 text-white normal-case tracking-normal" data-testid="fin-pp-balance-live">live</span>' : '') . '</p><p class="text-2xl font-extrabold leading-tight" data-testid="fin-pp-balance">' . h(money($b['available'], $b['currency'])) . '</p><p class="text-[10px] text-sky-100">available · total ' . h(money($b['total'], $b['currency'])) . ($b['withheld'] > 0 ? ' · on hold ' . h(money($b['withheld'], $b['currency'])) : '') . '</p>';
                    if ($moved) echo '<p class="text-[10px] text-sky-100 mt-1 border-t border-white/20 pt-1" data-testid="fin-pp-balance-adjust">PayPal\'s books as of ' . h($asOfTxt) . ': ' . h(money($rep['available'], $b['currency'])) . ' available · ' . h(paypal_balance_adjust_text($adj, (string)$b['currency'])) . '</p>';
                    elseif ($asOfTxt !== '') echo '<p class="text-[10px] text-sky-200 mt-0.5" data-testid="fin-pp-balance-asof">PayPal\'s books as of ' . h($asOfTxt) . '</p>';
                    echo '</div>';
                }
                if (!$ppBal['balances']) echo '<span class="text-xs text-slate-400">No balance reported.</span>';
            } else echo '<span class="text-xs text-slate-400">Balance unavailable' . (isset($ppBal['error']) ? ' (' . h((string)$ppBal['error']) . ')' : '') . '.</span>';
            echo '</div>';
            echo '<div><p class="text-[11px] font-bold uppercase tracking-wide text-emerald-700 mb-2">Incoming</p><div class="grid grid-cols-2 lg:grid-cols-4 gap-2">';
            echo $tile('Payments received', h(money($pp['received'])), $pp['received_n'] . ' payment' . ($pp['received_n'] === 1 ? '' : 's'), 'fin-pp-received', 'text-emerald-700');
            echo $tile('PayPal fees', '&minus; ' . h(money($pp['fees'])), 'on payments, refunds &amp; disputes', 'fin-pp-fees', 'text-rose-600');
            echo $tile('Net into balance', h(money($pp['net_received'])), 'received minus fees', 'fin-pp-net', 'text-emerald-700');
            echo $tile('Added from bank / other', h(money($pp['bank_in'] + $pp['other_in'])), 'funding &amp; other credits', 'fin-pp-bank-in');
            echo '</div></div>';
            echo '<div><p class="text-[11px] font-bold uppercase tracking-wide text-rose-700 mb-2">Outgoing</p><div class="grid grid-cols-2 lg:grid-cols-4 gap-2">';
            echo $tile('Withdrawn to bank', h(money($pp['withdrawn'])), $pp['withdrawn_n'] . ' transfer' . ($pp['withdrawn_n'] === 1 ? '' : 's'), 'fin-pp-withdrawn', 'text-rose-600');
            echo $tile('Sent to others', h(money($pp['sent'])), $pp['sent_n'] . ' payment' . ($pp['sent_n'] === 1 ? '' : 's') . ' sent', 'fin-pp-sent', 'text-rose-600');
            echo $tile('Refunds &amp; chargebacks', h(money($pp['refunds'] + $pp['chargebacks'])), $pp['refunds_n'] . ' refund' . ($pp['refunds_n'] === 1 ? '' : 's') . ' · ' . $pp['chargebacks_n'] . ' chargeback' . ($pp['chargebacks_n'] === 1 ? '' : 's'), 'fin-pp-refunds', 'text-amber-600');
            echo $tile('Other debits / holds', h(money($pp['other_out'] + abs(min(0, $pp['holds'])))), 'adjustments, reserves', 'fin-pp-other');
            echo '</div></div>';
            echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-4">';
            echo '<div class="lg:col-span-1 rounded-xl border border-slate-100 p-3"><h5 class="text-xs font-bold text-slate-700 mb-1">Incoming vs. outgoing</h5><div class="relative h-48"><canvas id="finPp"></canvas></div><p class="text-[11px] text-slate-500 mt-2 text-center">In <b class="text-emerald-700">' . h(money($pp['incoming'])) . '</b> · Out <b class="text-rose-600">' . h(money($pp['outgoing'])) . '</b></p></div>';
            echo '<div class="lg:col-span-2 rounded-xl border border-slate-100 p-3 text-xs text-slate-600" data-testid="fin-pp-explainer"><h5 class="text-xs font-bold text-slate-700 mb-1">How to read this</h5><p>Every line below comes from PayPal\'s own transaction books for the selected range - payments, fees, refunds, chargebacks, bank withdrawals and transfers. PayPal publishes its books a few hours after the money moves; anything ' . brand_name() . ' itself captured, refunded or saw disputed in that gap is already listed and tagged <span class="px-1.5 py-px rounded-full bg-sky-100 text-sky-700 font-bold text-[10px]">live</span>, so the totals and the balance match what you see in PayPal right now.' . ($lrTxt !== '' ? ' PayPal\'s books are currently complete up to <b>' . h($lrTxt) . '</b>.' : '') . '</p></div>';
            echo '</div>';
            // ---- full account activity: range + page size + pages
            $names = ['received' => ['Payment received', 'text-emerald-700'], 'sent' => ['Sent to', 'text-rose-600'], 'withdrawal' => ['Withdrawal to bank', 'text-rose-600'], 'bank_in' => ['Added from bank', 'text-emerald-700'], 'refund' => ['Refund issued', 'text-amber-600'], 'refund_in' => ['Refund received', 'text-emerald-700'], 'chargeback' => ['Chargeback', 'text-rose-600'], 'fee' => ['Fee', 'text-rose-600'], 'hold' => ['Hold / reserve', 'text-slate-500'], 'other_out' => ['Other debit', 'text-slate-500'], 'other_in' => ['Other credit', 'text-slate-500']];
            $perOpts = [10, 30, 50, 100];
            $per = in_array((int)($_GET['pp_per'] ?? 30), $perOpts, true) ? (int)($_GET['pp_per'] ?? 30) : 30;
            $total = count($pp['rows']); $pages = max(1, (int)ceil($total / $per));
            $page = max(1, min($pages, (int)($_GET['pp_page'] ?? 1)));
            $base = array_intersect_key($_GET, ['period' => 1, 'from' => 1, 'to' => 1, 'pp_range' => 1, 'pp_per' => 1]);
            $ppUrl = function (array $over) use ($cid, $base) { $q = array_filter(array_merge($base, $over), fn($v) => $v !== '' && $v !== null); return '/admin/company/' . $cid . '/finance' . ($q ? '?' . http_build_query($q) : '') . '#pp-activity'; };
            echo '<div id="pp-activity" class="rounded-xl border border-slate-100 overflow-hidden" data-testid="fin-pp-activity-card">';
            echo '<div class="px-3 py-2.5 bg-slate-50 flex flex-wrap items-center justify-between gap-2"><div class="text-xs font-bold text-slate-700">PayPal account activity <span class="font-normal text-slate-400">· ' . $total . ' ' . ($total === 1 ? 'movement' : 'movements') . '</span></div>';
            echo '<div class="flex flex-wrap items-center gap-1.5" data-testid="fin-pp-range">';
            echo '<a href="' . h($ppUrl(['pp_range' => '', 'pp_page' => 1])) . '" data-testid="fin-pp-range-period" class="px-2.5 py-1 rounded-full text-[11px] font-semibold border ' . (($ppAuto !== '' ? '12m' : $ppRange) === '' ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400') . '" title="Same range as the period selected at the top of the page">Period above</a>';
            foreach ($ppRanges as $rk => $rv) echo '<a href="' . h($ppUrl(['pp_range' => $rk, 'pp_page' => 1])) . '" data-testid="fin-pp-range-' . $rk . '" class="px-2.5 py-1 rounded-full text-[11px] font-semibold border ' . (($ppAuto !== '' ? '12m' : $ppRange) === $rk ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400') . '">' . h($rv[0]) . '</a>';
            echo '<form method="get" action="/admin/company/' . $cid . '/finance" class="ml-1 flex items-center gap-1 text-[11px] text-slate-500" data-testid="fin-pp-per-form">';
            foreach ($base as $k => $v) if ($k !== 'pp_per') echo '<input type="hidden" name="' . h((string)$k) . '" value="' . h((string)$v) . '">';
            echo 'Show <select name="pp_per" onchange="this.form.submit()" data-testid="fin-pp-per" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-[11px]">';
            foreach ($perOpts as $po) echo '<option value="' . $po . '"' . ($po === $per ? ' selected' : '') . '>' . $po . '</option>';
            echo '</select> per page</form></div></div>';
            echo '<div class="overflow-x-auto"><table class="w-full text-xs" data-testid="fin-pp-activity"><thead class="text-[10px] uppercase tracking-wide text-slate-400 bg-white border-b border-slate-100"><tr><th class="text-left px-3 py-2 whitespace-nowrap">Date</th><th class="text-left px-3 py-2">Activity</th><th class="text-left px-3 py-2 hidden md:table-cell">Transaction ID</th><th class="text-right px-3 py-2">Amount</th><th class="text-right px-3 py-2 hidden sm:table-cell">Fee</th><th class="text-right px-3 py-2 hidden lg:table-cell">Balance after</th></tr></thead><tbody class="divide-y divide-slate-50">';
            $slice = array_slice($pp['rows'], ($page - 1) * $per, $per);
            $wBanks = ppbank_map($cid); $wAuto = ppm_withdraw_bank($cid);
            foreach ($slice as $t) {
                [$nm, $cls] = $names[$t['bucket']] ?? ['Activity', 'text-slate-500'];
                $live = !empty($t['live']);
                $dts = $t['date'] !== '' ? strtotime($t['date']) : 0;
                echo '<tr class="hover:bg-slate-50/70" data-testid="fin-pp-row' . ($live ? ' fin-pp-row-live' : '') . '"><td class="px-3 py-2 sm:whitespace-nowrap text-slate-500 align-top">' . ($dts ? h(date('M j, Y', $dts)) . '<span class="block sm:inline sm:ml-1 text-slate-400">' . h(date('H:i', $dts)) . '</span>' : '') . '</td>';
                echo '<td class="px-3 py-2 min-w-0"><span class="font-semibold ' . $cls . '">' . h($nm) . '</span>' . ($t['counterparty'] !== '' ? ' <span class="text-slate-600">' . h($t['counterparty']) . '</span>' : '') . (($t['bucket'] === 'withdrawal' && $t['amount'] < 0 && ($wb = ppm_bank_of($t, $wBanks, $wAuto))) ? ' <span class="text-slate-600" data-testid="fin-pp-row-bank">' . h($wb['bank']) . ' x-' . h($wb['last4']) . '</span>' : '') . ($t['subject'] !== '' ? ' <span class="text-slate-400">· ' . h(mb_strimwidth($t['subject'], 0, 60, '…')) . '</span>' : '') . ($live ? ' <span class="px-1.5 py-px rounded-full bg-sky-100 text-sky-700 font-bold text-[10px] align-middle" title="Captured by ' . brand_name() . '; PayPal will list it in its books within a few hours">live</span>' : '') . ($t['status'] === 'P' ? ' <span class="px-1.5 py-px rounded-full bg-amber-100 text-amber-700 font-bold text-[10px] align-middle">pending</span>' : '') . '</td>';
                echo '<td class="px-3 py-2 hidden md:table-cell font-mono text-[10px] text-slate-400">' . h($t['id']) . '</td>';
                echo '<td class="px-3 py-2 text-right font-semibold whitespace-nowrap ' . ($t['amount'] < 0 ? 'text-rose-600' : 'text-emerald-700') . '">' . ($t['amount'] < 0 ? '&minus; ' : '+ ') . h(money(abs($t['amount']), $t['currency'])) . '</td>';
                echo '<td class="px-3 py-2 text-right whitespace-nowrap hidden sm:table-cell text-slate-500">' . ($t['fee'] != 0 ? '&minus; ' . h(money(abs($t['fee']), $t['currency'])) : '<span class="text-slate-300">—</span>') . '</td>';
                echo '<td class="px-3 py-2 text-right whitespace-nowrap hidden lg:table-cell text-slate-500">' . ($t['balance'] !== null ? h(money((float)$t['balance'], $t['currency'])) : '<span class="text-slate-300">—</span>') . '</td></tr>';
            }
            if (!$slice) echo '<tr><td colspan="6" class="px-3 py-8 text-center text-xs text-slate-400">No account activity in this range.</td></tr>';
            echo '</tbody></table></div>';
            if ($total > 0) {
                $lo = ($page - 1) * $per + 1; $hi = min($total, $page * $per);
                echo '<div class="px-3 py-2.5 bg-slate-50 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500" data-testid="fin-pp-pager"><span data-testid="fin-pp-pager-range">' . $lo . '–' . $hi . ' of ' . $total . '</span><div class="flex items-center gap-1">';
                $btn = fn(int $n, string $label, bool $active = false, bool $disabled = false, string $tid = '') => $disabled ? '<span class="px-2.5 py-1 rounded-lg border border-slate-200 text-slate-300">' . $label . '</span>' : '<a href="' . h($ppUrl(['pp_page' => $n])) . '"' . ($tid !== '' ? ' data-testid="' . $tid . '"' : '') . ' class="px-2.5 py-1 rounded-lg border ' . ($active ? 'bg-slate-800 text-white border-slate-800' : 'bg-white border-slate-200 text-slate-600 hover:border-slate-400') . '">' . $label . '</a>';
                echo $btn($page - 1, '&lsaquo; Prev', false, $page <= 1, 'fin-pp-prev');
                $win = []; for ($i = 1; $i <= $pages; $i++) if ($i <= 2 || $i > $pages - 2 || abs($i - $page) <= 1) $win[] = $i;
                $prev = 0; foreach ($win as $i) { if ($prev && $i > $prev + 1) echo '<span class="px-1 text-slate-300">…</span>'; echo $btn($i, (string)$i, $i === $page, false, 'fin-pp-page-' . $i); $prev = $i; }
                echo $btn($page + 1, 'Next &rsaquo;', false, $page >= $pages, 'fin-pp-next');
                echo '</div></div>';
            }
            echo '</div>';
            echo '</div>';
            $chart['pp'] = ['in' => [$pp['received'], $pp['bank_in'] + $pp['other_in']], 'out' => [$pp['fees'], $pp['withdrawn'], $pp['sent'], $pp['refunds'] + $pp['chargebacks'], $pp['other_out']]];
        }
        echo '</div>';
    }

    echo '<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>';
    echo '<script>(function(){ var D=' . json_encode($chart) . ';
      if (typeof Chart==="undefined") return;
      var money=function(v){return "$"+Number(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});};
      var tt={callbacks:{label:function(c){return " "+c.dataset.label+": "+money(c.parsed.y!==undefined&&c.parsed.y!==null?c.parsed.y:c.parsed);}}};
      var f=document.getElementById("finFlow"); if(f){ new Chart(f,{data:{labels:D.labels,datasets:[
        {type:"bar",label:"Charged",data:D.gross,backgroundColor:"rgba(14,165,233,.35)",borderColor:"#0284c7",borderWidth:1,borderRadius:4},
        {type:"line",label:"Left after fees, refunds & CB",data:D.net,borderColor:"#059669",backgroundColor:"#059669",tension:.3,pointRadius:D.labels.length>40?0:3},
        {type:"bar",label:"Fees",data:D.fees,backgroundColor:"rgba(225,29,72,.45)",borderRadius:4,hidden:true},
        {type:"bar",label:"Refunds & chargebacks",data:D.ded,backgroundColor:"rgba(245,158,11,.5)",borderRadius:4,hidden:true}]},
        options:{responsive:true,maintainAspectRatio:false,interaction:{mode:"index",intersect:false},plugins:{legend:{position:"bottom",labels:{boxWidth:10,font:{size:11}}},tooltip:tt},scales:{x:{ticks:{maxRotation:0,autoSkip:true,maxTicksLimit:8,font:{size:10}},grid:{display:false}},y:{beginAtZero:true,ticks:{callback:function(v){return money(v);},font:{size:10}}}}}}); }
      var g=document.getElementById("finGw"); if(g&&D.gw_labels.length){ new Chart(g,{type:"doughnut",data:{labels:D.gw_labels,datasets:[{data:D.gw_gross,backgroundColor:["#0284c7","#0ea5e9","#059669","#f59e0b","#e11d48","#8b5cf6","#14b8a6"],borderWidth:0}]},options:{responsive:true,maintainAspectRatio:false,cutout:"62%",plugins:{legend:{position:"bottom",labels:{boxWidth:10,font:{size:11}}},tooltip:{callbacks:{label:function(c){return " "+c.label+": "+money(c.parsed);}}}}}}); }
      var pp=document.getElementById("finPp"); if(pp&&D.pp){ new Chart(pp,{type:"bar",data:{labels:["Received","Added","Fees","To bank","Sent","Ref./CB","Other"],datasets:[{label:"Amount",data:[D.pp.in[0],D.pp.in[1],D.pp.out[0],D.pp.out[1],D.pp.out[2],D.pp.out[3],D.pp.out[4]],backgroundColor:["#059669","#34d399","#e11d48","#f43f5e","#fb7185","#f59e0b","#94a3b8"],borderRadius:4}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false},tooltip:tt},scales:{x:{ticks:{font:{size:9},maxRotation:60,minRotation:window.innerWidth<640?45:0,autoSkip:false},grid:{display:false}},y:{beginAtZero:true,ticks:{callback:function(v){return money(v);},font:{size:10}}}}}}); }
    })();</script>';
    echo '</main>'; layout_foot();
}

/* ================= All-companies Finance ================= */
function admin_all_finance(): void {
    $p = finance_period($_GET);
    $qs = fn(string $key) => '/admin/finance?period=' . $key;
    $curQs = http_build_query(array_intersect_key($_GET, ['period' => 1, 'from' => 1, 'to' => 1]));
    $companies = db()->query('SELECT * FROM companies ORDER BY enabled DESC, name')->fetchAll();

    $rows = []; $tot = ['gross' => 0.0, 'fees' => 0.0, 'net' => 0.0, 'net_after' => 0.0, 'refunds' => 0.0, 'chargebacks' => 0.0, 'payments' => 0, 'failed' => 0, 'pending' => 0, 'retried' => 0];
    $pp = ['balance' => 0.0, 'available' => 0.0, 'withheld' => 0.0, 'received' => 0.0, 'fees' => 0.0, 'withdrawn' => 0.0, 'withdrawn_n' => 0, 'sent' => 0.0, 'refunds' => 0.0, 'chargebacks' => 0.0, 'live' => 0, 'pending_perm' => 0, 'none' => 0, 'loading' => 0];
    $GLOBALS['pl_pp_deadline'] = microtime(true) + 8; // never keep the page waiting on PayPal for long
    $needFill = false;
    foreach ($companies as $c) {
        $cid = (int)$c['id'];
        $s = finance_summary($cid, $p['from'], $p['to']);
        foreach (['gross', 'fees', 'net', 'net_after', 'refunds', 'chargebacks', 'payments', 'failed', 'pending', 'retried'] as $k) $tot[$k] += $s[$k];
        $r = ['company' => $c, 'fin' => $s, 'pp' => null, 'bal' => null, 'pp_state' => 'none'];
        if (paypal_configured($cid)) {
            $to = $p['to'] ?? gmdate('Y-m-d');
            $from = $p['from'] ?? gmdate('Y-m-d', strtotime($to . ' -366 days'));
            if (strtotime($from) < strtotime($to . ' -366 days')) $from = gmdate('Y-m-d', strtotime($to . ' -366 days'));
            try { $r['pp'] = paypal_report_summary($cid, $from, $to); } catch (\Throwable $e) { $r['pp'] = ['ok' => false, 'error' => 'exception']; }
            $late = microtime(true) > $GLOBALS['pl_pp_deadline'] && !finance_cache_get($cid, 'pp:balance', 1800);
            try { $r['bal'] = $late ? ['ok' => false, 'error' => 'loading'] : paypal_balance_live($cid, paypal_balance($cid)); } catch (\Throwable $e) { $r['bal'] = ['ok' => false, 'error' => 'exception']; }
            if ($late) $needFill = true;
            if (!empty($r['pp']['ok'])) {
                $r['pp_state'] = 'live'; $pp['live']++;
                foreach (['received', 'fees', 'withdrawn', 'withdrawn_n', 'sent', 'refunds', 'chargebacks'] as $k) $pp[$k] += $r['pp'][$k];
            } elseif (($r['pp']['error'] ?? '') === 'loading') { $r['pp_state'] = 'loading'; $pp['loading']++; }
            else { $r['pp_state'] = 'perm'; $pp['pending_perm']++; }
            if (!empty($r['bal']['ok'])) foreach ($r['bal']['balances'] as $b) { if (($b['currency'] ?? 'USD') !== 'USD' && empty($b['primary'])) continue; $pp['balance'] += $b['total']; $pp['available'] += $b['available']; $pp['withheld'] += $b['withheld']; }
        } else $pp['none']++;
        $rows[] = $r;
    }
    unset($GLOBALS['pl_pp_deadline']);
    if ($pp['loading'] > 0 || $needFill) finance_fill_background();
    usort($rows, fn($a, $b) => $b['fin']['gross'] <=> $a['fin']['gross']);

    layout_head('Finance - all companies'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-3 sm:px-4 py-6 sm:py-8" data-testid="all-finance-page">'; render_flashes();
    echo '<div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 mb-5">';
    echo '<div><div class="flex items-center gap-2 text-xs text-slate-400 mb-1"><a href="/admin" class="hover:text-slate-600">Dashboard</a><span>&rsaquo;</span><span>Finance</span></div><h1 class="text-xl sm:text-2xl font-extrabold text-slate-800 flex items-center gap-2">&#128176; Finance - all companies</h1><p class="text-sm text-slate-500">Every company\'s money in one place. Showing <b data-testid="all-finance-period-label">' . h($p['label']) . '</b>.</p></div>';
    echo '<div class="flex flex-wrap items-center gap-1.5" data-testid="all-finance-period-picker">';
    foreach (['today' => 'Today', '7d' => '7 days', 'month' => 'This month', '30d' => '30 days', 'all' => 'All time'] as $k => $l) {
        echo '<a href="' . $qs($k) . '" data-testid="all-finance-period-' . $k . '" class="px-3 py-1.5 rounded-full text-xs font-semibold border ' . ($p['key'] === $k ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400') . '">' . $l . '</a>';
    }
    echo '<form method="get" class="flex items-center gap-1.5" data-testid="all-finance-custom-form"><input type="hidden" name="period" value="custom">';
    echo '<input type="date" name="from" value="' . h($p['key'] === 'custom' ? (string)$p['from'] : '') . '" data-testid="all-finance-from" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">';
    echo '<input type="date" name="to" value="' . h($p['key'] === 'custom' ? (string)$p['to'] : '') . '" data-testid="all-finance-to" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">';
    echo '<button data-testid="all-finance-custom-go" class="px-3 py-1.5 rounded-full text-xs font-semibold ' . ($p['key'] === 'custom' ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200') . '">Go</button></form>';
    echo '</div></div>';
    echo all_finance_view_switch('');

    $kpi = function (string $label, string $value, string $sub, string $tid, string $cls = 'text-slate-800') {
        return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3 sm:p-5 min-w-0"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">' . $label . '</p><p class="mt-1 text-xl sm:text-2xl font-extrabold leading-tight break-words ' . $cls . '" data-testid="' . $tid . '">' . $value . '</p><p class="text-[11px] text-slate-400 mt-1 leading-snug">' . $sub . '</p></div>';
    };
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-3" data-testid="all-finance-kpis">';
    echo $kpi('Charged to customers', h(money($tot['gross'])), $tot['payments'] . ' payments across ' . count(array_filter($rows, fn($r) => $r['fin']['payments'] > 0)) . ' companies', 'af-gross');
    echo $kpi('Processing fees', '&minus; ' . h(money($tot['fees'])), 'reported by PayPal/Stripe, standard rate for card gateways', 'af-fees', 'text-rose-600');
    echo $kpi('Net received', h(money($tot['net'])), 'after gateway fees', 'af-net', 'text-emerald-700');
    echo $kpi('Left after refunds &amp; chargebacks', h(money($tot['net_after'])), '&minus; ' . h(money($tot['refunds'])) . ' refunds · &minus; ' . h(money($tot['chargebacks'])) . ' chargebacks', 'af-net-after', 'text-brand-600');
    echo '</div>';
    if ($pp['loading'] > 0) echo '<div class="mb-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-xs text-sky-800" data-testid="af-pp-loading">&#8987; PayPal figures for <b>' . $pp['loading'] . '</b> compan' . ($pp['loading'] === 1 ? 'y are' : 'ies are') . ' still being fetched in the background (first visit after a move or a long break). Refresh this page in a minute.</div>';
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6" data-testid="all-finance-paypal-kpis">';
    echo $kpi('PayPal balance (all accounts)', h(money($pp['available'])), 'available to use · ' . h(money($pp['withheld'])) . ' on hold, not included · ' . $pp['live'] . ' account' . ($pp['live'] === 1 ? '' : 's') . ' live' . ($pp['pending_perm'] > 0 ? ' · ' . $pp['pending_perm'] . ' need permission' : ''), 'af-pp-balance', 'text-sky-700');
    echo $kpi('Withdrawn to bank', h(money($pp['withdrawn'])), $pp['withdrawn_n'] . ' transfer' . ($pp['withdrawn_n'] === 1 ? '' : 's') . ' · plus ' . h(money($pp['sent'])) . ' sent to others', 'af-pp-withdrawn', 'text-rose-600');
    echo $kpi('PayPal fees (PayPal books)', '&minus; ' . h(money($pp['fees'])), 'on ' . h(money($pp['received'])) . ' received', 'af-pp-fees', 'text-rose-600');
    echo $kpi('PayPal refunds &amp; chargebacks', h(money($pp['refunds'] + $pp['chargebacks'])), h(money($pp['refunds'])) . ' refunds · ' . h(money($pp['chargebacks'])) . ' chargebacks', 'af-pp-refunds', 'text-amber-600');
    echo '</div>';

    // charts
    $chart = ['labels' => [], 'gross' => [], 'net' => [], 'fees' => [], 'ded' => [], 'bal' => [], 'wd' => []];
    foreach ($rows as $r) {
        if ($r['fin']['payments'] === 0 && $r['pp_state'] !== 'live') continue;
        $chart['labels'][] = $r['company']['name']; $chart['gross'][] = $r['fin']['gross']; $chart['net'][] = $r['fin']['net_after']; $chart['fees'][] = $r['fin']['fees']; $chart['ded'][] = round($r['fin']['refunds'] + $r['fin']['chargebacks'], 2);
        $balT = 0.0; if (!empty($r['bal']['ok'])) foreach ($r['bal']['balances'] as $b) { if (($b['currency'] ?? 'USD') !== 'USD' && empty($b['primary'])) continue; $balT += $b['available']; }
        $chart['bal'][] = round($balT, 2); $chart['wd'][] = !empty($r['pp']['ok']) ? $r['pp']['withdrawn'] : 0;
    }
    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">';
    echo '<div class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 shadow-sm p-4 sm:p-5 min-w-0" data-testid="af-chart-companies"><h4 class="font-bold text-slate-800 text-sm">Charged vs. left per company</h4><p class="text-xs text-slate-400 mb-3">' . h($p['label']) . ' - bars: charged; green: left after fees, refunds &amp; chargebacks</p><div class="relative h-56 sm:h-72"><canvas id="afCompanies"></canvas></div></div>';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 sm:p-5 min-w-0" data-testid="af-chart-paypal"><h4 class="font-bold text-slate-800 text-sm">PayPal balance vs. withdrawn</h4><p class="text-xs text-slate-400 mb-3">Available balance (blue, on hold not included) and bank withdrawals in the period (red)</p><div class="relative h-56 sm:h-72"><canvas id="afPaypal"></canvas></div></div>';
    echo '</div>';

    // per-company table
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm mb-6 overflow-hidden" data-testid="af-by-company">';
    echo '<div class="px-4 sm:px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2"><h4 class="font-bold text-slate-800 text-sm">Per company</h4><form method="post" action="/admin/finance/refresh' . ($curQs !== '' ? '?' . h($curQs) : '') . '">' . csrf_field() . '<button data-testid="af-refresh" class="text-xs font-semibold text-sky-700 bg-white border border-sky-200 rounded-lg px-3 py-1.5 hover:bg-sky-50">&#8635; Refresh PayPal figures</button></form></div>';
    echo '<div class="overflow-x-auto"><table class="w-full text-sm min-w-[980px] pl-cards"><thead class="text-[11px] text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-4 py-2.5">Company</th><th class="text-right px-3">Payments</th><th class="text-right px-3">Charged</th><th class="text-right px-3">Fees</th><th class="text-right px-3">Net</th><th class="text-right px-3">Refunds + CB</th><th class="text-right px-3">PayPal balance <span class="block normal-case font-normal">(available)</span></th><th class="text-right px-3">On hold</th><th class="text-right px-3">Withdrawn</th><th class="text-right px-4">Open</th></tr></thead><tbody>';
    $ml = fn(string $l) => '<span class="pl-ml text-[10px] text-slate-400 uppercase mr-1">' . $l . '</span>';
    foreach ($rows as $r) {
        $c = $r['company']; $f = $r['fin']; $cid = (int)$c['id'];
        $balT = null; $heldT = 0.0;
        $ppb = !empty($r['pp']['ok']) ? $r['pp'] : null;
        $ppNote = fn(string $txt) => $ppb ? '<span class="block text-[10px] text-sky-600 font-normal">' . $txt . '</span>' : '';
        if (!empty($r['bal']['ok'])) { $balT = 0.0; foreach ($r['bal']['balances'] as $b) { if (($b['currency'] ?? 'USD') !== 'USD' && empty($b['primary'])) continue; $balT += $b['available']; $heldT += $b['withheld']; } }
        echo '<tr class="border-t border-slate-50 ' . (!$c['enabled'] ? 'opacity-60' : '') . '" data-testid="af-company-row-' . $cid . '">';
        echo '<td class="px-4 py-2.5 pl-full"><a href="/admin/company/' . $cid . '/finance' . ($curQs !== '' ? '?' . h($curQs) : '') . '" class="font-semibold text-slate-800 hover:text-brand-600">' . h($c['name']) . '</a>' . (!$c['enabled'] ? ' <span class="text-[10px] text-slate-400">hidden</span>' : '') . ($r['pp_state'] === 'perm' ? ' <a href="/admin/company/' . $cid . '/finance" class="text-[10px] font-semibold text-amber-700 bg-amber-50 border border-amber-200 rounded-full px-2 py-0.5" title="Tick Transaction search on this company\'s PayPal app">PayPal: needs permission</a>' : '') . ($r['pp_state'] === 'none' ? ' <span class="text-[10px] text-slate-400">no PayPal</span>' : '') . ($r['pp_state'] === 'loading' ? ' <span class="text-[10px] font-semibold text-sky-700 bg-sky-50 border border-sky-200 rounded-full px-2 py-0.5" data-testid="af-pp-loading-' . $cid . '">PayPal: loading&hellip;</span>' : '') . '</td>';
        echo '<td class="px-3 text-right">' . $ml('Payments') . $f['payments'] . '</td>';
        echo '<td class="px-3 text-right font-semibold whitespace-nowrap" data-testid="af-charged-' . $cid . '">' . $ml('Charged') . h(money($f['gross'])) . ($ppb ? $ppNote('PayPal: ' . h(money((float)$ppb['received'])) . ' received') : '') . '</td>';
        echo '<td class="px-3 text-right text-rose-600 whitespace-nowrap" data-testid="af-fees-' . $cid . '">' . $ml('Fees') . ($f['fees'] > 0 ? '&minus; ' . h(money($f['fees'])) : '&mdash;') . ($ppb ? $ppNote('PayPal: &minus; ' . h(money((float)$ppb['fees']))) : '') . '</td>';
        echo '<td class="px-3 text-right text-emerald-700 font-semibold whitespace-nowrap" data-testid="af-net-' . $cid . '">' . $ml('Net') . h(money($f['net'])) . ($ppb ? $ppNote('PayPal: ' . h(money((float)$ppb['received'] - (float)$ppb['fees'])) . ' net') : '') . '</td>';
        echo '<td class="px-3 text-right text-amber-600 whitespace-nowrap" data-testid="af-refunds-' . $cid . '">' . $ml('Refunds+CB') . (($f['refunds'] + $f['chargebacks']) > 0 ? '&minus; ' . h(money($f['refunds'] + $f['chargebacks'])) : '&mdash;') . ($ppb ? $ppNote('PayPal: &minus; ' . h(money((float)$ppb['refunds'] + (float)$ppb['chargebacks']))) : '') . '</td>';
        echo '<td class="px-3 text-right text-sky-700 font-semibold whitespace-nowrap">' . $ml('PayPal balance') . ($balT !== null ? h(money($balT)) : '&mdash;') . '</td>';
        echo '<td class="px-3 text-right text-slate-500 whitespace-nowrap">' . $ml('On hold') . ($balT !== null && $heldT > 0 ? h(money($heldT)) : '&mdash;') . '</td>';
        echo '<td class="px-3 text-right text-rose-600 whitespace-nowrap">' . $ml('Withdrawn') . (!empty($r['pp']['ok']) ? h(money($r['pp']['withdrawn'])) . ($r['pp']['sent'] > 0 ? '<span class="block text-[10px] text-slate-400 font-normal">+ ' . h(money($r['pp']['sent'])) . ' sent</span>' : '') : '&mdash;') . '</td>';
        echo '<td class="px-4 text-right"><a href="/admin/company/' . $cid . '/finance' . ($curQs !== '' ? '?' . h($curQs) : '') . '" data-testid="af-open-' . $cid . '" class="text-xs font-semibold text-brand-600 hover:underline whitespace-nowrap">Finance &rarr;</a></td></tr>';
    }
    echo '<tr class="border-t-2 border-slate-200 bg-slate-50 font-bold [&>td]:whitespace-nowrap" data-testid="af-total-row"><td class="px-4 py-2.5 pl-full">Total</td><td class="px-3 text-right">' . $ml('Payments') . $tot['payments'] . '</td><td class="px-3 text-right">' . $ml('Charged') . h(money($tot['gross'])) . '</td><td class="px-3 text-right text-rose-600">' . $ml('Fees') . '&minus; ' . h(money($tot['fees'])) . '</td><td class="px-3 text-right text-emerald-700">' . $ml('Net') . h(money($tot['net'])) . '</td><td class="px-3 text-right text-amber-600">' . $ml('Refunds+CB') . (($tot['refunds'] + $tot['chargebacks']) > 0.004 ? '&minus; ' . h(money($tot['refunds'] + $tot['chargebacks'])) : '<span class="text-slate-300">&mdash;</span>') . '</td><td class="px-3 text-right text-sky-700">' . $ml('PayPal balance') . h(money($pp['available'])) . '</td><td class="px-3 text-right text-slate-500">' . $ml('On hold') . h(money($pp['withheld'])) . '</td><td class="px-3 text-right text-rose-600">' . $ml('Withdrawn') . h(money($pp['withdrawn'])) . '</td><td class="px-4"></td></tr>';
    echo '</tbody></table></div></div>';

    echo '<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>';
    echo '<script>(function(){ var D=' . json_encode($chart) . ';
      if (typeof Chart==="undefined") return;
      var money=function(v){return "$"+Number(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});};
      var tt={callbacks:{label:function(c){return " "+c.dataset.label+": "+money(c.parsed.y);}}};
      var short=D.labels.map(function(l){return l.replace(/\\s+(LLC|INC|LTD)\\.?$/i,"");});
      var a=document.getElementById("afCompanies"); if(a&&D.labels.length){ new Chart(a,{type:"bar",data:{labels:short,datasets:[
        {label:"Charged",data:D.gross,backgroundColor:"rgba(14,165,233,.35)",borderColor:"#0284c7",borderWidth:1,borderRadius:4},
        {label:"Left after fees, refunds & CB",data:D.net,backgroundColor:"rgba(5,150,105,.55)",borderRadius:4},
        {label:"Fees",data:D.fees,backgroundColor:"rgba(225,29,72,.45)",borderRadius:4,hidden:true},
        {label:"Refunds & chargebacks",data:D.ded,backgroundColor:"rgba(245,158,11,.5)",borderRadius:4,hidden:true}]},
        options:{responsive:true,maintainAspectRatio:false,interaction:{mode:"index",intersect:false},plugins:{legend:{position:"bottom",labels:{boxWidth:10,font:{size:11}}},tooltip:tt},scales:{x:{ticks:{font:{size:10},maxRotation:window.innerWidth<640?45:0},grid:{display:false}},y:{beginAtZero:true,ticks:{callback:function(v){return money(v);},font:{size:10}}}}}}); }
      var b=document.getElementById("afPaypal"); if(b&&D.labels.length){ new Chart(b,{type:"bar",data:{labels:short,datasets:[
        {label:"PayPal balance (available)",data:D.bal,backgroundColor:"rgba(2,132,199,.6)",borderRadius:4},
        {label:"Withdrawn to bank",data:D.wd,backgroundColor:"rgba(225,29,72,.5)",borderRadius:4}]},
        options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:"bottom",labels:{boxWidth:10,font:{size:11}}},tooltip:tt},scales:{x:{ticks:{font:{size:9},autoSkip:false,maxRotation:45,minRotation:D.labels.length>3?45:0},grid:{display:false}},y:{beginAtZero:true,ticks:{callback:function(v){return money(v);},font:{size:10}}}}}}); }
    })();</script>';
    echo '</main>'; layout_foot();
}
