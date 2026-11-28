<?php
declare(strict_types=1);

/* Admin > Users: per-user IP restriction (create form fields, management panel, actions). */

function ip_switch_html(bool $on): string {
    return '<span class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors ' . ($on ? 'bg-emerald-500' : 'bg-slate-300') . '">'
        . '<span class="inline-block h-4 w-4 rounded-full bg-white shadow transition-transform ' . ($on ? 'translate-x-6' : 'translate-x-1') . '"></span></span>';
}

function staff_ip_badge(array $u): string {
    if ((int)($u['ip_restrict'] ?? 0) !== 1) return '';
    $n = staff_ip_active_count((int)$u['id']);
    if ($n === 0) return '';
    return '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold" data-testid="user-ip-badge-' . (int)$u['id'] . '" title="Can only sign in from ' . $n . ' approved IP address' . ($n === 1 ? '' : 'es') . '">&#128274; IP LOCKED &middot; ' . $n . '</span>';
}

function staff_ip_create_fields(): string {
    $my = access_client_ip();
    $tpl = '<div class="flex flex-wrap items-center gap-2" data-ip-row>'
        . '<input name="ips[]" maxlength="64" placeholder="e.g. 203.0.113.25" data-testid="new-user-ip-input-__N__" class="w-52 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-mono outline-none focus:ring-2 focus:ring-brand-500">'
        . '<input name="ip_labels[]" maxlength="60" placeholder="Label (optional), e.g. Office line 1" data-testid="new-user-ip-label-__N__" class="flex-1 min-w-[160px] rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-brand-500">'
        . '<button type="button" onclick="this.closest(\'[data-ip-row]\').remove()" data-testid="new-user-ip-remove-__N__" title="Remove this IP" class="text-sm font-bold px-3 py-1.5 rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-100">&times;</button></div>';
    $o = '<div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3" data-testid="new-user-ip-section">';
    $o .= '<label class="flex items-start gap-3 cursor-pointer" data-testid="new-user-ip-toggle-label">';
    $o .= '<input type="checkbox" name="ip_restrict" value="1" class="peer sr-only" data-testid="new-user-ip-toggle" onchange="document.getElementById(\'newIpBox\').classList.toggle(\'hidden\',!this.checked);if(this.checked&&!document.querySelector(\'#newIpRows [data-ip-row]\'))plIpAdd(\'\');">';
    $o .= '<span class="relative mt-0.5 inline-flex h-6 w-11 shrink-0 rounded-full bg-slate-300 transition-colors peer-checked:bg-emerald-500 after:absolute after:left-1 after:top-1 after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow after:transition-transform peer-checked:after:translate-x-5"></span>';
    $o .= '<span><span class="block text-sm font-bold text-slate-700">IP restriction</span><span class="block text-xs text-slate-500">Turn on to let this user sign in <b>only</b> from the office IP addresses you add here. Leave it off, or add no IPs, and they can sign in from anywhere.</span></span></label>';
    $o .= '<div id="newIpBox" class="hidden space-y-2 pl-14">';
    $o .= '<div id="newIpRows" class="space-y-2" data-testid="new-user-ip-rows"></div>';
    $o .= '<div class="flex flex-wrap items-center gap-2">';
    $o .= '<button type="button" onclick="plIpAdd(\'\')" data-testid="new-user-ip-add" class="text-xs font-bold px-3 py-2 rounded-lg bg-white border border-slate-200 text-slate-700 hover:border-brand-500 hover:text-brand-600">+ Add IP</button>';
    if ($my !== '') $o .= '<button type="button" onclick="plIpAdd(\'' . h($my) . '\')" data-testid="new-user-ip-add-mine" class="text-xs font-semibold px-3 py-2 rounded-lg text-brand-600 hover:bg-brand-50">Use my current IP (<span class="font-mono">' . h($my) . '</span>)</button>';
    $o .= '</div></div></div>';
    $o .= '<template id="ipRowTpl">' . $tpl . '</template>';
    $o .= '<script>var plIpN=0;function plIpAdd(ip){var box=document.getElementById("newIpRows");var rows=box.querySelectorAll("[data-ip-row] input[name=\'ips[]\']");for(var i=0;i<rows.length;i++){if(!rows[i].value){rows[i].value=ip;rows[i].focus();return;}}plIpN++;var d=document.createElement("div");d.innerHTML=document.getElementById("ipRowTpl").innerHTML.replace(/__N__/g,plIpN);var r=d.firstElementChild;box.appendChild(r);var inp=r.querySelector("input");inp.value=ip;inp.focus();}</script>';
    return $o;
}

