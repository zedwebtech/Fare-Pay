<?php
declare(strict_types=1);

/* Prefix report: which prefix (staff user / agent) brought how much business, company by company.
 * Counts portal sales (tagged by the staff link or the admin's tag) and PayPal Direct payments of tagged customers. */

const PR_RANGES = ['month' => 'This month', 'lastmonth' => 'Last month', '7' => 'Last 7 days', '15' => 'Last 15 days', '30' => 'Last 30 days', '3m' => 'Last 3 months', '6m' => 'Last 6 months', 'year' => 'This year', 'all' => 'All time'];

/* [from, to, range key, label] from the query string (default: this month). */
function pr_period(): array {
    $r = (string)($_GET['range'] ?? '');
    $from = trim((string)($_GET['from'] ?? '')); $to = trim((string)($_GET['to'] ?? ''));
    $ok = fn($d) => ($x = DateTime::createFromFormat('!Y-m-d', $d)) !== false && $x->format('Y-m-d') === $d;
    if (!isset(PR_RANGES[$r]) && ($ok($from) || $ok($to))) {
        return [$ok($from) ? $from : '', $ok($to) ? $to : '', 'custom', 'Custom range'];
    }
    if (!isset(PR_RANGES[$r])) $r = 'month';
    $t = gmdate('Y-m-d'); $now = time();
    $map = [
        'month' => [gmdate('Y-m-01'), $t],
        'lastmonth' => [gmdate('Y-m-01', strtotime('first day of last month', $now)), gmdate('Y-m-t', strtotime('first day of last month', $now))],
        '7' => [gmdate('Y-m-d', $now - 6 * 86400), $t], '15' => [gmdate('Y-m-d', $now - 14 * 86400), $t], '30' => [gmdate('Y-m-d', $now - 29 * 86400), $t],
        '3m' => [gmdate('Y-m-d', strtotime('-3 months', $now)), $t], '6m' => [gmdate('Y-m-d', strtotime('-6 months', $now)), $t],
        'year' => [gmdate('Y-01-01'), $t], 'all' => ['', ''],
    ];
    return [$map[$r][0], $map[$r][1], $r, PR_RANGES[$r]];
}

function pr_period_text(string $from, string $to, string $label): string {
    if ($from === '' && $to === '') return $label;
    $f = fn($d) => $d !== '' ? date('M j, Y', strtotime($d)) : '…';
    return $label . ' · ' . $f($from) . ' – ' . $f($to);
}

/* Every sale in the period: portal orders + PayPal Direct payments, each with its prefix id (0 = not tagged). */
function pr_sales(string $from, string $to): array {
    $dw = fn(string $col) => ($from !== '' ? " AND date($col) >= date(:f)" : '') . ($to !== '' ? " AND date($col) <= date(:t)" : '');
    $bind = array_filter([':f' => $from, ':t' => $to], fn($v) => $v !== '');
    $sql = "SELECT 'portal' src, o.uid, o.company_id, c.name company_name, o.customer_name name, o.customer_email email, o.gateway, o.amount, o.currency, o.status, o.txn_id, o.created_at at, " . sql_amt('o') . " usd,
            CAST(COALESCE(o.prefix_id, cp.prefix_id, 0) AS INTEGER) pid
        FROM orders o JOIN companies c ON c.id=o.company_id
        LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND LOWER(cp.customer_email)=LOWER(o.customer_email)
        WHERE " . sql_sale('o') . $dw('o.created_at') . "
        UNION ALL
        SELECT 'direct' src, d.uid, d.company_id, c.name company_name, d.payer_name name, d.payer_email email, 'paypal' gateway, d.amount, d.currency, d.status, d.txn_id, d.paid_at at,
            CASE WHEN COALESCE(d.currency,'USD') IN ('USD','') THEN d.amount ELSE 0 END usd,
            CAST(COALESCE(cp.prefix_id, 0) AS INTEGER) pid
        FROM pp_direct d JOIN companies c ON c.id=d.company_id
        LEFT JOIN customer_prefixes cp ON cp.company_id=d.company_id AND LOWER(cp.customer_email)=LOWER(d.payer_email)
        WHERE d.hidden=0 AND d.status NOT IN ('pending','denied')" . $dw('d.paid_at') . "
        ORDER BY at DESC";
    $st = db()->prepare($sql); $st->execute($bind);
    return $st->fetchAll();
}

