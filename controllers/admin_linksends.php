<?php
declare(strict_types=1);

/* Payment Links > "Links Sent to Customers": paste a General / Specific link, email it to one customer,
 * edit & resend, and follow every step (email opened in green, not opened in gray) on a live timeline. */

/* Who is using this page: the admin (all sends of the company) or a staff user (only their own sends / links). */
function ls_ctx(?array $set = null): array { static $c = ['staff' => null]; if ($set !== null) $c = $set; return $c; }
function ls_sid(): int { return (int)(ls_ctx()['staff']['id'] ?? 0); }
function ls_base(int $cid): string { return (ls_sid() ? '/staff/company/' : '/admin/company/') . $cid . '/links'; }
function ls_tab_url(int $cid, string $kind): string { return ls_base($cid) . ($kind === 'specific' ? '/specific' : ($kind === 'sent' ? '/sent' : '')); }
function ls_customer_url(int $cid, string $email): string {
    return ls_sid() ? '/staff/company/' . $cid . '/transactions?email=' . rawurlencode($email) : '/admin/company/' . $cid . '/customer/' . rawurlencode($email);
}
function ls_gw_label(array $l): string { $t = link_gateway_label($l); return ls_sid() ? (string)preg_replace('/ — [^·]*· /u', ' · ', $t) : $t; }

const LS_FILTERS = ['all' => 'All', 'opened' => 'Email opened', 'unopened' => 'Not opened', 'declined' => 'Declined', 'problem' => 'Bounced / failed', 'outside' => 'Sent outside'];

function ls_staff_name(int $sid): string {
    static $m = null;
    if ($m === null) $m = array_column(db()->query('SELECT id, username FROM staff_users')->fetchAll(), 'username', 'id');
    return (string)($m[$sid] ?? 'user');
}

function ls_opened(array $s): bool { return (int)$s['open_count'] > 0 || (int)$s['view_count'] > 0; }
function ls_is_paid_status(string $st): bool { return in_array($st, ['paid', 'partially_refunded', 'refunded', 'disputed'], true); }
/* When the send was paid (unix time, 0 = not paid). */
function ls_paid_at(array $orders): int {
    $t = 0;
    foreach ($orders as $o) if (ls_is_paid_status((string)$o['status'])) $t = max($t, (int)strtotime((string)(($o['paid_at'] ?? '') ?: $o['created_at'])));
    return $t;
}

function ls_in_filter(array $r, string $f): bool {
    $sk = $r['state'][0];
    $mailed = !link_send_is_outside($r['s']) || (int)$r['s']['email_count'] > 0; // a link sent outside has no email to open
    return match ($f) {
        'opened' => $mailed && (ls_opened($r['s']) || (bool)$r['orders']),
        'unopened' => $mailed && !ls_opened($r['s']) && !$r['orders'] && $sk !== 'closed',
        'declined' => $sk === 'declined',
        'problem' => $sk === 'bounced' || $sk === 'failed',
        'outside' => link_send_is_outside($r['s']),
        default => true,
    };
}

/* All sends of a company with their attempts, mail row and computed state ($waiting: only the ones nobody has paid yet). */
function ls_rows(int $cid, string $q, bool $waiting = false): array {
    link_send_fix_old_opens();
    link_send_fix_opens_v2();
    link_send_sync_outside($cid);
    $sql = 'SELECT s.* FROM link_sends s WHERE s.company_id=? AND COALESCE(s.outside,0)<2' . ($waiting ? ' AND ' . sql_send_unpaid('s') : '');
    $args = [$cid];
    if (ls_sid()) { $sql .= ' AND s.staff_id=?'; $args[] = ls_sid(); }
    if ($q !== '') { $sql .= ' AND (s.customer_name LIKE ? OR s.customer_email LIKE ? OR s.title LIKE ?)'; $like = '%' . $q . '%'; array_push($args, $like, $like, $like); }
    $st = db()->prepare($sql . ' ORDER BY s.created_at DESC, s.id DESC' . ($waiting ? '' : ' LIMIT 300')); $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $s) {
        $orders = link_send_orders($s);
        $mail = link_send_mail_row((int)$s['mail_id']);
        $out[] = ['s' => $s, 'orders' => $orders, 'mail' => $mail, 'state' => link_send_state($s, $orders, $mail)];
    }
    return $out;
}

/* Public URL of a General / Specific link. */
function ls_link_url(array $company, array $l): string { return rtrim(base_url(), '/') . '/' . $company['slug'] . '/' . $l['token']; }

/* Pasted link -> this company's General / Specific link. Returns [link|null, error]. */
function ls_resolve_link(int $cid, string $raw): array {
    $raw = trim($raw);
    if ($raw === '') return [null, 'Paste the payment link you created under General or Specific Payment Links.'];
    $path = (string)(parse_url($raw, PHP_URL_PATH) ?: $raw);
    $parts = array_values(array_filter(explode('/', trim($path, '/')), fn($p) => $p !== ''));
    if (($parts[0] ?? '') === 'go') return [null, 'That is a customer\'s private link. Paste a link from General or Specific Payment Links instead.'];
    $token = (string)($parts ? end($parts) : '');
    $st = db()->prepare('SELECT * FROM payment_links WHERE token=?'); $st->execute([$token]);
    $l = $token !== '' ? $st->fetch() : false;
    if (!$l) return [null, 'That payment link was not found. Copy it from the General or Specific Payment Links tab and paste it here.'];
    if ((int)$l['company_id'] !== $cid) return [null, 'That link belongs to another company. Paste a link from this company\'s Payment Links.'];
    if ((string)$l['link_kind'] === 'sent') return [null, 'That is a customer\'s private link. Paste a link from General or Specific Payment Links instead.'];
    if (trim((string)($l['expired_at'] ?? '')) !== '') return [null, 'That Specific link was already paid, so it has expired. Create a new Specific link for this customer.'];
    if (ls_sid() && (int)($l['staff_id'] ?? 0) !== ls_sid()) return [null, 'That link was not created by you. Paste one of your own General or Specific payment links.'];
    if ((int)$l['active'] !== 1) return [null, 'That payment link is disabled. Enable it first, or paste another link.'];
    return [$l, ''];
}

