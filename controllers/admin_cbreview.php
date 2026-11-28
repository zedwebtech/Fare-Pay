<?php
declare(strict_types=1);

/* Chargebacks > "1-year review": won / lost / refunded / under review per company, the files sent to
 * PayPal for each case (open the real file) and which kinds of files go with won cases. */

function cb_result_pill(string $r, string $tid): string {
    [$l, $c] = ['won' => ['Won', 'bg-emerald-100 text-emerald-700'], 'lost' => ['Lost', 'bg-rose-100 text-rose-700'], 'refunded' => ['Refunded', 'bg-slate-200 text-slate-600'],
        'review' => ['Under review', 'bg-indigo-100 text-indigo-700'], 'closed' => ['Closed', 'bg-slate-100 text-slate-500']][$r];
    return '<span class="inline-block text-[11px] font-bold rounded-full px-2 py-0.5 whitespace-nowrap ' . $c . '" data-testid="' . h($tid) . '">' . $l . '</span>';
}
function cb_rate_html(?float $rate, int $n = 0): string {
    if ($rate === null) return '<span class="text-slate-300">&mdash;</span>';
    $c = $rate >= 60 ? 'bg-emerald-500' : ($rate >= 35 ? 'bg-amber-400' : 'bg-rose-500');
    return '<span class="inline-flex items-center gap-2 whitespace-nowrap"><span class="inline-block w-16 h-1.5 rounded-full bg-slate-100 overflow-hidden"><span class="block h-full ' . $c . '" style="width:' . (int)$rate . '%"></span></span><b class="text-slate-700">' . (int)$rate . '%</b>' . ($n > 0 && $n < 3 ? '<span class="text-[10px] text-slate-400">few cases</span>' : '') . '</span>';
}
function cb_money_map(array $m): string { return $m ? implode(' + ', array_map(fn($c, $v) => money((float)$v, (string)$c), array_keys($m), $m)) : money(0); }

/* PayPal's basis for the result (resolved) or where the case stands (open). */
function cb_decision_text(array $d): string {
    if ($d['result'] !== 'review') {
        $why = h(cb_decision_label((string)$d['outcome_reason'] ?: (string)$d['outcome_code']) ?: 'Closed by PayPal');
        $at = cb_date((string)$d['updated_at'], 'M j, Y');
        return '<b class="text-slate-600">PayPal:</b> ' . $why . ($at !== '' ? '<br><span class="text-slate-400">decided ' . h($at) . '</span>' : '');
    }
    $st = strtoupper((string)$d['status']);
    $due = !empty($d['due']) && strtotime((string)$d['due']) ? ' &middot; reply by ' . h(date('M j', strtotime((string)$d['due']))) : '';
    if (in_array($st, ['WAITING_FOR_SELLER_RESPONSE', 'NEEDS_RESPONSE'], true)) return '<b class="text-rose-600">Waiting for your reply</b>' . $due;
    $now = ['UNDER_REVIEW' => 'PayPal is deciding', 'WAITING_FOR_BUYER_RESPONSE' => 'Waiting for the buyer', 'OPEN' => 'Case open'][$st] ?? cb_human($st);
    return '<span class="text-slate-500">' . h($now) . ((string)$d['stage'] !== '' ? ' &middot; ' . h(strtolower(cb_human((string)$d['stage']))) . ' stage' : '') . '</span>';
}

