<?php
declare(strict_types=1);

/* Chargeback alert protection UI: per-company setup + validation, and the alert / auto-refund
 * list shown on the company Chargebacks tab and on the all-companies Chargebacks page. */

function cba_provider_badge(string $p): string {
    if ($p === '') return '<span class="text-[11px] text-slate-400">&mdash;</span>';
    $cls = $p === 'cb911' ? 'bg-indigo-50 text-indigo-700 ring-indigo-200' : 'bg-teal-50 text-teal-700 ring-teal-200';
    return '<span class="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full ring-1 whitespace-nowrap ' . $cls . '" data-testid="cba-provider-badge">&#128737;&#65039; ' . h(cba_provider_name($p)) . '</span>';
}

function cba_kind_badge(array $r): string {
    $k = (string)$r['kind'];
    $cls = ['refund' => 'bg-emerald-50 text-emerald-700 ring-emerald-200', 'alert' => 'bg-amber-50 text-amber-800 ring-amber-200'][$k] ?? 'bg-slate-100 text-slate-600 ring-slate-200';
    return '<span class="inline-flex items-center text-[11px] font-bold px-2 py-0.5 rounded-full ring-1 whitespace-nowrap ' . $cls . '" data-testid="cba-kind-' . (int)$r['id'] . '">' . h(CBA_KINDS[$k] ?? $k) . '</span>';
}

