<?php
declare(strict_types=1);

/* Admin > company > "PayPal Direct Customers": people who paid the company's PayPal account directly
 * (not through FARE PAY). Separate from every revenue figure; documents per payment. */

function ppd_ago(string $iso): string {
    $t = strtotime($iso); if (!$t) return 'never';
    $d = time() - $t;
    return $d < 90 ? 'just now' : ($d < 5400 ? round($d / 60) . ' min ago' : ($d < 129600 ? round($d / 3600) . ' h ago' : date('M j, g:i A', $t)));
}
function ppd_status_pill(string $s, string $tid): string {
    [$l, $fg, $bg] = ppd_status_meta($s);
    return '<span class="inline-block text-[11px] font-bold rounded-full px-2 py-0.5 whitespace-nowrap" style="color:' . $fg . ';background:' . $bg . '" data-testid="' . h($tid) . '">' . h($l) . '</span>';
}
function ppd_doc_chips(int $cid, array $r, string $tidp): string {
    if (!ppd_documentable($r)) return '<span class="text-[11px] text-slate-400">' . ((string)$r['status'] === 'pending' ? 'Created automatically once PayPal completes it' : '-') . '</span>';
    $docs = ppd_docs($r);
    $o = '<div class="flex flex-wrap gap-1">';
    foreach (ppd_doc_types($r) as $t) {
        $has = isset($docs[$t]);
        $o .= '<a href="/admin/company/' . $cid . '/direct/' . h((string)$r['uid']) . '/doc/' . $t . '" target="_blank" class="text-[10px] font-semibold rounded-md px-1.5 py-0.5 ' . ($has ? 'bg-slate-100 text-slate-600' : 'bg-white text-slate-400 border border-dashed border-slate-200') . ' hover:bg-brand-50 hover:text-brand-700 whitespace-nowrap" title="' . h(PPD_DOC_TYPES[$t] . ($has ? ' ' . $docs[$t][0] : ' - being created automatically')) . '" data-testid="' . h($tidp) . '-' . $t . '">' . h(PPD_DOC_TYPES[$t]) . '</a>';
    }
    return $o . '</div>' . (!empty($r['docs_error']) ? '<span class="block text-[10px] text-rose-600 mt-1">Last build failed - retried automatically</span>' : (empty($r['docs_at']) ? '<span class="block text-[10px] text-slate-400 mt-1" data-testid="' . h($tidp) . '-creating">Creating automatically&hellip;</span>' : ''));
}
function ppd_filters(): array {
    $g = fn($k) => trim((string)($_GET[$k] ?? ''));
    $f = ['from' => $g('from'), 'to' => $g('to'), 'q' => $g('q'), 'status' => $g('status'), 'hidden' => $g('hidden') === '1' ? '1' : ''];
    foreach (['from', 'to'] as $k) if ($f[$k] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f[$k])) $f[$k] = '';
    return $f;
}