/* Files sent to PayPal for one case, as chips that open the real file. */
function cb_sent_files_html(int $cid, string $did, array $list, bool $compact = false, string $tid = ''): string {
    if (!$list) return '';
    $chips = []; $notes = [];
    foreach ($list as $i => $e) {
        foreach (($e['docs'] ?? []) as $j => $x) {
            [, $cls] = cb_kind_meta(cb_doc_kind((string)$x['name']));
            $chips[] = '<a href="/admin/cbdoc/' . $cid . '/' . rawurlencode($did) . '/' . (int)$i . '/' . (int)$j . '" target="_blank" class="inline-flex items-center ' . ($compact ? 'max-w-[11rem]' : 'max-w-[15rem]') . ' break-words text-[10px] font-semibold rounded-md px-1.5 py-0.5 ring-1 hover:underline ' . $cls . '" title="' . h(implode(' + ', array_map(fn($k) => cb_kind_meta($k)[0], cb_doc_kinds((string)$x['name']))) . ' - ' . $x['name']) . '" data-testid="' . h($tid) . '-file-' . (int)$i . '-' . (int)$j . '">' . h((string)$x['name']) . '</a>';
        }
        if (trim((string)($e['notes'] ?? '')) !== '') $notes[] = '<div class="text-[11px] text-slate-500 whitespace-pre-line"><b class="text-slate-600">' . h(cb_date((string)$e['date'], 'M j, Y') ?: '') . ($e['type'] !== '' ? ' &middot; ' . h(cb_human((string)$e['type'])) : '') . '</b><br>' . h((string)$e['notes']) . '</div>';
    }
    $more = $compact && count($chips) > 4 ? '<span class="text-[10px] text-slate-400">+' . (count($chips) - 4) . ' more</span>' : '';
    $o = '<div class="flex flex-wrap gap-1 mt-1">' . implode('', $compact ? array_slice($chips, 0, 4) : $chips) . $more . '</div>';
    if (!$chips) $o = '<div class="text-[10px] text-slate-400 mt-1">Written reply only - no files</div>';
    $first = '';
    foreach ($list as $e) if (trim((string)($e['notes'] ?? '')) !== '') { $first = trim((string)$e['notes']); break; }
    if ($notes && !$compact) $o .= '<div class="mt-1.5 text-[11px] text-slate-500 italic line-clamp-2" data-testid="' . h($tid) . '-note-preview">&ldquo;' . h(mb_strimwidth($first, 0, 220, '...')) . '&rdquo;</div><details class="mt-0.5"><summary class="text-[10px] font-semibold text-brand-600 cursor-pointer hover:underline" data-testid="' . h($tid) . '-note-toggle">Read your full written reply</summary><div class="mt-1 space-y-2 rounded-lg bg-slate-50 p-2 max-h-56 overflow-y-auto">' . implode('', $notes) . '</div></details>';
    return $o;
}

