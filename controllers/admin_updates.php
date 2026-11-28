<?php
declare(strict_types=1);

/* /admin/updates: everything new across the companies (lib/updates.php), newest first. */

const UPD_STATES = [
    'settled' => ['Settled', 'bg-emerald-50 text-emerald-700 border-emerald-200'], 'on_the_way' => ['On the way', 'bg-amber-50 text-amber-700 border-amber-200'],
    'returned' => ['Returned', 'bg-rose-50 text-rose-700 border-rose-200'], 'review' => ['Under review', 'bg-amber-50 text-amber-700 border-amber-200'],
    'won' => ['Won', 'bg-emerald-50 text-emerald-700 border-emerald-200'], 'lost' => ['Lost', 'bg-rose-50 text-rose-700 border-rose-200'],
    'limited' => ['Permanently limited', 'bg-red-50 text-red-600 border-red-200'], 'restored' => ['Restored', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    'refunded' => ['Refunded', 'bg-slate-50 text-slate-600 border-slate-200'], 'closed' => ['Closed', 'bg-slate-50 text-slate-600 border-slate-200'],
];

function upd_filter(): array {
    $kind = isset(UPD_KINDS[(string)($_GET['kind'] ?? '')]) ? (string)$_GET['kind'] : '';
    $cid = (int)($_GET['cid'] ?? 0);
    $w = []; $a = [];
    if ($kind !== '') { $w[] = 'u.kind=?'; $a[] = $kind; }
    if ($cid > 0) { $w[] = 'u.company_id=?'; $a[] = $cid; }
    return ['kind' => $kind, 'cid' => $cid, 'where' => $w ? ' WHERE ' . implode(' AND ', $w) : '', 'args' => $a];
}

function upd_row_html(array $u): string {
    [, $icon, $tone] = UPD_KINDS[$u['kind']] ?? ['', '&#128276;', 'bg-slate-100 text-slate-600'];
    if ($u['kind'] === 'pp_status') [$icon, $tone] = ['restored' => ['&#9989;', 'bg-emerald-100 text-emerald-700'], 'review' => ['&#128992;', 'bg-orange-100 text-orange-700'], 'limited' => ['&#128308;', 'bg-red-100 text-red-600']][(string)$u['state']] ?? [$icon, $tone];
    $st = UPD_STATES[(string)$u['state']] ?? null;
    if ($u['kind'] === 'pp_status' && (string)$u['state'] === 'review') $st = ['Under review', 'bg-orange-50 text-orange-700 border-orange-200'];
    $o = '<a href="' . h((string)$u['url']) . '" class="flex items-start gap-3 px-4 sm:px-5 py-3 border-t border-slate-100 hover:bg-slate-50 transition-colors ' . ($u['seen'] ? '' : 'bg-rose-50/40') . '" data-testid="upd-row-' . (int)$u['id'] . '">';
    $o .= '<span class="h-9 w-9 shrink-0 rounded-xl grid place-items-center text-base ' . $tone . '">' . $icon . '</span><span class="min-w-0 flex-1">';
    $o .= '<span class="flex flex-wrap items-center gap-1.5"><span class="font-bold text-slate-800" data-testid="upd-title-' . (int)$u['id'] . '">' . h((string)$u['title']) . '</span>';
    if (!$u['seen']) $o .= '<span class="text-[10px] font-bold uppercase tracking-wide bg-rose-600 text-white rounded-full px-1.5 py-0.5" data-testid="upd-new-' . (int)$u['id'] . '">New</span>';
    if ($st) $o .= '<span class="text-[10px] font-semibold border rounded-full px-2 py-0.5 ' . $st[1] . '" data-testid="upd-state-' . (int)$u['id'] . '">' . $st[0] . '</span>';
    $o .= '</span><span class="block text-xs text-slate-500 mt-0.5 break-words"><span class="font-semibold text-slate-600">' . h((string)$u['company_name']) . '</span>' . ((string)$u['detail'] !== '' ? ' &middot; ' . str_replace('{brand}', h(brand_name()), h((string)$u['detail'])) : '') . '</span></span>';
    $ts = strtotime((string)$u['happened_at']) ?: 0;
    return $o . '<span class="shrink-0 text-right text-[11px] text-slate-400 whitespace-nowrap"><span class="block font-semibold text-slate-500">' . h(ppm_local($ts, 'g:i A')) . '</span>ET</span></a>';
}

function admin_updates_page(): void {
    $f = upd_filter();
    $per = 50; $page = max(1, (int)($_GET['page'] ?? 1));
    $cnt = db()->prepare('SELECT COUNT(*) FROM pl_updates u' . $f['where']); $cnt->execute($f['args']); $total = (int)$cnt->fetchColumn();
    $pages = max(1, (int)ceil($total / $per)); $page = min($page, $pages);
    $st = db()->prepare('SELECT u.*, c.name AS company_name FROM pl_updates u JOIN companies c ON c.id=u.company_id' . $f['where'] . ' ORDER BY u.happened_at DESC, u.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($f['args']); $rows = $st->fetchAll();
    $kinds = []; foreach (db()->query('SELECT kind, COUNT(*) n, SUM(CASE WHEN seen=0 THEN 1 ELSE 0 END) u FROM pl_updates GROUP BY kind')->fetchAll() as $k) $kinds[$k['kind']] = $k;
    $companies = db()->query('SELECT id, name FROM companies ORDER BY enabled DESC, name')->fetchAll();
    $last = (int)global_get('upd_scan_at', '0');
    $q = fn(array $p) => '/admin/updates' . (($s = http_build_query(array_filter($p + ['kind' => $f['kind'], 'cid' => $f['cid'] ?: '']))) !== '' ? '?' . $s : '');

    layout_head('Updates'); admin_topbar();
    echo '<main class="max-w-5xl mx-auto px-3 sm:px-4 py-6 sm:py-8" data-testid="updates-page">'; render_flashes();
    echo '<div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 mb-5"><div><div class="flex items-center gap-2 text-xs text-slate-400 mb-1"><a href="/admin" class="hover:text-slate-600">Dashboard</a><span>&rsaquo;</span><span>Updates</span></div>';
    echo '<h1 class="text-xl sm:text-2xl font-extrabold text-slate-800">&#128276; Updates</h1><p class="text-sm text-slate-500 max-w-2xl">Everything new in every company, picked up automatically: money withdrawn to a bank (as soon as PayPal e-mails the transfer), payments sent, PayPal Working Capital repayments, new chargebacks and their results, and new direct PayPal payments.</p></div>';
    echo '<form method="post" action="/admin/updates/check?' . h(http_build_query(array_filter(['kind' => $f['kind'], 'cid' => $f['cid'] ?: '']))) . '" class="shrink-0 text-right">' . csrf_field() . '<button class="text-xs font-semibold text-white bg-slate-900 hover:bg-slate-700 rounded-lg px-3 py-2" data-testid="upd-check-btn">&#8635; Check PayPal now</button><p class="text-[11px] text-slate-400 mt-1" data-testid="upd-last-check">' . ($last ? 'Last checked ' . h(date('M j, H:i', $last)) . ' UTC' : 'Not checked yet') . ' &middot; automatic every few minutes</p></form></div>';

    $chip = fn(bool $on) => 'inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors ' . ($on ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-400');
    echo '<div class="flex flex-wrap items-center gap-1.5 mb-4" data-testid="upd-filters"><a href="' . h($q(['kind' => '', 'page' => ''])) . '" class="' . $chip($f['kind'] === '') . '" data-testid="upd-kind-all">All <span class="opacity-60">' . array_sum(array_map(fn($k) => (int)$k['n'], $kinds)) . '</span></a>';
    foreach (UPD_KINDS as $k => [$label, $icon]) {
        $u = (int)($kinds[$k]['u'] ?? 0);
        echo '<a href="' . h($q(['kind' => $k, 'page' => ''])) . '" class="' . $chip($f['kind'] === $k) . '" data-testid="upd-kind-' . $k . '">' . $icon . ' ' . $label . ' <span class="opacity-60">' . (int)($kinds[$k]['n'] ?? 0) . '</span>' . ($u ? '<span class="ml-0.5 rounded-full bg-rose-600 text-white text-[10px] font-bold px-1.5" data-testid="upd-kind-new-' . $k . '">' . $u . ' new</span>' : '') . '</a>';
    }
    echo '<form method="get" class="ml-auto">' . ($f['kind'] !== '' ? '<input type="hidden" name="kind" value="' . h($f['kind']) . '">' : '') . '<select name="cid" onchange="this.form.submit()" class="rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs" data-testid="upd-company-select"><option value="">All companies</option>';
    foreach ($companies as $c) echo '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === $f['cid'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select></form></div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="upd-list">';
    if (!$rows) echo '<div class="p-10 text-center text-sm text-slate-400" data-testid="upd-empty">Nothing here yet. New withdrawals, payments sent, chargebacks and direct PayPal payments will appear here by themselves.</div>';
    $day = ''; $unseen = [];
    foreach ($rows as $u) {
        $ts = strtotime((string)$u['happened_at']) ?: 0; $d = ppm_local($ts, 'Y-m-d');
        if ($d !== $day) {
            $day = $d; $today = ppm_local(time(), 'Y-m-d');
            $lbl = $d === $today ? 'Today' : ($d === ppm_local(time() - 86400, 'Y-m-d') ? 'Yesterday' : ppm_local($ts, 'l, M j, Y'));
            echo '<div class="px-4 sm:px-5 py-2 bg-slate-50 border-t border-slate-100 text-[11px] font-bold uppercase tracking-wide text-slate-500" data-testid="upd-day-' . $d . '">' . h($lbl) . '</div>';
        }
        echo upd_row_html($u);
        if (!$u['seen']) $unseen[] = (int)$u['id'];
    }
    echo '</div>';
    if ($pages > 1) {
        echo '<div class="flex items-center justify-between mt-4 text-xs text-slate-500" data-testid="upd-pager"><span>Page ' . $page . ' of ' . $pages . ' &middot; ' . $total . ' updates</span><span class="flex gap-2">';
        if ($page > 1) echo '<a href="' . h($q(['page' => $page - 1])) . '" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50" data-testid="upd-prev">&larr; Newer</a>';
        if ($page < $pages) echo '<a href="' . h($q(['page' => $page + 1])) . '" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50" data-testid="upd-next">Older &rarr;</a>';
        echo '</span></div>';
    }
    echo '<p class="text-[11px] text-slate-400 mt-4">Times in US Eastern (as PayPal shows them). PayPal lists new activity in its books up to ~3 hours late; bank transfers show up earlier from PayPal\'s transfer e-mail. Opening this page marks the new items as seen.</p>';
    echo '</main>'; layout_foot();
    if ($unseen) db()->exec('UPDATE pl_updates SET seen=1 WHERE id IN (' . implode(',', $unseen) . ')');
}

function admin_updates_ping(): void {
    header('Content-Type: application/json');
    $l = db()->query('SELECT u.id, u.title, u.detail, u.url, c.name AS company FROM pl_updates u JOIN companies c ON c.id=u.company_id WHERE u.seen=0 ORDER BY u.id DESC LIMIT 1')->fetch();
    echo json_encode(['unseen' => upd_unseen_count(), 'latest' => $l ? ['id' => (int)$l['id'], 'title' => (string)$l['title'], 'company' => (string)$l['company'], 'url' => (string)$l['url']] : null]);
}

function admin_updates_check(): void {
    csrf_check();
    @set_time_limit(240);
    $r = upd_scan_run(99, true);
    $ok = count(array_filter($r['pp'], fn($x) => !empty($x['ok'])));
    $bad = count($r['pp']) - $ok;
    flash_set('success', 'Checked ' . $ok . ' PayPal account' . ($ok === 1 ? '' : 's') . ': ' . $r['new'] . ' new update' . ($r['new'] === 1 ? '' : 's') . '.' . ($bad ? ' ' . $bad . ' account(s) did not answer - they are checked again automatically.' : ''));
    redirect('/admin/updates' . (($s = http_build_query(array_filter(['kind' => (string)($_GET['kind'] ?? ''), 'cid' => (string)($_GET['cid'] ?? '')]))) !== '' ? '?' . $s : ''));
}
