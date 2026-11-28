<?php
declare(strict_types=1);

require_once APP_ROOT . '/views/layout.php';

function staff_route(array $seg, string $method): void {
    if (($seg[1] ?? '') === 'logout') { $_SESSION = []; session_destroy(); redirect('/admin/login'); }

    $staff = require_staff();
    $sid = (int)$staff['id'];

    if (count($seg) === 1) { staff_home($staff); return; }
    if (($seg[1] ?? '') === 'ai-search' && $method === 'POST') { ais_endpoint($staff); return; }

    if (($seg[1] ?? '') === 'company') {
        $cid = (int)($seg[2] ?? 0);
        if (!staff_can_company($sid, $cid)) { http_response_code(403); echo 'Forbidden'; return; }
        $company = company_by_id($cid);
        if (!$company) { http_response_code(404); echo 'Company not found'; return; }
        $action = $seg[3] ?? '';
        if ($action === 'links') { staff_links_route($staff, $company, $seg, $method); return; }
        if (isset($seg[4]) || $method !== 'GET') { http_response_code(404); echo 'Not found'; return; }
        if ($action === 'transactions') { staff_customers_page($staff, $company, false); return; }
        if ($action === 'customers') { staff_customers_page($staff, $company, true); return; }
        if ($action === 'export')    { staff_customers_export($staff, $company); return; }
        redirect('/staff/company/'.$cid.'/transactions');
    }

    http_response_code(404); echo 'Not found';
}

function staff_home(array $staff): void {
    $sid = (int)$staff['id'];
    $cids = staff_company_ids($sid);
    if (count($cids) === 1) { redirect('/staff/company/'.$cids[0].'/transactions'); }

    layout_head('My Companies'); staff_topbar($staff);
    echo '<main class="max-w-4xl mx-auto px-4 py-8" data-testid="staff-home">'; render_flashes();
    echo '<h1 class="text-xl font-extrabold text-slate-800 mb-1">Your Companies</h1>';
    echo '<p class="text-sm text-slate-500 mb-4">Select a company to view its customers and payment links.</p>';
    if ($cids) echo '<div class="mb-6" data-testid="ais-bar">' . ais_bar_html($staff) . '</div>';
    if (!$cids) {
        echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400 text-sm">You have not been assigned to any company yet. Please contact your administrator.</div>';
    } else {
        $in = implode(',', array_fill(0, count($cids), '?'));
        $st = db()->prepare('SELECT id,name,slug FROM companies WHERE id IN ('.$in.') AND enabled=1 ORDER BY name');
        $st->execute($cids);
        $rows = $st->fetchAll();
        echo '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">';
        foreach ($rows as $c) {
            echo '<a href="/staff/company/'.(int)$c['id'].'/transactions" data-testid="staff-company-'.(int)$c['id'].'" class="block bg-white rounded-2xl border border-slate-100 shadow-sm p-5 hover:border-brand-300 card-hover">';
            echo '<h3 class="font-bold text-slate-800">'.h($c['name']).'</h3>';
            echo '<p class="text-xs text-brand-600 font-semibold mt-1">View transactions, customers &amp; links &rarr;</p>';
            echo '</a>';
        }
        echo '</div>';
        if (!$rows) echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400 text-sm">Your assigned companies are currently disabled.</div>';
    }
    echo '</main>'; layout_foot();
}

/* Build the scoped WHERE clause for a staff member viewing one company's transactions.
 * $portal = Portal Customers (completed sales only); otherwise every attempt incl. declines. */