function cb_review_head_html(array $t, int $cid): string {
    $rate = cb_rate($t['won'], $t['lost']);
    $o = '<div class="grid grid-cols-2 lg:grid-cols-6 gap-3 mb-6" data-testid="cbr-stats">';
    $o .= stat_card('Cases (12 months)', (string)$t['cases'], 'brand');
    $o .= stat_card('Won', (string)$t['won'], 'emerald');
    $o .= stat_card('Lost', (string)$t['lost'], $t['lost'] > 0 ? 'rose' : 'emerald');
    $o .= stat_card('Refunded by you', (string)$t['refunded'], 'brand');
    $o .= stat_card('Under review' . ($t['needs'] > 0 ? ' (' . $t['needs'] . ' need reply)' : ''), (string)$t['review'], 'amber');
    $o .= stat_card('Win rate', $rate === null ? '-' : (int)$rate . '%', $rate === null ? 'brand' : ($rate >= 50 ? 'emerald' : 'rose'));
    $o .= '</div>';
    $o .= '<p class="text-[11px] text-slate-400 -mt-3 mb-6" data-testid="cbr-rate-note">Win rate = won &divide; (won + lost). Cases you refunded yourself are counted on their own and left out of the win rate. Lost amount: <b class="text-rose-600">' . h(cb_money_map($t['lost_amt'])) . '</b>.</p>';
    return $o;
}
function cb_review_companies_html(array $co, string $base): string {
    uasort($co, fn($a, $b) => $b['cases'] <=> $a['cases']);
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="cbr-companies"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800">Each company</h3></div><div class="overflow-x-auto"><table class="w-full text-sm"><thead class="text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50 text-left"><tr>';
    foreach (['Company', 'Cases', 'Won', 'Lost', 'Refunded', 'Under review', 'Win rate', 'Lost amount', 'Files sent on'] as $hd) $o .= '<th class="px-4 py-2">' . $hd . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($co as $c) {
        $id = (int)$c['id'];
        $o .= '<tr class="border-t border-slate-100" data-testid="cbr-company-' . $id . '"><td class="px-4 py-2.5"><a href="' . h($base . '&company=' . $id) . '" class="font-bold text-slate-800 hover:text-brand-600 text-xs uppercase tracking-wide">' . h($c['name']) . '</a></td>'
            . '<td class="px-4 py-2.5 font-semibold">' . $c['cases'] . '</td><td class="px-4 py-2.5 text-emerald-700 font-semibold" data-testid="cbr-company-' . $id . '-won">' . $c['won'] . '</td><td class="px-4 py-2.5 text-rose-700 font-semibold" data-testid="cbr-company-' . $id . '-lost">' . $c['lost'] . '</td>'
            . '<td class="px-4 py-2.5 text-slate-600">' . $c['refunded'] . '</td><td class="px-4 py-2.5 text-indigo-700">' . $c['review'] . ($c['needs'] > 0 ? ' <span class="text-[10px] text-rose-600 font-bold">(' . $c['needs'] . ' need reply)</span>' : '') . '</td>'
            . '<td class="px-4 py-2.5">' . cb_rate_html(cb_rate($c['won'], $c['lost']), $c['won'] + $c['lost']) . '</td><td class="px-4 py-2.5 text-rose-600 whitespace-nowrap">' . h(cb_money_map($c['lost_amt'])) . '</td><td class="px-4 py-2.5 text-slate-500">' . $c['with_docs'] . ' of ' . $c['cases'] . '</td></tr>';
    }
    return $o . '</tbody></table></div></div>';
}
/* Which kinds of files go with won cases (decided cases only: won + lost). */
function cb_review_kinds_html(array $kinds, array $t): string {
    $all = cb_rate($t['won'], $t['lost']);
    $lines = [];
    foreach ($kinds as $k => $v) {
        $w = (int)($v['with']['won'] ?? 0); $l = (int)($v['with']['lost'] ?? 0);
        if ($w + $l === 0) continue;
        $lines[] = [$k, $w, $l, cb_rate($w, $l), cb_rate((int)($v['without']['won'] ?? 0), (int)($v['without']['lost'] ?? 0))];
    }
    usort($lines, fn($a, $b) => [$b[1] + $b[2] >= 3, $b[3], $b[1] + $b[2]] <=> [$a[1] + $a[2] >= 3, $a[3], $a[1] + $a[2]]); // 3+ decided cases first
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="cbr-kinds"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800">What helps us win</h3><p class="text-xs text-slate-400">Decided cases only (won + lost). Kinds are worked out from the file names you uploaded to PayPal. Overall win rate: <b>' . ($all === null ? '-' : (int)$all . '%') . '</b></p></div>';
    if (!$lines) return $o . '<p class="p-6 text-sm text-slate-400" data-testid="cbr-kinds-empty">No decided cases with files yet.</p></div>';
    $o .= '<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50 text-left"><tr><th class="px-4 py-2">Document kind</th><th class="px-4 py-2">Sent in</th><th class="px-4 py-2">Won</th><th class="px-4 py-2">Lost</th><th class="px-4 py-2">Win rate with it</th><th class="px-4 py-2">Without it</th></tr></thead><tbody>';
    foreach ($lines as [$k, $w, $l, $r, $wo]) {
        [$lbl, $cls] = cb_kind_meta($k);
        $diff = $r !== null && $wo !== null ? (int)($r - $wo) : null;
        $o .= '<tr class="border-t border-slate-100" data-testid="cbr-kind-' . $k . '"><td class="px-4 py-2.5"><span class="inline-block text-[11px] font-semibold rounded-md px-2 py-0.5 ring-1 ' . $cls . '">' . h($lbl) . '</span></td><td class="px-4 py-2.5">' . ($w + $l) . ' case' . ($w + $l === 1 ? '' : 's') . '</td><td class="px-4 py-2.5 text-emerald-700 font-semibold">' . $w . '</td><td class="px-4 py-2.5 text-rose-700 font-semibold">' . $l . '</td><td class="px-4 py-2.5">' . cb_rate_html($r, $w + $l) . '</td>'
            . '<td class="px-4 py-2.5 text-xs text-slate-500 whitespace-nowrap">' . ($wo === null ? '-' : (int)$wo . '%') . ($diff !== null && $diff !== 0 ? ' <b class="' . ($diff > 0 ? 'text-emerald-600' : 'text-rose-600') . '">' . ($diff > 0 ? '+' : '') . $diff . ' pts with it</b>' : '') . '</td></tr>';
    }
    return $o . '</tbody></table></div></div>';
}
function cb_review_side_html(array $s): string {
    $o = '<div class="space-y-6">';
    // By reason
    $o .= '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="cbr-reasons"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800">By case reason</h3></div><table class="w-full text-xs"><tbody>';
    uasort($s['reasons'], fn($a, $b) => array_sum($b) <=> array_sum($a));
    foreach ($s['reasons'] as $rs => $v) $o .= '<tr class="border-t border-slate-50"><td class="px-4 py-2 font-semibold text-slate-700">' . h(dispute_reason_label($rs)) . '</td><td class="px-2 py-2 whitespace-nowrap"><span class="text-emerald-700">' . $v['won'] . 'W</span> &middot; <span class="text-rose-700">' . $v['lost'] . 'L</span> &middot; <span class="text-slate-500">' . $v['refunded'] . 'R</span> &middot; <span class="text-indigo-700">' . $v['review'] . ' open</span></td><td class="px-4 py-2">' . cb_rate_html(cb_rate($v['won'], $v['lost'])) . '</td></tr>';
    $o .= '</tbody></table></div>';
    // How many files
    $o .= '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="cbr-buckets"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800">How many files were sent</h3></div><table class="w-full text-xs"><tbody>';
    foreach (['0' => 'No files', '1-2' => '1-2 files', '3-4' => '3-4 files', '5+' => '5 or more'] as $b => $lbl) { $w = (int)($s['buckets'][$b]['won'] ?? 0); $l = (int)($s['buckets'][$b]['lost'] ?? 0); if ($w + $l) $o .= '<tr class="border-t border-slate-50"><td class="px-4 py-2 font-semibold text-slate-700">' . $lbl . '</td><td class="px-2 py-2 whitespace-nowrap"><span class="text-emerald-700">' . $w . 'W</span> &middot; <span class="text-rose-700">' . $l . 'L</span></td><td class="px-4 py-2">' . cb_rate_html(cb_rate($w, $l), $w + $l) . '</td></tr>'; }
    $o .= '</tbody></table></div>';
    // Why PayPal decided
    $o .= '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="cbr-why"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800">Why PayPal decided</h3></div><div class="px-5 py-3 space-y-1 text-xs">';
    foreach (['lost' => 'text-rose-700', 'won' => 'text-emerald-700'] as $r => $c) { $wy = $s['why'][$r] ?? []; arsort($wy); foreach ($wy as $code => $n) $o .= '<div class="flex justify-between gap-2"><span><b class="' . $c . '">' . ucfirst($r) . '</b> &middot; ' . h(cb_decision_label((string)$code)) . '</span><b>' . $n . '</b></div>'; }
    if (!$s['why']) $o .= '<p class="text-slate-400">Shows once PayPal has decided cases.</p>';
    return $o . '</div></div></div>';
}
function cb_review_cases_html(array $rows, bool $global, string $base, int $keepCo = 0): string {
    $f = ['result' => (string)($_GET['result'] ?? ''), 'kind' => (string)($_GET['kind'] ?? ''), 'src' => (string)($_GET['src'] ?? '')];
    $rows = array_values(array_filter($rows, fn($d) => ($f['kind'] === '' || ($f['kind'] === 'none' ? !$d['ev']['list'] : in_array($f['kind'], $d['ev']['kinds'], true)))
        && ($f['src'] === '' || ($f['src'] === 'portal') === ((string)$d['order_uid'] !== ''))));
    $cnt = ['' => count($rows), 'won' => 0, 'lost' => 0, 'refunded' => 0, 'review' => 0, 'closed' => 0];
    foreach ($rows as $d) $cnt[$d['result']]++;
    if ($f['result'] !== '') $rows = array_values(array_filter($rows, fn($d) => $d['result'] === $f['result']));
    $tabs = '<div class="flex flex-wrap gap-1.5 px-5 pt-3" data-testid="cbr-result-tabs">';
    $tabDefs = ['' => ['All', 'bg-slate-800 text-white', 'bg-slate-100 text-slate-600'], 'won' => ['Won', 'bg-emerald-600 text-white', 'bg-emerald-50 text-emerald-700'], 'lost' => ['Lost', 'bg-rose-600 text-white', 'bg-rose-50 text-rose-700'], 'review' => ['Under review', 'bg-indigo-600 text-white', 'bg-indigo-50 text-indigo-700'], 'refunded' => ['Refunded', 'bg-slate-600 text-white', 'bg-slate-100 text-slate-600']];
    if ($cnt['closed'] > 0 || $f['result'] === 'closed') $tabDefs['closed'] = ['Closed', 'bg-slate-500 text-white', 'bg-slate-50 text-slate-500'];
    foreach ($tabDefs as $v => [$l, $on, $off]) {
        $q = array_merge($_GET, ['result' => $v, 'page' => 1]); if ($v === '') unset($q['result']);
        $tabs .= '<a href="?' . h(http_build_query($q)) . '#cbr-cases" class="text-xs font-bold rounded-full px-3 py-1.5 ' . ($f['result'] === $v ? $on : $off . ' hover:opacity-80') . '" data-testid="cbr-tab-' . ($v ?: 'all') . '">' . $l . ' <span class="opacity-75">' . $cnt[$v] . '</span></a>';
    }
    $tabs .= '</div>';
    [$per, $page, $allowed] = pager_params(50);
    $total = count($rows); $rows = array_slice($rows, ($page - 1) * $per, $per);
    $sel = 'rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500';
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mt-6" id="cbr-cases" data-testid="cbr-cases">' . $tabs . '<div class="px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-bold text-slate-800">Every case, with the files you sent PayPal and PayPal&rsquo;s decision</h3><p class="text-xs text-slate-400" data-testid="cbr-cases-count">' . $total . ' case(s) &middot; click a file to open the copy PayPal holds</p></div>';
    $o .= '<form method="get" class="flex flex-wrap items-center gap-2" data-testid="cbr-filter-form"><input type="hidden" name="view" value="review">' . ($keepCo > 0 ? '<input type="hidden" name="company" value="' . $keepCo . '">' : '');
    $o .= '<select name="result" onchange="this.form.submit()" class="' . $sel . '" data-testid="cbr-filter-result"><option value="">All results</option>';
    foreach (['won' => 'Won', 'lost' => 'Lost', 'refunded' => 'Refunded', 'review' => 'Under review', 'closed' => 'Closed'] as $v => $l) $o .= '<option value="' . $v . '"' . ($f['result'] === $v ? ' selected' : '') . '>' . $l . '</option>';
    $o .= '</select><select name="kind" onchange="this.form.submit()" class="' . $sel . '" data-testid="cbr-filter-kind"><option value="">Any documents</option><option value="none"' . ($f['kind'] === 'none' ? ' selected' : '') . '>Nothing sent</option>';
    foreach (array_merge(array_keys(CB_DOC_KINDS), ['note']) as $k) $o .= '<option value="' . $k . '"' . ($f['kind'] === $k ? ' selected' : '') . '>With ' . h(strtolower(cb_kind_meta($k)[0])) . '</option>';
    $o .= '</select><select name="src" onchange="this.form.submit()" class="' . $sel . '" data-testid="cbr-filter-source"><option value="">Paid via ' . brand_name() . ' + directly in PayPal</option><option value="portal"' . ($f['src'] === 'portal' ? ' selected' : '') . '>Paid through ' . brand_name() . '</option><option value="direct"' . ($f['src'] === 'direct' ? ' selected' : '') . '>Paid directly in PayPal</option></select></form></div>';
    $o .= '<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50 text-left"><tr><th class="px-4 py-2">Opened</th>' . ($global ? '<th class="px-3 py-2">Company</th>' : '') . '<th class="px-3 py-2">Buyer / how they paid</th><th class="px-3 py-2 text-right">Amount</th><th class="px-3 py-2">Result &amp; PayPal&rsquo;s decision</th><th class="px-3 py-2" style="min-width:22rem">Files &amp; reply you sent PayPal</th></tr></thead><tbody>';
    if (!$rows) $o .= '<tr><td colspan="6" class="px-4 py-10 text-center text-slate-400 text-sm" data-testid="cbr-cases-empty">No cases match.</td></tr>';
    foreach ($rows as $d) {
        $cid = (int)$d['company_id']; $did = (string)$d['dispute_id']; $tid = 'cbr-case-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $did);
        $buyer = trim((string)($d['customer_name'] ?? '')) ?: (string)$d['buyer_name'] ?: 'PayPal buyer';
        $kind = strtoupper((string)$d['channel']) === 'EXTERNAL' ? 'Card chargeback' : (strtoupper((string)$d['channel']) === 'INTERNAL' ? 'PayPal claim' : '');
        $o .= '<tr class="border-t border-slate-100 align-top" data-testid="' . $tid . '">';
        $o .= '<td class="px-4 py-3 whitespace-nowrap"><div class="font-semibold text-slate-700">' . h(cb_date((string)$d['opened_at']) ?: '-') . '</div><div class="text-[10px] text-slate-400">' . h($did) . '</div><div class="text-[10px] text-slate-400">' . h(dispute_reason_label((string)$d['reason'])) . ($kind !== '' ? ' &middot; ' . $kind : '') . '</div></td>';
        if ($global) $o .= '<td class="px-3 py-3"><a href="/admin/company/' . $cid . '/chargebacks?view=review" class="font-bold text-slate-800 hover:text-brand-600 text-xs uppercase tracking-wide">' . h((string)$d['company_name']) . '</a></td>';
        $o .= '<td class="px-3 py-3"><div class="font-semibold text-slate-800 max-w-[12rem] break-words">' . h($buyer) . '</div><div class="text-[10px] text-slate-400">' . ((string)$d['order_uid'] !== '' ? '<a class="inline-block mt-0.5 rounded bg-brand-50 text-brand-700 font-semibold px-1.5 py-0.5 hover:underline" href="/admin/company/' . $cid . '/txn/' . h((string)$d['order_uid']) . '" data-testid="' . $tid . '-source">Paid through ' . brand_name() . ' &rarr;</a>' : '<span class="inline-block mt-0.5 rounded bg-slate-100 text-slate-600 font-semibold px-1.5 py-0.5" data-testid="' . $tid . '-source">Paid directly in PayPal</span>') . '</div></td>';
        $o .= '<td class="px-3 py-3 text-right whitespace-nowrap font-bold text-slate-800">' . h(money((float)$d['amount'], (string)($d['currency'] ?: 'USD'))) . '</td>';
        $o .= '<td class="px-3 py-3">' . cb_result_pill($d['result'], $tid . '-result') . '<div class="text-[10px] text-slate-500 mt-1 max-w-[12rem]" data-testid="' . $tid . '-decision">' . cb_decision_text($d) . '</div></td>';
        $o .= '<td class="px-3 py-3" data-testid="' . $tid . '-files">' . ($d['ev']['list'] ? cb_sent_files_html($cid, $did, $d['ev']['list'], false, $tid) : '<span class="text-[11px] text-slate-400">' . ($d['evidence_json'] === null && (string)$d['evidence_checked'] !== 'unavailable' ? 'Reading from PayPal&hellip;' : 'Nothing sent to PayPal') . '</span>') . '</td></tr>';
    }
    $o .= '</tbody></table></div>';
    return $o . '<div class="px-4 pb-4">' . pager_bar($total, $page, $per, $allowed, strtok($base, '?'), $_GET, 'cbr-pager') . '</div></div>';
}

