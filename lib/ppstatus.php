<?php
declare(strict_types=1);

/* PayPal account status per company, read by AI from PayPal's e-mails in the company inbox:
 * under review (orange), permanently limited (dim red), restored / normal (white). An admin override wins. */

const PPST_SCAN_EVERY = 900;
const PPST_LABELS = ['' => 'Normal', 'review' => 'PayPal under review', 'limited' => 'PayPal permanently limited'];
const PPST_SUBJECTS = ['limit', 'review', 'restor', 'lifted', 'permanent', 'suspend', 'reinstat', 'account access', 'information', 'action required', 'unlock', 'closed', 'resolved', 'verify'];

function ppst_get(int $cid): array {
    $j = json_decode((string)setting_get($cid, 'ppst', ''), true);
    return (is_array($j) ? $j : []) + ['ai' => '', 'manual' => 'auto', 'reason' => '', 'subject' => '', 'mail_at' => '', 'at' => ''];
}
function ppst_put(int $cid, array $s): void { setting_set($cid, 'ppst', json_encode($s)); }
/* '' | review | limited - what the colour shows. */
function ppst_state(int $cid): string { $s = ppst_get($cid); return ppst_eff((string)$s['manual'], (string)$s['ai']); }
function ppst_eff(string $manual, string $ai): string {
    if ($manual === 'normal') return '';
    if (in_array($manual, ['review', 'limited'], true)) return $manual;
    return in_array($ai, ['review', 'limited'], true) ? $ai : '';
}
/* Tailwind classes for a card / row / bar in this state. */
function ppst_tone(string $st): string {
    return ['review' => 'bg-orange-50 border-orange-300', 'limited' => 'bg-red-50 border-red-200'][$st] ?? 'bg-white border-slate-100';
}
function ppst_badge(int $cid): string {
    $st = ppst_state($cid);
    if ($st === '') return '';
    $c = $st === 'review' ? 'bg-orange-100 text-orange-700 ring-orange-200' : 'bg-red-100 text-red-600 ring-red-200';
    return '<span class="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full ring-1 ' . $c . '" data-testid="ppst-badge-' . $cid . '">' . ($st === 'review' ? '&#9888;' : '&#9940;') . ' ' . PPST_LABELS[$st] . '</span>';
}

/* Rules first (fast, no AI needed); the AI decides the e-mails the rules cannot. */
function ppst_rule(string $subject, string $text): string {
    $t = mb_strtolower($subject . ' ' . mb_substr($text, 0, 4000));
    if (preg_match('/permanently limited|permanent(ly)? limitation|account (has been |is )?(permanently )?closed|we.{0,20}(will|can) no longer (offer|provide).{0,40}(service|paypal)|decided to permanently/', $t)) return 'limited';
    if (preg_match('/limitation (has been |was )?(lifted|removed)|(access|account).{0,30}(restored|reinstated|unlocked)|no longer limited|limitation.{0,15}resolved|you can (now )?use your account (again|as usual)/', $t)) return 'restored';
    if (preg_match('/account (access )?(has been |is |was )?(temporarily )?limited|under review|we.{0,10}reviewing your account|(limited|restricted) (your |some )?account|account (is )?on hold|need(s)? more information|action required on your account|suspended/', $t)) return 'review';
    return '';
}
function ppst_ai(string $subject, string $text): array {
    if (!empty($GLOBALS['PPST_NO_AI']) || !ai_available()) return [];
    $sys = 'You read e-mails a merchant received from PayPal about their PayPal BUSINESS ACCOUNT standing. Reply with ONE JSON object only.';
    $prompt = "Classify this e-mail. Return JSON {\"status\": one of \"under_review\" (account limited / restricted / on hold / under review / PayPal asks for documents or more information to keep using the account), \"restored\" (limitation lifted, access restored, account back to normal), \"permanently_limited\" (account permanently limited / closed / PayPal will no longer do business), \"unrelated\" (payments received, receipts, transfers, invoices, disputes about one sale, marketing, security codes, policy updates, anything not about the account's standing)}, \"reason\": short plain reason (max 15 words)}.\n"
        . "Only an e-mail really sent by PayPal about THIS account counts; forwarded tips or newsletters are unrelated.\n\nSubject: " . $subject . "\n\nE-mail:\n" . mb_substr($text, 0, 6000);
    $out = ai_generate($prompt, $sys, 0.0, 40);
    if (!preg_match('/\{.*\}/s', $out, $m) || !is_array($j = json_decode($m[0], true))) return [];
    $map = ['under_review' => 'review', 'restored' => 'restored', 'permanently_limited' => 'limited', 'unrelated' => ''];
    $st = strtolower(trim((string)($j['status'] ?? '')));
    return isset($map[$st]) ? ['status' => $map[$st], 'reason' => mb_substr(trim((string)($j['reason'] ?? '')), 0, 160)] : [];
}
/* review | restored | limited | '' for one e-mail. */
function ppst_classify(string $subject, string $text): array {
    $ai = ppst_ai($subject, $text);
    if ($ai) return $ai + ['by' => 'ai'];
    return ['status' => ppst_rule($subject, $text), 'reason' => '', 'by' => 'rules'];
}
function ppst_is_paypal(string $fromEmail): bool { return (bool)preg_match('/@([a-z0-9-]+\.)*paypal\.[a-z.]+$/i', trim($fromEmail)); }