function staff_customer_query(int $sid, int $cid, bool $portal = false): array {
    $prefIds = staff_prefix_ids($sid);
    $from = trim((string)($_GET['from'] ?? '')); $to = trim((string)($_GET['to'] ?? ''));
    $name = trim((string)($_GET['name'] ?? '')); $email = trim((string)($_GET['email'] ?? ''));
    $where = ['o.company_id = ?']; $params = [$cid];
    // Strict: staff only ever see transactions tagged with one of THEIR prefixes -
    // i.e. payments made through their own links (or customers the admin tagged to them).
    if ($prefIds) {
        $where[] = 'CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) IN ('.implode(',', array_fill(0, count($prefIds), '?')).')';
        foreach ($prefIds as $p) $params[] = $p;
    } else {
        $where[] = '0 = 1';
    }
    $where[] = sql_visible_orders('o'); // declined attempts that were later paid are folded into the paid row
    if ($portal) $where[] = "o.status IN ('paid','disputed','refunded','partially_refunded')";
    if ($from !== '') { $where[] = 'date(o.created_at) >= date(?)'; $params[] = $from; }
    if ($to !== '')   { $where[] = 'date(o.created_at) <= date(?)'; $params[] = $to; }
    if ($name !== '') { $where[] = 'o.customer_name LIKE ?'; $params[] = '%'.$name.'%'; }
    if ($email !== ''){ $where[] = 'o.customer_email LIKE ?'; $params[] = '%'.$email.'%'; }
    $sql = 'SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id FROM orders o
        LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email
        WHERE '.implode(' AND ', $where).' ORDER BY o.created_at DESC';
    return ['sql' => $sql, 'params' => $params, 'filters' => compact('from','to','name','email'), 'scoped' => true, 'has_prefix' => !empty($prefIds)];
}

/* Recent Transactions ($portal=false) or Portal Customers ($portal=true), read-only and limited to the user's prefix. */
function staff_customers_page(array $staff, array $company, bool $portal = true): void {
    $sid = (int)$staff['id']; $cid = (int)$company['id'];
    $tab = $portal ? 'customers' : 'transactions';
    $q = staff_customer_query($sid, $cid, $portal);
    $stmt = db()->prepare($q['sql']); $stmt->execute($q['params']);
    $rows = $stmt->fetchAll();
    $flt = $q['filters'];
    $total = count($rows);
    $okN = 0; $failN = 0; $pendN = 0; $refunded = 0; $revenue = 0.0; $emails = [];
    foreach ($rows as $r) {
        $st = (string)$r['status'];
        if (in_array($st, ['paid','disputed','refunded','partially_refunded'], true)) { $okN++; $revenue += order_net_amount($r); }
        if ($st === 'failed') $failN++;
        if ($st === 'pending') $pendN++;
        if (in_array($st, ['refunded','partially_refunded'], true)) $refunded++;
        if (trim((string)$r['customer_email']) !== '') $emails[strtolower((string)$r['customer_email'])] = 1;
    }
    $rate = ($okN + $failN) > 0 ? round($okN / ($okN + $failN) * 100) : 0;
    [$per, $page, $allowed] = pager_params(10);
    $pageRows = array_slice($rows, ($page - 1) * $per, $per);
    $self = '/staff/company/'.$cid.'/'.$tab;

    staff_company_shell($staff, $company, $portal ? 'Portal Customers' : 'Recent Transactions', $tab);
    if (!$portal) echo '<div class="mb-5" data-testid="ais-bar">' . ais_bar_html($staff) . '</div>';
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6" data-testid="staff-'.$tab.'-stats">';
    if ($portal) {
        echo stat_card('Total Revenue (net)', money($revenue), $revenue < 0 ? 'rose' : 'emerald');
        echo stat_card('Customers', (string)count($emails), 'brand');
        echo stat_card('Completed Sales', (string)$okN, 'brand');
        echo stat_card('Refunded', (string)$refunded, 'amber');
    } else {
        echo stat_card('Approved', (string)$okN, 'emerald');
        echo stat_card('Declined', (string)$failN, 'rose');
        echo stat_card('Pending', (string)$pendN, 'amber');
        echo stat_card('Approval Rate', $rate.'%', 'brand');
    }
    echo '</div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">';
    echo '<div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">';
    echo '<div><h3 class="font-bold text-slate-800">'.($portal ? 'Portal Customers' : 'Recent Transactions').'</h3>';
    $myCodes = []; $pm = prefix_code_map(); foreach (staff_prefix_ids($sid) as $pp) if (isset($pm[$pp])) $myCodes[] = $pm[$pp];
    echo '<p class="text-xs text-slate-400" data-testid="staff-'.$tab.'-count">'.$total.' '.($portal ? 'completed sale(s)' : 'transaction(s) - approved, declined &amp; pending').($myCodes ? ' &middot; prefix <b class="text-brand-600">'.h(implode(', ', $myCodes)).'</b> only' : '').' &middot; read-only</p></div>';
    $qsRaw = http_build_query(array_filter($flt + ['portal' => $portal ? '1' : ''], fn($v) => $v !== ''));
    echo '<a href="/staff/company/'.$cid.'/export'.($qsRaw !== '' ? '?'.h($qsRaw) : '').'" data-testid="staff-export-csv-btn" class="text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg px-3 py-2 shadow-sm">&#8681; Download CSV</a>';
    echo '</div>';

    $fi = 'w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500';
    $fl = 'block text-[11px] font-semibold text-slate-400 uppercase mb-1';
    echo '<form method="get" action="'.h($self).'" class="px-5 py-3 bg-slate-50/70 border-b border-slate-100 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2 items-end" data-testid="staff-filter-form">';
    echo '<div><label class="'.$fl.'">From</label><input type="date" name="from" value="'.h($flt['from']).'" data-testid="staff-filter-from" class="'.$fi.'"></div>';
    echo '<div><label class="'.$fl.'">To</label><input type="date" name="to" value="'.h($flt['to']).'" data-testid="staff-filter-to" class="'.$fi.'"></div>';
    echo '<div><label class="'.$fl.'">Customer name</label><input type="text" name="name" value="'.h($flt['name']).'" placeholder="Any" data-testid="staff-filter-name" class="'.$fi.'"></div>';
    echo '<div><label class="'.$fl.'">Email</label><input type="text" name="email" value="'.h($flt['email']).'" placeholder="Any" data-testid="staff-filter-email" class="'.$fi.'"></div>';
    echo '<div class="flex gap-2"><button data-testid="staff-filter-apply" class="flex-1 rounded-lg bg-brand-500 text-white text-xs font-bold px-3 py-2 hover:bg-brand-600">Apply</button><a href="'.h($self).'" data-testid="staff-filter-clear" class="rounded-lg border border-slate-200 text-slate-500 text-xs font-semibold px-3 py-2 hover:bg-slate-100">Clear</a></div>';
    echo '</form>';

    if (!$q['has_prefix']) echo '<p class="px-5 py-10 text-center text-slate-400 text-sm" data-testid="staff-no-prefix">No prefix is assigned to you yet. Please contact your administrator.</p>';
    else {
        echo '<div data-testid="staff-'.$tab.'-results">';
        render_txn_table($pageRows, all_prefixes(), false, '', true, false);
        echo '</div>';
        if ($total > 0) echo pager_bar($total, $page, $per, $allowed, $self, $flt, 'staff-'.$tab.'-pager');
    }
    echo '</div></main>'; layout_foot();
}