function cba_row_html(array $r, bool $showCompany, string $back): string {
    $id = (int)$r['id'];
    $cid = (int)$r['company_id'];
    $new = empty($r['seen_at']);
    $when = (string)($r['received_at'] ?: $r['created_at']);
    $cur = (string)($r['currency'] ?: 'USD');
    $refunded = $r['kind'] === 'alert' ? null : (float)($r['refund_amount'] ?? $r['amount']);
    $form = '<form method="post" action="/admin/cba/' . $id . '/update" class="inline-flex items-center gap-1">' . csrf_field() . '<input type="hidden" name="back" value="' . h($back) . '">';
    $o = '<tr id="cba-' . $id . '" class="border-t border-slate-100 align-top ' . ($new ? 'bg-amber-50/50' : 'hover:bg-slate-50/70') . '" data-testid="cba-row-' . $id . '">';
    $o .= '<td class="px-4 py-3 whitespace-nowrap"><div class="font-semibold text-slate-700">' . h(cb_date($when) ?: '-') . '</div><div class="text-[10px] text-slate-400">' . h(cb_date($when, 'H:i')) . '</div>' . ($new ? '<span class="inline-block mt-1 text-[9px] font-extrabold px-1.5 py-0.5 rounded bg-amber-500 text-white" data-testid="cba-new-' . $id . '">NEW</span>' : '') . '</td>';
    if ($showCompany) $o .= '<td class="px-3 py-3 min-w-[8rem]"><a href="/admin/company/' . $cid . '/chargebacks?view=respond#cba-' . $id . '" class="font-bold text-slate-800 hover:text-brand-600 text-xs uppercase tracking-wide" data-testid="cba-company-' . $id . '">' . h((string)$r['company_name']) . '</a></td>';
    $prov = cba_provider_badge((string)$r['provider']);
    $o .= '<td class="px-3 py-3">' . $prov . ((string)$r['alert_type'] !== '' ? '<div class="text-[10px] text-slate-500 mt-1 font-semibold" data-testid="cba-type-' . $id . '">' . h((string)$r['alert_type']) . '</div>' : '') . '</td>';
    $who = trim((string)$r['customer']);
    $o .= '<td class="px-3 py-3"><div class="font-semibold text-slate-800 max-w-[11rem] break-words">' . h($who !== '' ? $who : ((string)$r['customer_email'] !== '' ? (string)$r['customer_email'] : 'Unknown customer')) . '</div>'
        . ($who !== '' && (string)$r['customer_email'] !== '' ? '<div class="text-[11px] text-slate-400 max-w-[11rem] break-words">' . h((string)$r['customer_email']) . '</div>' : '')
        . ((string)$r['card_last4'] !== '' ? '<div class="text-[10px] text-slate-400">card &bull;&bull;&bull;&bull; ' . h((string)$r['card_last4']) . '</div>' : '') . '</td>';
    $o .= '<td class="px-3 py-3 text-right whitespace-nowrap"><div class="font-bold text-slate-700" data-testid="cba-amount-' . $id . '">' . h(money((float)$r['amount'], $cur)) . '</div>'
        . '<div class="text-[11px] font-bold ' . ($refunded !== null ? 'text-rose-600' : 'text-slate-400') . '" data-testid="cba-refunded-' . $id . '">' . ($refunded !== null ? '&minus;' . h(money($refunded, $cur)) . ' refunded' : 'not refunded') . '</div>'
        . '<div class="text-[10px] text-slate-500 font-semibold mt-0.5" data-testid="cba-gateway-' . $id . '">' . h((string)$r['gateway'] !== '' ? gateway_display_label((string)$r['gateway']) : '-') . '</div>'
        . ((string)$r['refund_txn'] !== '' ? '<div class="text-[10px] text-slate-400 font-mono max-w-[9rem] break-words ml-auto" title="Refund ' . h((string)$r['refund_txn']) . '">' . h((string)$r['refund_txn']) . '</div>' : '') . '</td>';
    $o .= '<td class="px-3 py-3 whitespace-nowrap">' . $form . '<span class="text-slate-400 text-xs">$</span><input name="fee" type="number" step="0.01" min="0" value="' . ($r['fee'] !== null ? h(number_format((float)$r['fee'], 2, '.', '')) : '') . '" placeholder="0.00" data-testid="cba-fee-input-' . $id . '" class="w-16 rounded-md border border-slate-200 px-1.5 py-1 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-brand-500">'
        . '<button class="text-[10px] font-bold text-brand-600 hover:text-brand-800 px-1" data-testid="cba-fee-save-' . $id . '">Save</button></form></td>';
    $o .= '<td class="px-4 py-3 w-[13rem]">' . cba_kind_badge($r) . '<div class="text-[10px] text-slate-400 mt-1 break-words" data-testid="cba-match-' . $id . '">' . h((string)$r['match_note']) . '</div><div class="mt-1.5 flex flex-wrap items-start gap-x-3 gap-y-1">';
    if ((string)$r['order_uid'] !== '') $o .= '<a href="/admin/company/' . $cid . '/txn/' . h((string)$r['order_uid']) . '" class="text-[11px] font-bold text-brand-600 hover:text-brand-800 whitespace-nowrap" data-testid="cba-open-' . $id . '">Open sale &rarr;</a>';
    if ((string)$r['detail'] !== '') $o .= '<details class="cba-mail"><summary class="text-[11px] font-semibold text-slate-500 cursor-pointer hover:text-slate-800 whitespace-nowrap" data-testid="cba-email-toggle-' . $id . '">Alert e-mail</summary><div class="mt-1.5 w-[12rem] max-h-60 overflow-y-auto whitespace-pre-line break-words text-[11px] text-slate-600 bg-slate-50 rounded-xl p-2.5 ring-1 ring-slate-200" data-testid="cba-email-' . $id . '"><b class="text-slate-800">' . h((string)$r['subject']) . '</b>' . "\n" . h((string)$r['detail']) . '</div></details>';
    return $o . '</div></td></tr>';
}

function cba_list_html(array $rows, bool $showCompany, string $back, string $pagerBase, bool $filtered = false): string {
    if (!$rows) return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-10 text-center text-slate-400 text-sm" data-testid="cba-empty">' . ($filtered ? 'No alerts match these filters.' : 'No chargeback alerts yet. Alerts and auto-refunds from Chargebacks911 / Pinpoint Payments appear here automatically. Refunds you make yourself (here or in PayPal / your gateway) are normal refunds and are not listed.') . '</div>';
    [$per, $page, $pages, $off] = chargeback_paging(count($rows));
    $shown = array_slice($rows, $off, $per);
    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="cba-list"><div class="overflow-x-auto"><table class="w-full text-sm"><thead class="text-[10px] text-slate-400 uppercase tracking-wider bg-slate-50 text-left"><tr>'
        . '<th class="px-4 py-2.5">Date</th>' . ($showCompany ? '<th class="px-3 py-2.5">Company</th>' : '') . '<th class="px-3 py-2.5">Provider</th><th class="px-3 py-2.5">Customer</th><th class="px-3 py-2.5 text-right">Sale &middot; gateway</th><th class="px-3 py-2.5">Fee</th><th class="px-4 py-2.5">Status</th></tr></thead><tbody>';
    foreach ($shown as $r) $o .= cba_row_html($r, $showCompany, $back);
    cba_mark_seen($shown);
    return $o . '</tbody></table></div><div class="px-4 pb-4">' . chargeback_pager($pagerBase, $page, $pages, $per, count($rows)) . '</div></div>';
}