/* Read new PayPal e-mails in the company inbox (oldest first) and move the status. $client: IMAP client or a test mock. */
function ppst_scan(array $company, $client = null): array {
    $cid = (int)$company['id'];
    $lock = @fopen(DATA_DIR . '/.ppst-' . $cid . '.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return ['ok' => true, 'read' => 0, 'state' => ppst_state($cid), 'changed' => false, 'busy' => true]; }
    try { return ppst_scan_locked($company, $client); }
    finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
}
function ppst_scan_locked(array $company, $client): array {
    $cid = (int)$company['id'];
    $client = $client ?? ($GLOBALS['PL_IMAP_MOCK'] ?? imap_connect_for_company($cid, 15));
    $first = setting_get($cid, 'ppst_first', '') !== '1';
    $done = json_decode((string)setting_get($cid, 'ppst_uids', ''), true) ?: [];
    $items = $client->listFromSubjects('paypal', PPST_SUBJECTS, $first ? strtotime('-120 days') : time() - 21 * 86400, 120);
    usort($items, fn($a, $b) => ((int)($a['date'] ?? 0) <=> (int)($b['date'] ?? 0)) ?: ((int)$a['uid'] <=> (int)$b['uid']));
    $s = ppst_get($cid); $oldAi = (string)$s['ai']; $read = 0;
    $fails = json_decode((string)setting_get($cid, 'ppst_fails', ''), true) ?: [];
    try {
        foreach ($items as $it) {
            $uid = (int)($it['uid'] ?? 0);
            if ($uid > 0 && isset($done[$uid])) continue;
            if (!ppst_is_paypal((string)($it['from_email'] ?? ''))) { if ($uid > 0) $done[$uid] = 1; continue; }
            $at = (int)($it['date'] ?? 0);
            if ($s['mail_at'] !== '' && $at > 0 && $at < (strtotime((string)$s['mail_at']) ?: 0)) { if ($uid > 0) $done[$uid] = 1; unset($fails[$uid]); continue; } // older than what decided the status
            $subject = (string)($it['subject'] ?? '');
            try {
                $msg = $client->fetchMessage((int)$it['seq'], 'INBOX', false); $read++;
                $c = ppst_classify($subject, html_entity_decode(strip_tags((string)($msg['content'] ?? '')), ENT_QUOTES, 'UTF-8'));
            } catch (\Throwable $e) { if ($uid <= 0) continue; // retried on the next scans; an e-mail that keeps failing is skipped after 3 tries
                $fails[$uid] = (int)($fails[$uid] ?? 0) + 1;
                if ($fails[$uid] >= 3 && $uid > 0) { $done[$uid] = 1; unset($fails[$uid]); }
                error_log('[farepay ppst] ' . $cid . ' uid ' . $uid . ': ' . $e->getMessage());
                continue;
            }
            unset($fails[$uid]);
            if ($uid > 0) $done[$uid] = 1;
            if ($c['status'] === '') continue;
            $s['ai'] = $c['status'] === 'restored' ? '' : $c['status'];
            $s['reason'] = $c['reason']; $s['subject'] = mb_substr($subject, 0, 200); $s['by'] = $c['by'];
            $s['mail_at'] = gmdate('c', $at ?: time()); $s['at'] = gmdate('c');
        }
    } finally { $client->close(); }
    if (count($done) > 2000) $done = array_slice($done, -2000, null, true);
    setting_set($cid, 'ppst_uids', json_encode($done));
    setting_set($cid, 'ppst_fails', json_encode($fails));
    setting_set($cid, 'ppst_scan_at', (string)time());
    setting_set($cid, 'ppst_first', '1');
    $now = ppst_get($cid); $s['manual'] = $now['manual']; $s['manual_at'] = $now['manual_at'] ?? ''; // an override saved during the scan wins
    ppst_put($cid, $s);
    $before = ppst_eff((string)$s['manual'], $oldAi); // only what the e-mails changed raises an alert
    $after = ppst_state($cid);
    if ($after !== $before) ppst_alert($company, $before, $after, $s, $first);
    return ['ok' => true, 'read' => $read, 'state' => $after, 'changed' => $after !== $before];
}
/* Phone alert + Updates feed entry for a status change (the very first read of the inbox is only filed). */
function ppst_alert(array $company, string $from, string $to, array $s, bool $quiet = false): void {
    $cid = (int)$company['id'];
    $title = (string)$company['name'] . ' - ' . ($to === '' ? 'PayPal account restored' : PPST_LABELS[$to]);
    $detail = trim(($s['reason'] ?? '') !== '' ? (string)$s['reason'] : (string)($s['subject'] ?? ''));
    try {
        $have = upd_existing($cid);
        upd_put($cid, $have, 'pp_status', ($to ?: 'restored') . '-' . str_replace('.', '', sprintf('%.4f', microtime(true))), ['title' => $title, 'detail' => $detail, 'state' => $to ?: 'restored', 'url' => '/admin/company/' . $cid, 'at' => gmdate('c')], $quiet);
    } catch (\Throwable $e) { error_log('[farepay ppst upd] ' . $e->getMessage()); }
    if ($quiet) return;
    $icon = $to === '' ? "\u{2705}" : ($to === 'review' ? "\u{1F7E0}" : "\u{1F534}");
    try { push_send_all($icon . ' ' . $title, $detail !== '' ? mb_substr($detail, 0, 140) : 'Open the company to see the details.', '/admin/company/' . $cid, 'ppst-' . $cid . '-' . ($to ?: 'ok'), $to === '' ? 'info' : 'chargeback'); }
    catch (\Throwable $e) { error_log('[farepay ppst push] ' . $e->getMessage()); }
}
/* Admin pick: auto | normal | review | limited. */
function ppst_set_manual(array $company, string $pick): void {
    if (!in_array($pick, ['auto', 'normal', 'review', 'limited'], true)) return;
    $cid = (int)$company['id']; $before = ppst_state($cid);
    $s = ppst_get($cid); $s['manual'] = $pick; $s['manual_at'] = gmdate('c'); ppst_put($cid, $s);
    $after = ppst_state($cid);
    if ($after !== $before) ppst_alert($company, $before, $after, ['reason' => 'Set by you on the company page'] + $s, true);
}
function ppst_scan_due(): bool {
    if (!pp_on_primary_host()) return false;
    foreach (db()->query('SELECT id FROM companies WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (company_imap_configured((int)$id) && time() - (int)setting_get((int)$id, 'ppst_scan_at', '0') >= PPST_SCAN_EVERY) return true;
    }
    return false;
}
function ppst_scan_run(int $max = 2): array {
    $out = [];
    if (!pp_on_primary_host()) return $out;
    foreach (db()->query('SELECT * FROM companies WHERE enabled=1')->fetchAll() as $c) {
        $id = (int)$c['id'];
        if (count($out) >= $max) break;
        if (!company_imap_configured($id) || time() - (int)setting_get($id, 'ppst_scan_at', '0') < PPST_SCAN_EVERY) continue;
        setting_set($id, 'ppst_scan_at', (string)time());
        try { $out[$id] = ppst_scan($c); } catch (\Throwable $e) { $out[$id] = ['ok' => false, 'error' => $e->getMessage()]; setting_set($id, 'ppst_error', gmdate('c') . ' ' . $e->getMessage()); }
    }
    return $out;
}
/* Company page card: current status, what decided it, manual override and "check now". */
function ppst_card_html(array $company): string {
    $cid = (int)$company['id']; $s = ppst_get($cid); $st = ppst_state($cid);
    $o = '<div class="rounded-2xl border shadow-sm p-4 sm:p-5 mb-6 ' . ppst_tone($st) . '" data-testid="ppst-card">';
    $o .= '<div class="flex flex-wrap items-center justify-between gap-3"><div class="min-w-0"><h3 class="text-sm font-extrabold text-slate-800">PayPal account status: <span data-testid="ppst-state">' . h($st === '' ? 'Normal' : PPST_LABELS[$st]) . '</span>' . ($s['manual'] !== 'auto' ? ' <span class="text-[11px] font-semibold text-slate-500">(set by you)</span>' : '') . '</h3>';
    $o .= '<p class="text-xs text-slate-500 mt-1" data-testid="ppst-source">' . (company_imap_configured($cid) ? 'Read automatically from PayPal\'s e-mails in this company\'s inbox every 15 minutes.' : 'Connect this company\'s inbox (Inbox tab) so PayPal\'s e-mails can set this automatically.');
    if ($s['subject'] !== '') $o .= ' Last PayPal e-mail about the account: <b>' . h($s['subject']) . '</b>' . ($s['mail_at'] !== '' ? ' (' . h(date('M j, Y', strtotime((string)$s['mail_at']))) . ')' : '') . ($s['reason'] !== '' ? ' - ' . h($s['reason']) : '') . '.';
    $o .= '</p></div><div class="flex flex-wrap items-center gap-2">';
    $o .= '<form method="post" action="/admin/company/' . $cid . '/ppstatus" class="flex items-center gap-2">' . csrf_field() . '<select name="pick" class="text-xs rounded-xl border border-slate-200 bg-white px-2 py-2" data-testid="ppst-pick">';
    foreach (['auto' => 'Automatic (from e-mails)', 'normal' => 'Normal (white)', 'review' => 'Under review (orange)', 'limited' => 'Permanently limited (red)'] as $k => $lbl) $o .= '<option value="' . $k . '"' . ((string)$s['manual'] === $k ? ' selected' : '') . '>' . $lbl . '</option>';
    $o .= '</select><button class="text-xs font-bold rounded-xl bg-slate-900 text-white px-3 py-2 hover:bg-slate-700" data-testid="ppst-save">Save</button></form>';
    if (company_imap_configured($cid)) $o .= '<form method="post" action="/admin/company/' . $cid . '/ppstatus">' . csrf_field() . '<input type="hidden" name="check" value="1"><button class="text-xs font-bold rounded-xl border border-slate-300 bg-white text-slate-700 px-3 py-2 hover:bg-slate-50" data-testid="ppst-check">&#8635; Check inbox now</button></form>';
    return $o . '</div></div></div>';
}
function admin_ppst_post(array $company): void {
    csrf_check();
    if (!empty($_POST['check'])) {
        try { $r = ppst_scan($company); flash_set('success', 'Inbox checked: ' . $r['read'] . ' PayPal e-mail(s) read. Status: ' . ($r['state'] === '' ? 'Normal' : PPST_LABELS[$r['state']]) . '.'); }
        catch (\Throwable $e) { flash_set('error', 'Could not read the inbox: ' . $e->getMessage()); }
    } else {
        ppst_set_manual($company, (string)($_POST['pick'] ?? 'auto'));
        flash_set('success', 'PayPal account status saved.');
    }
    redirect('/admin/company/' . (int)$company['id']);
}
/* Dashboard: every company whose PayPal account is under review / permanently limited (shown even with no sales yet). */
function ppst_dashboard_strip(): string {
    $o = '';
    foreach (db()->query('SELECT id, name FROM companies WHERE enabled=1 ORDER BY name')->fetchAll() as $c) {
        $st = ppst_state((int)$c['id']);
        if ($st === '') continue;
        $o .= '<a href="/admin/company/' . (int)$c['id'] . '" class="flex items-center justify-between gap-3 rounded-2xl border px-4 py-3 ' . ppst_tone($st) . ' hover:shadow-sm" data-testid="dash-ppst-' . (int)$c['id'] . '" data-ppst="' . $st . '"><span class="font-bold text-slate-800">' . h((string)$c['name']) . '</span>' . ppst_badge((int)$c['id']) . '</a>';
    }
    return $o === '' ? '' : '<div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 mb-6" data-testid="dash-ppst-strip">' . $o . '</div>';
}