function staff_customers_export(array $staff, array $company): void {
    $sid = (int)$staff['id']; $cid = (int)$company['id'];
    $portal = (string)($_GET['portal'] ?? '') === '1';
    $q = staff_customer_query($sid, $cid, $portal);
    $stmt = db()->prepare($q['sql']); $stmt->execute($q['params']);
    $rows = $stmt->fetchAll();
    $pmap = prefix_code_map();
    if (function_exists('header_remove')) { header_remove('Content-Encoding'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Content-Disposition: attachment; filename="'.slugify($company['name']).'-'.($portal ? 'customers' : 'transactions').'-'.date('Ymd_His').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date','Customer','Email','Phone','Prefix','Amount','Currency','Status','Decline reason','Source','Transaction ID']);
    foreach ($rows as $o) {
        fputcsv($out, [
            date('Y-m-d H:i', strtotime($o['created_at'])),
            $o['customer_name'], $o['customer_email'], mask_phone($o['customer_phone'] ?? ''),
            $pmap[(int)$o['prefix_id']] ?? '',
            number_format((float)$o['amount'], 2, '.', ''), $o['currency'],
            str_replace(['Paid', 'Failed'], ['Approved', 'Declined'], order_status_export_label($o)), (string)$o['status'] === 'failed' ? decline_short($o) : '', gateway_label((string)$o['gateway']), $o['txn_id'],
        ]);
    }
    fclose($out); exit;
}

/* Payment Links for a staff user: General / Specific links they create themselves (tagged to their prefix)
 * and "Links Sent to Customers" (shared with the admin page, scoped to their own sends). */
function staff_links_route(array $staff, array $company, array $seg, string $method): void {
    ls_ctx(['staff' => $staff]);
    $a = $seg[4] ?? ''; $b = $seg[5] ?? '';
    if ($method === 'POST') {
        if ($a === 'add') { staff_link_add($staff, $company); return; }
        if ($a === 'send') { admin_link_send_create($company); return; }
        if ($a === 'sent' && ctype_digit($b) && ($seg[6] ?? '') === 'resend') { admin_link_send_resend($company, (int)$b); return; }
        if ($a === 'sent' && ctype_digit($b) && ($seg[6] ?? '') === 'delete') { admin_link_send_delete($company, (int)$b); return; }
        if (ctype_digit($a) && $b === 'delete') { staff_link_delete($staff, $company, (int)$a); return; }
        // Editing or turning links off stays with the admin.
        if (($a === 'sent' && ctype_digit($b) && ($seg[6] ?? '') === 'edit') || (ctype_digit($a) && $b === 'toggle')) {
            flash_set('error', 'Only the admin can edit or turn off links.'); redirect(ls_tab_url((int)$company['id'], $a === 'sent' ? 'sent' : 'general'));
        }
        http_response_code(404); echo 'Not found'; return;
    }
    if ($a === 'sent') { admin_link_sends_page($company); return; }
    if ($a === '' || $a === 'specific') { staff_links_page($staff, $company, $a === 'specific' ? 'specific' : 'general'); return; }
    http_response_code(404); echo 'Not found';
}

/* Page head shared by the staff company pages. */
function staff_company_shell(array $staff, array $company, string $title, string $tab, string $sub = ''): void {
    $sid = (int)$staff['id'];
    layout_head($company['name'].' - '.$title); staff_topbar($staff);
    echo '<main class="max-w-7xl mx-auto px-4 py-8" data-testid="staff-'.h($tab).'-page">'; render_flashes();
    echo '<div class="flex flex-wrap items-center gap-3 mb-4">';
    echo (count(staff_company_ids($sid)) > 1) ? '<a href="/staff" class="text-slate-400 hover:text-slate-600 text-sm">&larr; My Companies</a><span class="text-slate-300">/</span>' : '';
    echo '<h1 class="text-xl font-extrabold text-slate-800">'.h($company['name']).'</h1></div>';
    staff_tabs($company, $tab);
    if ($sub !== '') staff_link_subtabs($sid, (int)$company['id'], $sub);
}

function staff_link_subtabs(int $sid, int $cid, string $active): void {
    $kc = ['general' => 0, 'specific' => 0, 'sent' => 0];
    link_send_sync_outside($cid);
    $st = db()->prepare("SELECT COALESCE(link_kind,'general') k, COUNT(*) n FROM payment_links WHERE company_id=? AND staff_id=? AND COALESCE(expired_at,'')='' AND NOT EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1) GROUP BY 1");
    $st->execute([$cid, $sid]);
    foreach ($st->fetchAll() as $r) if ($r['k'] !== 'sent') $kc[$r['k'] === 'specific' ? 'specific' : 'general'] += (int)$r['n'];
    $st = db()->prepare('SELECT COUNT(*) FROM link_sends s WHERE s.company_id=? AND s.staff_id=? AND ' . sql_send_unpaid('s')); $st->execute([$cid, $sid]);
    $kc['sent'] = (int)$st->fetchColumn();
    $tabs = ['general' => 'General Payment Links', 'specific' => 'Specific Payment Links', 'sent' => '&#9993; Links Sent to Customers'];
    echo '<div class="flex flex-wrap items-center gap-2 mb-5" data-testid="staff-link-kind-tabs">';
    foreach ($tabs as $k => $label) {
        $cls = $k === $active ? 'bg-slate-900 text-white shadow-sm' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800';
        echo '<a href="'.h(ls_tab_url($cid, $k)).'" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-bold transition-colors '.$cls.'" data-testid="staff-link-kind-tab-'.$k.'">'.$label.' <span class="text-[11px] font-semibold opacity-70">('.$kc[$k].')</span></a>';
    }
    echo '</div>';
}

/* Gateway options a staff user can pick: every gateway configured for the company right now. */
function staff_gateway_options(int $cid): array {
    $opts = array_map(fn($l) => (string)preg_replace('/ — [^·]*· /u', ' · ', $l), configured_card_gateway_accounts($cid));
    if (paypal_configured($cid)) { $opts['paypal'] = 'PayPal - Card'; $opts['paypal_express'] = 'PayPal'; }
    return $opts;
}

function staff_links_page(array $staff, array $company, string $kind = 'general'): void {
    ls_ctx(['staff' => $staff]);
    $cid = (int)$company['id'];
    $sid = (int)$staff['id'];
    $spec = $kind === 'specific';
    $niche = company_niche($company);
    $pm = prefix_code_map();
    $myCode = $pm[staff_primary_prefix_id($sid)] ?? '';
    $st = db()->prepare("SELECT * FROM payment_links WHERE company_id=? AND staff_id=? AND COALESCE(link_kind,'general')=? AND COALESCE(expired_at,'')='' AND NOT EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1) ORDER BY created_at DESC");
    $st->execute([$cid, $sid, $kind]);
    $links = $st->fetchAll();
    $gws = staff_gateway_options($cid);
    $in = 'w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 outline-none';
    $lab = 'block text-xs font-semibold text-slate-500 mb-1';

    staff_company_shell($staff, $company, 'Payment Links', 'links', $kind);
    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">';
    // Create form
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 h-fit" data-testid="staff-link-create-card"><h3 class="font-bold text-slate-800 mb-1">'.($spec ? 'New Specific Link' : 'New General Link').'</h3>';
    echo '<p class="text-xs text-slate-400 mb-4">'.($spec ? 'Fixed amount, one customer - it expires once paid.' : 'The customer enters the amount on the checkout page.').($myCode !== '' ? ' Sales are tagged <b class="text-brand-600">'.h($myCode).'</b>.' : '').'</p>';
    if (!$gws) {
        echo '<div class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2.5 text-xs text-amber-800" data-testid="staff-no-gateway">No payment gateway is set up for this company yet. Please ask the admin.</div></div>';
    } else {
        echo '<form method="post" action="'.h(ls_base($cid)).'/add" class="space-y-3" data-testid="staff-link-create-form">'.csrf_field().'<input type="hidden" name="link_kind" value="'.$kind.'">';
        echo '<div><label class="'.$lab.'">TITLE</label><input name="title" required maxlength="190" placeholder="'.h(['digital' => 'e.g. Website maintenance', 'ticket' => 'e.g. Flight NYC to LA', 'car' => 'e.g. SUV rental - 5 days'][$niche]).'" data-testid="staff-link-title-input" class="'.$in.'"></div>';
        if (niche_is_booking($niche)) echo '<div><label class="'.$lab.'">DESCRIPTION <span class="font-normal text-slate-400">(shown on PayPal, invoice &amp; receipt)</span></label><textarea name="description" rows="2" maxlength="500" data-testid="staff-link-description-input" class="'.$in.'"></textarea></div>';
        $ppHere = paypal_configured($cid);
        echo '<div><label class="'.$lab.'">CURRENCY</label>'.str_replace('<select ', '<select onchange="plCurPick(this)" ', currency_select_html('currency', 'USD', 'staff-link-currency-select', $in)).currency_hint_html('staff-link-currency-hint')
            .($ppHere ? '<span class="hidden block mt-1 rounded-lg bg-sky-50 border border-sky-200 text-sky-800 text-[11px] px-2.5 py-1.5" id="linkCurPp" data-testid="staff-link-currency-paypal-note"></span>' : '<span class="hidden block mt-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-700 text-[11px] px-2.5 py-1.5" id="linkCurNoPp" data-testid="staff-link-currency-needs-paypal">&#9888; PayPal is not set up for this company - other currencies need PayPal. Ask the admin.</span>').'</div>'.currency_pick_js($ppHere ? paypal_held_currencies($cid) : null);
        if ($spec) echo '<div><label class="'.$lab.'">AMOUNT <span id="linkAmountCur" data-testid="staff-link-amount-currency">(USD)</span></label><input id="linkAmount" name="amount" type="number" step="0.01" min="0.5" required placeholder="126.99" data-testid="staff-link-amount-input" class="'.$in.' font-bold"></div>';
        else echo '<div class="rounded-xl bg-indigo-50 border border-indigo-100 px-3 py-2.5 text-xs text-indigo-700" data-testid="staff-link-general-note"><b>Customer enters the amount</b> on the checkout page.</div>';
        echo '<div><label class="'.$lab.'">PAYMENT GATEWAY</label><select name="pay_method" data-testid="staff-link-gateway-select" class="'.$in.'">';
        foreach ($gws as $k => $label) echo '<option value="'.h($k).'">'.h($label).'</option>';
        echo '</select></div>';
        echo '<button class="w-full rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-600" data-testid="staff-link-create-btn">Create link</button></form></div>';
    }
    // List
    echo '<div class="lg:col-span-2 space-y-3" data-testid="staff-links-list">';
    if (!$links) echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400 text-sm" data-testid="staff-links-empty">No '.($spec ? 'Specific' : 'General').' links yet - create your first one with the form.</div>';
    foreach ($links as $l) {
        $lid = (int)$l['id'];
        $url = base_url().'/'.$company['slug'].'/'.$l['token'];
        $hasCode = (int)($l['passcode_on'] ?? 0) === 1 && trim((string)($l['passcode'] ?? '')) !== '';
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 flex flex-col sm:flex-row sm:items-center gap-3 sm:gap-4" data-testid="staff-link-'.$lid.'">';
        echo '<div class="flex-1 min-w-0">';
        echo '<div class="flex flex-wrap items-center gap-x-2 gap-y-1"><h4 class="font-bold text-slate-800 min-w-0 break-words">'.h($l['title']).'</h4>';
        echo $l['active'] ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold" data-testid="staff-link-state-'.$lid.'">ACTIVE</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-400 font-bold" data-testid="staff-link-state-'.$lid.'">OFF</span>';
        if ($spec) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-violet-100 text-violet-700 font-bold">ONE-TIME</span>';
        if (!currency_is_usd((string)$l['currency'])) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold" data-testid="staff-link-currency-badge-'.$lid.'">'.h(strtoupper((string)$l['currency'])).'</span>';
        echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-sky-100 text-sky-700 font-bold" data-testid="staff-link-gw-'.$lid.'">'.h(ls_gw_label($l)).'</span>';
        if ($hasCode) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold">&#128274; ACCESS CODE '.h((string)$l['passcode']).'</span>';
        echo '</div>';
        if (!empty($l['description'])) echo '<p class="text-xs text-slate-400 mt-0.5 break-words">'.h($l['description']).'</p>';
        echo $spec ? '<p class="text-brand-600 font-extrabold">'.money((float)$l['amount'], $l['currency']).'</p>' : '<p class="text-indigo-600 font-extrabold">Customer enters amount'.(currency_is_usd((string)$l['currency']) ? '' : ' in '.h(strtoupper((string)$l['currency']))).'</p>';
        echo '<div class="mt-1 flex items-center gap-2"><textarea readonly rows="1" data-autosize onclick="this.select()" data-testid="staff-link-url-'.$lid.'" class="text-xs text-slate-500 bg-slate-50 rounded-lg px-2 py-1 w-full max-w-md font-mono min-w-0 resize-none overflow-hidden break-all leading-snug align-middle">'.h($url).'</textarea>';
        echo '<button type="button" onclick="navigator.clipboard.writeText(\''.h($url).'\');this.textContent=\'Copied!\'" data-testid="staff-link-copy-'.$lid.'" class="text-xs font-semibold text-brand-600 whitespace-nowrap">Copy</button></div>';
        echo '</div>';
        echo '<div class="flex flex-wrap items-center gap-2 sm:shrink-0">';
        if ($l['active']) echo '<a href="'.h(ls_tab_url($cid, 'sent')).'?link='.$lid.'" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-2.5 py-1.5 text-xs font-bold text-white hover:bg-slate-700" data-testid="staff-link-send-'.$lid.'">&#9993; Send to customer</a>';
        echo '<a href="'.$url.'" target="_blank" class="text-xs font-semibold text-slate-500 hover:text-brand-600">Open &#8599;</a>';
        echo '<form method="post" action="'.h(ls_base($cid)).'/'.$lid.'/delete" onsubmit="return confirm(\'Delete this link? Customers can no longer pay through it. Past payments stay in your transactions.\')">'.csrf_field().'<button class="grid h-8 w-8 place-items-center rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600" title="Delete this link" aria-label="Delete this link" data-testid="staff-link-delete-'.$lid.'">&#128465;</button></form>';
        echo '</div></div>';
    }
    echo '</div></div></main>'; layout_foot();
}

function staff_link_add(array $staff, array $company): void {
    csrf_check();
    $cid = (int)$company['id']; $sid = (int)$staff['id'];
    $kind = (string)($_POST['link_kind'] ?? '') === 'specific' ? 'specific' : 'general';
    $back = ls_tab_url($cid, $kind);
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 190);
    $cur = strtoupper(trim((string)($_POST['currency'] ?? 'USD')));
    if (!currency_valid($cur)) { flash_set('error', 'Pick a currency from the list.'); redirect($back); }
    $amount = $kind === 'specific' ? round((float)($_POST['amount'] ?? 0), currency_decimals($cur)) : 0.0;
    if ($title === '') { flash_set('error', 'A title is required.'); redirect($back); }
    if ($kind === 'specific' && $amount < 0.5) { flash_set('error', 'Enter a valid amount for this specific link.'); redirect($back); }
    $pmv = pay_method_validate($cid, (string)($_POST['pay_method'] ?? ''));
    if ($pmv === null || !isset(staff_gateway_options($cid)[(string)($_POST['pay_method'] ?? '')])) { flash_set('error', 'Pick one of the company\'s payment gateways.'); redirect($back); }
    $pmv = currency_pay_method($cid, $cur, $pmv[0], $pmv[1]);
    if ($pmv === null) { flash_set('error', $cur.' links are paid through PayPal only, and PayPal is not set up for this company. Use USD or ask the admin.'); redirect($back); }
    [$payMethod, $gwAcct] = $pmv;
    $desc = niche_is_booking(company_niche($company)) ? mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500) : '';
    $pid = staff_primary_prefix_id($sid);
    db()->prepare('INSERT INTO payment_links (company_id, token, title, description, amount, currency, active, open_amount, pay_method, gw_account_id, passcode_on, passcode, prefix_id, staff_id, created_at, link_kind) VALUES (?,?,?,?,?,?,1,?,?,?,0,NULL,?,?,?,?)')
        ->execute([$cid, rand_token(6), $title, $desc, $amount, $cur, $kind === 'general' ? 1 : 0, $payMethod, $gwAcct, $pid > 0 ? $pid : null, $sid, gmdate('c'), $kind]);
    flash_set('success', ($kind === 'specific' ? 'Specific link created ('.money($amount, $cur).')' : (currency_is_usd($cur) ? 'General link created' : $cur.' general link created')).' - copy it or press Send to customer.');
    if (!currency_is_usd($cur)) flash_set('info', paypal_currency_setup_note($cur, paypal_held_currencies($cid)));
    redirect($back);
}

/* Delete one of the user's own General / Specific links (their sales stay - orders keep the prefix). */
function staff_link_delete(array $staff, array $company, int $lid): void {
    csrf_check();
    $cid = (int)$company['id'];
    $st = db()->prepare("SELECT link_kind FROM payment_links WHERE id=? AND company_id=? AND staff_id=? AND COALESCE(link_kind,'general')<>'sent'");
    $st->execute([$lid, $cid, (int)$staff['id']]);
    $kind = $st->fetchColumn();
    if ($kind === false) { flash_set('error', 'You can only delete your own links.'); redirect(ls_tab_url($cid, 'general')); }
    db()->prepare('DELETE FROM payment_links WHERE id=?')->execute([$lid]);
    flash_set('success', 'Link deleted.');
    redirect(ls_tab_url($cid, (string)$kind === 'specific' ? 'specific' : 'general'));
}