function cba_stats_html(array $t): string {
    $o = '<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4" data-testid="cba-stats">';
    $o .= stat_card('Alerts this month', (string)$t['m_n'], $t['m_n'] > 0 ? 'amber' : 'emerald');
    $o .= stat_card('Refunded this month', money($t['m_refunded']), $t['m_refunded'] > 0 ? 'rose' : 'emerald');
    $o .= stat_card('Provider fees this month', money($t['m_fees']), 'brand');
    $o .= stat_card('Provider fees all time', money($t['fees']), 'brand');
    $o .= '</div><div class="flex flex-wrap gap-2 mb-4" data-testid="cba-by-provider">';
    foreach (array_keys(CBA_PROVIDERS) as $p) {
        $b = $t['by'][$p] ?? null;
        if (!$b) continue;
        $o .= '<span class="inline-flex items-center gap-1.5 rounded-full bg-white ring-1 ring-slate-200 px-3 py-1 text-[11px] text-slate-600" data-testid="cba-by-' . $p . '"><b class="text-slate-800">' . h(cba_provider_name($p)) . '</b> ' . (int)$b['n'] . ' alert(s) &middot; ' . h(money((float)$b['refunded'])) . ' auto-refunded &middot; fees ' . h(money((float)$b['fees'])) . '</span>';
    }
    return $o . '<span class="text-[11px] text-slate-400 self-center">Fees are shown separately &mdash; they do not change revenue.</span></div>';
}

/* What to request from each provider so its alerts reach FARE PAY. */
function cba_ask_html(string $p, string $inbox): string {
    $to = h($inbox !== '' ? $inbox : 'this company\'s inbox');
    $items = $p === 'cb911' ? [
        '<b>API v2 username + password</b> (from your Chargebacks911 account manager) &mdash; enter them above. Recommended: alerts + outcomes come straight from Chargebacks911.',
        'Alert / refund e-mail notifications sent to <b>' . $to . '</b>, and the address they come from (backup).',
        'Your <b>fee per alert</b> (Ethoca / Verifi CDRN / RDR) from your contract.',
    ] : [
        'Alert &amp; refund e-mail notifications sent to <b>' . $to . '</b>, and the <b>address they send from</b> (enter it above).',
        'One <b>sample alert e-mail</b> to check it is read correctly (forward it to the same inbox, then Validate).',
        'Your <b>fee per alert</b> from your contract. Also ask whether they offer an alerts API or webhook &mdash; tell us and we can connect it like Chargebacks911.',
    ];
    $o = '<details class="mt-3 rounded-xl bg-slate-50 ring-1 ring-slate-200 px-3 py-2" data-testid="cba-' . $p . '-ask"><summary class="cursor-pointer text-[11px] font-bold text-slate-600">What to ask ' . h(cba_provider_name($p)) . ' for</summary><ol class="mt-2 ml-4 list-decimal space-y-1 text-[11px] text-slate-600">';
    foreach ($items as $i) $o .= '<li>' . $i . '</li>';
    return $o . '</ol><p class="text-[10px] text-slate-400 mt-2">They also need your merchant details (MID, descriptor, gateway) to enrol you in Ethoca / Verifi &mdash; that is between you and them; ' . brand_name() . ' does not need it.</p></details>';
}