function admin_ppd_page(array $company): void {
    $cid = (int)$company['id'];
    $ppOn = paypal_configured($cid);
    $synced = (string)setting_get($cid, 'ppd_synced_at', '');
    if ($ppOn && ($synced === '' || strtotime($synced) < time() - 600 || ppd_pending_docs($cid) > 0)) ppd_kick($cid);
    $newN = ppd_new_count($cid);
    $f = ppd_filters();
    $w = ['company_id=?']; $p = [$cid];
    $w[] = $f['hidden'] === '1' ? 'hidden=1' : 'hidden=0';
    if ($f['from'] !== '') { $w[] = 'paid_at >= ?'; $p[] = $f['from'] . 'T00:00:00'; }
    if ($f['to'] !== '') { $w[] = 'paid_at <= ?'; $p[] = $f['to'] . 'T23:59:59+99'; }
    if ($f['q'] !== '') { $w[] = '(LOWER(payer_name) LIKE ? OR LOWER(payer_email) LIKE ? OR txn_id LIKE ? OR LOWER(subject) LIKE ?)'; $q = '%' . strtolower($f['q']) . '%'; array_push($p, $q, $q, '%' . strtoupper($f['q']) . '%', $q); }
    if (in_array($f['status'], ['completed', 'pending', 'partially_refunded', 'refunded', 'disputed', 'reversed', 'denied'], true)) { $w[] = 'status=?'; $p[] = $f['status']; }
    $st = db()->prepare('SELECT * FROM pp_direct WHERE ' . implode(' AND ', $w) . ' ORDER BY paid_at DESC'); $st->execute($p);
    $rows = $st->fetchAll();
    $all = db()->prepare('SELECT COUNT(*) n, COUNT(DISTINCT CASE WHEN payer_email <> \'\' THEN LOWER(payer_email) ELSE \'n:\' || LOWER(payer_name) END) c, SUM(CASE WHEN docs_at IS NOT NULL AND docs_stale=0 THEN 1 ELSE 0 END) d FROM pp_direct WHERE company_id=? AND hidden=0'); $all->execute([$cid]); $tot = $all->fetch();
    $byCur = db()->prepare("SELECT currency, SUM(amount - COALESCE(refunded_amount,0)) s FROM pp_direct WHERE company_id=? AND hidden=0 AND status NOT IN ('pending','denied','reversed') GROUP BY currency"); $byCur->execute([$cid]);
    $sums = implode(' + ', array_map(fn($r) => money((float)$r['s'], (string)$r['currency']), $byCur->fetchAll())) ?: money(0);
    [$per, $page, $allowed] = pager_params(25);
    $total = count($rows); $rows = array_slice($rows, ($page - 1) * $per, $per);

    layout_head($company['name'] . ' - PayPal Direct Customers'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'direct');
    echo '<div class="rounded-2xl border border-sky-200 bg-sky-50 px-5 py-4 mb-6 flex flex-wrap items-center justify-between gap-3" data-testid="ppd-intro">';
    echo '<div class="text-sm text-sky-900"><b>Customers who paid ' . h((string)$company['name']) . ' directly in PayPal</b> - PayPal invoices, PayPal.me, Virtual Terminal, other websites - not through ' . brand_name() . '. Read from PayPal\'s own records since ' . h(date('F j, Y', strtotime(PPD_SINCE))) . '. <b>Not counted in revenue, totals, reports or the dashboard.</b></div>';
    echo '<div class="flex items-center gap-3"><span class="text-xs text-sky-800" data-testid="ppd-synced-at">' . ($ppOn ? 'Last read from PayPal: <b>' . h(ppd_ago($synced)) . '</b>' : 'PayPal is not set up for this company') . '</span>';
    if ($ppOn) echo '<form method="post" action="/admin/company/' . $cid . '/direct/sync">' . csrf_field() . '<button type="submit" data-testid="ppd-sync-btn" class="text-xs font-bold text-white bg-brand-600 hover:bg-brand-700 rounded-lg px-3 py-2 shadow-sm">&#8635; Sync with PayPal</button></form>';
    echo '</div></div>';
    if ($newN > 0) echo '<div class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-3 mb-6 flex flex-wrap items-center justify-between gap-3" data-testid="ppd-new-banner"><span class="inline-flex items-center gap-2 text-sm font-bold text-rose-700"><span class="inline-flex items-center justify-center h-7 w-7 rounded-full bg-rose-600 text-white">' . PPD_BELL_SVG . '</span><span data-testid="ppd-new-count">' . $newN . ' new customer' . ($newN === 1 ? '' : 's') . ' paid directly in PayPal</span><span class="font-normal text-rose-600">- marked NEW below until you open them</span></span>'
        . '<form method="post" action="/admin/company/' . $cid . '/direct/seen">' . csrf_field() . '<button type="submit" data-testid="ppd-mark-seen-btn" class="text-xs font-semibold text-rose-700 border border-rose-200 bg-white hover:bg-rose-100 rounded-lg px-3 py-1.5">Mark all as seen</button></form></div>';
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">';
    echo stat_card('Direct payments', (string)(int)$tot['n'], 'brand');
    echo stat_card('Direct customers', (string)(int)$tot['c'], 'brand');
    echo stat_card('Received directly (not in revenue)', $sums, 'emerald');
    echo stat_card('Document sets built', (int)$tot['d'] . ' / ' . (int)$tot['n'], 'amber');
    echo '</div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">';
    echo '<div class="px-5 py-4 border-b border-slate-100"><h3 class="font-bold text-slate-800">PayPal Direct Customers</h3><p class="text-xs text-slate-400" data-testid="ppd-count">' . $total . ' matching payment(s) &middot; invoice, receipt, proof of supplier, transaction info, proof of fulfillment, service completion record and dispute shield - created automatically for every payment</p></div>';
    $in = 'w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500';
    $lab = 'block text-[11px] font-semibold text-slate-400 uppercase mb-1';
    echo '<form method="get" class="px-5 py-3 bg-slate-50/70 border-b border-slate-100 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2 items-end" data-testid="ppd-filter-form">';
    echo '<div><label class="' . $lab . '">From</label><input type="date" name="from" value="' . h($f['from']) . '" data-testid="ppd-filter-from" class="' . $in . '"></div>';
    echo '<div><label class="' . $lab . '">To</label><input type="date" name="to" value="' . h($f['to']) . '" data-testid="ppd-filter-to" class="' . $in . '"></div>';
    echo '<div class="lg:col-span-2"><label class="' . $lab . '">Name, e-mail, PayPal ID or item</label><input type="text" name="q" value="' . h($f['q']) . '" placeholder="Any" data-testid="ppd-filter-q" class="' . $in . '"></div>';
    echo '<div><label class="' . $lab . '">Status</label><select name="status" data-testid="ppd-filter-status" class="' . $in . ' bg-white"><option value="">All</option>';
    foreach (['completed', 'pending', 'partially_refunded', 'refunded', 'disputed', 'reversed', 'denied'] as $s) echo '<option value="' . $s . '"' . ($f['status'] === $s ? ' selected' : '') . '>' . h(ppd_status_meta($s)[0]) . '</option>';
    echo '</select></div>';
    echo '<div class="flex gap-2"><button data-pl-search data-testid="ppd-filter-apply" class="flex-1 rounded-lg bg-brand-500 text-white text-xs font-bold px-3 py-2 hover:bg-brand-600">Apply</button><a href="/admin/company/' . $cid . '/direct" data-testid="ppd-filter-clear" class="rounded-lg border border-slate-200 text-slate-500 text-xs font-semibold px-3 py-2 hover:bg-slate-100">Clear</a></div>';
    echo '<div style="grid-column:1/-1" class="flex flex-wrap items-center justify-between gap-2">' . date_range_presets_html('ppd') . '<label class="text-[11px] text-slate-500 inline-flex items-center gap-1"><input type="checkbox" name="hidden" value="1" onchange="this.form.submit()"' . ($f['hidden'] === '1' ? ' checked' : '') . ' data-testid="ppd-filter-hidden"> Show hidden (not customers)</label></div>';
    echo '</form>';

    echo '<div data-live-region data-testid="ppd-results"><div class="overflow-x-auto"><table class="w-full text-sm" data-testid="ppd-table"><thead><tr class="text-left text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-100">';
    foreach (['Date', 'Customer', 'Paid for', 'Amount', 'Status', 'Documents', ''] as $hd) echo '<th class="px-4 py-2.5 font-semibold">' . $hd . '</th>';
    echo '</tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="7" class="px-4 py-10 text-center text-sm text-slate-400" data-testid="ppd-empty">' . ($ppOn ? ($synced === '' ? 'Reading this company\'s PayPal history - refresh in a minute.' : 'No direct PayPal payments match.') : 'Set up PayPal for this company to see its direct customers.') . '</td></tr>';
    $cpm = db()->prepare('SELECT LOWER(customer_email) e, prefix_id FROM customer_prefixes WHERE company_id=?'); $cpm->execute([$cid]);
    $cpMap = array_column($cpm->fetchAll(), 'prefix_id', 'e'); $pfxAll = all_prefixes();
    foreach ($rows as $r) {
        $u = h((string)$r['uid']); $url = '/admin/company/' . $cid . '/direct/' . $u;
        $items = json_decode((string)(($r['items_json'] ?? '') ?: ($r['items_pp'] ?? '')), true) ?: [];
        $what = trim((string)$r['subject']) ?: (string)($items[0]['name'] ?? '');
        $att = ppd_portal_attempts($r);
        $isNew = (int)($r['is_new'] ?? 0) === 1;
        echo '<tr class="border-b border-slate-50 align-top ' . ($isNew ? 'bg-rose-50/60 hover:bg-rose-50' : 'hover:bg-slate-50/60') . '" data-testid="ppd-row-' . $u . '">';
        echo '<td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap">' . h(date('M j, Y', strtotime((string)$r['paid_at']))) . '<div class="text-[11px] text-slate-400">' . h(date('g:i A', strtotime((string)$r['paid_at']))) . ' UTC</div></td>';
        echo '<td class="px-4 py-3"><a href="' . $url . '" class="font-semibold text-slate-800 hover:text-brand-600" data-testid="ppd-name-' . $u . '">' . h((string)$r['payer_name'] ?: 'PayPal customer') . '</a>' . ($isNew ? ' <span class="inline-flex items-center gap-0.5 align-middle rounded-full bg-rose-600 text-white text-[10px] font-bold px-1.5 py-0.5" data-testid="ppd-new-' . $u . '">' . PPD_BELL_SVG . 'NEW</span>' : '') . '<div class="text-xs text-slate-400">' . implode(' &middot; ', array_filter([(string)$r['payer_email'] !== '' ? h((string)$r['payer_email']) : '<i>no e-mail from PayPal</i>', h((string)$r['payer_country'])])) . '</div>'
            . ($att ? '<span class="inline-block mt-1 text-[10px] font-bold rounded-full px-1.5 py-0.5 bg-amber-100 text-amber-800" data-testid="ppd-tried-' . $u . '" title="Same person tried to pay on ' . brand_name() . ' in the week before">Tried on portal &times;' . count($att) . '</span>' : '')
            . (trim((string)$r['payer_email']) !== '' && $pfxAll && !in_array((string)$r['status'], ['pending', 'denied'], true) ? '<div class="mt-1" data-testid="ppd-prefix-' . $u . '" title="Prefix (staff user) this customer belongs to - counted in the Prefix report">' . prefix_selector($cid, (string)$r['payer_email'], (int)($cpMap[strtolower((string)$r['payer_email'])] ?? 0) ?: null, $pfxAll, $_SERVER['REQUEST_URI'] ?? '/admin/company/' . $cid . '/direct') . '</div>' : '') . '</td>';
        echo '<td class="px-4 py-3 text-xs text-slate-600">' . h(mb_strimwidth($what !== '' ? $what : '-', 0, 60, '...')) . '<div class="text-[11px] text-slate-400">' . h(ppd_type_label((string)$r['event_code'])) . '</div></td>';
        echo '<td class="px-4 py-3 whitespace-nowrap"><b data-testid="ppd-amount-' . $u . '">' . h(money((float)$r['amount'], (string)$r['currency'])) . '</b>' . ((float)$r['fee'] > 0 ? '<div class="text-[11px] text-slate-400">fee ' . h(money((float)$r['fee'], (string)$r['currency'])) . '</div>' : '') . '</td>';
        echo '<td class="px-4 py-3">' . ppd_status_pill((string)$r['status'], 'ppd-status-' . (string)$r['uid']) . '</td>';
        echo '<td class="px-4 py-3" style="max-width:260px">' . ppd_doc_chips($cid, $r, 'ppd-doc-' . (string)$r['uid']) . '</td>';
        echo '<td class="px-4 py-3 text-right"><a href="' . $url . '" class="text-xs font-semibold text-brand-600 hover:underline whitespace-nowrap" data-testid="ppd-open-' . $u . '">Details &rarr;</a></td></tr>';
    }
    echo '</tbody></table></div>';
    echo pager_bar($total, $page, $per, $allowed, '/admin/company/' . $cid . '/direct', $_GET, 'ppd-pager');
    echo '</div></div></main>'; layout_foot();
}