function staff_ip_status_text(bool $on, int $active): string {
    if (!$on) return 'Off &mdash; this user can sign in from anywhere.';
    if ($active === 0) return 'On, but no active IP yet &mdash; they can still sign in from anywhere until you add or turn on an IP.';
    return 'On &mdash; sign-in allowed <b>only</b> from the ' . $active . ' active IP address' . ($active === 1 ? '' : 'es') . ' below.';
}

function staff_ip_panel(array $u): string {
    $sid = (int)$u['id'];
    $rules = staff_ip_rules($sid);
    $on = (int)($u['ip_restrict'] ?? 0) === 1;
    $active = count(array_filter($rules, fn($r) => (int)$r['enabled'] === 1));
    $locked = $on && $active > 0;
    $base = '/admin/users/' . $sid . '/ip';
    $my = access_client_ip();
    $o = '<div id="user-ip-' . $sid . '" class="mt-3 rounded-xl border px-3 py-3 ' . ($locked ? 'border-amber-200 bg-amber-50/50' : 'border-slate-100 bg-slate-50') . '" data-testid="user-ip-panel-' . $sid . '">';
    $o .= '<div class="flex flex-wrap items-center justify-between gap-2">';
    $o .= '<div class="min-w-0"><p class="text-[11px] font-semibold text-slate-400 uppercase">&#128274; IP restriction</p><p class="text-xs text-slate-600" data-testid="user-ip-status-' . $sid . '">' . staff_ip_status_text($on, $active) . '</p></div>';
    $o .= '<form method="post" action="' . $base . '/restrict">' . csrf_field() . '<input type="hidden" name="on" value="' . ($on ? 0 : 1) . '">';
    $o .= '<button data-testid="user-ip-toggle-' . $sid . '" title="Turn IP restriction ' . ($on ? 'off' : 'on') . '" class="flex items-center gap-2 text-xs font-bold ' . ($on ? 'text-emerald-700' : 'text-slate-500') . '">' . ip_switch_html($on) . ($on ? 'ON' : 'OFF') . '</button></form></div>';
    if ($rules) {
        $o .= '<div class="mt-2 divide-y divide-slate-200/70 rounded-lg border border-slate-200 bg-white" data-testid="user-ip-list-' . $sid . '">';
        foreach ($rules as $r) {
            $rid = (int)$r['id'];
            $en = (int)$r['enabled'] === 1;
            $o .= '<div class="flex flex-wrap items-center gap-2 px-3 py-2" data-testid="user-ip-row-' . $rid . '">';
            $o .= '<span class="font-mono text-sm font-semibold ' . ($en ? 'text-slate-800' : 'text-slate-400 line-through') . '" data-testid="user-ip-value-' . $rid . '">' . h($r['ip']) . '</span>';
            if (trim((string)$r['label']) !== '') $o .= '<span class="text-xs text-slate-500">' . h($r['label']) . '</span>';
            $o .= '<span class="ml-auto flex items-center gap-2">';
            $o .= '<form method="post" action="' . $base . '/' . $rid . '/toggle">' . csrf_field() . '<input type="hidden" name="on" value="' . ($en ? 0 : 1) . '"><button data-testid="user-ip-row-toggle-' . $rid . '" title="Turn this IP ' . ($en ? 'off' : 'on') . '" class="flex items-center gap-1.5 text-[11px] font-bold ' . ($en ? 'text-emerald-700' : 'text-slate-400') . '">' . ip_switch_html($en) . ($en ? 'ON' : 'OFF') . '</button></form>';
            $o .= '<form method="post" action="' . $base . '/' . $rid . '/delete" onsubmit="return confirm(\'Delete IP ' . h($r['ip']) . '?\')">' . csrf_field() . '<button data-testid="user-ip-row-delete-' . $rid . '" class="text-[11px] font-semibold px-2.5 py-1 rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-100">Delete</button></form>';
            $o .= '</span></div>';
        }
        $o .= '</div>';
    }
    $o .= '<form method="post" action="' . $base . '/add" class="mt-2 flex flex-wrap items-center gap-2" data-testid="user-ip-add-form-' . $sid . '">' . csrf_field();
    $o .= '<input name="ip" required maxlength="64" placeholder="IP address, e.g. 203.0.113.25" data-testid="user-ip-add-input-' . $sid . '" class="w-56 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-mono outline-none focus:ring-2 focus:ring-brand-500">';
    $o .= '<input name="label" maxlength="60" placeholder="Label (optional)" data-testid="user-ip-add-label-' . $sid . '" class="flex-1 min-w-[140px] rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm outline-none focus:ring-2 focus:ring-brand-500">';
    $o .= '<button data-testid="user-ip-add-btn-' . $sid . '" class="text-xs font-bold text-white bg-slate-700 hover:bg-slate-800 rounded-lg px-4 py-2">+ Add IP</button>';
    if ($my !== '') $o .= '<button type="button" onclick="this.form.ip.value=\'' . h($my) . '\';this.form.ip.focus()" data-testid="user-ip-add-mine-' . $sid . '" class="text-[11px] font-semibold text-brand-600 hover:text-brand-700">Use my IP (<span class="font-mono">' . h($my) . '</span>)</button>';
    $o .= '</form></div>';
    return $o;
}