/* Setup card on the company Chargebacks tab: one panel per provider + Validate. */
function cba_setup_html(array $company): string {
    $cid = (int)$company['id'];
    $inbox = company_imap_configured($cid) ? (string)setting_get($cid, 'imap_user', '') : '';
    $anyOn = false;
    foreach (array_keys(CBA_PROVIDERS) as $p) if (cba_cfg($cid, $p)['on']) $anyOn = true;
    $ic = 'w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none';
    $o = '<style>#cba-setup[open] [data-testid=cba-setup-toggle]{display:none}</style><details id="cba-setup" class="bg-white rounded-2xl border border-slate-100 shadow-sm mb-5"' . ($anyOn && empty($_GET['setup']) ? '' : ' open') . ' data-testid="cba-setup">';
    $o .= '<summary class="cursor-pointer list-none px-5 py-4 flex items-center justify-between gap-3"><div><p class="font-extrabold text-slate-800">&#128737;&#65039; Chargeback alert protection</p><p class="text-xs text-slate-500">Chargebacks911 / Pinpoint Payments auto-refund a sale before it becomes a chargeback. ' . brand_name() . ' pulls those alerts from the Chargebacks911 API and reads the providers&#39; alert e-mails from this company&#39;s inbox' . ($inbox !== '' ? ' (<b>' . h($inbox) . '</b>)' : '') . '.</p></div>'
        . '<span class="text-xs font-bold text-brand-600 whitespace-nowrap" data-testid="cba-setup-toggle">Set up &darr;</span></summary>';
    $o .= '<form method="post" action="/admin/company/' . $cid . '/protection" class="px-5 pb-5">' . csrf_field() . '<button type="submit" name="act" value="save" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"></button>';
    if ($inbox === '') $o .= '<div class="mb-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-4 py-2.5" data-testid="cba-no-inbox">&#9888; No mailbox connected for this company. <a href="/admin/company/' . $cid . '" class="underline font-bold">Connect the company email on the Overview tab</a> &mdash; alert e-mails are read there (not needed for Chargebacks911 if its API is connected).</div>';
    $o .= '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
    foreach (CBA_PROVIDERS as $p => $d) {
        $c = cba_cfg($cid, $p);
        $chk = json_decode((string)setting_get($cid, 'cba_' . $p . '_check', ''), true);
        if (is_array($chk) && !empty($chk['checks'])) {
            // The switch and fee lines always reflect the current settings, not the last Validate run.
            foreach ($chk['checks'] as $i => $x) {
                if ($x[0] === 'Fee per alert') $chk['checks'][$i] = ['Fee per alert', $c['fee'] > 0 ? 'pass' : 'warn', $c['fee'] > 0 ? money($c['fee']) . ' is recorded on every new alert (editable per alert).' : 'No fee set - alerts will show $0.00.'];
                if ($x[0] === 'Protection switched on') $chk['checks'][$i] = ['Protection switched on', $c['on'] ? 'pass' : 'fail', $c['on'] ? $d['name'] . ' alerts are tracked for this company.' : 'Tick "Protection active" and save.'];
            }
            $chk['ok'] = !array_filter($chk['checks'], fn($x) => $x[1] === 'fail');
        }
        $o .= '<div class="rounded-2xl ring-1 ' . ($c['on'] ? 'ring-brand-200 bg-brand-50/30' : 'ring-slate-200') . ' p-4" data-testid="cba-provider-' . $p . '">';
        $o .= '<div class="flex items-center justify-between gap-2 mb-3"><p class="font-bold text-slate-800">' . h($d['name']) . '</p><label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-600 cursor-pointer"><input type="checkbox" name="' . $p . '_on" value="1"' . ($c['on'] ? ' checked' : '') . ' class="h-4 w-4 rounded accent-indigo-600" data-testid="cba-' . $p . '-on">Protection active</label></div>';
        $o .= '<div><label class="block text-[11px] font-semibold text-slate-500 mb-1">FEE PER ALERT (USD)</label><input name="' . $p . '_fee" type="number" step="0.01" min="0" value="' . h(number_format($c['fee'], 2, '.', '')) . '" class="' . $ic . ' max-w-[10rem]" data-testid="cba-' . $p . '-fee"></div>';
        if ($p === 'cb911') {
            $hasPass = (string)setting_get($cid, 'cba_cb911_api_pass', '') !== '';
            $o .= '<div class="grid grid-cols-2 gap-3 mt-3"><div><label class="block text-[11px] font-semibold text-slate-500 mb-1">API USERNAME</label><input name="cb911_api_user" value="' . h((string)setting_get($cid, 'cba_cb911_api_user', '')) . '" autocomplete="off" placeholder="From Chargebacks911" class="' . $ic . '" data-testid="cba-cb911-api-user"></div>'
                . '<div><label class="block text-[11px] font-semibold text-slate-500 mb-1">API PASSWORD</label><input name="cb911_api_pass" type="password" autocomplete="new-password" placeholder="' . ($hasPass ? '&bull;&bull;&bull;&bull;&bull;&bull; saved' : 'From Chargebacks911') . '" class="' . $ic . '" data-testid="cba-cb911-api-pass"></div></div>'
                . '<p class="text-[10px] text-slate-400 mt-1">Chargebacks911 API v2 login (recommended): ' . brand_name() . ' pulls every alert and its outcome directly, every 10 minutes. Clear the username to disconnect.</p>';
        }
        $o .= '<div class="mt-3"><label class="block text-[11px] font-semibold text-slate-500 mb-1">ALERT E-MAILS COME FROM</label><input name="' . $p . '_senders" value="' . h(implode(', ', $c['senders'])) . '" class="' . $ic . '" data-testid="cba-' . $p . '-senders"><p class="text-[10px] text-slate-400 mt-1">Sender domain or address, comma separated. Ask ' . h($d['name']) . ' to send alert &amp; refund notifications to ' . h($inbox !== '' ? $inbox : 'this company\'s inbox') . '.</p></div>';
        $o .= cba_ask_html($p, $inbox);
        $o .= '<div class="mt-3 flex items-center gap-2"><button name="act" value="validate:' . $p . '" class="text-xs font-bold text-white bg-slate-900 hover:bg-slate-700 rounded-full px-4 py-2" data-testid="cba-' . $p . '-validate">Save &amp; Validate</button>'
            . (is_array($chk) ? '<span class="text-[11px] font-semibold ' . (!empty($chk['ok']) ? 'text-emerald-600' : 'text-rose-600') . '" data-testid="cba-' . $p . '-check-status">' . (!empty($chk['ok']) ? '&#10003; Validated' : '&#9888; Needs attention') . ' &middot; ' . h(cb_date((string)$chk['at'], 'M j, H:i')) . '</span>' : '') . '</div>';
        if (is_array($chk) && !empty($chk['checks'])) {
            $o .= '<ul class="mt-3 space-y-1.5" data-testid="cba-' . $p . '-checks">';
            foreach ($chk['checks'] as $i => $x) {
                $ico = ['pass' => '<span class="text-emerald-600">&#10003;</span>', 'warn' => '<span class="text-amber-500">&#9888;</span>', 'fail' => '<span class="text-rose-600">&#10007;</span>'][$x[1]] ?? '';
                $o .= '<li class="flex gap-2 text-[11px] leading-snug" data-testid="cba-' . $p . '-check-' . $i . '"><span class="shrink-0 font-bold">' . $ico . '</span><span><b class="text-slate-700">' . h((string)$x[0]) . '</b> <span class="text-slate-500">' . h((string)$x[2]) . '</span></span></li>';
            }
            $o .= '</ul>';
        }
        $o .= '</div>';
    }
    $o .= '</div><div class="mt-4 flex items-center justify-between gap-3 flex-wrap"><p class="text-[11px] text-slate-400 max-w-2xl">Every alert gets this company&#39;s fee for that provider (you can change a single alert&#39;s fee in the list). Only refunds the provider made because of an alert count as <b>auto-refunds</b>; refunds you make yourself &mdash; here or straight in PayPal / your gateway &mdash; stay normal refunds. One phone alert + one e-mail per alert / auto-refund.</p>'
        . '<button name="act" value="save" class="text-xs font-bold text-white bg-brand-500 hover:bg-brand-600 rounded-full px-5 py-2.5" data-testid="cba-save">Save settings</button></div>';
    return $o . '</form></details>';
}