function admin_ppd_detail(array $company, string $uid): void {
    $cid = (int)$company['id'];
    $r = ppd_row($cid, $uid);
    if (!$r) { flash_set('error', 'That PayPal payment was not found.'); redirect('/admin/company/' . $cid . '/direct'); }
    if ((int)($r['is_new'] ?? 0) === 1) db()->prepare('UPDATE pp_direct SET is_new=0 WHERE id=?')->execute([(int)$r['id']]);
    if (ppd_documentable($r) && (empty($r['docs_at']) || (int)$r['docs_stale'] === 1)) ppd_kick($cid);
    $addr = json_decode((string)$r['address_json'], true) ?: [];
    $home = trim(implode(', ', array_filter([trim(($addr['address1'] ?? '') . ' ' . ($addr['address2'] ?? '')), $addr['city'] ?? '', trim(($addr['state'] ?? '') . ' ' . ($addr['zip'] ?? '')), $addr['country'] ?? ''])), ', ');
    $items = json_decode((string)(($r['items_json'] ?? '') ?: ($r['items_pp'] ?? '')), true) ?: [];
    $kv = fn($k, $v, $tid = '') => trim((string)$v) === '' ? '' : '<div class="flex justify-between gap-4 py-1.5 border-b border-slate-50 text-sm"><span class="text-slate-400">' . h($k) . '</span><span class="font-semibold text-slate-700 text-right"' . ($tid !== '' ? ' data-testid="' . $tid . '"' : '') . '>' . h($v) . '</span></div>';
    $card = fn($title, $body, $tid) => '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5" data-testid="' . $tid . '"><h3 class="font-bold text-slate-800 mb-2">' . $title . '</h3>' . $body . '</div>';
    $base = '/admin/company/' . $cid . '/direct/' . h($uid);

    layout_head('PayPal direct - ' . ((string)$r['payer_name'] ?: (string)$r['payer_email'])); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'direct');
    echo '<a href="/admin/company/' . $cid . '/direct" class="text-xs font-semibold text-slate-400 hover:text-slate-600" data-testid="ppd-back">&larr; All PayPal direct customers</a>';
    echo '<div class="mt-3 mb-5 flex flex-wrap items-center gap-3"><h2 class="text-2xl font-extrabold text-slate-800" data-testid="ppd-detail-name">' . h((string)$r['payer_name'] ?: 'PayPal customer') . '</h2>' . ppd_status_pill((string)$r['status'], 'ppd-detail-status')
        . '<span class="text-xl font-bold text-slate-700" data-testid="ppd-detail-amount">' . h(money((float)$r['amount'], (string)$r['currency'])) . '</span><span class="text-[11px] font-bold rounded-full px-2 py-0.5 bg-sky-100 text-sky-800">Paid directly in PayPal &middot; not in revenue</span>' . ((int)$r['hidden'] === 1 ? '<span class="text-[11px] font-bold rounded-full px-2 py-0.5 bg-slate-200 text-slate-600">Hidden</span>' : '') . '</div>';
    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-6"><div class="lg:col-span-2 space-y-6">';
    $v = ppd_account_label($r);
    $ac = $r['address_confirmed'] === null || (ppd_is_card($r) && (int)($r['payer_verified'] ?? 0) !== 1) ? '' : ((int)$r['address_confirmed'] === 1 ? 'Confirmed' : 'Not confirmed');
    echo $card('Payment (from PayPal)', $kv('PayPal transaction ID', (string)$r['txn_id'], 'ppd-detail-txn') . $kv('Type', ppd_type_label((string)$r['event_code']) . ' (' . $r['event_code'] . ')') . $kv('Paid on', date('F j, Y g:i A', strtotime((string)$r['paid_at'])) . ' UTC')
        . $kv('Amount', money((float)$r['amount'], (string)$r['currency'])) . $kv('PayPal fee', (float)$r['fee'] > 0 ? money((float)$r['fee'], (string)$r['currency']) : '') . $kv('Net received', money((float)$r['amount'] - (float)$r['fee'], (string)$r['currency']))
        . $kv('Refunded', (float)$r['refunded_amount'] > 0 ? money((float)$r['refunded_amount'], (string)$r['currency']) : '') . $kv('PayPal invoice ID', (string)$r['invoice_ref']) . $kv('Seller protection', ppd_protection_label((string)$r['protection']))
        . $kv('Paid with', ppd_instrument_label($r)), 'ppd-detail-payment');
    echo $card('Customer', $kv('Name', (string)$r['payer_name']) . $kv('E-mail', (string)$r['payer_email'], 'ppd-detail-email') . $kv('Phone', (string)$r['phone']) . $kv('Address', $home) . $kv('Ship-to name', ppd_clean_name((string)($addr['ship_name'] ?? '')))
        . $kv('Account', $v) . $kv('Address status', $ac) . $kv('Country', (string)$r['payer_country'] !== '' ? ppd_country_name((string)$r['payer_country']) : '') . $kv('PayPal account ID', (string)$r['payer_id']), 'ppd-detail-customer');
    $it = ''; foreach ($items as $i) $it .= '<div class="flex justify-between gap-4 py-1.5 border-b border-slate-50 text-sm"><span class="text-slate-700">' . h((string)$i['name']) . (!empty($i['description']) ? '<span class="block text-xs text-slate-400">' . h((string)$i['description']) . '</span>' : '') . '</span><span class="font-semibold">' . h(money((float)$i['amount'], (string)$r['currency'])) . '</span></div>';
    echo $card('What was paid for', ($it ?: '<p class="text-sm text-slate-400">PayPal sent no item details' . (trim((string)$r['subject']) !== '' ? ' - subject: ' . h((string)$r['subject']) : '') . '.</p>') . ((string)$r['note'] !== '' ? '<p class="mt-2 text-xs text-slate-500">Note from the buyer: ' . h((string)$r['note']) . '</p>' : ''), 'ppd-detail-items');
    $att = ppd_portal_attempts($r);
    if ($att) {
        $a = ''; foreach ($att as $o) $a .= '<a href="/admin/company/' . $cid . '/txn/' . h((string)$o['uid']) . '" class="flex justify-between gap-4 py-1.5 border-b border-slate-50 text-sm hover:text-brand-600"><span>' . h(date('M j, Y g:i A', strtotime((string)$o['created_at']))) . '</span><span>' . h(money((float)$o['amount'], (string)$o['currency'])) . ' &middot; ' . h(ucfirst((string)$o['status'])) . '</span></a>';
        echo $card('Tried on ' . brand_name() . ' first', '<p class="text-xs text-slate-400 mb-2">Same e-mail or name, in the 7 days before this PayPal payment.</p>' . $a, 'ppd-detail-attempts');
    }
    echo '</div><div class="space-y-6">';
    $docs = ppd_docs($r);
    $dl = '';
    if (ppd_documentable($r)) foreach (ppd_doc_types($r) as $t) $dl .= '<div class="flex items-center justify-between gap-2 py-1.5 border-b border-slate-50 text-sm"><a href="' . $base . '/doc/' . $t . '" target="_blank" class="font-semibold text-slate-700 hover:text-brand-600" data-testid="ppd-detail-doc-' . $t . '">' . h(PPD_DOC_TYPES[$t]) . '</a><span class="flex items-center gap-2 text-xs text-slate-400">' . h(isset($docs[$t]) ? $docs[$t][0] : 'creating...') . '<a href="' . $base . '/doc/' . $t . '?dl=1" class="hover:text-brand-600" title="Download" data-testid="ppd-detail-dl-' . $t . '">&#8681;</a></span></div>';
    if ($dl === '') $dl = '<p class="text-sm ' . (!empty($r['docs_error']) ? 'text-rose-600' : 'text-slate-400') . '" data-testid="ppd-detail-docs-pending">' . (!ppd_documentable($r) ? ((string)$r['status'] === 'pending' ? 'Created once PayPal completes this payment.' : 'Not created for this payment.') : (!empty($r['docs_error']) ? 'Could not create the documents: ' . h((string)$r['docs_error']) : 'Being created automatically - ready in a few minutes.')) . '</p>';
    $rb = ppd_documentable($r) && $docs ? '<form method="post" action="' . $base . '/docs" class="mt-3">' . csrf_field() . '<button type="submit" data-testid="ppd-rebuild-btn" class="w-full rounded-xl border border-slate-200 text-slate-600 text-sm font-semibold px-4 py-2 hover:bg-slate-50">&#8635; Rebuild documents</button></form>' : '';
    if (ppd_documentable($r) && !$docs && empty($r['docs_error'])) $dl = '<p class="text-sm text-slate-500 mb-2" data-testid="ppd-detail-docs-auto">All documents are created automatically - ready in a few minutes.</p>' . $dl;
    echo $card('Documents', $dl . $rb, 'ppd-detail-docs');
    $ce = trim((string)($company['email'] ?? ''));
    $send = '<form method="post" action="' . $base . '/send" data-testid="ppd-send-form">' . csrf_field()
        . '<div class="text-sm py-1" data-testid="ppd-send-company">Company mailbox <b class="block text-xs break-words">' . h($ce ?: 'not set') . '</b><span class="block text-xs text-slate-400">a copy of all documents - the customer is never e-mailed</span></div>'
        . '<button type="submit" data-testid="ppd-send-btn" class="mt-2 w-full rounded-xl bg-slate-800 text-white text-sm font-semibold px-4 py-2.5 hover:bg-slate-700"' . (ppd_documentable($r) && filter_var($ce, FILTER_VALIDATE_EMAIL) ? '' : ' disabled style="opacity:.5"') . '>&#128228; Send to company mailbox</button>'
        . ((string)($r['sent_at'] ?? '') !== '' ? '<p class="mt-2 text-xs text-slate-400" data-testid="ppd-sent-info">Last sent ' . h(ppd_ago((string)$r['sent_at'])) . ' to ' . h((string)$r['sent_to']) . '</p>' : '<p class="mt-2 text-xs text-slate-400">Nothing is e-mailed until you press Send.</p>') . '</form>';
    echo $card('Send documents', $send, 'ppd-detail-send');
    echo $card('Not a customer?', '<p class="text-xs text-slate-400 mb-2">Hide transfers that are not sales (e.g. money moved between your own accounts). Hidden payments stay out of this list.</p><form method="post" action="' . $base . '/hide">' . csrf_field() . '<button type="submit" data-testid="ppd-hide-btn" class="w-full rounded-xl border border-slate-200 text-slate-600 text-sm font-semibold px-4 py-2 hover:bg-slate-50">' . ((int)$r['hidden'] === 1 ? 'Show in the list again' : 'Hide from the list') . '</button></form>', 'ppd-detail-hide');
    echo '</div></div></main>'; layout_foot();
}