/* Declined portal attempts per prefix in the period. */
function pr_declines(string $from, string $to): array {
    $w = "o.status='failed' AND " . sql_visible_orders('o') . ($from !== '' ? ' AND date(o.created_at) >= date(?)' : '') . ($to !== '' ? ' AND date(o.created_at) <= date(?)' : '');
    $st = db()->prepare("SELECT CAST(COALESCE(o.prefix_id, cp.prefix_id, 0) AS INTEGER) pid, COUNT(*) n FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND LOWER(cp.customer_email)=LOWER(o.customer_email) WHERE $w GROUP BY 1");
    $st->execute(array_values(array_filter([$from, $to], fn($v) => $v !== '')));
    return array_column($st->fetchAll(), 'n', 'pid');
}

/* id => [code, who, archived] for every prefix (archived ones keep their history). */
function pr_prefixes(): array {
    $own = prefix_owner_map(); $out = [];
    foreach (db()->query('SELECT id, code, label, COALESCE(deleted,0) deleted FROM prefixes WHERE company_id=0 ORDER BY deleted, code')->fetchAll() as $p) {
        $out[(int)$p['id']] = ['code' => (string)$p['code'], 'who' => $own[(int)$p['id']] ?? trim((string)$p['label']), 'archived' => (int)$p['deleted'] === 1];
    }
    return $out;
}

function pr_url(array $ov = []): string {
    $q = array_merge(array_intersect_key($_GET, ['prefix' => 1, 'range' => 1, 'from' => 1, 'to' => 1]), $ov);
    if (isset($ov['range'])) unset($q['from'], $q['to']);
    return '/admin/prefix-report?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
}

/* Horizontal bar chart: [[label, value], ...] (USD). */
function pr_bars(string $title, array $rows, string $tid): string {
    if (!$rows) return '';
    $max = max(array_map(fn($r) => (float)$r[1], $rows)) ?: 1.0;
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 mb-6" data-testid="' . $tid . '"><h3 class="font-bold text-slate-800 text-sm mb-4">' . h($title) . '</h3><div class="space-y-2.5">';
    foreach ($rows as $i => [$label, $val]) {
        $pct = max(1.5, round((float)$val / $max * 100, 1));
        $o .= '<div class="grid grid-cols-[minmax(90px,180px)_1fr] items-center gap-3" data-testid="' . $tid . '-row-' . $i . '"><span class="text-xs font-bold text-slate-600 text-right break-words" title="' . h($label) . '">' . h($label) . '</span>'
            . '<div class="flex items-center gap-2 min-w-0"><div class="h-6 rounded-lg bg-brand-500/85 transition-[width] duration-700" style="width:' . $pct . '%"></div><span class="text-xs font-extrabold text-slate-700 whitespace-nowrap">' . h(money((float)$val)) . '</span></div></div>';
    }
    return $o . '</div></div>';
}