function admin_cba_setup_save(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    foreach (CBA_PROVIDERS as $p => $d) {
        setting_set($cid, 'cba_' . $p . '_on', !empty($_POST[$p . '_on']) ? '1' : '0');
        setting_set($cid, 'cba_' . $p . '_fee', number_format(max(0.0, round((float)($_POST[$p . '_fee'] ?? $d['fee']), 2)), 2, '.', ''));
        $snd = implode(', ', array_filter(array_map(fn($s) => strtolower(trim($s)), preg_split('/[\s,;]+/', (string)($_POST[$p . '_senders'] ?? '')) ?: [])));
        setting_set($cid, 'cba_' . $p . '_senders', $snd !== '' ? mb_substr($snd, 0, 300) : $d['senders']);
    }
    $user = mb_substr(trim((string)($_POST['cb911_api_user'] ?? '')), 0, 120);
    $pass = (string)($_POST['cb911_api_pass'] ?? '');
    if (trim($pass) === '') $pass = '';
    if ($user !== (string)setting_get($cid, 'cba_cb911_api_user', '') || $pass !== '') {
        foreach (['cba_cb911_api_token', 'cba_cb911_api_token_exp', 'cba_cb911_client_id', 'cba_cb911_client_name', 'cba_cb911_outcomes', 'cba_cb911_sync_last'] as $k) setting_set($cid, $k, null);
    }
    setting_set($cid, 'cba_cb911_api_user', $user);
    if ($user === '') setting_set($cid, 'cba_cb911_api_pass', null);
    elseif ($pass !== '') setting_set($cid, 'cba_cb911_api_pass', mb_substr($pass, 0, 200));
    $act = (string)($_POST['act'] ?? 'save');
    if (str_starts_with($act, 'validate:') && isset(CBA_PROVIDERS[substr($act, 9)])) {
        @set_time_limit(110);
        $p = substr($act, 9);
        $r = cba_validate($company, $p);
        flash_set($r['ok'] ? 'success' : 'error', cba_provider_name($p) . ($r['ok'] ? ' setup validated' : ' setup needs attention') . ($r['imported'] > 0 ? ' - ' . $r['imported'] . ' alert(s) on the list.' : '.'));
    } else {
        flash_set('success', 'Chargeback protection settings saved.');
    }
    redirect('/admin/company/' . $cid . '/chargebacks?view=respond&setup=1#cba-setup');
}

