<?php
declare(strict_types=1);

/* All-companies Chargebacks tab: disputed FARE PAY sales + PayPal disputes on payments not made through FARE PAY. */

function cb_ppd_key(int $cid, string $did): string { return 'ppd:' . $cid . ':' . $did; }

/* Chargebacks nobody has opened yet (badge on the Chargebacks tab). */
function chargebacks_new_count(): int {
    try {
        $acked = array_flip(chargeback_acked());
        $n = 0;
        foreach (db()->query("SELECT uid FROM orders WHERE status='disputed'")->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if (!isset($acked[(string)$uid])) $n++;
        }
        foreach (db()->query("SELECT company_id, dispute_id FROM paypal_disputes WHERE COALESCE(order_uid,'')='' AND COALESCE(alerted_at,'') NOT IN ('','quiet')")->fetchAll() as $r) {
            if (!isset($acked[cb_ppd_key((int)$r['company_id'], (string)$r['dispute_id'])])) $n++;
        }
        return $n + cba_new_count();
    } catch (\Throwable $e) { return 0; }
}

/* Main admin tab row (Dashboard ... All Emails, Chargebacks) - shown in the header on every admin page. */
function admin_main_tabs(string $active, ?callable $tabBase = null, bool $inHeader = false): void {
    $tabBase = $tabBase ?? fn(string $v) => $v === 'dashboard' ? '/admin' : '/admin?view=' . $v;
    $activeCount = (int)db()->query('SELECT COUNT(*) FROM companies WHERE enabled=1')->fetchColumn();
    $hiddenCount = (int)db()->query('SELECT COUNT(*) FROM companies WHERE enabled=0')->fetchColumn();
    $cbNew = chargebacks_new_count();
    $upd = upd_unseen_count();
    // [key, testid, url, label html]
    $tabs = [
        ['dashboard', 'tab-dashboard', $tabBase('dashboard'), 'Dashboard'],
        ['customers', 'tab-all-customers', '/admin/customers', 'All Customers'],
        ['prefixreport', 'tab-prefix-report', '/admin/prefix-report', 'Prefix report'],
        ['finance', 'tab-all-finance', '/admin/finance', 'Finance'],
        ['active', 'tab-active', $tabBase('active'), 'Active Companies <span class="text-xs">(' . $activeCount . ')</span>'],
        ['hidden', 'tab-hidden', $tabBase('hidden'), 'Hidden Companies <span class="text-xs">(' . $hiddenCount . ')</span>'],
        ['emails', 'tab-all-emails', '/admin/emails', 'All Emails'],
        ['chargebacks', 'tab-chargebacks', '/admin/chargebacks', 'Chargebacks' . ($cbNew > 0 ? '<span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-rose-600 text-white text-[10px] font-bold animate-pulse" title="' . $cbNew . ' new chargeback(s) / alert(s) not opened yet" data-testid="{T}-new-count">' . $cbNew . '</span>' : '')],
        ['updates', 'tab-updates', '/admin/updates', 'Updates<span id="{ID}" class="' . ($upd > 0 ? 'inline-flex' : 'hidden') . ' pl-upd-count items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-rose-600 text-white text-[10px] font-bold" title="New updates not opened yet" data-testid="{T}-count">' . $upd . '</span>'],
    ];
    $tabCls = fn(bool $on) => 'inline-flex items-center gap-1 px-2.5 py-2 text-sm font-semibold -mb-px border-b-2 shrink-0 whitespace-nowrap ' . ($on ? 'border-brand-500 text-brand-600' : 'border-transparent text-slate-400 hover:text-slate-600');
    $link = fn(array $t, string $tid, string $cls, string $id) => '<a href="' . h($t[2]) . '" data-testid="' . $tid . '" class="' . $cls . '">' . str_replace(['{T}', '{ID}'], [$tid, $id], $t[3]) . '</a>';
    if (!$inHeader) {
        echo '<div class="flex items-center gap-1 sm:gap-2 mb-5 border-b border-slate-200 flex-wrap" data-testid="company-view-tabs">';
        foreach ($tabs as $t) echo $link($t, $t[1], $tabCls($active === $t[0]), $t[0] === 'updates' ? 'pl-upd-count' : '');
        echo '</div>';
        return;
    }
    // Phones / tablets: the open tab + a "Menu" button that unfolds every tab in a grid (no word ever cut off).
    $cur = null; foreach ($tabs as $t) if ($t[0] === $active) $cur = $t;
    echo '<details class="lg:hidden group/mnav py-1.5" data-testid="main-tabs-mobile">';
    echo '<summary class="list-none cursor-pointer select-none flex items-center justify-between gap-3 rounded-xl border-2 border-slate-900 bg-white px-3 py-2 shadow-[3px_3px_0_#0f172a]" data-testid="main-tabs-mobile-toggle">'
        . '<span class="font-bold text-slate-800 text-sm min-w-0" data-testid="main-tabs-mobile-current">' . h($cur ? trim(strip_tags((string)preg_replace('/<span[^>]*rounded-full.*$/s', '', $cur[3]))) : 'Go to…') . '</span>'
        . '<span class="inline-flex items-center gap-1 text-xs font-extrabold text-brand-700 shrink-0">Menu <span class="transition-transform group-open/mnav:rotate-180">&#9662;</span></span></summary>';
    echo '<div class="grid grid-cols-2 sm:grid-cols-3 gap-1.5 pt-2" data-testid="main-tabs-mobile-grid">';
    foreach ($tabs as $t) {
        $on = $active === $t[0];
        echo $link($t, 'm-' . $t[1], 'flex items-center gap-1.5 rounded-xl px-2.5 py-2 text-[13px] font-semibold leading-tight ' . ($on ? 'bg-sky-100 text-slate-900 ring-2 ring-sky-400' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'), '');
    }
    echo '</div></details>';
    // Desktop: every tab visible, wrapping to a second line if the screen is narrow (never clipped).
    echo '<nav class="hidden lg:flex flex-wrap items-center justify-center gap-x-0.5 -mx-1 px-1" data-testid="company-view-tabs">';
    foreach ($tabs as $t) echo $link($t, $t[1], $tabCls($active === $t[0]), $t[0] === 'updates' ? 'pl-upd-count' : '');
    echo '</nav>';
}

/* Which main tab the current admin URL belongs to ('' = none, e.g. a company page). */
function admin_main_tab_active(): string {
    $path = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH), '/');
    if ($path === '/admin') { $v = (string)($_GET['view'] ?? 'dashboard'); return in_array($v, ['active', 'hidden'], true) ? $v : 'dashboard'; }
    foreach (['/admin/customers' => 'customers', '/admin/prefix-report' => 'prefixreport', '/admin/finance' => 'finance', '/admin/emails' => 'emails', '/admin/chargebacks' => 'chargebacks', '/admin/cbalerts' => 'chargebacks', '/admin/updates' => 'updates'] as $p => $t) {
        if ($path === $p || str_starts_with($path, $p . '/')) return $t;
    }
    return '';
}