function admin_prefix_report_page(): void {
    [$from, $to, $range, $rlabel] = pr_period();
    $pfx = pr_prefixes();
    $sel = (int)($_GET['prefix'] ?? 0);
    if ($sel > 0 && !isset($pfx[$sel])) $sel = 0;
    $sales = pr_sales($from, $to);
    if (($_GET['export'] ?? '') === '1' && $sel > 0) { pr_export($pfx[$sel]['code'], array_values(array_filter($sales, fn($s) => (int)$s['pid'] === $sel))); return; }
    $period = pr_period_text($from, $to, $rlabel);

    layout_head('Prefix report'); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8" data-testid="prefix-report-page">'; render_flashes();
    echo '<div class="text-xs text-slate-400 mb-1"><a href="/admin" class="hover:text-slate-600">Dashboard</a> &rsaquo; Prefix report</div>';
    echo '<h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#127991;&#65039; Report by prefix</h1>';
    echo '<p class="text-sm text-slate-500 mb-5 max-w-3xl">Which prefix (staff user) brought how much business, company by company. Pick a prefix and a date range, then open a company to see every customer and payment. Counts portal sales (automatic through the user\'s links, or tagged on All Customers) and PayPal Direct payments of tagged customers.</p>';

    // Filters
    $in = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:ring-2 focus:ring-brand-500';
    echo '<form method="get" action="/admin/prefix-report" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 mb-6" data-testid="prefix-report-filters">';
    echo '<div class="grid grid-cols-1 sm:grid-cols-[minmax(220px,1.4fr)_1fr_1fr_auto] gap-3 items-end">';
    echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">Prefix</label><select name="prefix" data-testid="prefix-report-select" class="' . $in . '"><option value="">All prefixes (ranking)</option>';
    foreach ($pfx as $id => $p) echo '<option value="' . $id . '"' . ($id === $sel ? ' selected' : '') . '>' . h($p['code'] . ($p['who'] !== '' ? ' - ' . $p['who'] : '') . ($p['archived'] ? ' (archived)' : '')) . '</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">From</label><input type="date" name="from" value="' . h($from) . '" data-testid="prefix-report-from" class="' . $in . '"></div>';
    echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">To</label><input type="date" name="to" value="' . h($to) . '" data-testid="prefix-report-to" class="' . $in . '"></div>';
    echo '<button data-testid="prefix-report-show-btn" class="rounded-xl bg-slate-900 text-white text-sm font-bold px-5 py-2.5 hover:bg-slate-700">Show report</button></div>';
    echo '<div class="mt-3 flex flex-wrap items-center gap-1.5" data-testid="prefix-report-ranges"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400 mr-1">Date range</span>';
    foreach (PR_RANGES as $k => $l) {
        $on = $k === $range;
        echo '<a href="' . h(pr_url(['range' => $k])) . '" data-testid="prefix-report-range-' . $k . '" class="rounded-full px-3 py-1 text-[11px] font-bold transition-colors ' . ($on ? 'bg-brand-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-100') . '">' . h($l) . '</a>';
    }
    echo '</div></form>';

    if (!$pfx) {
        echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center" data-testid="prefix-report-empty"><p class="font-bold text-slate-700">No prefixes yet</p><p class="text-sm text-slate-500 mt-1">Every staff user gets their own prefix when you create them. <a href="/admin/users" class="font-semibold text-brand-600 underline">Create a staff user</a></p></div>';
    } elseif ($sel > 0) {
        pr_single($sel, $pfx[$sel], $sales, $period, pr_declines($from, $to)[$sel] ?? 0);
    } else {
        pr_ranking($pfx, $sales, $period);
    }
    echo '</main>'; layout_foot();
}

function pr_kpi(string $label, string $value, string $sub, string $tid, string $cls = 'text-slate-800'): string {
    return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3.5"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">' . $label . '</p><p class="text-xl font-extrabold leading-tight ' . $cls . '" data-testid="' . $tid . '">' . $value . '</p><p class="text-[11px] text-slate-500 mt-0.5">' . $sub . '</p></div>';
}