/* Fee change on one alert row. */
function admin_cba_update(int $id): void {
    csrf_check();
    $r = cba_row($id);
    $back = (string)($_POST['back'] ?? '');
    if (!str_starts_with($back, '/admin')) $back = '/admin/chargebacks?view=alerts';
    if (!$r) { flash_set('error', 'Alert not found.'); redirect($back); }
    if (isset($_POST['fee'])) {
        $fee = trim((string)$_POST['fee']);
        db()->prepare('UPDATE cb_alerts SET fee=? WHERE id=?')->execute([$fee === '' ? null : max(0.0, round((float)$fee, 2)), $id]);
        flash_set('success', 'Fee updated.');
    }
    redirect($back . '#cba-' . $id);
}

function cba_mark_seen(array $rows): void {
    $ids = array_map(fn($r) => (int)$r['id'], array_filter($rows, fn($r) => empty($r['seen_at'])));
    if (!$ids) return;
    db()->prepare('UPDATE cb_alerts SET seen_at=? WHERE id IN (' . implode(',', $ids) . ')')->execute([gmdate('c')]);
}

/* Section on the company Chargebacks tab. */
function cba_company_section(array $company): string {
    $cid = (int)$company['id'];
    $rows = cba_rows($cid);
    $o = '<section class="mt-8" data-testid="cba-company-section"><div class="flex items-end justify-between gap-3 flex-wrap mb-3"><div><h2 class="text-lg font-extrabold text-slate-800">Alerts &amp; auto-refunds</h2><p class="text-xs text-slate-500">Pre-chargeback alerts and the sales your protection provider auto-refunded. Refunds you make yourself are not listed.</p></div></div>';
    $o .= cba_setup_html($company);
    if ($rows) $o .= cba_stats_html(cba_totals($rows));
    $o .= cba_list_html($rows, false, '/admin/company/' . $cid . '/chargebacks?view=respond', '/admin/company/' . $cid . '/chargebacks?view=respond');
    return $o . '</section>';
}