/* POST /admin/users/{id}/ip/restrict | add | {ipId}/toggle | {ipId}/delete */
function admin_user_ip_route(int $sid, array $seg, string $method): void {
    if ($method !== 'POST') redirect('/admin/users');
    csrf_check();
    $st = db()->prepare('SELECT * FROM staff_users WHERE id=?');
    $st->execute([$sid]);
    $u = $st->fetch();
    if (!$u) { flash_set('error', 'User not found.'); redirect('/admin/users'); }
    $name = (string)$u['username'];
    $act = (string)($seg[4] ?? '');
    $on = (int)($_POST['on'] ?? 0) === 1 ? 1 : 0;
    if ($act === 'restrict') {
        db()->prepare('UPDATE staff_users SET ip_restrict=? WHERE id=?')->execute([$on, $sid]);
        $hint = ($on && staff_ip_active_count($sid) === 0) ? ' Add an IP address - until then they can still sign in from anywhere.' : '';
        flash_set('success', 'IP restriction turned ' . ($on ? 'ON' : 'OFF') . ' for "' . $name . '".' . $hint);
    } elseif ($act === 'add') {
        $first = staff_ip_rules($sid) === [];
        $err = staff_ip_add($sid, (string)($_POST['ip'] ?? ''), (string)($_POST['label'] ?? ''));
        if ($err !== '') { flash_set('error', $err); }
        else {
            // The first IP added to an unrestricted user switches the restriction on.
            if ($first && (int)$u['ip_restrict'] !== 1) db()->prepare('UPDATE staff_users SET ip_restrict=1 WHERE id=?')->execute([$sid]);
            flash_set('success', 'IP ' . staff_ip_normalize((string)$_POST['ip']) . ' added for "' . $name . '".' . ($first && (int)$u['ip_restrict'] !== 1 ? ' IP restriction is now ON.' : ''));
        }
    } elseif (ctype_digit($act) && in_array($seg[5] ?? '', ['toggle', 'delete'], true)) {
        $toggle = $seg[5] === 'toggle';
        $q = db()->prepare($toggle ? 'UPDATE staff_ips SET enabled=? WHERE id=? AND staff_id=?' : 'DELETE FROM staff_ips WHERE id=? AND staff_id=?');
        $q->execute($toggle ? [$on, (int)$act, $sid] : [(int)$act, $sid]);
        if ($q->rowCount() === 0) flash_set('error', 'That IP address was not found for "' . $name . '".');
        else flash_set('success', $toggle ? 'IP turned ' . ($on ? 'ON' : 'OFF') . ' for "' . $name . '".' : 'IP deleted for "' . $name . '".');
    }
    redirect('/admin/users#user-ip-' . $sid);
}