function pr_ranking(array $pfx, array $sales, string $period): void {
    $agg = []; $untag = [0.0, 0];
    foreach ($sales as $s) {
        $pid = (int)$s['pid'];
        if ($pid <= 0 || !isset($pfx[$pid])) { $untag[0] += (float)$s['usd']; $untag[1]++; continue; }
        $a = &$agg[$pid];
        $a['total'] = ($a['total'] ?? 0) + (float)$s['usd']; $a['n'] = ($a['n'] ?? 0) + 1;
        $a[$s['src']] = ($a[$s['src']] ?? 0) + (float)$s['usd'];
        $a['co'][$s['company_name']] = ($a['co'][$s['company_name']] ?? 0) + (float)$s['usd'];
        unset($a);
    }
    uasort($agg, fn($x, $y) => $y['total'] <=> $x['total']);
    $tagged = array_sum(array_column($agg, 'total')); $taggedN = array_sum(array_column($agg, 'n'));
    $top = $agg ? array_key_first($agg) : 0;
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6" data-testid="prefix-report-kpis">';
    echo pr_kpi('Business from prefixes', h(money($tagged)), $taggedN . ' payment' . ($taggedN === 1 ? '' : 's') . ' tagged to a prefix', 'pr-kpi-tagged', 'text-brand-700');
    echo pr_kpi('Not tagged', h(money($untag[0])), $untag[1] . ' payment' . ($untag[1] === 1 ? '' : 's') . ' without a prefix', 'pr-kpi-untagged', 'text-slate-600');
    echo pr_kpi('Prefixes with sales', count($agg) . ' <span class="text-sm font-bold text-slate-400">of ' . count($pfx) . '</span>', h($period), 'pr-kpi-active');
    echo pr_kpi('Top prefix', $top ? h($pfx[$top]['code']) : '-', $top ? h(money($agg[$top]['total'])) . ($pfx[$top]['who'] !== '' ? ' · ' . h($pfx[$top]['who']) : '') : 'no tagged sales yet', 'pr-kpi-top', 'text-emerald-700');
    echo '</div>';
    echo pr_bars('Business by prefix (USD)', array_map(fn($pid) => [$pfx[$pid]['code'], $agg[$pid]['total']], array_keys($agg)), 'pr-chart-prefix');

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="prefix-report-ranking"><div class="px-5 py-4 border-b border-slate-100"><h3 class="font-bold text-slate-800">Ranking · ' . h($period) . '</h3><p class="text-xs text-slate-500">Click a prefix to see its companies and customers.</p></div>';
    $cards = '';
    echo '<div class="hidden md:block overflow-x-auto"><table class="w-full text-sm min-w-[720px]"><thead class="text-[11px] uppercase tracking-wide text-slate-400 bg-slate-50/80"><tr><th class="text-left px-5 py-2.5 w-10">#</th><th class="text-left px-3">Prefix</th><th class="text-left px-3">Companies</th><th class="text-right px-3">Portal sales</th><th class="text-right px-3">PayPal direct</th><th class="text-right px-5">Total</th></tr></thead><tbody>';
    $rank = 0;
    foreach ($pfx as $pid => $p) if (!isset($agg[$pid])) $agg[$pid] = ['total' => 0.0, 'n' => 0, 'co' => []];
    foreach ($agg as $pid => $a) {
        $rank++; $p = $pfx[$pid]; arsort($a['co']);
        echo '<tr class="border-t border-slate-100 hover:bg-slate-50/70' . ($a['n'] ? '' : ' opacity-60') . '" data-testid="pr-rank-row-' . $pid . '"><td class="px-5 py-3 font-bold text-slate-400">' . $rank . '</td>';
        echo '<td class="px-3 py-3"><a href="' . h(pr_url(['prefix' => $pid])) . '" class="inline-flex items-center gap-2" data-testid="pr-rank-link-' . $pid . '"><span class="rounded-md bg-brand-50 text-brand-700 ring-1 ring-brand-200 font-extrabold text-xs px-2 py-0.5">' . h($p['code']) . '</span><span class="text-xs text-slate-500">' . h($p['who']) . ($p['archived'] ? ' <i>archived</i>' : '') . '</span></a></td>';
        echo '<td class="px-3 py-3"><div class="flex flex-wrap gap-1.5">';
        foreach ($a['co'] as $cn => $v) echo '<span class="rounded-lg bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">' . h($cn) . ' <b class="text-slate-800">' . h(money($v)) . '</b></span>';
        if (!$a['co']) echo '<span class="text-xs text-slate-400">No sales in this period</span>';
        echo '</div></td>';
        echo '<td class="px-3 py-3 text-right tabular-nums">' . (($a['portal'] ?? 0) > 0 ? h(money($a['portal'])) : '<span class="text-slate-300">-</span>') . '</td>';
        echo '<td class="px-3 py-3 text-right tabular-nums">' . (($a['direct'] ?? 0) > 0 ? h(money($a['direct'])) : '<span class="text-slate-300">-</span>') . '</td>';
        echo '<td class="px-5 py-3 text-right"><div class="font-extrabold text-brand-700 tabular-nums" data-testid="pr-rank-total-' . $pid . '">' . h(money($a['total'])) . '</div><div class="text-[11px] text-slate-500">' . $a['n'] . ' payment' . ($a['n'] === 1 ? '' : 's') . '</div></td></tr>';
        $chips = '';
        foreach ($a['co'] as $cn => $v) $chips .= '<span class="rounded-lg bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">' . h($cn) . ' <b class="text-slate-800">' . h(money($v)) . '</b></span>';
        $cards .= '<a href="' . h(pr_url(['prefix' => $pid])) . '" class="block px-4 py-3.5 border-t border-slate-100 first:border-t-0' . ($a['n'] ? '' : ' opacity-60') . '" data-testid="pr-rank-card-' . $pid . '">'
            . '<div class="flex items-start justify-between gap-3"><div class="flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0"><span class="text-xs font-bold text-slate-400">#' . $rank . '</span><span class="rounded-md bg-brand-50 text-brand-700 ring-1 ring-brand-200 font-extrabold text-xs px-2 py-0.5">' . h($p['code']) . '</span><span class="text-xs text-slate-500 break-words">' . h($p['who']) . ($p['archived'] ? ' <i>archived</i>' : '') . '</span></div>'
            . '<div class="text-right shrink-0"><div class="font-extrabold text-brand-700 tabular-nums">' . h(money($a['total'])) . '</div><div class="text-[11px] text-slate-500">' . $a['n'] . ' payment' . ($a['n'] === 1 ? '' : 's') . '</div></div></div>'
            . ($chips !== '' ? '<div class="mt-2 flex flex-wrap gap-1.5">' . $chips . '</div>' : '')
            . '<div class="mt-1.5 text-[11px] text-slate-500">Portal <b class="text-slate-700">' . h(money($a['portal'] ?? 0)) . '</b> · PayPal direct <b class="text-slate-700">' . h(money($a['direct'] ?? 0)) . '</b></div></a>';
    }
    echo '</tbody></table></div><div class="md:hidden" data-testid="prefix-report-ranking-cards">' . $cards . '</div></div>';
}