function admin_link_sends_page(array $company): void {
    $cid = (int)$company['id'];
    $q = trim((string)($_GET['q'] ?? ''));
    $f = (string)($_GET['f'] ?? 'all');
    if (!isset(LS_FILTERS[$f])) $f = 'all';
    // Only links still waiting for the customer (not opened, opened, declined, pending...). Paid ones - here or on the
    // link sent outside - leave at once: they are under Portal Customers / PayPal Direct Customers.
    $open = ls_rows($cid, $q, true);
    $counts = [];
    foreach (array_keys(LS_FILTERS) as $k) $counts[$k] = count(array_filter($open, fn($r) => ls_in_filter($r, $k)));
    $shown = array_values(array_filter($open, fn($r) => ls_in_filter($r, $f)));
    $openUid = (string)($_GET['open'] ?? '');
    $stats = ls_stats($cid);
    if (($_GET['frag'] ?? '') === '1') { echo ls_list_html($company, $shown, $stats['paid'] > 0, $openUid, $q, $f); return; }

    if (ls_sid()) {
        staff_company_shell(ls_ctx()['staff'], $company, 'Links Sent to Customers', 'links', 'sent');
    } else {
        layout_head($company['name'] . ' - Links Sent to Customers'); admin_topbar();
        echo '<main class="max-w-7xl mx-auto px-4 py-8">';
        render_flashes();
        admin_company_header($company);
        company_tabs($company, 'links');
        admin_link_subtabs($cid, 'sent');
    }
    echo '<div class="grid grid-cols-1 lg:grid-cols-5 gap-6">';
    echo '<div class="lg:col-span-2">' . ls_send_form($company) . '</div>';
    echo '<div class="lg:col-span-3 space-y-4">';
    $stat = fn(string $k, string $label, string $val, string $tone, string $href = '') => '<' . ($href !== '' ? 'a href="' . h($href) . '" title="Paid customers are under Portal Customers"' : 'div') . ' class="block rounded-2xl bg-white border border-slate-100 shadow-sm px-4 py-3' . ($href !== '' ? ' transition-colors hover:border-emerald-300' : '') . '" data-testid="ls-stat-' . $k . '"><p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">' . $label . '</p><p class="mt-0.5 text-xl font-extrabold ' . $tone . '">' . $val . '</p></' . ($href !== '' ? 'a' : 'div') . '>';
    echo '<div class="grid grid-cols-2 sm:grid-cols-4 gap-3">';
    echo $stat('sent', 'Sent', (string)$stats['sent'], 'text-slate-800');
    echo $stat('waiting', 'Waiting', (string)count($open), 'text-amber-600');
    echo $stat('paid', 'Paid &rarr; Portal Customers', (string)$stats['paid'], 'text-emerald-600', (ls_sid() ? '/staff/company/' : '/admin/company/') . $cid . '/customers');
    echo $stat('collected', 'Collected', money($stats['collected']), 'text-emerald-600');
    echo '</div>';
    echo '<div class="flex flex-wrap items-center gap-2" data-testid="ls-filters">';
    foreach (LS_FILTERS as $k => $label) {
        $on = $k === $f;
        $dot = $k === 'opened' ? '<span class="h-2 w-2 rounded-full bg-emerald-500"></span>' : ($k === 'unopened' ? '<span class="h-2 w-2 rounded-full bg-slate-300"></span>' : '');
        echo '<a href="?' . h(http_build_query(array_filter(['f' => $k === 'all' ? '' : $k, 'q' => $q]))) . '" data-testid="ls-filter-' . $k . '" class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-bold transition-colors ' . ($on ? 'bg-slate-900 text-white' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800') . '">' . $dot . h($label) . ' <span class="opacity-60">' . $counts[$k] . '</span></a>';
    }
    echo '<form method="get" class="ml-auto flex items-center gap-2" data-testid="ls-search-form">' . ($f !== 'all' ? '<input type="hidden" name="f" value="' . h($f) . '">' : '');
    echo '<input name="q" value="' . h($q) . '" placeholder="Search name, email, title" data-testid="ls-search-input" class="w-48 sm:w-56 rounded-full border border-slate-200 bg-white px-3.5 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></form>';
    echo '</div>';
    echo '<div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-400" data-testid="ls-live-indicator"><span class="inline-flex items-center gap-2"><span class="relative flex h-2 w-2"><span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75 animate-ping"></span><span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-500"></span></span>Live &middot; updates automatically</span><span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-emerald-500"></span>Green box = done (email opened, link clicked, paid)</span><span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-rose-500"></span>Red box = declined, with the reason</span><span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm border border-dashed border-slate-400"></span>Gray box = not yet</span></div>';
    echo '<div id="ls-list">' . ls_list_html($company, $shown, $stats['paid'] > 0, $openUid, $q, $f) . '</div>';
    echo '</div></div></main>';
    echo ls_page_js();
    layout_foot();
}

function ls_field_cls(): string { return 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:ring-2 focus:ring-brand-500 focus:border-brand-500'; }
function ls_label_cls(): string { return 'block text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400 mb-1.5'; }

function ls_send_form(array $company): string {
    $cid = (int)$company['id'];
    $old = $_SESSION['ls_old'] ?? []; unset($_SESSION['ls_old']);
    $preLink = (string)($old['payment_link'] ?? '');
    if ($preLink === '' && (int)($_GET['link'] ?? 0) > 0) {
        $st = db()->prepare("SELECT * FROM payment_links WHERE id=? AND company_id=? AND COALESCE(link_kind,'general')<>'sent'");
        $st->execute([(int)$_GET['link'], $cid]);
        if (($l = $st->fetch()) && (!ls_sid() || (int)$l['staff_id'] === ls_sid())) $preLink = ls_link_url($company, $l);
    }
    // This company's General / Specific links, so the pasted link is recognised as you paste it.
    $map = [];
    $st = db()->prepare("SELECT l.*, (SELECT COUNT(*) FROM link_sends s WHERE s.base_link_id=l.id) sends FROM payment_links l WHERE l.company_id=? AND COALESCE(l.link_kind,'general')<>'sent'" . (ls_sid() ? ' AND l.staff_id=' . ls_sid() : ''));
    $st->execute([$cid]);
    foreach ($st->fetchAll() as $l) {
        $spec = (string)$l['link_kind'] === 'specific';
        $map[(string)$l['token']] = ['k' => $spec ? 'specific' : 'general', 't' => (string)$l['title'], 'd' => trim((string)($l['description'] ?? '')), 'a' => $spec ? money((float)$l['amount'], (string)$l['currency']) : '', 'on' => (int)$l['active'], 'x' => trim((string)($l['expired_at'] ?? '')) !== '' ? 1 : 0, 'n' => $spec ? (int)$l['sends'] : 0, 'c' => strtoupper((string)($l['currency'] ?: 'USD'))];
    }
    $in = ls_field_cls(); $lab = ls_label_cls();
    $v = fn(string $k) => h((string)($old[$k] ?? ''));
    $o = '<div class="bg-white rounded-3xl border border-slate-100 shadow-sm overflow-hidden lg:sticky lg:top-20" data-testid="ls-send-card">';
    $o .= '<div class="px-5 pt-5 pb-4 bg-gradient-to-br from-slate-900 to-slate-800 text-white"><p class="text-[10px] font-bold uppercase tracking-[0.2em] text-white/50">Send to a customer</p><h3 class="mt-1 text-lg font-extrabold" data-testid="ls-form-heading">Email a payment link</h3><p class="text-xs text-white/60 mt-1">Paste a link from General or Specific Payment Links and add the customer. The email uses the link\'s own title, description, amount and currency.</p></div>';
    $o .= '<form method="post" action="' . h(ls_base($cid)) . '/send" class="p-5 space-y-4" data-testid="ls-send-form" onsubmit="if(this.dataset.busy){return false;}this.dataset.busy=1;this.querySelectorAll(\'button\').forEach(function(b){b.classList.add(\'opacity-60\',\'pointer-events-none\');});">' . csrf_field();
    $o .= '<div class="grid grid-cols-1 sm:grid-cols-2 gap-3">';
    $o .= '<div><label class="' . $lab . '">Customer name</label><input name="customer_name" required maxlength="190" value="' . $v('customer_name') . '" placeholder="Jane Cooper" data-testid="ls-customer-name-input" class="' . $in . '"></div>';
    $o .= '<div><label class="' . $lab . '">Customer email</label><input name="customer_email" type="email" required maxlength="190" value="' . $v('customer_email') . '" placeholder="jane@example.com" data-testid="ls-customer-email-input" class="' . $in . '"></div>';
    $o .= '</div>';
    $o .= '<div><label class="' . $lab . '">Payment link</label><div class="relative"><span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">&#128279;</span><input name="payment_link" id="lsLink" required value="' . h($preLink) . '" placeholder="Paste the payment link here" autocomplete="off" data-unknown="' . h(ls_sid() ? 'That link was not created by you - paste one of your own General or Specific payment links.' : 'This link is not one of this company\'s General or Specific payment links.') . '" data-testid="ls-payment-link-input" class="' . $in . ' pl-9 font-mono text-xs"></div>';
    $o .= '<div id="lsDetect" class="mt-2 rounded-xl border border-dashed border-slate-200 px-3 py-2.5 text-xs text-slate-400" data-testid="ls-link-detect">Copy ' . (ls_sid() ? 'one of your links' : 'a link') . ' from <a href="' . h(ls_tab_url($cid, 'general')) . '" class="font-semibold text-brand-600 underline">General</a> (customer enters the amount) or <a href="' . h(ls_tab_url($cid, 'specific')) . '" class="font-semibold text-brand-600 underline">Specific</a> (fixed amount) and paste it above.</div></div>';
    $o .= '<div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-3.5" data-testid="ls-email-preview"><p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400 mb-2">Email preview</p>';
    $o .= '<p class="text-xs text-slate-500 break-words"><span class="font-semibold text-slate-600">To:</span> <span id="lsPvTo">-</span></p>';
    $o .= '<p class="text-xs text-slate-500 break-words"><span class="font-semibold text-slate-600">Subject:</span> <span id="lsPvSubj" data-testid="ls-preview-subject">-</span></p>';
    $o .= '<div class="mt-2 rounded-xl bg-white border border-slate-100 p-3"><p class="text-xs text-slate-500">Hi <span id="lsPvName">there</span>, <b id="lsCo">' . h((string)$company['name']) . '</b> has sent you a payment request.</p><p id="lsPvDesc" class="mt-1 text-xs text-slate-600 whitespace-pre-line" data-testid="ls-preview-desc"></p><span class="mt-2 inline-block rounded-full bg-brand-500 px-3 py-1 text-[11px] font-bold text-white" id="lsPvBtn" data-testid="ls-preview-btn">Open payment page</span></div></div>';
    if (!smtp_configured()) $o .= '<div class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2.5 text-xs text-amber-800" data-testid="ls-smtp-warning">&#9888; Email sending (SMTP) is not set up, so emails will wait in the queue. ' . (ls_sid() ? 'Ask the admin to set it up,' : '<a href="/admin/smtp" class="font-semibold underline">Set up SMTP</a>') . ' or use <b>Save without email</b> and share the link yourself.</div>';
    $o .= '<div class="flex flex-col sm:flex-row gap-2 pt-1">';
    $o .= '<button name="send_mode" value="email" class="flex-1 inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-3 text-sm font-bold text-white shadow-sm shadow-brand-500/30 transition-colors hover:bg-brand-600" data-testid="ls-send-email-btn">&#9993; Send to customer</button>';
    $o .= '<button name="send_mode" value="link" class="inline-flex items-center justify-center gap-2 rounded-xl bg-white px-4 py-3 text-sm font-bold text-slate-600 ring-1 ring-slate-200 transition-colors hover:text-slate-900 hover:ring-slate-300" data-testid="ls-create-link-btn">Save without email</button>';
    $o .= '</div></form></div>';
    $o .= '<script>window.LS_LINKS=' . json_encode($map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>';
    return $o;
}

/* Sent links + stats over every send (paid ones included): [sent, paid, collected in USD]. */
function ls_stats(int $cid): array {
    $w = 's.company_id=' . $cid . ' AND COALESCE(s.outside,0)<2' . (ls_sid() ? ' AND s.staff_id=' . ls_sid() : '');
    $sent = (int)db()->query("SELECT COUNT(*) FROM link_sends s WHERE $w")->fetchColumn();
    $po = db()->query("SELECT s.id sid, o.status, o.amount, o.currency, o.fx_usd FROM link_sends s JOIN orders o ON o.link_id=s.link_id WHERE $w AND o.status IN ('paid','partially_refunded','refunded','disputed')")->fetchAll();
    $sum = 0.0;
    foreach ($po as $o) if ((string)$o['status'] === 'paid') $sum += (float)$o['amount'] * ((float)($o['fx_usd'] ?? 0) > 0 ? (float)$o['fx_usd'] : (currency_is_usd((string)$o['currency']) ? 1.0 : 0.0));
    return ['sent' => $sent, 'paid' => count(array_unique(array_column($po, 'sid'))), 'collected' => $sum];
}

/* The waiting cards, 10 per page by default (page size 10 / 50 / 100 / 200 / 300). */
function ls_list_html(array $company, array $rows, bool $anyPaid, string $openUid, string $q, string $f): string {
    $o = '';
    if (!$rows) {
        return $o . '<div class="rounded-3xl border border-dashed border-slate-300 bg-white p-12 text-center" data-testid="ls-empty"><p class="text-3xl">&#9993;&#65039;</p><p class="mt-2 font-bold text-slate-700">' . ($q !== '' || $f !== 'all' ? 'No waiting links match this view' : ($anyPaid ? 'Nothing waiting - every sent link is paid' : 'No links sent yet')) . '</p><p class="mt-1 text-sm text-slate-400">Only links the customer has not paid yet show here (not opened, opened, declined, pending). Paid ones are under Portal Customers.</p></div>';
    }
    [$per, $page, $allowed] = pager_params(10);
    $total = count($rows);
    $page = min($page, max(1, (int)ceil($total / $per)));
    $o .= '<div class="space-y-3" data-testid="ls-list">';
    foreach (array_slice($rows, ($page - 1) * $per, $per) as $r) $o .= ls_card($company, $r, $openUid);
    $o .= '</div>';
    $extra = array_filter(['f' => $f === 'all' ? '' : $f, 'q' => $q]);
    return $o . '<div class="mt-3 bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">' . str_replace('border-t border-slate-100', '', pager_bar($total, $page, $per, $allowed, ls_tab_url((int)$company['id'], 'sent'), $extra, 'ls-pager')) . '</div>';
}

/* Full history of the links sent to one customer - used on the Customers / All Customers pages. */
function ls_customer_history_html(array $company, array $sends): string {
    if (!$sends) return '';
    $o = '<div class="mt-6 bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="customer-sent-links"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800 text-sm">&#9993; Payment links sent to this customer</h3><p class="text-xs text-slate-400">Email, opens, retries, declines and payment</p></div><div class="divide-y divide-slate-100">';
    foreach ($sends as $s) {
        $orders = link_send_orders($s);
        [$sk, $slabel, $scls] = link_send_state($s, $orders, link_send_mail_row((int)$s['mail_id']));
        $uidH = h((string)$s['uid']);
        $o .= '<details class="group" data-testid="customer-sent-link-' . $uidH . '"' . ($sk === 'paid' ? '' : ' open') . '><summary class="list-none cursor-pointer select-none px-5 py-3 flex items-center gap-3"><span class="min-w-0 flex-1"><span class="block font-semibold text-slate-800 break-words">' . h((string)$s['title']) . '</span><span class="block text-[11px] text-slate-400">Sent to ' . h((string)$s['customer_email']) . ' &middot; ' . h(date('M j, Y H:i', strtotime((string)($s['emailed_at'] ?: $s['created_at'])))) . '</span></span>';
        $o .= '<span class="inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-bold ring-1 ' . $scls . '">' . h($slabel) . '</span><span class="text-slate-300 transition-transform group-open:rotate-180">&#9662;</span></summary>';
        $o .= '<div class="px-5 pb-4">' . ls_timeline_html($company, $s, $orders, false) . '</div></details>';
    }
    return $o . '</div></div>';
}

/* Green when the customer opened the email (or the link), gray when not opened yet. */
function ls_open_pill(array $s, array $orders): string {
    $uidH = h((string)$s['uid']);
    if (trim((string)($s['bounced_at'] ?? '')) !== '') return '<span class="inline-flex items-center gap-1 rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-bold text-rose-700" data-testid="ls-open-pill-' . $uidH . '" data-open="bounced">&#9993; Bounced</span>';
    if (link_send_is_outside($s) && (int)$s['email_count'] === 0) return '<span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-bold text-indigo-700" data-testid="ls-open-pill-' . $uidH . '" data-open="outside" title="You shared this Specific link outside the panel">&#8599; Sent outside</span>';
    if (ls_opened($s) || $orders) {
        $last = (string)($s['last_open_at'] ?: ($s['last_view_at'] ?: ''));
        return '<span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-emerald-500 px-2 py-0.5 text-[11px] font-bold text-white" data-testid="ls-open-pill-' . $uidH . '" data-open="yes">&#9993; Opened' . ((int)$s['open_count'] > 1 ? ' ×' . (int)$s['open_count'] : '') . ($last !== '' ? ' &middot; ' . h(date('M j, H:i', strtotime($last))) : '') . '</span>';
    }
    if ((int)$s['email_count'] === 0) return '<span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-400" data-testid="ls-open-pill-' . $uidH . '" data-open="no">&#128279; Not emailed</span>';
    return '<span class="inline-flex items-center gap-1 rounded-full bg-slate-200 px-2 py-0.5 text-[11px] font-bold text-slate-500" data-testid="ls-open-pill-' . $uidH . '" data-open="no">&#9993; Not opened</span>';
}

function ls_card(array $company, array $r, string $openUid): string {
    $s = $r['s']; $orders = $r['orders']; [$sk, $slabel, $scls] = $r['state'];
    $uid = (string)$s['uid']; $uidH = h($uid);
    $out = link_send_is_outside($s);
    $url = $out ? link_send_pay_url($s) : link_send_url($s);
    $amt = link_send_amount_label($s);
    $paid = array_values(array_filter($orders, fn($o) => !in_array((string)$o['status'], ['failed', 'pending'], true)));
    if ($amt === '' && $paid) $amt = money((float)$paid[0]['amount'], (string)$paid[0]['currency']);
    $name = trim((string)$s['customer_name']) ?: (string)$s['customer_email'];
    $ini = strtoupper(implode('', array_map(fn($p) => mb_substr($p, 0, 1), array_slice(preg_split('/\s+/', $name) ?: ['?'], 0, 2))));
    $opened = ls_opened($s) || $orders;
    $bad = in_array($sk, ['declined', 'bounced', 'failed'], true);
    $avatar = $out && $sk === 'pending' ? 'bg-amber-400 text-white' : ($sk === 'paid' || $sk === 'closed' || ($opened && !$bad) ? 'bg-emerald-500 text-white' : ($bad ? 'bg-rose-500 text-white' : 'bg-slate-200 text-slate-500'));
    $edge = $bad && $sk !== 'declined' ? 'border-l-rose-400' : ($opened ? 'border-l-emerald-500' : 'border-l-slate-300');
    $o = '<details class="group rounded-2xl bg-white border border-slate-100 border-l-4 ' . $edge . ' shadow-sm transition-shadow hover:shadow-md open:shadow-md' . ($openUid === $uid ? ' ring-2 ring-brand-300' : '') . '" data-uid="' . $uidH . '" data-opened="' . ($opened ? '1' : '0') . '" data-outside="' . ($out ? '1' : '0') . '" data-testid="ls-card-' . $uidH . '"' . ($openUid === $uid ? ' open' : '') . '>';
    $o .= '<summary class="list-none cursor-pointer select-none rounded-2xl p-4 flex flex-wrap sm:flex-nowrap items-center gap-x-3.5 gap-y-2 ' . ($opened ? 'bg-emerald-50/40' : '') . '" data-testid="ls-card-summary-' . $uidH . '">';
    $o .= '<span class="h-10 w-10 shrink-0 rounded-2xl grid place-items-center text-sm font-extrabold ' . $avatar . '">' . h($ini !== '' ? $ini : '?') . '</span>';
    $o .= '<div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-x-2 gap-y-0.5"><span class="font-bold text-slate-800 break-words" data-testid="ls-card-name-' . $uidH . '">' . h($name) . '</span><span class="text-xs text-slate-400 break-words" data-testid="ls-card-email-' . $uidH . '">' . h((string)$s['customer_email']) . '</span>' . ls_open_pill($s, $orders) . '</div>';
    $o .= '<p class="text-sm text-slate-600 break-words" data-testid="ls-card-title-' . $uidH . '">' . h((string)$s['title']) . '</p>';
    $o .= '<div class="mt-1 flex flex-wrap items-center gap-1.5 text-[10px] font-bold uppercase tracking-wide">';
    $o .= '<span class="rounded-full px-1.5 py-0.5 ' . ((string)$s['kind'] === 'specific' ? 'bg-violet-100 text-violet-700' : 'bg-sky-100 text-sky-700') . '">' . h((string)$s['kind']) . '</span>';
    if (!currency_is_usd((string)$s['currency'])) $o .= '<span class="rounded-full px-1.5 py-0.5 bg-amber-100 text-amber-800" data-testid="ls-card-currency-' . $uidH . '" title="Paid through PayPal only">' . h(strtoupper((string)$s['currency'])) . '</span>';
    if (!ls_sid() && (int)($s['staff_id'] ?? 0) > 0) $o .= '<span class="rounded-full px-1.5 py-0.5 bg-amber-100 text-amber-800" data-testid="ls-card-staff-' . $uidH . '">by ' . h(ls_staff_name((int)$s['staff_id'])) . '</span>';
    $o .= '<span class="normal-case tracking-normal font-medium text-slate-400">' . ($out ? 'Shared outside &middot; first used ' . h(date('M j, H:i', strtotime((string)$s['created_at']))) . ((int)$s['email_count'] > 0 ? ' &middot; emailed ' . h(date('M j, H:i', strtotime((string)$s['emailed_at']))) : '') : ((int)$s['email_count'] > 0 ? 'Sent ' : 'Saved ') . h(date('M j, H:i', strtotime((string)($s['emailed_at'] ?: $s['created_at']))))) . ((int)$s['email_count'] > 1 ? ' &middot; ' . (int)$s['email_count'] . ' emails' : '') . '</span>';
    $o .= '<span class="normal-case tracking-normal font-medium text-slate-400" title="Link opens · payment attempts" data-testid="ls-card-stats-' . $uidH . '">&middot; &#128064; ' . (int)$s['view_count'] . ' &middot; &#128179; ' . count($orders) . '</span>';
    $o .= '</div></div>';
    $o .= '<div class="order-last sm:order-none w-full sm:w-auto shrink-0 flex sm:block items-center justify-between gap-2 pl-[3.375rem] sm:pl-0 sm:text-right"><p class="font-extrabold text-slate-800" data-testid="ls-card-amount-' . $uidH . '">' . ($amt !== '' ? h($amt) : '<span class="text-xs font-bold text-indigo-600">Customer enters amount' . (currency_is_usd((string)$s['currency']) ? '' : ' in ' . h(strtoupper((string)$s['currency']))) . '</span>') . '</p>';
    $o .= '<span class="sm:mt-1 inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-bold ring-1 ' . $scls . '" data-testid="ls-card-status-' . $uidH . '">' . h($slabel) . '</span></div>';
    $confirm = $out ? 'Remove ' . h(addslashes($name)) . ' from this list? The Specific link is switched off so nobody can pay it, and it goes back to Specific Payment Links (off).' : 'Delete this sent link for ' . h(addslashes($name)) . '? The customer\\\'s link stops working and it is removed from this log.';
    if ($sk !== 'paid' && $sk !== 'closed') $o .= '<form method="post" action="' . h(ls_base((int)$company['id'])) . '/sent/' . (int)$s['id'] . '/delete" class="shrink-0" onclick="event.stopPropagation()" onsubmit="return confirm(\'' . $confirm . '\')">' . csrf_field() . '<button type="submit" title="Delete this sent link" aria-label="Delete this sent link" class="grid h-8 w-8 place-items-center rounded-lg text-slate-300 transition-colors hover:bg-rose-50 hover:text-rose-500" data-testid="ls-delete-' . $uidH . '">&#128465;</button></form>';
    $o .= '<span class="shrink-0 text-slate-300 transition-transform group-open:rotate-180">&#9662;</span>';
    $o .= '</summary>';
    $o .= '<div class="border-t border-slate-100 px-5 py-5 grid grid-cols-1 md:grid-cols-5 gap-6">';
    $o .= '<div class="md:col-span-3">' . ls_timeline_html($company, $s, $orders) . '</div>';
    $o .= '<div class="md:col-span-2 space-y-3">' . ls_card_side($company, $s, $orders, $url, $sk) . '</div>';
    $o .= '</div></details>';
    return $o;
}

function ls_timeline_html(array $company, array $s, array $orders, bool $live = true): string {
    $cid = (int)$company['id']; $uidH = h((string)$s['uid']);
    // The whole step box takes the colour: green = done, solid green = paid, red = declined, amber = waiting, dashed gray = not yet.
    $box = ['done' => 'border-emerald-300 bg-emerald-50', 'open' => 'border-emerald-300 bg-emerald-50', 'paid' => 'border-emerald-600 bg-emerald-500 shadow-sm shadow-emerald-200', 'bad' => 'border-rose-300 bg-rose-50', 'wait' => 'border-amber-300 bg-amber-50', 'muted' => 'border-slate-200 bg-slate-50', 'todo' => 'border-dashed border-slate-300 bg-white'];
    $mark = ['done' => ['bg-emerald-500 text-white', '&#10003;'], 'open' => ['bg-emerald-500 text-white', '&#10003;'], 'paid' => ['bg-white text-emerald-600', '&#10003;'], 'bad' => ['bg-rose-500 text-white', '&#10005;'], 'wait' => ['bg-amber-400 text-white', '&#8987;'], 'muted' => ['bg-slate-300 text-white', '&#8211;'], 'todo' => ['bg-white ring-2 ring-inset ring-slate-300', '']];
    $ink = ['done' => 'text-emerald-800', 'open' => 'text-emerald-800', 'paid' => 'text-white', 'bad' => 'text-rose-800', 'wait' => 'text-amber-800', 'muted' => 'text-slate-400', 'todo' => 'text-slate-500'];
    $sub = ['done' => 'text-emerald-700', 'open' => 'text-emerald-700', 'paid' => 'text-emerald-50', 'bad' => 'text-rose-700', 'wait' => 'text-amber-700', 'muted' => 'text-slate-400', 'todo' => 'text-slate-400'];
    $o = '<div class="rounded-2xl border border-slate-100 bg-white p-4 shadow-sm" data-testid="ls-timeline-card-' . $uidH . '">';
    $o .= '<div class="mb-4 flex items-center justify-between gap-2"><p class="flex items-center gap-2 text-sm font-extrabold text-slate-800">&#128339; Payment timeline</p>' . ($live ? '<span class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-emerald-600" data-testid="ls-timeline-live-' . $uidH . '"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span>live</span>' : '') . '</div>';
    $o .= '<ol class="relative" data-testid="ls-timeline-' . $uidH . '">';
    $rows = link_send_timeline($s, $orders);
    $last = count($rows) - 1;
    foreach ($rows as $i => $t) {
        [$at, $ico, $title, $detail, $tn] = $t;
        $ouid = (string)($t[5] ?? '');
        $tn = isset($box[$tn]) ? $tn : 'done';
        $next = $rows[$i + 1][4] ?? 'todo';
        $o .= '<li data-testid="ls-tl-item-' . $uidH . '-' . $i . '" data-tone="' . h($tn) . '">';
        $o .= '<div class="flex gap-3 rounded-xl border px-3 py-2.5 transition-colors ' . $box[$tn] . '" data-testid="ls-tl-box-' . $uidH . '-' . $i . '">';
        $o .= '<span class="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full text-xs font-black ' . $mark[$tn][0] . '">' . $mark[$tn][1] . '</span><div class="min-w-0 flex-1">';
        $o .= '<div class="flex flex-wrap items-baseline justify-between gap-x-3"><p class="text-sm font-bold ' . $ink[$tn] . '" data-testid="ls-tl-title-' . $uidH . '-' . $i . '"><span class="mr-1">' . $ico . '</span>' . h($title) . '</p>';
        if ($at !== '') $o .= '<p class="text-[11px] ' . ($tn === 'paid' ? 'text-emerald-100' : 'text-slate-400') . '">' . h(date('M j, Y H:i', strtotime((string)$at))) . '</p>';
        $o .= '</div>';
        if (!empty($t['lines'])) {
            $o .= '<div class="mt-1 space-y-0.5 text-xs ' . $sub[$tn] . '" data-testid="ls-tl-detail-' . $uidH . '-' . $i . '">';
            foreach ($t['lines'] as [$lk, $lv]) $o .= '<p class="break-words"><span class="font-bold">' . h($lk) . ':</span> ' . h($lv) . '</p>';
            $o .= '</div>';
        } elseif (trim($detail) !== '') $o .= '<p class="mt-0.5 text-xs ' . $sub[$tn] . ' break-words" data-testid="ls-tl-detail-' . $uidH . '-' . $i . '">' . h($detail) . '</p>';
        if (!empty($t['subs'])) {
            $o .= '<div class="mt-2 space-y-1.5">';
            foreach ($t['subs'] as $k => [$st, $line, $stTone]) {
                $o .= '<div class="rounded-lg border bg-white px-2.5 py-1.5 text-[11px] ' . ($stTone === 'open' ? 'border-emerald-300 text-emerald-800' : 'border-slate-200 text-slate-500') . '" data-testid="ls-tl-email-' . $uidH . '-' . $k . '" data-opened="' . ($stTone === 'open' ? '1' : '0') . '"><p class="font-semibold break-words">&#9993; ' . h($st) . '</p><p class="break-words">' . h($line) . '</p></div>';
            }
            $o .= '</div>';
        }
        if ($ouid !== '' && !ls_sid()) $o .= '<a href="/admin/company/' . $cid . '/txn/' . h($ouid) . '" class="mt-1 inline-block text-[11px] font-semibold hover:underline ' . ($tn === 'paid' ? 'text-white underline' : 'text-brand-600') . '" data-testid="ls-tl-txn-' . h($ouid) . '">View transaction &rarr;</a>';
        $o .= '</div></div>';
        if ($i < $last) $o .= '<span class="ml-[1.45rem] block h-2.5 w-0.5 ' . ($next === 'todo' ? 'bg-slate-200' : 'bg-emerald-300') . '"></span>';
        $o .= '</li>';
    }
    return $o . '</ol></div>';
}

function ls_card_side(array $company, array $s, array $orders, string $url, string $sk = ''): string {
    $cid = (int)$company['id']; $uidH = h((string)$s['uid']); $sid = (int)$s['id'];
    $out = link_send_is_outside($s);
    $btn = 'inline-flex items-center justify-center gap-1.5 rounded-xl px-3 py-2 text-xs font-bold transition-colors';
    $o = '<div><p class="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 mb-1.5">' . ($out ? 'Specific link you shared outside the panel' : 'Customer\'s private link') . '</p><div class="flex items-center gap-2"><textarea readonly rows="1" data-autosize onclick="this.select()" data-testid="ls-link-url-' . $uidH . '" class="min-w-0 flex-1 rounded-lg bg-slate-50 px-2.5 py-1.5 font-mono text-[11px] text-slate-500 outline-none resize-none overflow-hidden break-all leading-snug align-middle">' . h($url) . '</textarea><button type="button" onclick="navigator.clipboard.writeText(\'' . h($url) . '\');this.textContent=\'Copied!\'" data-testid="ls-copy-link-' . $uidH . '" class="text-xs font-bold text-brand-600 whitespace-nowrap">Copy</button></div></div>';
    $pl = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $pl->execute([(int)$s['link_id']]);
    $priv = $pl->fetch() ?: [];
    if ($priv) $o .= '<div class="flex items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2.5"><span class="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Gateway</span><span class="text-xs font-bold text-slate-700 text-right" data-testid="ls-gateway-' . $uidH . '">' . h(ls_gw_label($priv)) . '</span></div>';
    if (trim((string)($s['short_code'] ?? '')) !== '') { $short = link_send_short_url($s); $o .= '<div class="flex items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2.5"><span class="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Short address (works from Spam)</span><span class="flex items-center gap-2"><span class="font-mono text-xs font-bold text-slate-700" data-testid="ls-short-url-' . $uidH . '">' . h((string)preg_replace('#^https?://#', '', $short)) . '</span><button type="button" onclick="navigator.clipboard.writeText(\'' . h($short) . '\');this.textContent=\'Copied!\'" data-testid="ls-copy-short-' . $uidH . '" class="text-xs font-bold text-brand-600 whitespace-nowrap">Copy</button></span></div>'; }
    if (trim((string)$s['description']) !== '') $o .= '<div class="rounded-xl bg-slate-50 px-3 py-2.5"><p class="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Description sent</p><p class="mt-0.5 text-xs text-slate-600 whitespace-pre-line" data-testid="ls-desc-' . $uidH . '">' . h((string)$s['description']) . '</p></div>';
    $fails = array_values(array_filter($orders, fn($x) => (string)$x['status'] === 'failed'));
    if ($fails) {
        $fail = end($fails);
        $d = decline_info($fail);
        $later = (string)(end($orders)['status'] ?? '') !== 'failed';
        $o .= '<div class="rounded-xl bg-rose-50 border border-rose-100 px-3 py-2.5" data-testid="ls-decline-' . $uidH . '"><p class="text-[10px] font-bold uppercase tracking-[0.16em] text-rose-400">' . ($later ? 'Earlier attempt declined' : 'Why it was declined') . (count($fails) > 1 ? ' · ' . count($fails) . ' declines' : '') . '</p><p class="mt-0.5 text-sm font-bold text-rose-700">' . h($d['reason'] !== '' ? $d['reason'] : 'Declined') . '</p><p class="mt-1 text-[11px] text-rose-600/80">Customer sees: ' . h($d['customer_why']) . '</p>' . (!$later ? '<p class="mt-1.5 text-[11px] font-semibold text-rose-700">' . (ls_sid() ? 'Not going through? Ask the admin to switch the gateway.' : 'Not going through? Switch the gateway in <b>Edit &amp; resend</b> below.') . '</p>' : '') . '</div>';
    }
    if (trim((string)($s['bounced_at'] ?? '')) !== '') $o .= '<div class="rounded-xl bg-rose-50 border border-rose-100 px-3 py-2.5 text-xs text-rose-700" data-testid="ls-bounce-' . $uidH . '"><b>Email bounced:</b> ' . h((string)$s['bounce_reason']) . '. ' . (ls_sid() ? 'Ask the admin to correct the address.' : 'Use <b>Edit &amp; resend</b> to correct the address.') . '</div>';
    if ($sk === 'closed' && ($c = link_send_closed($s))) {
        // Paid another way: this link is switched off so the customer cannot pay twice.
        $o .= '<div class="rounded-xl bg-emerald-500 px-3 py-2.5 text-xs font-semibold text-white" data-testid="ls-closed-note-' . $uidH . '">&#10003; ' . h($c['label']) . ($c['ref'] !== '' ? ' (the same Specific link you sent the customer yourself)' : '') . '. This link was switched off so nobody can pay it twice. The customer is under Portal Customers.</div>';
        if ($c['ref'] !== '' && !ls_sid()) $o .= '<a href="/admin/company/' . $cid . '/txn/' . h($c['ref']) . '" class="' . $btn . ' bg-white text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-closed-txn-' . $uidH . '">View the payment &rarr;</a>';
        return $o;
    }
    if (ls_paid_at($orders) > 0) {
        // Paid: nothing left to send - the customer is under Portal Customers (the list itself shows waiting links only).
        $o .= '<div class="rounded-xl bg-emerald-500 px-3 py-2.5 text-xs font-semibold text-white" data-testid="ls-paid-note-' . $uidH . '">&#10003; Paid' . ($out ? ' on the link you sent outside the panel' : '') . '. Added to Portal Customers' . (!ls_sid() ? ' and All Customers' : '') . '.</div>';
        $o .= '<div class="flex flex-wrap gap-2 pt-1"><a href="' . h($url) . '" target="_blank" class="' . $btn . ' bg-white text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-open-link-' . $uidH . '">Open &#8599;</a>';
        $o .= '<a href="' . h(ls_customer_url($cid, (string)end($orders)['customer_email'])) . '" class="' . $btn . ' bg-white text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-view-customer-' . $uidH . '">Customer</a></div>';
        return $o;
    }
    $o .= '<div class="flex flex-wrap gap-2 pt-1">';
    $o .= '<form method="post" action="' . h(ls_base($cid)) . '/sent/' . $sid . '/resend" onsubmit="if(this.dataset.busy){return false;}this.dataset.busy=1;">' . csrf_field() . '<button class="' . $btn . ' bg-slate-900 text-white hover:bg-slate-700" data-testid="ls-resend-' . $uidH . '">&#9993; ' . ((int)$s['email_count'] > 0 ? 'Resend' : 'Email it') . '</button></form>';
    $o .= '<a href="' . h($url) . '" target="_blank" class="' . $btn . ' bg-white text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-open-link-' . $uidH . '">Open &#8599;</a>';
    if ($orders) $o .= '<a href="' . h(ls_customer_url($cid, (string)end($orders)['customer_email'])) . '" class="' . $btn . ' bg-white text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-view-customer-' . $uidH . '">Customer</a>';
    $lk = db()->prepare('SELECT active FROM payment_links WHERE id=?'); $lk->execute([(int)$s['link_id']]);
    $active = (int)$lk->fetchColumn() === 1;
    if (ls_sid()) return $o . (!$active ? '<span class="' . $btn . ' text-slate-400" data-testid="ls-link-off-' . $uidH . '">Link turned off by admin</span>' : '') . '</div>';
    $o .= '<form method="post" action="' . h(ls_base($cid)) . '/' . (int)$s['link_id'] . '/toggle">' . csrf_field() . '<button class="' . $btn . ' ' . ($active ? 'text-slate-400 hover:text-amber-600' : 'text-amber-600 hover:text-emerald-600') . '" data-testid="ls-toggle-' . $uidH . '">' . ($active ? 'Disable link' : 'Link disabled · enable') . '</button></form>';
    $o .= '</div>';
    $o .= ls_edit_form($company, $s);
    return $o;
}

/* Gateway the customer's link charges through: every gateway configured for this company right now. */
function ls_gateway_select(array $company, array $s, ?array $old, string $in, string $lab, string $uidH): string {
    $cid = (int)$company['id'];
    $pl = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $pl->execute([(int)$s['link_id']]);
    $priv = $pl->fetch();
    if (!$priv) return '';
    $cur = link_method_key($priv);
    // Short labels for the narrow column: "Authorize.Net · Maverick", "NMI · Cliq", "PayPal - Card".
    $opts = currency_is_usd((string)($priv['currency'] ?? 'USD')) ? array_map(fn($l) => (string)preg_replace('/ — [^·]*· /u', ' · ', $l), configured_card_gateway_accounts($cid)) : []; // non-USD: PayPal only
    if (paypal_configured($cid)) { $opts['paypal'] = 'PayPal - Card'; $opts['paypal_express'] = 'PayPal'; }
    if (!isset($opts[$cur])) $opts = [$cur => link_gateway_label($priv) . ' (current)'] + $opts;
    $sel = $old !== null ? (string)($old['pay_method'] ?? $cur) : $cur;
    $o = '<div><label class="' . $lab . '">Gateway</label><select name="pay_method" data-testid="ls-edit-gateway-' . $uidH . '" class="' . $in . '">';
    foreach ($opts as $k => $label) $o .= '<option value="' . h($k) . '"' . ($k === $sel ? ' selected' : '') . '>' . h($label) . ($k === $cur ? ' - current' : '') . '</option>';
    $o .= '</select><input type="hidden" name="pay_method_was" value="' . h($cur) . '"><p class="mt-1 text-[11px] text-slate-400">Payment not going through? Pick another gateway, then Save &amp; resend.</p></div>';
    return $o;
}

/* Inline "Edit & resend": fix a wrong email / name / title / description (or swap the link) and send again. */
function ls_edit_form(array $company, array $s): string {
    $cid = (int)$company['id']; $uidH = h((string)$s['uid']);
    $in = ls_field_cls(); $lab = ls_label_cls();
    $bl = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $bl->execute([(int)$s['base_link_id']]);
    $base = $bl->fetch();
    // Values typed before a failed save come back, with the panel open.
    $old = $_SESSION['ls_edit_old'][(int)$s['id']] ?? null;
    unset($_SESSION['ls_edit_old'][(int)$s['id']]);
    $v = fn(string $k, string $cur) => h($old !== null ? (string)($old[$k] ?? '') : $cur);
    $o = '<details class="rounded-2xl border border-slate-200 bg-slate-50/60" data-ls-edit="1" data-testid="ls-edit-' . $uidH . '"' . ($old !== null || trim((string)($s['bounced_at'] ?? '')) !== '' ? ' open' : '') . '>';
    $o .= '<summary class="list-none cursor-pointer select-none px-3.5 py-2.5 text-xs font-bold text-slate-700 flex items-center justify-between" data-testid="ls-edit-toggle-' . $uidH . '"><span>&#9998; Edit &amp; resend</span><span class="text-slate-400 font-medium">wrong email? fix it here</span></summary>';
    $o .= '<form method="post" action="' . h(ls_base($cid)) . '/sent/' . (int)$s['id'] . '/edit" class="px-3.5 pb-3.5 space-y-2.5" data-testid="ls-edit-form-' . $uidH . '" onsubmit="if(this.dataset.busy){return false;}this.dataset.busy=1;">' . csrf_field();
    $o .= '<div><label class="' . $lab . '">Customer name</label><input name="customer_name" required maxlength="190" value="' . $v('customer_name', (string)$s['customer_name']) . '" data-testid="ls-edit-name-' . $uidH . '" class="' . $in . '"></div>';
    $o .= '<div><label class="' . $lab . '">Customer email</label><input name="customer_email" type="email" required maxlength="190" value="' . $v('customer_email', (string)$s['customer_email']) . '" data-testid="ls-edit-email-' . $uidH . '" class="' . $in . '"></div>';
    $o .= ls_gateway_select($company, $s, $old, $in, $lab, $uidH);
    if (link_send_is_outside($s)) $o .= '<p class="rounded-xl bg-indigo-50 px-3 py-2 text-[11px] text-indigo-700" data-testid="ls-edit-outside-note-' . $uidH . '">The customer keeps the same Specific link you sent them (same amount). Save &amp; resend emails it to them from here.</p>';
    else $o .= '<div><label class="' . $lab . '">Payment link</label><input name="payment_link" value="' . $v('payment_link', $base ? ls_link_url($company, $base) : '') . '" placeholder="Paste a General or Specific link" data-testid="ls-edit-link-' . $uidH . '" class="' . $in . ' font-mono text-xs"><p class="mt-1 text-[11px] text-slate-400">Leave as is to keep the same link and amount.</p></div>';
    $o .= '<div class="flex flex-wrap gap-2 pt-1"><button name="mode" value="resend" class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-brand-500 px-3 py-2 text-xs font-bold text-white hover:bg-brand-600" data-testid="ls-edit-resend-' . $uidH . '">&#9993; Save &amp; resend</button><button name="mode" value="save" class="inline-flex items-center justify-center rounded-xl bg-white px-3 py-2 text-xs font-bold text-slate-600 ring-1 ring-slate-200 hover:text-slate-900" data-testid="ls-edit-save-' . $uidH . '">Save only</button></div>';
    return $o . '</form></details>';
}

function ls_page_js(): string {
    return <<<'JS'
<script>
(function(){
  var L=document.getElementById('lsLink');
  if(L){
    var M=window.LS_LINKS||{},det=document.getElementById('lsDetect');
    var nm=document.querySelector('[data-testid=ls-customer-name-input]'),em=document.querySelector('[data-testid=ls-customer-email-input]'),co=document.getElementById('lsCo').textContent;
    var hint=det.innerHTML,cur=null;
    function tok(v){v=(v||'').trim();if(!v)return null;var p=v;try{p=new URL(v,location.origin).pathname;}catch(e){}var a=p.split('/').filter(Boolean);return a.length?{go:a[0]==='go',t:a[a.length-1]}:null;}
    function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
    function detect(){var k=tok(L.value);cur=null;
      if(!k){det.className='mt-2 rounded-xl border border-dashed border-slate-200 px-3 py-2.5 text-xs text-slate-400';det.innerHTML=hint;det.dataset.state='empty';pv();return;}
      var m=M[k.t];
      if(k.go||!m){det.className='mt-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5 text-xs text-rose-700';det.textContent=k.go?'That is a customer\u2019s private link - paste a link from General or Specific Payment Links.':L.dataset.unknown;det.dataset.state='bad';pv();return;}
      if(m.x){det.className='mt-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-xs text-emerald-800';det.textContent='\u201c'+m.t+'\u201d was already paid, so it has expired. Create a new Specific link for this customer.';det.dataset.state='expired';pv();return;}
      if(!m.on){det.className='mt-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-800';det.textContent='\u201c'+m.t+'\u201d is disabled - enable it first, or paste another link.';det.dataset.state='off';pv();return;}
      cur=m;var spec=m.k==='specific';
      det.className='mt-2 rounded-xl border px-3 py-2.5 text-xs flex items-center gap-2 '+(spec?'border-violet-200 bg-violet-50 text-violet-800':'border-sky-200 bg-sky-50 text-sky-800');
      det.innerHTML='<span class="rounded-full px-2 py-0.5 text-[10px] font-bold '+(spec?'bg-violet-600 text-white':'bg-sky-600 text-white')+'">'+(spec?'SPECIFIC':'GENERAL')+'</span><span class="font-semibold break-words" data-testid="ls-detect-title">'+esc(m.t)+'</span><span class="ml-auto font-extrabold whitespace-nowrap" data-testid="ls-detect-amount">'+(spec?esc(m.a):'Customer enters amount'+(m.c!=='USD'?' in '+esc(m.c):''))+'</span>';
      det.classList.add('flex-wrap');
      if(m.d)det.innerHTML+='<span class="basis-full text-[11px] text-slate-600 whitespace-pre-line break-words" data-testid="ls-detect-desc">'+esc(m.d)+'</span>';
      if(spec&&m.n>0)det.innerHTML+='<span class="basis-full text-[11px] font-semibold text-amber-700" data-testid="ls-specific-already-sent">Already sent to '+m.n+' customer'+(m.n>1?'s':'')+' - Specific links are one per customer and expire once paid.</span>';
      det.dataset.state=m.k;
      pv();}
    function pv(){var amt=cur&&cur.k==='specific'?cur.a:'';
      document.getElementById('lsPvTo').textContent=(nm.value||'Customer')+(em.value?' <'+em.value+'>':'');
      document.getElementById('lsPvSubj').textContent=(cur?cur.t:'Payment')+(amt?' - '+amt:'')+' - '+co;
      document.getElementById('lsPvName').textContent=nm.value||'there';
      document.getElementById('lsPvDesc').textContent=cur?cur.d:'';
      document.getElementById('lsPvBtn').textContent=amt?('Pay '+amt):'Open payment page';}
    L.addEventListener('input',detect);L.addEventListener('paste',function(){setTimeout(detect,0);});
    [nm,em].forEach(function(x){x.addEventListener('input',pv);});detect();
  }
  var list=document.getElementById('ls-list');
  if(list){setInterval(function(){
    if(document.hidden)return;
    var a=document.activeElement;if(a&&list.contains(a)&&/INPUT|TEXTAREA|SELECT/.test(a.tagName))return;
    if(list.querySelector('details[data-ls-edit][open]'))return;
    var open=[].map.call(list.querySelectorAll('details[data-uid][open]'),function(x){return x.dataset.uid;});
    var u=new URL(location.href);u.searchParams.set('frag','1');u.searchParams.delete('open');
    fetch(u.toString(),{credentials:'same-origin'}).then(function(r){return r.ok?r.text():null;}).then(function(h){if(!h||h.indexOf('data-testid="ls-')<0)return;
      list.innerHTML=h;list.querySelectorAll('details[data-uid]').forEach(function(el){el.open=open.indexOf(el.dataset.uid)>=0;});}).catch(function(){});
  },10000);}
})();
</script>
JS;
}

/* Shared validation of the customer fields (title, description and currency come from the link). */
function ls_customer_input(): array {
    return [
        'customer_name' => trim((string)($_POST['customer_name'] ?? '')),
        'customer_email' => strtolower(trim((string)($_POST['customer_email'] ?? ''))),
        'payment_link' => trim((string)($_POST['payment_link'] ?? '')),
        'pay_method' => trim((string)($_POST['pay_method'] ?? '')),
    ];
}
function ls_customer_error(array $in): string {
    if ($in['customer_name'] === '') return 'Enter the customer\'s name.';
    if (!filter_var($in['customer_email'], FILTER_VALIDATE_EMAIL)) return 'Enter a valid customer email address.';
    return '';
}
function ls_clean(array $in): array {
    return ['name' => mb_substr($in['customer_name'], 0, 190), 'email' => mb_substr($in['customer_email'], 0, 190)];
}

function admin_link_send_create(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $back = ls_tab_url($cid, 'sent');
    $in = ls_customer_input();
    $email = (string)($_POST['send_mode'] ?? 'email') !== 'link';
    $err = ls_customer_error($in);
    $base = null;
    if ($err === '') [$base, $err] = ls_resolve_link($cid, $in['payment_link']);
    if ($err !== '') { $_SESSION['ls_old'] = $in; flash_set('error', $err); redirect($back); }
    $s = link_send_create($company, $base, ls_clean($in) + ['staff_id' => ls_sid()], $email);
    if (!empty($s['_duplicate'])) {
        flash_set('success', 'Already sent to ' . $s['customer_email'] . ' a moment ago - no second email was sent.');
        redirect($back . '?open=' . rawurlencode((string)$s['uid']));
    }
    flash_set('success', $email
        ? 'Payment link sent to ' . $s['customer_name'] . ' (' . $s['customer_email'] . ').' . (smtp_configured() ? ' The timeline turns green when they really open it.' : ' SMTP is not set up yet, so the email is waiting in the queue.')
        : 'Payment link saved for ' . $s['customer_name'] . ' - copy it from the card below or press Email it.');
    redirect($back . '?open=' . rawurlencode((string)$s['uid']));
}

function ls_find_send(array $company, int $sid): array {
    $st = db()->prepare('SELECT * FROM link_sends WHERE id=? AND company_id=?' . (ls_sid() ? ' AND staff_id=' . ls_sid() : '')); $st->execute([$sid, (int)$company['id']]);
    $s = $st->fetch();
    if (!$s) { flash_set('error', 'Sent link not found.'); redirect(ls_tab_url((int)$company['id'], 'sent')); }
    return $s;
}

function admin_link_send_resend(array $company, int $sid): void {
    csrf_check();
    $s = ls_find_send($company, $sid);
    $back = ls_tab_url((int)$company['id'], 'sent') . '?open=' . rawurlencode((string)$s['uid']);
    if (link_send_just_emailed($s)) { flash_set('success', 'Already emailed to ' . $s['customer_email'] . ' less than a minute ago - no second email was sent.'); redirect($back); }
    $s = link_send_email($company, $s);
    flash_set('success', 'Payment link emailed again to ' . $s['customer_email'] . '.');
    redirect($back);
}

/* Trash: remove an unpaid send from the log and switch off the customer's private link. */
function admin_link_send_delete(array $company, int $sid): void {
    csrf_check();
    $back = ls_tab_url((int)$company['id'], 'sent');
    $s = ls_find_send($company, $sid);
    $orders = link_send_orders($s);
    if (in_array(link_send_state($s, $orders, null)[0], ['paid', 'closed'], true)) { flash_set('error', 'This link was paid - it already lives under Customers and Recent Transactions.'); redirect($back); }
    db()->prepare("UPDATE mail_queue SET status='failed', last_error=? WHERE id=? AND status IN ('queued','retrying')")->execute(['Cancelled - sent link deleted', (int)$s['mail_id']]);
    if (link_send_is_outside($s)) {
        // The card stays hidden (so it is not added back); the Specific link is switched off and returns to its tab.
        db()->prepare('UPDATE link_sends SET outside=2 WHERE id=?')->execute([$sid]);
        link_send_event($sid, 'removed', 'Removed from Links Sent to Customers; Specific link switched off');
        db()->prepare("UPDATE payment_links SET active=0 WHERE id=? AND link_kind='specific'")->execute([(int)$s['link_id']]);
        flash_set('success', 'Removed. "' . $s['title'] . '" is switched off and back under Specific Payment Links.');
        redirect($back);
    }
    db()->prepare('DELETE FROM link_send_events WHERE send_id=?')->execute([$sid]);
    db()->prepare('DELETE FROM link_sends WHERE id=?')->execute([$sid]);
    // Declined / pending attempts keep their transaction records, so their link is only switched off.
    if ($orders) db()->prepare("UPDATE payment_links SET active=0 WHERE id=? AND link_kind='sent'")->execute([(int)$s['link_id']]);
    else db()->prepare("DELETE FROM payment_links WHERE id=? AND link_kind='sent'")->execute([(int)$s['link_id']]);
    flash_set('success', 'Sent link for ' . ($s['customer_name'] ?: $s['customer_email']) . ' deleted.');
    redirect($back);
}

function admin_link_send_edit(array $company, int $sid): void {
    csrf_check();
    $cid = (int)$company['id'];
    $s = ls_find_send($company, $sid);
    $back = ls_tab_url($cid, 'sent') . '?open=' . rawurlencode((string)$s['uid']);
    $in = ls_customer_input();
    if (link_send_is_outside($s)) $in['payment_link'] = ''; // a link sent outside keeps its own Specific link
    $err = ls_customer_error($in);
    $base = null;
    if ($err === '' && $in['payment_link'] !== '') {
        [$base, $lerr] = ls_resolve_link($cid, $in['payment_link']);
        // Unchanged link (even if it was disabled since) keeps the current link and amount.
        if (!$base) {
            $bl = db()->prepare('SELECT token FROM payment_links WHERE id=?'); $bl->execute([(int)$s['base_link_id']]);
            $tok = (string)$bl->fetchColumn();
            if ($tok === '' || !str_ends_with(rtrim((string)(parse_url($in['payment_link'], PHP_URL_PATH) ?: $in['payment_link']), '/'), '/' . $tok)) $err = $lerr;
        }
    }
    // Gateway: only when the admin changed it (otherwise a swapped link keeps its own gateway).
    $gw = null;
    if ($err === '' && $in['pay_method'] !== '' && $in['pay_method'] !== (string)($_POST['pay_method_was'] ?? '')) {
        $gw = pay_method_validate($cid, $in['pay_method']);
        if ($gw === null) $err = 'That gateway is not configured for this company any more - pick another one.';
        elseif (!currency_is_usd($effCur = (string)($base && (int)$base['id'] !== (int)$s['base_link_id'] ? $base['currency'] : $s['currency'])) && !in_array($gw[0], ['paypal', 'paypal_express'], true)) $err = 'This is a ' . strtoupper($effCur) . ' link - it can only be paid through PayPal.';
    }
    if ($err !== '') { $_SESSION['ls_edit_old'][$sid] = $in; flash_set('error', $err); redirect($back); }
    $s = link_send_update($s, ls_clean($in), $base, $gw);
    if ((string)($_POST['mode'] ?? 'resend') === 'resend') {
        if (link_send_just_emailed($s)) { flash_set('success', 'Saved. It was emailed less than a minute ago, so no second email was sent.'); redirect($back); }
        $s = link_send_email($company, $s);
        flash_set('success', 'Saved and sent again to ' . $s['customer_email'] . '.');
    } else {
        flash_set('success', 'Changes saved.');
    }
    redirect($back);
}
