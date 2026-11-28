<?php
declare(strict_types=1);

/* Company Finance > "Withdrawn to bank" / "Money sent out" (PayPal account, month by month). */

function ppm_switch(string $base, array $items, string $active, string $tid): string {
    $cls = fn(bool $on) => 'inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-bold transition-colors ' . ($on ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200' : 'text-slate-500 hover:text-slate-800');
    $o = '<div class="inline-flex flex-wrap gap-1 p-1 rounded-2xl bg-slate-100 mb-5" data-testid="' . $tid . '">';
    foreach ($items as $k => $l) $o .= '<a href="' . $base . ($k !== '' ? '?view=' . $k : '') . '" class="' . $cls($active === $k) . '" data-testid="' . $tid . '-' . ($k ?: 'overview') . '">' . $l . '</a>';
    return $o . '</div>';
}
function finance_view_switch(int $cid, string $active): string {
    $o = ppm_switch('/admin/company/' . $cid . '/finance', ['' => '&#128200; Overview', 'withdrawals' => '&#127974; Withdrawn to bank', 'sent' => '&#128228; Money sent out'], $active, 'finance-view-switch');
    return str_replace('data-testid="finance-view-switch-', 'data-testid="finance-view-', $o);
}
function all_finance_view_switch(string $active): string {
    return ppm_switch('/admin/finance', ['' => '&#128200; Overview', 'track' => '&#128197; Month by month', 'withdrawals' => '&#127974; Withdrawn to bank', 'sent' => '&#128228; Money sent out'], $active, 'af-view');
}

function ppbank_kick(int $cid): void {
    register_shutdown_function(function () use ($cid) {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        if (!request_finish_for_client() && background_kick('/cron?job=ppbank&cid=' . $cid . '&token=' . rawurlencode(mail_cron_token()))) return;
        @ignore_user_abort(true); @set_time_limit(120);
        try { ppbank_scan($cid); } catch (Throwable $e) { error_log('[farepay ppbank] ' . $cid . ': ' . $e->getMessage()); }
    });
}

function ppm_range_picker(string $path, string $view, array $rg): string {
    $base = $path . '?view=' . $view;
    $pill = fn(bool $on) => 'px-3 py-1.5 rounded-full text-xs font-semibold border ' . ($on ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400');
    $o = '<div class="flex flex-wrap items-center gap-1.5 mb-5" data-testid="ppm-range-picker">';
    foreach (['this' => 'This month', 'last' => 'Last month', '3m' => '3 months', '6m' => '6 months', '12m' => '12 months'] as $k => $l) $o .= '<a href="' . $base . '&range=' . $k . '" class="' . $pill($rg['key'] === $k) . '" data-testid="ppm-range-' . $k . '">' . $l . '</a>';
    $o .= '<form method="get" class="inline-flex items-center gap-1.5 ml-1"><input type="hidden" name="view" value="' . h($view) . '"><input type="hidden" name="range" value="month"><select name="m" onchange="this.form.submit()" data-testid="ppm-month-select" class="rounded-full border px-3 py-1.5 text-xs ' . ($rg['key'] === 'month' ? 'border-slate-800 font-semibold' : 'border-slate-200') . '"><option value="">Pick a month&hellip;</option>';
    for ($m = new DateTimeImmutable('first day of this month', ppm_tz()); $m->format('Y-m-d') >= $rg['min']; $m = $m->modify('-1 month')) {
        $o .= '<option value="' . $m->format('Y-m') . '"' . ($rg['m'] === $m->format('Y-m') ? ' selected' : '') . '>' . $m->format('F Y') . '</option>';
    }
    $o .= '</select></form>';
    $o .= '<form method="get" class="inline-flex items-center gap-1.5 ml-1" data-testid="ppm-custom-form"><input type="hidden" name="view" value="' . h($view) . '"><input type="hidden" name="range" value="custom">'
        . '<input type="date" name="from" min="' . h($rg['min']) . '" value="' . h($rg['key'] === 'custom' ? $rg['from'] : '') . '" data-testid="ppm-from" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">'
        . '<input type="date" name="to" min="' . h($rg['min']) . '" value="' . h($rg['key'] === 'custom' ? $rg['to'] : '') . '" data-testid="ppm-to" class="rounded-full border border-slate-200 px-3 py-1.5 text-xs w-[132px]">'
        . '<button class="' . $pill($rg['key'] === 'custom') . '" data-testid="ppm-custom-go">Go</button></form>';
    return $o . '</div>';
}

/* Bank for one withdrawal: PayPal's transfer e-mail for it, else the company's default bank (see ppm_withdraw_bank). */
function ppm_bank_of(array $t, array $banks, array $auto): ?array {
    if (isset($banks[strtoupper((string)$t['id'])])) return $banks[strtoupper((string)$t['id'])] + ['src' => 'mail'];
    return !empty($auto['bank']) && (float)$t['amount'] < 0 ? $auto + ['src' => 'auto'] : null;
}
function ppm_auto_bank(int $cid): array { return json_decode((string)setting_get($cid, 'ppbank_auto', ''), true) ?: []; }
/* Bank PayPal pays out to: the one the admin set, else the bank in PayPal's latest transfer e-mail. */
function ppm_withdraw_bank(int $cid): array {
    if ($a = ppm_auto_bank($cid)) return $a + ['src' => 'auto'];
    $s = db()->prepare('SELECT bank, last4 FROM pp_bank_mail WHERE company_id=? ORDER BY mail_at DESC LIMIT 1'); $s->execute([$cid]);
    $r = $s->fetch();
    return $r ? ['bank' => (string)$r['bank'], 'last4' => (string)$r['last4'], 'src' => 'default'] : [];
}
function ppm_sent_type(array $t): string {
    if (ppm_is_wc($t)) return 'PayPal loan repayment';
    return ['T0000' => 'Payment sent', 'T0001' => 'Mass payment', 'T0002' => 'Subscription payment', 'T0003' => 'Automatic / pre-approved payment', 'T0005' => 'Online payment', 'T0006' => 'Online checkout payment', 'T0007' => 'Website payment'][(string)$t['code']] ?? 'Payment sent';
}

function ppm_total_text(array $tot): string { return $tot ? implode(' + ', array_map(fn($c, $v) => money((float)$v, (string)$c), array_keys($tot), $tot)) : money(0); }

function ppm_kpis(array $rows, array $months, bool $wd, array $banks, array $auto = []): string {
    $tot = []; $who = [];
    foreach ($rows as $t) {
        $tot[(string)($t['currency'] ?: 'USD')] = round(($tot[(string)($t['currency'] ?: 'USD')] ?? 0) - (float)$t['amount'], 2);
        $b = $wd ? ppm_bank_of($t, $banks, $auto) : null;
        $k = $wd ? ($b ? $b['bank'] . ' x-' . $b['last4'] : '') : strtolower((string)($t['email'] ?: $t['counterparty']));
        if ($k !== '') $who[$k] = 1;
    }
    $active = count(array_filter($months, fn($m) => $m['n'] > 0));
    $card = fn(string $l, string $v, string $sub, string $tid, string $c = 'text-slate-800') => '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3 sm:p-5 min-w-0"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">' . $l . '</p><p class="mt-1 text-xl sm:text-2xl font-extrabold leading-tight break-words ' . $c . '" data-testid="' . $tid . '">' . $v . '</p><p class="text-[11px] text-slate-400 mt-1">' . $sub . '</p></div>';
    $o = '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6" data-testid="ppm-kpis">';
    $o .= $card($wd ? 'Total withdrawn to bank' : 'Total sent out', h(ppm_total_text($tot)), $wd ? 'completed transfers only' : 'completed payments only', 'ppm-total', $wd ? 'text-sky-700' : 'text-rose-600');
    $o .= $card($wd ? 'Transfers' : 'Payments', (string)count($rows), 'in ' . $active . ' of ' . count($months) . ' month' . (count($months) === 1 ? '' : 's'), 'ppm-count');
    $o .= $card($wd ? 'Bank accounts' : 'Recipients', (string)count($who), $wd ? 'different bank accounts' : 'different people / businesses', 'ppm-who');
    $o .= $card('Average', $rows && count($tot) === 1 ? h(money(array_values($tot)[0] / count($rows), (string)array_key_first($tot))) : '&mdash;', $wd ? 'per transfer' : 'per payment', 'ppm-avg');
    return $o . '</div>';
}

/* Month-by-month summary table (click a month to jump to its list). */
function ppm_month_summary(array $months, bool $wd): string {
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="ppm-month-summary"><div class="px-5 py-3 border-b border-slate-100"><h4 class="font-bold text-slate-800 text-sm">Month by month</h4><p class="text-[11px] text-slate-400">1st to the last day of each month (US Eastern time, as PayPal shows it)</p></div><table class="w-full text-sm"><thead class="text-[11px] text-slate-400 uppercase bg-slate-50 text-left"><tr><th class="px-5 py-2">Month</th><th class="px-3 py-2 text-right">' . ($wd ? 'Transfers' : 'Payments') . '</th><th class="px-5 py-2 text-right">' . ($wd ? 'Withdrawn to bank' : 'Sent out') . '</th></tr></thead><tbody>';
    foreach ($months as $k => $m) {
        $o .= '<tr class="border-t border-slate-50" data-testid="ppm-sum-' . $k . '"><td class="px-5 py-2">' . ($m['n'] ? '<a href="#ppm-m-' . $k . '" class="font-semibold text-slate-800 hover:text-brand-600">' . h($m['label']) . '</a>' : '<span class="text-slate-400">' . h($m['label']) . '</span>') . '</td><td class="px-3 py-2 text-right ' . ($m['n'] ? 'font-semibold' : 'text-slate-300') . '">' . $m['n'] . '</td><td class="px-5 py-2 text-right font-bold ' . ($m['n'] ? ($wd ? 'text-sky-700' : 'text-rose-600') : 'text-slate-300') . '">' . h(ppm_total_text($m['total'])) . '</td></tr>';
    }
    return $o . '</tbody></table></div>';
}

function ppm_month_card(string $k, array $m, bool $wd, array $banks, array $auto = []): string {
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-4 scroll-mt-40" id="ppm-m-' . $k . '" data-testid="ppm-month-' . $k . '"><div class="px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2 bg-slate-50/60"><h4 class="font-extrabold text-slate-800">' . h($m['label']) . '</h4><span class="text-sm text-slate-500">' . $m['n'] . ' ' . ($wd ? 'transfer' : 'payment') . ($m['n'] === 1 ? '' : 's') . ' &middot; <b class="' . ($wd ? 'text-sky-700' : 'text-rose-600') . '" data-testid="ppm-month-total-' . $k . '">' . h(ppm_total_text($m['total'])) . '</b></span></div>';
    $o .= '<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="text-[11px] text-slate-400 uppercase text-left"><tr><th class="px-5 py-2">Date (ET)</th><th class="px-3 py-2 text-right">Amount</th>';
    $o .= $wd ? '<th class="px-3 py-2">Bank account</th><th class="px-3 py-2">PayPal transaction</th><th class="px-5 py-2">Bank reference</th>' : '<th class="px-3 py-2">Sent to</th><th class="px-3 py-2">Note</th><th class="px-5 py-2">PayPal transaction</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($m['rows'] as $t) {
        $id = (string)$t['id']; $amt = -(float)$t['amount']; $cur = (string)($t['currency'] ?: 'USD');
        $o .= '<tr class="border-t border-slate-50 align-top" data-testid="ppm-row-' . h($id) . '"><td class="px-5 py-2.5 whitespace-nowrap"><div class="font-semibold text-slate-800">' . h(ppm_local($t['ts'], 'D, M j, Y')) . '</div><div class="text-[11px] text-slate-400">' . h(ppm_local($t['ts'], 'g:i A')) . ' &middot; ' . (!empty($t['aged']) ? '<span class="text-emerald-600 font-semibold" title="PayPal\'s report still lists this transfer as pending, but the money left the balance more than 7 days ago and nothing came back">Sent to bank</span>' : '<span class="text-emerald-600 font-semibold">Completed</span>') . '</div></td>';
        $o .= '<td class="px-3 py-2.5 text-right whitespace-nowrap font-extrabold ' . ($amt < 0 ? 'text-emerald-600' : 'text-slate-800') . '" data-testid="ppm-amount-' . h($id) . '">' . ($amt < 0 ? '+ ' : '') . h(money(abs($amt), $cur)) . ($amt < 0 ? '<div class="text-[10px] font-semibold">returned to PayPal</div>' : '') . '</td>';
        if ($wd) {
            $b = ppm_bank_of($t, $banks, $auto);
            $kind = (string)$t['code'] === 'T0400' ? 'Automatic transfer' : ((string)$t['code'] === 'T0403' ? 'You requested it' : 'Withdrawal');
            $o .= '<td class="px-3 py-2.5" data-testid="ppm-bank-' . h($id) . '">' . ($b ? '<span class="font-semibold text-slate-800">' . h($b['bank']) . '</span> <span class="font-mono text-xs text-slate-500 whitespace-nowrap">x-' . h($b['last4']) . '</span>' . ($b['src'] === 'auto' ? ' <span class="text-[10px] text-slate-400">(set by you)</span>' : ($b['src'] === 'default' ? ' <span class="text-[10px] text-slate-400" data-testid="ppm-bank-default-' . h($id) . '">(default bank)</span>' : '')) : '<span class="text-[11px] text-slate-400" title="PayPal names the bank only in its transfer e-mail, and sends none for automatic transfers">' . ((string)$t['code'] === 'T0400' ? 'set the bank for automatic transfers above' : 'not in PayPal\'s e-mails') . '</span>') . '<div class="text-[10px] text-slate-400">' . $kind . '</div></td>';
            $o .= '<td class="px-3 py-2.5 font-mono text-[11px] text-slate-500">' . h($id) . '</td><td class="px-5 py-2.5 font-mono text-[11px] text-slate-500">' . h((string)($t['bank_ref'] ?? '') ?: '-') . '</td>';
        } else {
            $o .= '<td class="px-3 py-2.5"><div class="font-semibold text-slate-800">' . h((string)$t['counterparty'] ?: 'PayPal account') . '</div><div class="text-[11px] text-slate-400">' . h(implode(' · ', array_filter([strcasecmp((string)($t['email'] ?? ''), (string)$t['counterparty']) === 0 ? '' : (string)($t['email'] ?? ''), ppm_sent_type($t)]))) . '</div></td>';
            $o .= '<td class="px-3 py-2.5 text-xs text-slate-500 max-w-[16rem]">' . h(mb_strimwidth(trim((string)($t['note'] ?? '') ?: (string)$t['subject']), 0, 140, '...') ?: '-') . '</td><td class="px-5 py-2.5 font-mono text-[11px] text-slate-500">' . h($id) . '</td>';
        }
        $o .= '</tr>';
    }
    return $o . '</tbody></table></div></div>';
}

function admin_company_finance_money(array $company, string $view): void {
    $cid = (int)$company['id']; $wd = $view === 'withdrawals';
    $rg = ppm_range($_GET);
    $res = paypal_configured($cid) ? ppm_rows($cid, $rg, $view) : ['ok' => false, 'error' => 'not_configured'];
    $banks = $wd ? ppbank_map($cid) : []; $auto = $wd ? ppm_withdraw_bank($cid) : [];
    if ($wd && company_imap_configured($cid) && time() - (int)setting_get($cid, 'ppbank_scan_at', '0') >= PPBANK_SCAN_EVERY) ppbank_kick($cid);
    layout_head($company['name'] . ' - ' . ($wd ? 'Withdrawn to bank' : 'Money sent out')); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-3 sm:px-4 py-6 sm:py-8" data-testid="ppm-page">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'finance');
    echo finance_view_switch($cid, $view);
    echo '<div class="flex flex-col lg:flex-row lg:items-end justify-between gap-3 mb-3"><div><h2 class="text-lg font-extrabold text-slate-800">' . ($wd ? '&#127974; Withdrawn to bank' : '&#128228; Money sent out') . '</h2><p class="text-sm text-slate-500 max-w-3xl">' . ($wd
        ? 'Every withdrawal from this company\'s PayPal account to a bank, straight from PayPal\'s records - whether the money came from ' . brand_name() . ' sales or from payments taken directly in PayPal. Only completed transfers are shown.'
        : 'Every payment sent from this company\'s PayPal account to another person or business (including PayPal loan repayments), straight from PayPal\'s records. Only completed payments are shown; refunds and chargebacks are not included.')
        . ' Showing <b data-testid="ppm-range-label">' . h($rg['label']) . '</b>.</p></div>';
    if ($wd) echo '<form method="post" action="/admin/company/' . $cid . '/finance/bankscan?' . h(http_build_query(array_intersect_key($_GET, ['view' => 1, 'range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]))) . '">' . csrf_field() . '<button class="text-xs font-semibold text-sky-700 bg-white border border-sky-200 rounded-lg px-3 py-1.5 hover:bg-sky-50" data-testid="ppm-bankscan-btn">&#8635; Read bank names from PayPal e-mails</button></form>';
    echo '</div>';
    echo ppm_range_picker('/admin/company/' . $cid . '/finance', $view, $rg);
    if (!$res['ok']) {
        $err = (string)($res['error'] ?? '');
        echo '<div class="bg-white rounded-2xl border border-amber-200 p-6 text-sm text-amber-800" data-testid="ppm-unavailable">' . ($err === 'not_configured' ? 'PayPal is not connected for this company.' : ($err === 'not_authorized' ? 'PayPal\'s reporting access (Transaction Search) is not enabled on this company\'s PayPal app - see the Overview tab.' : 'PayPal did not answer just now - please try again in a minute.')) . '</div>';
        echo '</main>'; layout_foot(); return;
    }
    $months = ppm_months($res['rows'], $rg);
    echo ppm_kpis($res['rows'], $months, $wd, $banks, $auto);
    if ($wd) {
        $autoN = count(array_filter($res['rows'], fn($t) => (string)$t['code'] === 'T0400' && !isset($banks[strtoupper((string)$t['id'])])));
        if ($autoN > 0 || $auto) echo ppm_auto_bank_form($cid, ppm_auto_bank($cid), $banks, $autoN, $auto);
        $by = [];
        foreach ($res['rows'] as $t) { $b = ppm_bank_of($t, $banks, $auto); $k = $b ? $b['bank'] . ' x-' . $b['last4'] : 'Bank not known'; $by[$k]['n'] = ($by[$k]['n'] ?? 0) + 1; $by[$k]['t'][(string)($t['currency'] ?: 'USD')] = round(($by[$k]['t'][(string)($t['currency'] ?: 'USD')] ?? 0) - (float)$t['amount'], 2); }
        uksort($by, fn($a, $b) => [$a === 'Bank not known', -array_sum($by[$a]['t'])] <=> [$b === 'Bank not known', -array_sum($by[$b]['t'])]);
        if ($by) {
            echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="ppm-by-bank"><div class="px-5 py-3 border-b border-slate-100"><h4 class="font-bold text-slate-800 text-sm">By bank account</h4></div><table class="w-full text-sm"><tbody>';
            foreach ($by as $k => $v) echo '<tr class="border-t border-slate-50"><td class="px-5 py-2 font-semibold text-slate-700">' . h($k) . '</td><td class="px-3 py-2 text-right text-slate-500">' . $v['n'] . ' transfer' . ($v['n'] === 1 ? '' : 's') . '</td><td class="px-5 py-2 text-right font-bold text-sky-700">' . h(ppm_total_text($v['t'])) . '</td></tr>';
            echo '</tbody></table></div>';
        }
    }
    echo '<div class="grid grid-cols-1 xl:grid-cols-3 gap-6"><div>' . ppm_month_summary($months, $wd) . '</div><div class="xl:col-span-2">';
    $any = false;
    foreach ($months as $k => $m) { if ($m['n']) { echo ppm_month_card($k, $m, $wd, $banks, $auto); $any = true; } }
    if (!$any) echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-10 text-center text-slate-400 text-sm" data-testid="ppm-empty">' . ($wd ? 'No money was withdrawn to a bank in this period.' : 'No money was sent out in this period.') . '</div>';
    echo '</div></div>';
    if ($wd && $res['pending']) {
        echo '<div class="bg-white rounded-2xl border border-amber-100 shadow-sm overflow-hidden mt-2" data-testid="ppm-pending"><div class="px-5 py-3 border-b border-amber-100 bg-amber-50/50"><h4 class="font-bold text-slate-800 text-sm">On the way to the bank</h4><p class="text-[11px] text-slate-500">Requested in the last 7 days and not settled yet - not counted in the totals above.</p></div><table class="w-full text-sm"><tbody>';
        foreach ($res['pending'] as $t) { $b = ppm_bank_of($t, $banks, $auto); echo '<tr class="border-t border-slate-50" data-testid="ppm-pending-' . h((string)$t['id']) . '"><td class="px-5 py-2">' . h(ppm_local($t['ts'], 'D, M j, Y g:i A')) . (!empty($t['from_mail']) ? '<div class="text-[10px] text-slate-400">from PayPal\'s transfer e-mail - not in PayPal\'s books yet</div>' : '') . '</td><td class="px-3 py-2 text-right font-bold">' . h(money(abs((float)$t['amount']), (string)($t['currency'] ?: 'USD'))) . '</td><td class="px-3 py-2 text-slate-600">' . ($b ? h($b['bank']) . ' <span class="whitespace-nowrap font-mono text-xs">x-' . h($b['last4']) . '</span>' : '-') . '</td><td class="px-5 py-2 font-mono text-[11px] text-slate-500">' . h((string)$t['id']) . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
    $lr = $res['last_refreshed'] !== '' ? date('M j, H:i', strtotime($res['last_refreshed'])) . ' UTC' : '';
    echo '<p class="text-[11px] text-slate-400 mt-4" data-testid="ppm-footnote">' . ($res['skipped'] > 0 ? $res['skipped'] . ' cancelled / returned / not completed - not shown. ' : '') . ($lr !== '' ? 'PayPal\'s records as of ' . h($lr) . ' (PayPal adds new activity up to ~3 hours later). ' : '') . ($wd ? 'Bank name and last 4 digits come from PayPal\'s "Your transfer request is processing" e-mails in the company inbox (PayPal sends none for automatic transfers).' : '') . '</p>';
    echo '</main>'; layout_foot();
}

/* PayPal does not e-mail automatic transfers, so the admin names their bank once. */
function ppm_auto_bank_form(int $cid, array $auto, array $banks, int $autoN, array $def = []): string {
    $seen = [];
    foreach ($banks as $b) $seen[$b['bank'] . ' x-' . $b['last4']] = $b;
    $o = '<div class="rounded-2xl border border-amber-200 bg-amber-50/60 px-5 py-3 mb-6 text-sm" data-testid="ppm-auto-bank"><div class="flex flex-wrap items-center justify-between gap-3"><div class="text-slate-700"><b>Default bank</b> - automatic transfers (PayPal\'s own schedule' . ($autoN ? ', ' . $autoN . ' in this period' : '') . ') and any transfer PayPal did not e-mail are shown with it, since PayPal never names the bank for those. '
        . ($auto ? 'You set: <b data-testid="ppm-auto-bank-current">' . h($auto['bank']) . ' <span class="whitespace-nowrap">x-' . h($auto['last4']) . '</span></b>.'
            : (!empty($def['bank']) ? 'Now: <b data-testid="ppm-default-bank">' . h($def['bank']) . ' <span class="whitespace-nowrap">x-' . h($def['last4']) . '</span></b> (the bank in PayPal\'s latest transfer e-mail). Change it if they go to another bank:' : 'Tell it once which bank they go to:')) . '</div>';
    $o .= '<form method="post" action="/admin/company/' . $cid . '/finance/bankauto?' . h(http_build_query(array_intersect_key($_GET, ['view' => 1, 'range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]))) . '" class="flex flex-wrap items-center gap-2">' . csrf_field();
    $o .= '<select name="pick" data-testid="ppm-auto-bank-pick" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white" onchange="var p=this.value.split(\'|\');if(p.length==2){this.form.bank.value=p[0];this.form.last4.value=p[1];}"><option value="">Banks seen in PayPal e-mails&hellip;</option>';
    foreach ($seen as $l => $b) $o .= '<option value="' . h($b['bank'] . '|' . $b['last4']) . '">' . h($l) . '</option>';
    $o .= '</select><input name="bank" value="' . h((string)($auto['bank'] ?? '')) . '" placeholder="Bank name" required maxlength="120" data-testid="ppm-auto-bank-name" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs w-72"><input name="last4" value="' . h((string)($auto['last4'] ?? '')) . '" placeholder="Last 4" required pattern="\d{4}" maxlength="4" inputmode="numeric" data-testid="ppm-auto-bank-last4" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs w-20"><button class="text-xs font-bold text-white bg-slate-800 hover:bg-slate-700 rounded-lg px-3 py-1.5" data-testid="ppm-auto-bank-save">Save</button>' . ($auto ? '<button name="clear" value="1" formnovalidate class="text-xs font-semibold text-slate-500 hover:text-rose-600" data-testid="ppm-auto-bank-clear">Clear</button>' : '') . '</form></div></div>';
    return $o;
}
function admin_company_bankauto(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $bank = trim((string)($_POST['bank'] ?? '')); $last4 = trim((string)($_POST['last4'] ?? ''));
    if (!empty($_POST['clear'])) { setting_set($cid, 'ppbank_auto', ''); flash_set('success', 'Automatic-transfer bank cleared.'); }
    elseif ($bank === '' || !preg_match('/^\d{4}$/', $last4)) flash_set('error', 'Enter the bank name and the last 4 digits of the account.');
    else { setting_set($cid, 'ppbank_auto', json_encode(['bank' => mb_substr($bank, 0, 120), 'last4' => $last4])); flash_set('success', 'Automatic transfers now show ' . $bank . ' x-' . $last4 . '.'); }
    redirect('/admin/company/' . $cid . '/finance?' . http_build_query(array_intersect_key($_GET, ['range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]) + ['view' => 'withdrawals']));
}

function admin_company_bankscan(array $company): void {
    csrf_check();
    @set_time_limit(120);
    try { $r = ppbank_scan((int)$company['id'], true); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
    flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Checked ' . $r['read'] . ' PayPal transfer e-mail(s): bank details for ' . $r['found'] . ' transfer(s)' . ($r['new'] ? ', ' . $r['new'] . ' new' : '') . '.' : 'Could not read the inbox: ' . $r['error']);
    $q = array_intersect_key($_GET, ['view' => 1, 'range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]);
    redirect('/admin/company/' . (int)$company['id'] . '/finance?' . http_build_query($q + ['view' => 'withdrawals']));
}

/* ================= All companies: totals month by month (single transactions stay on each company's tab) ================= */
const PPM_ALL_VIEWS = [
    'track' => ['&#128197;', 'Month by month', 'Every company\'s PayPal account added together, month by month: money received ({brand} sales and payments taken directly in PayPal), withdrawn to a bank, sent to people or businesses, and repaid to PayPal Working Capital.'],
    'withdrawals' => ['&#127974;', 'Withdrawn to bank', 'Money withdrawn from every company\'s PayPal account to a bank, added together month by month. Only completed transfers are counted.'],
    'sent' => ['&#128228;', 'Money sent out', 'Money sent from every company\'s PayPal account to other people or businesses, and repaid to PayPal Working Capital, added together month by month. Refunds and chargebacks are not included.'],
];
/* [key, label, text colour, unit, chart colour ('' = not charted)] */
function ppm_all_cols(string $view): array {
    if ($view === 'withdrawals') return [['wd', 'Withdrawn to bank', 'text-sky-700', 'transfer', '#0284c7']];
    if ($view === 'sent') return [['sent', 'Sent to people / businesses', 'text-rose-600', 'payment', '#e11d48'], ['wc', 'PayPal Working Capital', 'text-violet-700', 'repayment', '#7c3aed'], ['out', 'Total sent out', 'text-slate-800', 'payment', '']];
    return [['received', 'Received in PayPal', 'text-emerald-700', 'payment', '#059669'], ['wd', 'Withdrawn to bank', 'text-sky-700', 'transfer', '#0284c7'], ['sent', 'Sent to others', 'text-rose-600', 'payment', '#e11d48'], ['wc', 'PayPal Working Capital', 'text-violet-700', 'repayment', '#7c3aed']];
}
function ppm_cell(array $b, array $col, bool $sub = true): string {
    [$k, , $cls, $unit] = $col;
    $n = (int)($b[$k . '_n'] ?? 0);
    if ($n === 0) return '<span class="text-slate-300">&mdash;</span>';
    return '<span class="font-bold ' . $cls . '">' . h(ppm_total_text($b[$k] ?? [])) . '</span>' . ($sub ? '<span class="block text-[10px] text-slate-400 font-normal">' . $n . ' ' . $unit . ($n === 1 ? '' : 's') . '</span>' : '');
}
function ppm_month_keys(array $rg): array {
    $out = [];
    for ($m = new DateTimeImmutable(substr($rg['to'], 0, 7) . '-01', ppm_tz()); $m->format('Y-m') >= substr($rg['from'], 0, 7); $m = $m->modify('-1 month')) $out[$m->format('Y-m')] = $m->format('F Y');
    return $out;
}
function ppm_all_notes(array $d): string {
    $names = fn(array $l) => implode(', ', array_map('h', $l));
    $o = '';
    if ($d['loading']) $o .= '<div class="mb-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-xs text-sky-800" data-testid="af-money-loading">&#8987; PayPal figures for <b>' . $names($d['loading']) . '</b> are still being fetched in the background and are not in the totals yet. Refresh this page in a minute.</div>';
    if ($d['failed']) $o .= '<div class="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-800" data-testid="af-money-failed">PayPal did not answer just now for <b>' . $names($d['failed']) . '</b> - not in the totals. Try again in a minute.</div>';
    if ($d['perm']) $o .= '<div class="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-800" data-testid="af-money-perm">Not included: <b>' . $names($d['perm']) . '</b> - PayPal\'s reporting access (Transaction search) is not enabled on that PayPal app (see its Finance tab).</div>';
    if ($d['none']) $o .= '<p class="mb-3 text-[11px] text-slate-400" data-testid="af-money-none">No PayPal connected: ' . $names($d['none']) . '.</p>';
    return $o;
}
function ppm_all_kpis(string $view, array $d, array $months): string {
    $t = $d['tot'];
    $n = fn(string $k) => (int)($t[$k . '_n'] ?? 0);
    $v = fn(string $k) => h(ppm_total_text($t[$k] ?? []));
    $pl = fn(int $x, string $u) => $x . ' ' . $u . ($x === 1 ? '' : 's');
    $card = fn(string $l, string $val, string $sub, string $tid, string $c) => '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3 sm:p-5 min-w-0"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">' . $l . '</p><p class="mt-1 text-xl sm:text-2xl font-extrabold leading-tight break-words ' . $c . '" data-testid="' . $tid . '">' . $val . '</p><p class="text-[11px] text-slate-400 mt-1 leading-snug">' . $sub . '</p></div>';
    $pending = $n('wd_pending') ? ' &middot; + ' . $v('wd_pending') . ' on the way' : '';
    $o = '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6" data-testid="af-money-kpis">';
    if ($view === 'withdrawals') {
        $withWd = count(array_filter($d['companies'], fn($c) => !empty($c['tot']['wd_n'])));
        $o .= $card('Total withdrawn to bank', $v('wd'), $pl($n('wd'), 'completed transfer'), 'af-kpi-wd', 'text-sky-700');
        $o .= $card('On the way to the bank', $n('wd_pending') ? $v('wd_pending') : h(money(0)), $n('wd_pending') ? $pl($n('wd_pending'), 'transfer') . ' started in the last 7 days - not counted yet' : 'nothing waiting', 'af-kpi-pending', 'text-amber-600');
        $o .= $card('Monthly average', h(money(round((float)($t['wd']['USD'] ?? 0) / max(1, count($months)), 2))), 'USD, over ' . $pl(count($months), 'month'), 'af-kpi-avg', 'text-slate-800');
        $o .= $card('PayPal accounts', $withWd . ' <span class="text-sm font-semibold text-slate-400">of ' . count($d['companies']) . '</span>', 'withdrew money in this period', 'af-kpi-accounts', 'text-slate-800');
    } elseif ($view === 'sent') {
        $o .= $card('Sent to people / businesses', $v('sent'), $pl($n('sent'), 'payment'), 'af-kpi-sent', 'text-rose-600');
        $o .= $card('PayPal Working Capital', $v('wc'), $pl($n('wc'), 'loan repayment'), 'af-kpi-wc', 'text-violet-700');
        $o .= $card('Total sent out', $v('out'), 'people / businesses + Working Capital', 'af-kpi-out', 'text-slate-800');
        $o .= $card('Payments', (string)$n('out'), 'completed payments in ' . $pl(count($months), 'month'), 'af-kpi-count', 'text-slate-800');
    } else {
        $o .= $card('Received in PayPal', $v('received'), $pl($n('received'), 'payment') . ' &middot; PayPal fees &minus; ' . $v('fees'), 'af-kpi-received', 'text-emerald-700');
        $o .= $card('Withdrawn to bank', $v('wd'), $pl($n('wd'), 'completed transfer') . $pending, 'af-kpi-wd', 'text-sky-700');
        $o .= $card('Sent to people / businesses', $v('sent'), $pl($n('sent'), 'payment'), 'af-kpi-sent', 'text-rose-600');
        $o .= $card('PayPal Working Capital', $v('wc'), $pl($n('wc'), 'loan repayment'), 'af-kpi-wc', 'text-violet-700');
    }
    return $o . '</div>';
}
function ppm_all_months_table(string $view, array $d, array $months, array $cols, string $rangeLabel): string {
    $lv = $view === 'sent' ? 'sent' : 'withdrawals';
    $usd = fn(array $b) => (float)($b[$cols[0][0]]['USD'] ?? 0);
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="af-money-months"><div class="px-5 py-3 border-b border-slate-100"><h4 class="font-bold text-slate-800 text-sm">Month by month</h4><p class="text-[11px] text-slate-400">1st to the last day of each month (US Eastern time, as PayPal shows it). Click a month to see each company\'s share.</p></div>';
    $o .= '<div class="overflow-x-auto"><table class="w-full text-sm ' . (count($cols) > 2 ? 'min-w-[680px]' : '') . '"><thead class="text-[11px] text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-5 py-2">Month</th>';
    foreach ($cols as $c) $o .= '<th class="text-right px-4 py-2">' . $c[1] . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($months as $ym => $label) {
        $b = $d['months'][$ym] ?? []; $by = $b['by'] ?? [];
        $by = array_filter($by, fn($cb) => (bool)array_filter($cols, fn($c) => !empty($cb[$c[0] . '_n'])));
        uasort($by, fn($a, $z) => $usd($z) <=> $usd($a));
        $o .= '<tr class="border-t border-slate-100' . ($by ? ' cursor-pointer hover:bg-slate-50' : '') . '" data-testid="af-month-' . $ym . '"' . ($by ? ' onclick="plAfToggle(\'' . $ym . '\',this)"' : '') . '><td class="px-5 py-2.5 whitespace-nowrap"><span class="inline-block w-4 text-center leading-none align-middle text-slate-400 transition-transform origin-center" data-af-caret>' . ($by ? '&#9656;' : '') . '</span><span class="font-semibold ' . ($by ? 'text-slate-800' : 'text-slate-400') . '">' . h($label) . '</span>' . ($by ? '<span class="ml-1.5 text-[10px] text-slate-400">' . count($by) . ' account' . (count($by) === 1 ? '' : 's') . '</span>' : '') . '</td>';
        foreach ($cols as $c) $o .= '<td class="px-4 py-2.5 text-right whitespace-nowrap" data-testid="af-month-' . $ym . '-' . $c[0] . '">' . ppm_cell($b, $c) . '</td>';
        $o .= '</tr>';
        foreach ($by as $cid => $cb) {
            $o .= '<tr class="hidden bg-slate-50/70 text-[13px]" data-af-sub="' . $ym . '" data-testid="af-month-' . $ym . '-co-' . $cid . '"><td class="pl-10 pr-3 py-1.5"><a href="/admin/company/' . $cid . '/finance?view=' . $lv . '&amp;range=month&amp;m=' . $ym . '" class="text-slate-600 hover:text-brand-600" onclick="event.stopPropagation()">' . h($d['companies'][$cid]['name']) . ' &rarr;</a></td>';
            foreach ($cols as $c) $o .= '<td class="px-4 py-1.5 text-right whitespace-nowrap">' . ppm_cell($cb, $c, false) . '</td>';
            $o .= '</tr>';
        }
    }
    $o .= '<tr class="border-t-2 border-slate-200 bg-slate-50" data-testid="af-money-total"><td class="px-5 py-2.5 font-extrabold text-slate-800">Total <span class="font-normal text-[11px] text-slate-400">' . h($rangeLabel) . '</span></td>';
    foreach ($cols as $c) $o .= '<td class="px-4 py-2.5 text-right whitespace-nowrap" data-testid="af-money-total-' . $c[0] . '">' . ppm_cell($d['tot'], $c) . '</td>';
    return $o . '</tr></tbody></table></div></div>';
}
function ppm_all_company_table(string $view, array $d, array $cols, string $qs): string {
    $lv = $view === 'sent' ? 'sent' : 'withdrawals';
    $co = $d['companies'];
    uasort($co, fn($a, $z) => (float)($z['tot'][$cols[0][0]]['USD'] ?? 0) <=> (float)($a['tot'][$cols[0][0]]['USD'] ?? 0));
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="af-money-companies"><div class="px-5 py-3 border-b border-slate-100"><h4 class="font-bold text-slate-800 text-sm">By company</h4><p class="text-[11px] text-slate-400">Totals for the whole period. Each company\'s Finance tab lists the single transactions.</p></div>';
    $o .= '<div class="overflow-x-auto"><table class="w-full text-sm ' . (count($cols) > 2 ? 'min-w-[680px]' : '') . '"><thead class="text-[11px] text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-5 py-2">Company</th>';
    foreach ($cols as $c) $o .= '<th class="text-right px-4 py-2">' . $c[1] . '</th>';
    $o .= '<th class="px-4 py-2"></th></tr></thead><tbody>';
    foreach ($co as $cid => $c) {
        $o .= '<tr class="border-t border-slate-100' . ($c['enabled'] ? '' : ' opacity-60') . '" data-testid="af-co-' . $cid . '"><td class="px-5 py-2.5 font-semibold text-slate-800">' . h($c['name']) . ($c['enabled'] ? '' : ' <span class="text-[10px] text-slate-400 font-normal">hidden</span>') . '</td>';
        foreach ($cols as $col) $o .= '<td class="px-4 py-2.5 text-right whitespace-nowrap" data-testid="af-co-' . $cid . '-' . $col[0] . '">' . ppm_cell($c['tot'], $col) . '</td>';
        $o .= '<td class="px-4 py-2.5 text-right"><a href="/admin/company/' . $cid . '/finance?view=' . $lv . ($qs !== '' ? '&amp;' . h($qs) : '') . '" class="text-xs font-semibold text-brand-600 hover:underline whitespace-nowrap" data-testid="af-co-open-' . $cid . '">Details &rarr;</a></td></tr>';
    }
    return $o . '</tbody></table></div></div>';
}
function ppm_all_chart(array $d, array $months, array $cols): string {
    $keys = array_reverse(array_keys($months));
    $sets = [];
    foreach ($cols as $c) {
        if ($c[4] === '') continue;
        $sets[] = ['label' => $c[1], 'data' => array_map(fn($ym) => round((float)($d['months'][$ym][$c[0]]['USD'] ?? 0), 2), $keys), 'backgroundColor' => $c[4], 'borderRadius' => 4];
    }
    $labels = array_map(fn($ym) => (new DateTimeImmutable($ym . '-01'))->format('M Y'), $keys);
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 sm:p-5 mb-6 min-w-0" data-testid="af-money-chart"><h4 class="font-bold text-slate-800 text-sm">Month by month (USD)</h4><p class="text-xs text-slate-400 mb-3">All PayPal accounts added together</p><div class="relative h-56 sm:h-72"><canvas id="afMoney"></canvas></div></div>';
    $o .= '<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script><script>(function(){if(typeof Chart==="undefined")return;var money=function(v){return "$"+Number(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});};'
        . 'var el=document.getElementById("afMoney");if(!el)return;new Chart(el,{type:"bar",data:{labels:' . json_encode($labels) . ',datasets:' . json_encode($sets) . '},options:{responsive:true,maintainAspectRatio:false,interaction:{mode:"index",intersect:false},plugins:{legend:{position:"bottom",labels:{boxWidth:10,font:{size:11}}},tooltip:{callbacks:{label:function(c){return " "+c.dataset.label+": "+money(c.parsed.y);}}}},scales:{x:{ticks:{font:{size:10},maxRotation:window.innerWidth<640?45:0},grid:{display:false}},y:{beginAtZero:true,ticks:{callback:function(v){return money(v);},font:{size:10}}}}}});})();</script>';
    return $o;
}

function admin_all_finance_money(string $view): void {
    [$icon, $label, $intro] = PPM_ALL_VIEWS[$view];
    $intro = str_replace('{brand}', brand_name(), $intro);
    $rg = ppm_range($_GET);
    $d = ppm_all_months($rg);
    $cols = ppm_all_cols($view);
    $months = ppm_month_keys($rg);
    $qs = http_build_query(array_intersect_key($_GET, ['range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]));
    layout_head('Finance - ' . $label); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-3 sm:px-4 py-6 sm:py-8" data-testid="af-money-page">'; render_flashes();
    echo '<div class="flex items-center gap-2 text-xs text-slate-400 mb-1"><a href="/admin" class="hover:text-slate-600">Dashboard</a><span>&rsaquo;</span><a href="/admin/finance" class="hover:text-slate-600">Finance</a><span>&rsaquo;</span><span>' . $label . '</span></div>';
    echo '<h1 class="text-xl sm:text-2xl font-extrabold text-slate-800 mb-4">&#128176; Finance - all companies</h1>';
    echo all_finance_view_switch($view);
    echo '<div class="flex flex-col lg:flex-row lg:items-end justify-between gap-3 mb-3"><div><h2 class="text-lg font-extrabold text-slate-800" data-testid="af-money-title">' . $icon . ' ' . $label . '</h2><p class="text-sm text-slate-500 max-w-3xl">' . $intro . ' Showing <b data-testid="af-money-range-label">' . h($rg['label']) . '</b> for <b data-testid="af-money-accounts">' . count($d['companies']) . '</b> PayPal account' . (count($d['companies']) === 1 ? '' : 's') . '.</p></div>';
    echo '<form method="post" action="/admin/finance/refresh?' . h(http_build_query(['view' => $view] + array_intersect_key($_GET, ['range' => 1, 'm' => 1, 'from' => 1, 'to' => 1]))) . '">' . csrf_field() . '<button class="text-xs font-semibold text-sky-700 bg-white border border-sky-200 rounded-lg px-3 py-1.5 hover:bg-sky-50 whitespace-nowrap" data-testid="af-money-refresh">&#8635; Refresh from PayPal</button></form></div>';
    echo ppm_range_picker('/admin/finance', $view, $rg);
    echo ppm_all_notes($d);
    echo ppm_all_kpis($view, $d, $months);
    echo ppm_all_chart($d, $months, $cols);
    echo ppm_all_months_table($view, $d, $months, $cols, $rg['label']);
    echo ppm_all_company_table($view, $d, $cols, $qs);
    $lr = $d['last_refreshed'] !== '' ? date('M j, H:i', strtotime($d['last_refreshed'])) . ' UTC' : '';
    echo '<p class="text-[11px] text-slate-400" data-testid="af-money-footnote">' . ($lr !== '' ? 'PayPal\'s records as of ' . h($lr) . ' (PayPal adds new activity up to ~3 hours later). ' : '') . 'Every PayPal account is re-read automatically every 20 minutes; new withdrawals, payments sent and chargebacks also appear under Updates. Amounts in other currencies are shown separately (charts show USD).</p>';
    echo '<script>function plAfToggle(m,row){var open=false;document.querySelectorAll(\'[data-af-sub="\'+m+\'"]\').forEach(function(r){r.classList.toggle("hidden");open=!r.classList.contains("hidden");});var c=row.querySelector("[data-af-caret]");if(c)c.style.transform=open?"rotate(90deg)":"";}</script>';
    echo '</main>'; layout_foot();
}