function pr_single(int $pid, array $p, array $sales, string $period, int $declined): void {
    $mine = array_values(array_filter($sales, fn($s) => (int)$s['pid'] === $pid));
    $tot = ['portal' => 0.0, 'direct' => 0.0]; $n = ['portal' => 0, 'direct' => 0]; $emails = []; $co = [];
    foreach ($mine as $s) {
        $tot[$s['src']] += (float)$s['usd']; $n[$s['src']]++;
        $emails[strtolower((string)$s['email'])] = 1;
        $c = &$co[(int)$s['company_id']];
        $c['name'] = $s['company_name']; $c['total'] = ($c['total'] ?? 0) + (float)$s['usd']; $c[$s['src']] = ($c[$s['src']] ?? 0) + (float)$s['usd'];
        $c['rows'][] = $s; $c['cust'][strtolower((string)$s['email'])] = 1;
        unset($c);
    }
    uasort($co, fn($x, $y) => $y['total'] <=> $x['total']);
    $all = $tot['portal'] + $tot['direct'];
    echo '<div class="flex flex-wrap items-center justify-between gap-3 mb-4"><div class="flex flex-wrap items-center gap-2"><span class="rounded-lg bg-brand-600 text-white font-extrabold px-2.5 py-1" data-testid="pr-single-code">' . h($p['code']) . '</span><span class="font-bold text-slate-700">' . h($p['who']) . '</span><span class="text-xs text-slate-500">· ' . h($period) . '</span></div>';
    echo '<a href="' . h(pr_url(['export' => '1'])) . '" data-testid="pr-export-csv" class="rounded-xl bg-emerald-600 text-white text-xs font-bold px-3.5 py-2 hover:bg-emerald-700 shadow-sm">&#8681; Download CSV</a></div>';
    echo '<div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-6" data-testid="pr-single-kpis">';
    echo pr_kpi('Total business', h(money($all)), 'amounts charged, before fees', 'pr-kpi-total', 'text-brand-700');
    echo pr_kpi('Portal sales', h(money($tot['portal'])), $n['portal'] . ' payment' . ($n['portal'] === 1 ? '' : 's') . ' through ' . h(brand_name()) . ($declined ? ' · <span class="text-rose-600 font-semibold">' . $declined . ' declined</span>' : ''), 'pr-kpi-portal');
    echo pr_kpi('PayPal direct', h(money($tot['direct'])), $n['direct'] . ' payment' . ($n['direct'] === 1 ? '' : 's') . ' paid directly in PayPal', 'pr-kpi-direct', 'text-sky-700');
    echo pr_kpi('Customers', (string)count($emails), count($mine) . ' payment' . (count($mine) === 1 ? '' : 's') . ' in total', 'pr-kpi-customers');
    echo pr_kpi('Companies', (string)count($co), 'where this prefix brought sales', 'pr-kpi-companies');
    echo '</div>';
    echo pr_bars('Business by company (USD)', array_values(array_map(fn($c) => [$c['name'], $c['total']], $co)), 'pr-chart-company');

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="pr-by-company"><div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3"><div><h3 class="font-bold text-slate-800">By company</h3><p class="text-xs text-slate-500">Click a company to see every customer and payment of ' . h($p['code']) . ' there.</p></div>';
    if ($co) echo '<button type="button" onclick="var d=document.querySelectorAll(\'[data-pr-co]\'),o=[].some.call(d,function(x){return !x.open});d.forEach(function(x){x.open=o});this.textContent=o?\'Close all\':\'Open all\'" data-testid="pr-open-all" class="shrink-0 whitespace-nowrap text-xs font-bold text-brand-600 hover:underline">Open all</button>';
    echo '</div>';
    if (!$co) echo '<p class="px-5 py-10 text-center text-sm text-slate-500" data-testid="pr-single-empty">No sales for ' . h($p['code']) . ' in this period.' . ($declined ? ' ' . $declined . ' declined attempt' . ($declined === 1 ? '' : 's') . '.' : '') . '</p>';
    foreach ($co as $cid => $c) {
        $share = $all > 0 ? round($c['total'] / $all * 100) : 0;
        echo '<details data-pr-co class="group border-t border-slate-100 first:border-t-0" data-testid="pr-co-' . $cid . '"><summary class="list-none cursor-pointer select-none px-5 py-3.5 flex flex-wrap items-center gap-x-4 gap-y-1 hover:bg-slate-50/70"><span class="text-slate-400 text-xs transition-transform group-open:rotate-90">&#9654;</span><span class="font-extrabold text-slate-800 flex-1 min-w-[160px]">' . h($c['name']) . '</span>';
        echo '<span class="text-xs text-slate-500">' . count($c['cust']) . ' customer' . (count($c['cust']) === 1 ? '' : 's') . '</span><span class="text-xs text-slate-500">Portal <b class="text-slate-700">' . h(money($c['portal'] ?? 0)) . '</b></span><span class="text-xs text-slate-500">PayPal direct <b class="text-slate-700">' . h(money($c['direct'] ?? 0)) . '</b></span>';
        echo '<span class="inline-flex items-center gap-2 w-28"><span class="h-1.5 flex-1 rounded-full bg-slate-100 overflow-hidden"><span class="block h-full bg-brand-500" style="width:' . $share . '%"></span></span><span class="text-[11px] font-bold text-slate-500">' . $share . '%</span></span>';
        echo '<span class="text-right"><span class="block font-extrabold text-brand-700" data-testid="pr-co-total-' . $cid . '">' . h(money($c['total'])) . '</span><span class="block text-[11px] text-slate-500">' . count($c['rows']) . ' payment' . (count($c['rows']) === 1 ? '' : 's') . '</span></span></summary>';
        $mob = '';
        echo '<div class="px-5 pb-4 overflow-x-auto hidden sm:block"><table class="w-full text-sm min-w-[640px]"><thead class="text-[11px] uppercase tracking-wide text-slate-400"><tr><th class="text-left py-2">Date</th><th class="text-left">Customer</th><th class="text-left">Source</th><th class="text-right">Amount</th><th class="text-left pl-4">Status</th></tr></thead><tbody>';
        foreach ($c['rows'] as $s) {
            $direct = $s['src'] === 'direct';
            $href = $direct ? '/admin/company/' . $cid . '/direct' : '/admin/company/' . $cid . '/txn/' . rawurlencode((string)$s['uid']);
            echo '<tr class="border-t border-slate-100" data-testid="pr-pay-' . h((string)$s['uid']) . '"><td class="py-2 text-xs text-slate-500 whitespace-nowrap">' . h(date('M j, Y H:i', strtotime((string)$s['at']))) . '</td>';
            echo '<td class="py-2"><a href="' . h($href) . '" class="font-semibold text-slate-800 hover:text-brand-600">' . h((string)($s['name'] ?: 'Customer')) . '</a><div class="text-[11px] text-slate-500">' . h((string)$s['email']) . '</div></td>';
            echo '<td class="py-2"><span class="rounded-full px-2 py-0.5 text-[10px] font-bold ' . ($direct ? 'bg-sky-100 text-sky-700' : 'bg-brand-50 text-brand-700') . '">' . ($direct ? 'PayPal direct' : 'Portal · ' . h(gateway_display_name((string)$s['gateway']))) . '</span></td>';
            echo '<td class="py-2 text-right font-bold tabular-nums">' . h(money((float)$s['amount'], (string)$s['currency'])) . '</td>';
            echo '<td class="py-2 pl-4"><span class="text-xs font-semibold text-slate-600">' . h(ucwords(str_replace('_', ' ', (string)$s['status']))) . '</span></td></tr>';
            $mob .= '<a href="' . h($href) . '" class="block py-2.5 border-t border-slate-100" data-testid="pr-pay-m-' . h((string)$s['uid']) . '"><div class="flex items-start justify-between gap-3"><span class="font-semibold text-slate-800 break-words min-w-0">' . h((string)($s['name'] ?: 'Customer')) . '</span><span class="font-bold tabular-nums shrink-0">' . h(money((float)$s['amount'], (string)$s['currency'])) . '</span></div>'
                . '<div class="text-[11px] text-slate-500 break-all">' . h((string)$s['email']) . '</div>'
                . '<div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-slate-500"><span>' . h(date('M j, Y H:i', strtotime((string)$s['at']))) . '</span><span class="rounded-full px-2 py-0.5 text-[10px] font-bold ' . ($direct ? 'bg-sky-100 text-sky-700' : 'bg-brand-50 text-brand-700') . '">' . ($direct ? 'PayPal direct' : 'Portal · ' . h(gateway_display_name((string)$s['gateway']))) . '</span><span class="font-semibold text-slate-600">' . h(ucwords(str_replace('_', ' ', (string)$s['status']))) . '</span></div></a>';
        }
        echo '</tbody></table></div><div class="px-5 pb-3 sm:hidden">' . $mob . '</div></details>';
    }
    echo '</div>';
}