/* Login page view for a blocked staff sign-in (wrong network): illustration, IP, attempts, admin notice. */
function staff_ip_restricted_html(string $ip, ?array $block): string {
    $n = (int)($block['attempts'] ?? 0);
    $notified = !empty($block['notified']);
    $o = '<div class="pl-pop bg-white rounded-3xl shadow-xl border-2 border-slate-900 overflow-hidden" data-testid="login-restricted">';
    $o .= '<div class="bg-gradient-to-b from-rose-50 to-white px-6 pt-5"><img src="/assets/restricted.webp?v=' . (int)@filemtime(APP_ROOT . '/assets/restricted.webp') . '" alt="Account restricted" width="520" height="520" class="pl-bob mx-auto h-52 w-auto" data-testid="login-restricted-image"></div>';
    $o .= '<div class="px-6 pb-6 text-center">';
    $o .= '<h2 class="text-2xl font-extrabold text-slate-900" data-testid="login-restricted-title">Account restricted</h2>';
    $o .= '<p class="mt-2 text-sm text-slate-600">' . ($block === null ? 'You were signed out because this network is not on your approved office list.' : 'This account can only be opened from your approved office network.') . '</p>';
    $o .= '<div class="mt-4 inline-flex items-center gap-2 rounded-full bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white"><span class="h-2 w-2 rounded-full bg-rose-400"></span>Your IP <span class="font-mono" data-testid="login-restricted-ip">' . h($ip) . '</span></div>';
    if ($notified) {
        $o .= '<div class="mt-5 flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-left" data-testid="login-restricted-notified">'
            . '<svg class="mt-0.5 h-6 w-6 shrink-0 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l8.9 5.3a2 2 0 002.2 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>'
            . '<div><p class="text-sm font-extrabold text-amber-900">Your admin has been notified</p><p class="text-xs text-amber-800">After ' . $n . ' attempts from this IP, an alert with your username, IP address, location and device was sent to the admin.</p></div></div>';
    } elseif ($n >= STAFF_BLOCK_ALERT_AT) {
        $o .= '<p class="mt-5 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700" data-testid="login-restricted-contact">' . $n . ' attempts from this IP. Please contact your admin to get access.</p>';
    } elseif ($n > 0) {
        $dots = '';
        for ($i = 1; $i <= STAFF_BLOCK_ALERT_AT; $i++) $dots .= '<span class="h-2.5 w-8 rounded-full ' . ($i <= $n ? 'bg-rose-500' : 'bg-slate-200') . '"></span>';
        $o .= '<div class="mt-5" data-testid="login-restricted-attempts"><div class="flex justify-center gap-1.5">' . $dots . '</div><p class="mt-2 text-xs text-slate-500">Attempt <b>' . $n . '</b> of ' . STAFF_BLOCK_ALERT_AT . ' &middot; on the ' . STAFF_BLOCK_ALERT_AT . 'rd your admin is notified</p></div>';
    }
    $o .= '<a href="/admin/login" data-testid="login-restricted-back" class="mt-6 inline-flex w-full justify-center rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 py-2.5 text-sm font-semibold text-white shadow-lg shadow-indigo-200 hover:opacity-95">Back to sign in</a>';
    $o .= '<p class="mt-3 text-[11px] text-slate-400">In the office and still blocked? Ask your admin to add this IP to your account.</p>';
    return $o . '</div></div>';
}