/* The whole review for all companies ($cid = 0) or one. */
function cb_review_html(int $cid, string $base): string {
    $fCo = $cid ?: (int)($_GET['company'] ?? 0);
    $rows = cb_review_rows($fCo);
    $s = cb_review_stats($rows);
    $prog = ['need' => 0, 'done' => 0]; $last = '';
    foreach ($fCo ? [$fCo] : array_map(fn($c) => (int)$c['id'], pp_dispute_companies()) as $id) { $p = cb_history_progress($id); $prog['need'] += $p['need']; $prog['done'] += $p['done']; }
    $o = '<div class="rounded-2xl border border-slate-200 bg-slate-50 px-5 py-3 mb-6 text-xs text-slate-600 flex flex-wrap items-center justify-between gap-2" data-testid="cbr-intro"><span><b>Every PayPal case in the last 12 months</b> - won, lost, refunded and under review; chargebacks and PayPal claims; whether the customer paid through ' . brand_name() . ' or directly in PayPal. For each case you see the files and written reply you sent PayPal and PayPal&rsquo;s decision. ';
    $o .= $prog['need'] > 0 && $prog['done'] < $prog['need'] ? '<span class="text-amber-700" data-testid="cbr-history-progress">Cases older than 6 months are still being read from PayPal (' . $prog['done'] . ' of ' . $prog['need'] . ' months) - refresh later.</span>' : '<span class="text-emerald-700" data-testid="cbr-history-progress">All 12 months read from PayPal.</span>';
    $o .= '</span>';
    if (!$cid) {
        $co = []; foreach (pp_dispute_companies() as $c) $co[(int)$c['id']] = (string)$c['name'];
        $o .= '<form method="get" class="flex items-center gap-2"><input type="hidden" name="view" value="review"><select name="company" onchange="this.form.submit()" data-testid="cbr-filter-company" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white"><option value="">All companies</option>';
        foreach ($co as $id => $n) $o .= '<option value="' . $id . '"' . ($fCo === $id ? ' selected' : '') . '>' . h($n) . '</option>';
        $o .= '</select></form>';
    }
    $o .= '</div>';
    $o .= cb_review_head_html($s['total'], $cid);
    if (!$cid && !$fCo) $o .= cb_review_companies_html($s['companies'], $base);
    $o .= '<div class="grid grid-cols-1 xl:grid-cols-3 gap-6"><div class="xl:col-span-2">' . cb_review_kinds_html($s['kinds'], $s['total']) . '</div>' . cb_review_side_html($s) . '</div>';
    return $o . cb_review_cases_html($rows, !$cid && !$fCo, $base . ($fCo && !$cid ? '&company=' . $fCo : ''), $cid ? 0 : $fCo);
}