function pr_export(string $code, array $rows): void {
    if (function_exists('header_remove')) { header_remove('Content-Encoding'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Disposition: attachment; filename="prefix-' . slugify($code) . '-' . gmdate('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date (UTC)', 'Prefix', 'Company', 'Customer', 'Email', 'Source', 'Gateway', 'Amount', 'Currency', 'Amount USD', 'Status', 'Transaction ID']);
    foreach ($rows as $s) {
        fputcsv($out, [(string)$s['at'], $code, $s['company_name'], $s['name'], $s['email'], $s['src'] === 'direct' ? 'PayPal direct' : 'Portal', gateway_display_name((string)$s['gateway']),
            number_format((float)$s['amount'], 2, '.', ''), $s['currency'], number_format((float)$s['usd'], 2, '.', ''), $s['status'], $s['txn_id']]);
    }
    fclose($out); exit;
}

/* Small "Totals by prefix" strip for All Customers (all time, all companies). */
function pr_totals_strip(): string {
    $pfx = pr_prefixes();
    if (!$pfx) return '';
    $agg = [];
    foreach (pr_sales('', '') as $s) { $pid = (int)$s['pid']; if ($pid > 0 && isset($pfx[$pid])) { $agg[$pid] = ($agg[$pid] ?? 0) + (float)$s['usd']; } }
    arsort($agg);
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3 mb-4 flex flex-wrap items-center gap-2" data-testid="ac-prefix-totals"><span class="text-sm font-bold text-slate-700 mr-1">&#127991;&#65039; Totals by prefix</span><span class="text-[11px] text-slate-500 mr-2">All time · all companies</span>';
    foreach ($agg as $pid => $v) $o .= '<a href="/admin/prefix-report?prefix=' . $pid . '&amp;range=all" data-testid="ac-prefix-total-' . $pid . '" class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 ring-1 ring-brand-200 px-2.5 py-1 text-xs hover:bg-brand-100"><b class="text-brand-700">' . h($pfx[$pid]['code']) . '</b><span class="font-semibold text-slate-700">' . h(money($v)) . '</span></a>';
    if (!$agg) $o .= '<span class="text-xs text-slate-500">No tagged sales yet.</span>';
    return $o . '<a href="/admin/prefix-report" class="ml-auto text-xs font-bold text-brand-600 hover:underline" data-testid="ac-prefix-report-link">Prefix report &rarr;</a></div>';
}