/* Every chargeback across all companies, normalised into one list (newest first). */
function chargebacks_all_rows(): array {
    $acked = array_flip(chargeback_acked());
    $ppd = db()->query('SELECT d.*, c.name AS company_name FROM paypal_disputes d JOIN companies c ON c.id=d.company_id')->fetchAll();
    $byUid = [];
    foreach ($ppd as $d) { $u = (string)($d['order_uid'] ?? ''); if ($u !== '' && !isset($byUid[$u])) $byUid[$u] = $d; }
    $orders = db()->query("SELECT o.*, c.name AS company_name, l.title AS link_title FROM orders o JOIN companies c ON c.id=o.company_id LEFT JOIN payment_links l ON l.id=o.link_id
        WHERE o.status='disputed' OR o.uid IN (SELECT order_uid FROM paypal_disputes WHERE COALESCE(order_uid,'')<>'')")->fetchAll();
    $rows = []; $seen = [];
    foreach ($orders as $o) {
        $uid = (string)$o['uid']; $d = $byUid[$uid] ?? null; $seen[$uid] = true;
        $disputed = (string)$o['status'] === 'disputed';
        $dueTs = $disputed ? dispute_deadline_ts($o) : (($d && strtotime((string)$d['due'])) ? strtotime((string)$d['due']) : null);
        $rows[] = [
            'key' => $uid, 'source' => 'farepay', 'company_id' => (int)$o['company_id'], 'company_name' => (string)$o['company_name'],
            'customer' => trim((string)($o['customer_name'] ?? '')) ?: (string)($d['buyer_name'] ?? '') ?: 'Customer',
            'email' => (string)($o['customer_email'] ?? ''), 'amount' => (float)$o['amount'], 'currency' => (string)($o['currency'] ?: 'USD'),
            'gateway' => (string)$o['gateway'], 'link_title' => (string)($o['link_title'] ?? ''),
            'reason' => (string)($o['dispute_reason'] ?: ($d['reason'] ?? '')), 'stage' => (string)($o['dispute_stage'] ?: ($d['stage'] ?? '')),
            'gw_status' => strtoupper((string)($d['status'] ?? '') ?: (string)($o['dispute_status'] ?? '')),
            'outcome' => $d && cb_result($d) === 'refunded' ? 'refunded' : strtolower((string)($o['dispute_outcome'] ?: ($d['outcome'] ?? ''))),
            'responded_at' => trim((string)($o['dispute_responded_at'] ?? '')),
            'evidence_count' => (int)($d['evidence_count'] ?? 0), 'evidence_at' => (string)($d['evidence_at'] ?? ''), 'evidence_checked' => (string)($d['evidence_checked'] ?? ''),
            'evidence_list' => json_decode((string)($d['evidence_json'] ?? ''), true) ?: [],
            'due_ts' => $dueTs, 'opened' => trim((string)($o['dispute_opened_at'] ?? '')) ?: (string)($d['opened_at'] ?? '') ?: (string)$o['created_at'],
            'updated' => (string)($d['updated_at'] ?? ''), 'dispute_id' => (string)($o['dispute_id'] ?: ($d['dispute_id'] ?? '')),
            'order_status' => (string)$o['status'], 'open_url' => '/admin/chargeback/open/' . rawurlencode($uid),
            'is_new' => $disputed && !isset($acked[$uid]),
        ];
    }
    foreach ($ppd as $d) {
        $u = (string)($d['order_uid'] ?? '');
        if ($u !== '' && isset($seen[$u])) continue;
        $cid = (int)$d['company_id']; $did = (string)$d['dispute_id']; $k = cb_ppd_key($cid, $did);
        $rows[] = [
            'key' => $k, 'source' => 'direct', 'company_id' => $cid, 'company_name' => (string)$d['company_name'],
            'customer' => trim((string)($d['buyer_name'] ?? '')) ?: 'PayPal buyer', 'email' => '', 'amount' => (float)$d['amount'], 'currency' => (string)($d['currency'] ?: 'USD'),
            'gateway' => 'paypal', 'link_title' => '', 'reason' => (string)$d['reason'], 'stage' => (string)$d['stage'],
            'gw_status' => strtoupper((string)$d['status']), 'outcome' => cb_result($d) === 'refunded' ? 'refunded' : strtolower((string)$d['outcome']), 'responded_at' => '',
            'evidence_count' => (int)($d['evidence_count'] ?? 0), 'evidence_at' => (string)($d['evidence_at'] ?? ''), 'evidence_checked' => (string)($d['evidence_checked'] ?? ''),
            'evidence_list' => json_decode((string)($d['evidence_json'] ?? ''), true) ?: [],
            'due_ts' => strtotime((string)$d['due']) ?: null, 'opened' => (string)$d['opened_at'], 'updated' => (string)$d['updated_at'],
            'dispute_id' => $did, 'order_status' => '', 'open_url' => '/admin/chargeback/ppd/' . $cid . '/' . rawurlencode($did),
            'is_new' => !in_array((string)($d['alerted_at'] ?? ''), ['', 'quiet'], true) && !isset($acked[$k]),
        ];
    }
    usort($rows, fn($a, $b) => (strtotime($b['opened']) ?: 0) <=> (strtotime($a['opened']) ?: 0));
    return $rows;
}

/* Where the dispute stands right now. */
function cb_state(array $r): string {
    if (in_array($r['outcome'], ['won', 'lost', 'refunded'], true)) return $r['outcome'];
    $s = $r['gw_status'];
    if ($s === 'RESOLVED') return 'resolved';
    if ($s === 'UNDER_REVIEW') return 'review';
    if ($s === 'WAITING_FOR_BUYER_RESPONSE') return 'waiting_buyer';
    if (in_array($s, ['WAITING_FOR_SELLER_RESPONSE', 'NEEDS_RESPONSE'], true)) return 'needs_response';
    return $r['responded_at'] !== '' ? 'responded' : 'needs_response';
}
function cb_state_group(string $state): string {
    return ['needs_response' => 'open', 'review' => 'review', 'waiting_buyer' => 'review', 'responded' => 'review', 'won' => 'won', 'lost' => 'lost'][$state] ?? 'closed';
}
function cb_date(string $v, string $fmt = 'M j, Y'): string { $t = $v !== '' ? strtotime($v) : false; return $t ? date($fmt, $t) : ''; }

function cb_state_html(array $r, string $state): string {
    $b = 'inline-flex items-center gap-1 text-xs font-bold px-2 py-0.5 rounded-full whitespace-nowrap ';
    $stage = dispute_stage_label($r['stage']);
    $sub = $stage !== '' ? '<div class="text-[10px] text-slate-400 mt-0.5">' . h($stage) . '</div>' : '';
    if ($state === 'needs_response') {
        $due = $r['due_ts'];
        $late = $due !== null && $due < time();
        $dueTxt = $due !== null ? ($late ? 'overdue &middot; was due ' . h(date('M j', $due)) : 'respond by ' . h(date('M j', $due))) : '';
        return '<span class="' . $b . ($late ? 'bg-rose-600 text-white' : 'bg-amber-100 text-amber-800') . '">&#9888; Needs your response</span>' . ($dueTxt !== '' ? '<div class="text-[10px] font-semibold mt-0.5 ' . ($late ? 'text-rose-600' : 'text-amber-700') . '">' . $dueTxt . '</div>' : '') . $sub;
    }
    $map = [
        'review' => ['bg-indigo-100 text-indigo-700', '&#128269; Under review', 'PayPal is reviewing the case'],
        'waiting_buyer' => ['bg-sky-100 text-sky-700', '&#8987; Waiting for buyer', 'PayPal asked the buyer to reply'],
        'responded' => ['bg-sky-100 text-sky-700', '&#8987; Responded', 'Awaiting the decision'],
        'won' => ['bg-emerald-100 text-emerald-700', '&#10003; Won', 'Funds stay with you'],
        'lost' => ['bg-rose-100 text-rose-700', '&#10007; Lost', 'Funds returned to buyer'],
        'refunded' => ['bg-slate-200 text-slate-600', '&#8617; Refunded', 'Customer was refunded'],
        'resolved' => ['bg-slate-200 text-slate-600', 'Resolved', 'Closed by PayPal'],
    ][$state];
    return '<span class="' . $b . $map[0] . '" data-testid="cb-state-' . h($state) . '">' . $map[1] . '</span><div class="text-[10px] text-slate-400 mt-0.5">' . $map[2] . ($stage !== '' ? ' &middot; ' . h($stage) : '') . '</div>';
}

/* Have our documents / evidence reached PayPal? */
function cb_docs_html(array $r, string $state): string {
    $b = 'inline-flex items-center gap-1 text-xs font-bold whitespace-nowrap ';
    if ($r['evidence_count'] > 0) {
        $d = cb_date($r['evidence_at'], 'M j');
        return '<span class="' . $b . 'text-emerald-700">&#10003; Submitted</span><div class="text-[10px] text-slate-400">' . $r['evidence_count'] . ' document' . ($r['evidence_count'] === 1 ? '' : 's') . ' sent to PayPal' . ($d !== '' ? ' &middot; ' . h($d) : '') . '</div>'
            . ($r['evidence_list'] ? cb_sent_files_html((int)$r['company_id'], (string)$r['dispute_id'], $r['evidence_list'], true, 'cb-files-' . preg_replace('/[^A-Za-z0-9_-]/', '-', (string)$r['key'])) : '');
    }
    if ($r['responded_at'] !== '') {
        $d = cb_date($r['responded_at'], 'M j');
        return '<span class="' . $b . 'text-emerald-700">&#10003; Submitted</span><div class="text-[10px] text-slate-400">marked responded' . ($d !== '' ? ' &middot; ' . h($d) : '') . '</div>';
    }
    if ($state === 'needs_response') return '<span class="' . $b . 'text-rose-600">&#10007; Not submitted</span><div class="text-[10px] text-slate-400">nothing sent yet</div>';
    if ($r['evidence_checked'] === '' && $r['gateway'] === 'paypal' && in_array($state, ['review', 'waiting_buyer'], true)) {
        return '<span class="' . $b . 'text-slate-500" title="Shows once PayPal is checked again (automatic every 10 minutes on the live site, or Check PayPal now)">&#8635; Checking with PayPal</span><div class="text-[10px] text-slate-400">updates on next PayPal check</div>';
    }
    if ($r['evidence_checked'] !== '' && $r['gateway'] === 'paypal') return '<span class="' . $b . 'text-slate-500">No documents</span><div class="text-[10px] text-slate-400">none found on PayPal</div>';
    return '<span class="text-xs text-slate-300">&mdash;</span>';
}

function cb_source_html(array $r): string {
    if ($r['source'] === 'farepay') {
        return '<span class="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200 whitespace-nowrap" data-testid="cb-source-farepay">&#128279; ' . brand_name() . ' link</span>'
            . '<div class="text-[10px] text-slate-400 mt-0.5 max-w-[11rem] break-words" title="' . h($r['link_title']) . '">' . h(gateway_label($r['gateway'])) . ($r['link_title'] !== '' ? ' &middot; ' . h($r['link_title']) : '') . '</div>';
    }
    return '<span class="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 ring-1 ring-amber-200 whitespace-nowrap" data-testid="cb-source-direct">Not via ' . brand_name() . '</span>'
        . '<div class="text-[10px] text-slate-400 mt-0.5">Direct PayPal payment</div>';
}

function cb_row_html(array $r): string {
    $state = cb_state($r);
    $tid = h(preg_replace('/[^A-Za-z0-9_-]/', '-', $r['key']));
    $o = '<tr class="border-t border-slate-100 ' . ($r['is_new'] ? 'bg-rose-50/60' : 'hover:bg-slate-50/70') . '" data-testid="cb-row-' . $tid . '">';
    $o .= '<td class="px-4 py-3 whitespace-nowrap align-top"><div class="font-semibold text-slate-700">' . h(cb_date($r['opened']) ?: '-') . '</div><div class="text-[10px] text-slate-400 max-w-[9rem] break-words" title="' . h(dispute_reason_label($r['reason'])) . '">' . h(dispute_reason_label($r['reason'])) . '</div></td>';
    $o .= '<td class="px-3 py-3 align-top min-w-[8.5rem]"><a href="/admin/company/' . $r['company_id'] . '/chargebacks" class="font-bold text-slate-800 hover:text-brand-600 text-xs uppercase tracking-wide" data-testid="cb-company-' . $tid . '">' . h($r['company_name']) . '</a></td>';
    $o .= '<td class="px-3 py-3 align-top pl-full"><div class="font-semibold text-slate-800 max-w-[12rem] break-words">' . h($r['customer']) . '</div>' . ($r['email'] !== '' ? '<div class="text-[11px] text-slate-400 max-w-[12rem] break-words">' . h($r['email']) . '</div>' : '') . '</td>';
    $o .= '<td class="px-3 py-3 text-right align-top whitespace-nowrap font-extrabold text-rose-700 pl-amt" data-testid="cb-amount-' . $tid . '">' . h(money($r['amount'], $r['currency'])) . '</td>';
    $o .= '<td class="px-3 py-3 align-top">' . cb_source_html($r) . '</td>';
    $o .= '<td class="px-3 py-3 align-top" data-testid="cb-status-' . $tid . '">' . cb_state_html($r, $state) . '</td>';
    $o .= '<td class="px-3 py-3 align-top pl-full" data-testid="cb-docs-' . $tid . '">' . cb_docs_html($r, $state) . '</td>';
    $o .= '<td class="px-3 py-3 align-top whitespace-nowrap text-[11px] text-slate-500">' . h(cb_date($r['updated'], 'M j, H:i') ?: '-') . '</td>';
    $o .= '<td class="px-4 py-3 align-top text-right whitespace-nowrap">' . ($r['is_new'] ? '<span class="inline-block mr-1.5 text-[9px] font-extrabold px-1.5 py-0.5 rounded bg-rose-600 text-white align-middle" data-testid="cb-new-' . $tid . '">NEW</span>' : '')
        . '<a href="' . h($r['open_url']) . '" class="inline-flex items-center gap-1 text-xs font-bold text-white bg-brand-500 hover:bg-brand-600 rounded-lg px-3 py-1.5 transition-colors" data-testid="cb-open-' . $tid . '">Open &rarr;</a></td>';
    return $o . '</tr>';
}

function admin_chargebacks_page(): void {
    dispute_backfill_opened_dates();
    $all = chargebacks_all_rows();
    $fCo = (int)($_GET['company'] ?? 0);
    $fSrc = in_array((string)($_GET['source'] ?? ''), ['farepay', 'direct'], true) ? (string)$_GET['source'] : '';
    $fSt = in_array((string)($_GET['status'] ?? ''), ['open', 'review', 'won', 'lost', 'closed'], true) ? (string)$_GET['status'] : '';
    $cnt = ['all' => 0, 'farepay' => 0, 'direct' => 0]; $st = ['open' => 0, 'review' => 0, 'won' => 0, 'lost' => 0, 'closed' => 0];
    $openAmt = 0.0; $companies = []; $rows = [];
    foreach ($all as $r) {
        $companies[$r['company_id']] = $r['company_name'];
        $g = cb_state_group(cb_state($r));
        if ($fCo && $r['company_id'] !== $fCo) continue;
        $cnt['all']++; $cnt[$r['source']]++;
        if ($fSrc !== '' && $r['source'] !== $fSrc) continue;
        $st[$g]++;
        if (in_array($g, ['open', 'review'], true)) $openAmt += $r['amount'];
        if ($fSt !== '' && $g !== $fSt) continue;
        $rows[] = $r;
    }
    asort($companies);
    $q = fn(array $over) => '/admin/chargebacks' . (($p = http_build_query(array_filter(array_merge(['company' => $fCo ?: '', 'source' => $fSrc, 'status' => $fSt], $over), fn($v) => $v !== '' && $v !== 0))) !== '' ? '?' . $p : '');

    layout_head('Chargebacks'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    echo '<div class="flex items-center justify-between gap-3 flex-wrap mb-6">';
    echo '<div><h1 class="text-2xl font-extrabold text-slate-800" data-testid="page-heading">Chargebacks</h1><p class="text-sm text-slate-500">Every chargeback across all companies &mdash; paid through a ' . brand_name() . ' link or straight on PayPal</p></div>';
    echo '<form method="post" action="/admin/chargebacks/sync">' . csrf_field() . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? '/admin/chargebacks') . '"><button class="text-xs font-bold text-white bg-slate-900 hover:bg-slate-700 rounded-full px-4 py-2.5 shadow-sm" data-testid="cb-check-paypal-top">&#8635; Check PayPal now</button></form>';
    echo '</div>';

    echo cba_view_switch('chargebacks');

    echo '<div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-6" data-testid="chargeback-stats">';
    echo stat_card('Total chargebacks', (string)$cnt[$fSrc !== '' ? $fSrc : 'all'], 'brand');
    echo stat_card('Needs your response', (string)$st['open'], $st['open'] > 0 ? 'rose' : 'emerald');
    echo stat_card('Under review', (string)$st['review'], 'amber');
    echo stat_card('Won / Lost', $st['won'] . ' / ' . $st['lost'], 'emerald');
    echo stat_card('Open amount', money($openAmt), $openAmt > 0 ? 'rose' : 'emerald');
    echo '</div>';

    // Filters: source pills + company / status selects
    $pill = fn(bool $on) => 'px-3 py-1.5 rounded-full text-xs font-bold transition-colors ' . ($on ? 'bg-slate-900 text-white' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800');
    echo '<div class="flex flex-wrap items-center justify-between gap-3 mb-4">';
    echo '<div class="flex flex-wrap items-center gap-2" data-testid="cb-source-filter">';
    echo '<a href="' . h($q(['source' => ''])) . '" class="' . $pill($fSrc === '') . '" data-testid="cb-source-all">All (' . $cnt['all'] . ')</a>';
    echo '<a href="' . h($q(['source' => 'farepay'])) . '" class="' . $pill($fSrc === 'farepay') . '" data-testid="cb-source-farepay-filter">&#128279; Paid through ' . brand_name() . ' (' . $cnt['farepay'] . ')</a>';
    echo '<a href="' . h($q(['source' => 'direct'])) . '" class="' . $pill($fSrc === 'direct') . '" data-testid="cb-source-direct-filter">Not via ' . brand_name() . ' (' . $cnt['direct'] . ')</a>';
    echo '</div>';
    echo '<form method="get" action="/admin/chargebacks" class="flex flex-wrap items-center gap-2" data-testid="cb-filter-form">';
    if ($fSrc !== '') echo '<input type="hidden" name="source" value="' . h($fSrc) . '">';
    if (isset($_GET['per'])) echo '<input type="hidden" name="per" value="' . (int)$_GET['per'] . '">';
    echo '<select name="company" onchange="this.form.submit()" data-testid="cb-filter-company" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500"><option value="">All companies</option>';
    foreach ($companies as $id => $name) echo '<option value="' . (int)$id . '"' . ($fCo === (int)$id ? ' selected' : '') . '>' . h($name) . '</option>';
    echo '</select>';
    echo '<select name="status" onchange="this.form.submit()" data-testid="cb-filter-status" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500"><option value="">All statuses</option>';
    foreach (['open' => 'Needs response', 'review' => 'Under review', 'won' => 'Won', 'lost' => 'Lost', 'closed' => 'Refunded / closed'] as $v => $lbl) echo '<option value="' . $v . '"' . ($fSt === $v ? ' selected' : '') . '>' . $lbl . ' (' . $st[$v] . ')</option>';
    echo '</select>';
    if ($fCo || $fSt !== '' || $fSrc !== '') echo '<a href="/admin/chargebacks" class="text-xs font-semibold text-slate-500 hover:text-slate-800 px-2" data-testid="cb-filter-clear">Clear</a>';
    echo '</form></div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="chargeback-list">';
    if (!$rows) {
        echo '<p class="p-10 text-center text-slate-400 text-sm" data-testid="no-chargebacks">' . ($all ? 'No chargebacks match these filters.' : '&#127881; No chargebacks across any company.') . '</p>';
    } else {
        [$per, $page, $pages, $off] = chargeback_paging(count($rows));
        echo '<div class="overflow-x-auto"><table class="w-full text-sm pl-cards"><thead class="text-[10px] text-slate-400 uppercase tracking-wider bg-slate-50 text-left"><tr>'
            . '<th class="px-4 py-2.5">Opened</th><th class="px-3 py-2.5">Company</th><th class="px-3 py-2.5">Customer</th><th class="px-3 py-2.5 text-right">Amount</th><th class="px-3 py-2.5">Paid through</th><th class="px-3 py-2.5">Status now</th><th class="px-3 py-2.5">Documents</th><th class="px-3 py-2.5">Last update</th><th class="px-4 py-2.5"></th></tr></thead><tbody>';
        foreach (array_slice($rows, $off, $per) as $r) echo cb_row_html($r);
        echo '</tbody></table></div>';
        echo '<div class="px-4 pb-4">' . chargeback_pager($q([]), $page, $pages, $per, count($rows)) . '</div>';
    }
    echo '</div>';
    echo '<p class="text-[11px] text-slate-400 mt-3 mb-8">Chargebacks paid through a ' . brand_name() . ' link open the sale (respond, mark won / lost on the company\'s Chargebacks tab). Ones <b>not via ' . brand_name() . '</b> were found on the company\'s PayPal account &mdash; respond to them in PayPal (Resolution Center). New chargebacks are checked on PayPal every 10 minutes plus instant webhooks, and show here with a red <b>NEW</b> tag until opened.</p>';

    // Monitoring: PayPal sync health + card-gateway inbox watcher
    $wrows = [];
    foreach (db()->query('SELECT id, name FROM companies WHERE enabled=1 ORDER BY name')->fetchAll() as $c) {
        $wc = (int)$c['id'];
        $provs = array_keys(configured_card_providers($wc));
        if (!array_intersect($provs, ['authnet', 'nmi']) || (string)setting_get($wc, 'card_enabled', '1') !== '1') continue;
        $has = company_imap_configured($wc);
        $last = (int)setting_get($wc, 'cb_mail_scan_last', '0');
        $err = trim((string)setting_get($wc, 'cb_mail_scan_error', ''));
        $wrows[] = '<span class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11px] font-semibold ' . ($has ? ($err !== '' ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700') : 'bg-slate-100 text-slate-500') . '" data-testid="cb-watcher-' . $wc . '">'
            . h($c['name']) . ': ' . ($has ? ($err !== '' ? 'inbox error - ' . h(mb_substr($err, 0, 60)) : 'watching inbox' . ($last > 0 ? ', last scan ' . max(0, (int)round((time() - $last) / 60)) . ' min ago' : ' (first scan within 10 min)')) : 'no inbox connected - <a class="underline" href="/admin/company/' . $wc . '">connect email in company settings</a>') . '</span>';
    }
    echo pp_monitor_panel();
    if ($wrows) {
        echo '<div class="rounded-xl border border-slate-200 bg-white px-4 py-3 mb-5 text-xs text-slate-600" data-testid="cb-mail-watcher"><b>Chargeback mail watcher:</b> Authorize.Net and NMI notify chargebacks by <b>email</b> (not webhook). ' . brand_name() . ' scans each company inbox every 10 minutes, matches the notice to the sale, flags it here and sends the phone alert.<div class="mt-2 flex flex-wrap gap-2">' . implode('', $wrows) . '</div></div>';
    }
    echo '</main>';
    layout_foot();
}