function admin_ppd_sync(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    try { $r = ppd_sync($cid, true, 25); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
    if (empty($r['ok'])) flash_set('error', 'PayPal did not answer: ' . (string)($r['error'] ?? 'unknown error') . '. Try again in a minute.');
    else flash_set('success', 'Read from PayPal: ' . (int)$r['new'] . ' new direct payment(s)' . ((int)$r['updated'] + (int)$r['adjusted'] > 0 ? ', ' . ((int)$r['updated'] + (int)$r['adjusted']) . ' updated' : '') . ' - ' . (int)$r['portal'] . ' ' . brand_name() . ' sale(s) left out.' . (!empty($r['more']) ? ' Older months continue in the background.' : '') . ' Documents are created in the background.');
    ppd_kick($cid);
    redirect('/admin/company/' . $cid . '/direct');
}

function admin_ppd_seen(array $company): void {
    csrf_check();
    db()->prepare('UPDATE pp_direct SET is_new=0 WHERE company_id=? AND is_new=1')->execute([(int)$company['id']]);
    flash_set('success', 'All new PayPal direct customers marked as seen.');
    redirect('/admin/company/' . (int)$company['id'] . '/direct');
}

function admin_ppd_action(array $company, string $uid, string $act): void {
    csrf_check();
    $cid = (int)$company['id'];
    $r = ppd_row($cid, $uid);
    $back = '/admin/company/' . $cid . '/direct/' . rawurlencode($uid);
    if (!$r) { flash_set('error', 'That PayPal payment was not found.'); redirect('/admin/company/' . $cid . '/direct'); }
    if ($act === 'hide') {
        db()->prepare('UPDATE pp_direct SET hidden=? WHERE id=?')->execute([(int)$r['hidden'] === 1 ? 0 : 1, (int)$r['id']]);
        flash_set('success', (int)$r['hidden'] === 1 ? 'Shown in the list again.' : 'Hidden from the list.');
        redirect($back);
    }
    if ($act === 'docs') {
        if (!ppd_documentable($r)) { flash_set('error', 'Documents are created for completed payments only.'); redirect($back); }
        if (!empty($r['docs_at'])) { db()->prepare('UPDATE pp_direct SET docs_stale=1 WHERE id=?')->execute([(int)$r['id']]); $r['docs_stale'] = 1; }
        @set_time_limit(180);
        $res = ppd_docs_build($company, ppd_row($cid, $uid));
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'All documents are ready.' : 'Could not create the documents: ' . $res['error']);
        redirect($back);
    }
    if (ppd_documentable($r)) { @set_time_limit(180); ppd_docs_ensure($company, $r); $r = ppd_row($cid, $uid); }
    $res = ppd_send($company, $r);
    flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Documents sent to ' . implode(' and ', $res['sent']) . '.' : $res['error']);
    redirect($back);
}

function admin_ppd_doc(array $company, string $uid, string $type): void {
    $cid = (int)$company['id'];
    $r = ppd_row($cid, $uid);
    if (!$r || !in_array($type, ppd_doc_types($r), true) || !ppd_documentable($r)) { http_response_code(404); echo 'Document not found'; return; }
    @set_time_limit(180);
    $docs = ppd_docs_ensure($company, $r);
    if (!isset($docs[$type])) { http_response_code(500); echo 'Could not create the document: ' . h((string)(ppd_row($cid, $uid)['docs_error'] ?? 'unknown error')); return; }
    [$no, $path] = $docs[$type];
    if (!is_file($path)) {
        $alt = docs_dir() . '/' . basename($path);
        if (is_file($alt)) $path = $alt;
        elseif (ppd_docs_build($company, $r)['ok']) $path = ppd_docs(ppd_row($cid, $uid))[$type][1] ?? '';
    }
    if ($path === '' || !is_file($path)) { http_response_code(500); echo 'Could not open the document'; return; }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $no . '.pdf"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