/* All-companies view: /admin/chargebacks?view=alerts */
function admin_cba_page(): void {
    $f = ['company' => (int)($_GET['company'] ?? 0), 'provider' => in_array((string)($_GET['provider'] ?? ''), array_keys(CBA_PROVIDERS), true) ? (string)$_GET['provider'] : '', 'kind' => isset(CBA_KINDS[(string)($_GET['kind'] ?? '')]) ? (string)$_GET['kind'] : ''];
    $all = cba_rows(null, ['company' => $f['company'], 'provider' => $f['provider']]);
    $rows = cba_rows(null, $f);
    $q = fn(array $over) => '/admin/chargebacks?' . http_build_query(array_filter(array_merge(['view' => 'alerts', 'company' => $f['company'] ?: '', 'provider' => $f['provider'], 'kind' => $f['kind']], $over), fn($v) => $v !== '' && $v !== 0));
    layout_head('Chargebacks - Alerts & auto-refunds'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    echo '<div class="mb-6"><h1 class="text-2xl font-extrabold text-slate-800" data-testid="page-heading">Chargebacks</h1><p class="text-sm text-slate-500">Pre-chargeback alerts and auto-refunds from Chargebacks911 / Pinpoint Payments &mdash; all companies</p></div>';

    echo cba_view_switch('alerts');
    echo cba_stats_html(cba_totals($all));
    $pill = fn(bool $on) => 'px-3 py-1.5 rounded-full text-xs font-bold transition-colors ' . ($on ? 'bg-slate-900 text-white' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800');
    echo '<div class="flex flex-wrap items-center justify-between gap-3 mb-4"><div class="flex flex-wrap gap-2" data-testid="cba-kind-filter"><a href="' . h($q(['kind' => ''])) . '" class="' . $pill($f['kind'] === '') . '" data-testid="cba-kind-all">All</a>';
    foreach (CBA_KINDS as $k => $lbl) echo '<a href="' . h($q(['kind' => $k])) . '" class="' . $pill($f['kind'] === $k) . '" data-testid="cba-kind-filter-' . $k . '">' . h($lbl) . ' (' . count(array_filter($all, fn($r) => $r['kind'] === $k)) . ')</a>';
    echo '</div><form method="get" action="/admin/chargebacks" class="flex flex-wrap items-center gap-2" data-testid="cba-filter-form"><input type="hidden" name="view" value="alerts">' . ($f['kind'] !== '' ? '<input type="hidden" name="kind" value="' . h($f['kind']) . '">' : '');
    $sel = 'rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500';
    echo '<select name="company" onchange="this.form.submit()" data-testid="cba-filter-company" class="' . $sel . '"><option value="">All companies</option>';
    foreach (db()->query('SELECT id, name FROM companies ORDER BY name')->fetchAll() as $c) echo '<option value="' . (int)$c['id'] . '"' . ($f['company'] === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select><select name="provider" onchange="this.form.submit()" data-testid="cba-filter-provider" class="' . $sel . '"><option value="">All providers</option>';
    foreach (CBA_PROVIDERS as $k => $d) echo '<option value="' . $k . '"' . ($f['provider'] === $k ? ' selected' : '') . '>' . h($d['name']) . '</option>';
    echo '</select>';
    if ($f['company'] || $f['provider'] !== '' || $f['kind'] !== '') echo '<a href="/admin/chargebacks?view=alerts" class="text-xs font-semibold text-slate-500 hover:text-slate-800 px-2" data-testid="cba-filter-clear">Clear</a>';
    echo '</form></div>';
    echo cba_list_html($rows, true, (string)($_SERVER['REQUEST_URI'] ?? '/admin/chargebacks?view=alerts'), $q([]), $f['company'] || $f['provider'] !== '' || $f['kind'] !== '');
    echo '<p class="text-[11px] text-slate-400 mt-3 mb-8">Set up each company&#39;s provider, fee and alert sender on its <b>Chargebacks</b> tab. Alert e-mails are read from the company inbox every 10 minutes; refunds made directly in a gateway arrive by webhook.</p>';
    echo '</main>';
    layout_foot();
}

/* Sub-tabs on the Chargebacks page: Chargebacks | Alerts & auto-refunds. */
function cba_view_switch(string $active): string {
    $n = cba_new_count();
    $cls = fn(bool $on) => 'inline-flex items-center gap-1.5 px-3 sm:px-4 py-2 rounded-xl text-sm font-bold whitespace-nowrap transition-colors ' . ($on ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200' : 'text-slate-500 hover:text-slate-800');
    return '<div class="flex flex-wrap w-fit max-w-full gap-1 p-1 rounded-2xl bg-slate-100 mb-5" data-testid="cb-view-switch"><a href="/admin/chargebacks" class="' . $cls($active === 'chargebacks') . '" data-testid="cb-view-chargebacks">&#9888;&#65039; Chargebacks</a>'
        . '<a href="/admin/chargebacks?view=review" class="' . $cls($active === 'review') . '" data-testid="cb-view-review">&#128202; 1-year review</a>'
        . '<a href="/admin/chargebacks?view=alerts" class="' . $cls($active === 'alerts') . '" data-testid="cb-view-alerts">&#128737;&#65039; Alerts &amp; auto-refunds' . ($n > 0 ? '<span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-amber-500 text-white text-[10px] font-bold" data-testid="cb-view-alerts-new">' . $n . '</span>' : '') . '</a></div>';
}