function admin_cb_review_page(): void {
    layout_head('Chargebacks - 1-year review'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    echo '<div class="flex items-center justify-between gap-3 flex-wrap mb-6"><div><h1 class="text-2xl font-extrabold text-slate-800" data-testid="page-heading">Chargebacks</h1><p class="text-sm text-slate-500">12-month review: results per company and the documents that win</p></div>';
    echo '<form method="post" action="/admin/chargebacks/sync">' . csrf_field() . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? '/admin/chargebacks?view=review') . '"><button class="text-xs font-bold text-white bg-slate-900 hover:bg-slate-700 rounded-full px-4 py-2.5 shadow-sm" data-testid="cbr-check-paypal">&#8635; Check PayPal now</button></form></div>';
    echo cba_view_switch('review');
    echo cb_review_html(0, '/admin/chargebacks?view=review');
    echo '</main>'; layout_foot();
}

/* Open one file we sent PayPal (fetched from PayPal the first time, then from our copy). */
function admin_cb_doc(int $cid, string $did, int $i, int $j): void {
    $company = company_by_id($cid);
    $row = $company ? pp_dispute_row($cid, $did) : null;
    if (!$row) { http_response_code(404); echo 'Case not found'; return; }
    @set_time_limit(60);
    $r = cb_doc_fetch($company, $row, $i, $j);
    if (!$r['ok']) { http_response_code(!empty($r['missing']) ? 404 : 424); layout_head('File not available'); echo '<main class="max-w-xl mx-auto px-4 py-16 text-center"><h1 class="text-xl font-bold text-slate-800 mb-2">File not available</h1><p class="text-sm text-slate-500" data-testid="cbdoc-error">' . h($r['error']) . '</p></main>'; layout_foot(); return; }
    $inline = preg_match('#^(application/pdf|image/|text/plain)#', $r['mime']) && empty($_GET['dl']);
    header('Content-Type: ' . $r['mime']);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $r['name']) . '"');
    header('Content-Length: ' . filesize($r['path']));
    header('X-Content-Type-Options: nosniff');
    readfile($r['path']);
    exit;
}
