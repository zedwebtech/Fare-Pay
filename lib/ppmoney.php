<?php
declare(strict_types=1);

/* Finance > "Withdrawn to bank" and "Money sent out": money leaving a company's PayPal account, straight
 * from PayPal's own records (portal sales or not), month by month in US Eastern time (PayPal's own dates).
 * Bank name + last 4 digits are not in PayPal's API; they come from PayPal's "Your transfer request is
 * processing" e-mails in the company inbox, matched by transaction ID. */

const PPM_TZ = 'America/New_York';
const PPBANK_SCAN_EVERY = 900;

function ppm_tz(): DateTimeZone { static $z = null; return $z ??= new DateTimeZone(PPM_TZ); }
function ppm_local(int $ts, string $fmt): string { return (new DateTimeImmutable('@' . $ts))->setTimezone(ppm_tz())->format($fmt); }

/* A real calendar date in that exact format (no month 13 / Feb 31), else null. */
function ppm_date(string $v, string $fmt): ?DateTimeImmutable {
    $d = DateTimeImmutable::createFromFormat('!' . $fmt, $v, ppm_tz());
    return $d && $d->format($fmt) === $v ? $d : null;
}
/* this | last | 3m | 6m | 12m (default) | month (m=YYYY-MM) | custom (from/to). Up to 12 months back. */
function ppm_range(array $g): array {
    $today = new DateTimeImmutable('today', ppm_tz());
    $first = $today->modify('first day of this month');
    $min = $first->modify('-12 months');
    $key = (string)($g['range'] ?? '12m');
    $m = '';
    switch ($key) {
        case 'this': $f = $first; $t = $today; $label = 'This month (' . $first->format('F Y') . ')'; break;
        case 'last': $f = $first->modify('-1 month'); $t = $first->modify('-1 day'); $label = 'Last month (' . $f->format('F Y') . ')'; break;
        case '3m': case '6m': $n = (int)$key; $f = $first->modify('-' . ($n - 1) . ' months'); $t = $today; $label = 'Last ' . $n . ' months'; break;
        case 'month':
            $f = ppm_date((string)($g['m'] ?? ''), 'Y-m') ?? $first;
            $f = $f > $first ? $first : ($f < $min ? $min : $f);
            $m = $f->format('Y-m'); $t = $f->modify('last day of this month'); $label = $f->format('F Y'); break;
        case 'custom':
            $f = ppm_date((string)($g['from'] ?? ''), 'Y-m-d') ?? $min;
            $t = ppm_date((string)($g['to'] ?? ''), 'Y-m-d') ?? $today;
            $label = ''; break;
        default: $key = '12m'; $f = $first->modify('-11 months'); $t = $today; $label = 'Last 12 months';
    }
    if ($f < $min) $f = $min;
    if ($t > $today) $t = $today;
    if ($f > $t) $f = $t;
    if ($key === 'custom') $label = $f->format('M j, Y') . ' - ' . $t->format('M j, Y');
    return ['key' => $key, 'm' => $m, 'from' => $f->format('Y-m-d'), 'to' => $t->format('Y-m-d'), 'label' => $label, 'min' => $min->format('Y-m-d')];
}

function ppm_range_ts(array $rg): array {
    return [(new DateTimeImmutable($rg['from'] . ' 00:00:00', ppm_tz()))->getTimestamp(), (new DateTimeImmutable($rg['to'] . ' 23:59:59', ppm_tz()))->getTimestamp()];
}
function ppm_report(int $cid, array $rg, bool $force = false): array {
    [$fromTs, $toTs] = ppm_range_ts($rg);
    return paypal_report_transactions($cid, gmdate('Y-m-d', $fromTs), gmdate('Y-m-d', min($toTs, time())), $force);
}
function ppm_is_wc(array $t): bool { return stripos((string)($t['counterparty'] ?? ''), 'working capital') !== false; }

/* Completed withdrawals (T04xx) or payments sent to people/businesses (T00xx, money out) in the range. */
function ppm_rows(int $cid, array $rg, string $kind): array {
    $r = ppm_report($cid, $rg);
    return empty($r['ok']) ? $r : ppm_rows_from($cid, $r, $rg, $kind);
}
function ppm_rows_from(int $cid, array $r, array $rg, string $kind): array {
    [$fromTs, $toTs] = ppm_range_ts($rg);
    // Money the bank sent back (a credit on the withdrawal family) cancels a withdrawal of the same amount.
    $returned = [];
    foreach ($r['transactions'] as $t) if (str_starts_with((string)$t['code'], 'T04') && (float)$t['amount'] > 0) $returned[] = [round((float)$t['amount'], 2), strtotime((string)$t['date']) ?: 0];
    $isReturned = function (float $amt, int $ts) use (&$returned): bool {
        foreach ($returned as $i => [$a, $rt]) if ($a === round(abs($amt), 2) && $rt >= $ts && $rt <= $ts + 45 * 86400) { unset($returned[$i]); return true; }
        return false;
    };
    $rows = []; $pending = []; $skipped = 0;
    foreach ($r['transactions'] as $t) {
        $ts = strtotime((string)$t['date']) ?: 0;
        if ($ts < $fromTs || $ts > $toTs) continue;
        $code = (string)$t['code']; $st = (string)$t['status'];
        if ($kind === 'withdrawals' ? !str_starts_with($code, 'T04') : (!str_starts_with($code, 'T00') || (float)$t['amount'] >= 0)) continue;
        if ($st === 'S') { $rows[] = $t + ['ts' => $ts]; continue; }
        // PayPal's report often leaves bank withdrawals at "P" for good although the money left the balance:
        // after 7 days with nothing sent back it has settled; newer ones are still on the way.
        if ($kind === 'withdrawals' && $st === 'P' && (float)$t['amount'] < 0) {
            if ($ts < time() - 7 * 86400) { if (!$isReturned((float)$t['amount'], $ts)) $rows[] = $t + ['ts' => $ts, 'aged' => true]; else $skipped++; }
            else $pending[] = $t + ['ts' => $ts];
            continue;
        }
        $skipped++;
    }
    if ($kind === 'withdrawals') {
        // PayPal e-mails a transfer at once, its books list it ~3 h later: show it as on the way meanwhile.
        $known = [];
        foreach ($r['transactions'] as $t) if (str_starts_with((string)$t['code'], 'T04')) $known[strtoupper((string)$t['id'])] = 1;
        $lr = strtotime((string)($r['last_refreshed'] ?? '')) ?: 0;
        $s = db()->prepare('SELECT txn_id, amount, currency, mail_at FROM pp_bank_mail WHERE company_id=? AND mail_at > ? AND amount IS NOT NULL');
        $s->execute([$cid, gmdate('c', max(time() - 7 * 86400, $lr - 7200))]);
        foreach ($s->fetchAll() as $m) {
            $ts = strtotime((string)$m['mail_at']) ?: 0; $id = strtoupper((string)$m['txn_id']);
            if (isset($known[$id]) || $ts < $fromTs || $ts > $toTs) continue;
            $pending[] = ['id' => $id, 'code' => 'T0403', 'status' => 'P', 'amount' => -(float)$m['amount'], 'currency' => (string)($m['currency'] ?: 'USD'), 'ts' => $ts, 'date' => gmdate('c', $ts), 'bank_ref' => '', 'from_mail' => true];
        }
    }
    usort($rows, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return ['ok' => true, 'rows' => $rows, 'pending' => $pending, 'skipped' => $skipped, 'last_refreshed' => (string)($r['last_refreshed'] ?? ''), 'fetched_at' => (string)($r['fetched_at'] ?? '')];
}

/* One company's PayPal money per ET month: received (business), withdrawn to bank (+ on the way),
 * sent to people/businesses, PayPal Working Capital repayments ('out' = sent + wc). [ym => [key => [cur => amount], key_n => count]] */
function ppm_company_months(int $cid, array $rg): array {
    $r = ppm_report($cid, $rg);
    if (empty($r['ok'])) return $r;
    [$fromTs, $toTs] = ppm_range_ts($rg);
    $m = [];
    $add = function (string $k, array $t, float $v) use (&$m) {
        $ym = ppm_local((int)$t['ts'], 'Y-m'); $cur = (string)($t['currency'] ?: 'USD');
        $m[$ym][$k][$cur] = round(($m[$ym][$k][$cur] ?? 0) + $v, 2);
        $m[$ym][$k . '_n'] = ($m[$ym][$k . '_n'] ?? 0) + 1;
    };
    foreach ($r['transactions'] as $t) {
        $ts = strtotime((string)$t['date']) ?: 0;
        if ($ts < $fromTs || $ts > $toTs || in_array((string)$t['status'], ['D', 'F', 'V'], true) || paypal_report_bucket((string)$t['code'], (float)$t['amount']) !== 'received') continue;
        $t['ts'] = $ts;
        $add('received', $t, (float)$t['amount']);
        $add('fees', $t, abs((float)$t['fee']));
    }
    $wd = ppm_rows_from($cid, $r, $rg, 'withdrawals');
    foreach ($wd['rows'] as $t) $add('wd', $t, -(float)$t['amount']);
    foreach ($wd['pending'] as $t) $add('wd_pending', $t, -(float)$t['amount']);
    foreach (ppm_rows_from($cid, $r, $rg, 'sent')['rows'] as $t) { $add(ppm_is_wc($t) ? 'wc' : 'sent', $t, -(float)$t['amount']); $add('out', $t, -(float)$t['amount']); }
    return ['ok' => true, 'months' => $m, 'last_refreshed' => (string)($r['last_refreshed'] ?? '')];
}

/* Every PayPal account added up: per month, per company and in total (page time budget, rest in the background). */
function ppm_all_months(array $rg): array {
    $out = ['months' => [], 'companies' => [], 'tot' => [], 'loading' => [], 'perm' => [], 'none' => [], 'failed' => [], 'last_refreshed' => ''];
    $merge = function (array &$dst, array $src): void {
        foreach ($src as $k => $v) {
            if (is_array($v)) { foreach ($v as $c => $x) $dst[$k][$c] = round(($dst[$k][$c] ?? 0) + $x, 2); }
            else $dst[$k] = ($dst[$k] ?? 0) + $v;
        }
    };
    $GLOBALS['pl_pp_deadline'] = microtime(true) + 10;
    foreach (db()->query('SELECT id, name, enabled FROM companies ORDER BY enabled DESC, name')->fetchAll() as $c) {
        $cid = (int)$c['id'];
        if (!paypal_configured($cid)) { $out['none'][$cid] = (string)$c['name']; continue; }
        try { $r = ppm_company_months($cid, $rg); } catch (\Throwable $e) { $r = ['ok' => false, 'error' => 'exception']; }
        if (empty($r['ok'])) {
            $e = (string)($r['error'] ?? '');
            $out[$e === 'loading' ? 'loading' : ($e === 'not_authorized' ? 'perm' : 'failed')][$cid] = (string)$c['name'];
            continue;
        }
        $out['companies'][$cid] = ['name' => (string)$c['name'], 'enabled' => (int)$c['enabled'], 'tot' => []];
        foreach ($r['months'] as $ym => $b) {
            $out['months'][$ym] ??= ['by' => []];
            $merge($out['months'][$ym], $b);
            $out['months'][$ym]['by'][$cid] = $b;
            $merge($out['companies'][$cid]['tot'], $b);
            $merge($out['tot'], $b);
        }
        if ($r['last_refreshed'] !== '' && ($out['last_refreshed'] === '' || $r['last_refreshed'] < $out['last_refreshed'])) $out['last_refreshed'] = $r['last_refreshed'];
    }
    unset($GLOBALS['pl_pp_deadline']);
    if ($out['loading'] || $out['failed']) finance_fill_background();
    return $out;
}

/* Rows grouped by ET month (newest first), every month of the range present (empty ones too). */
function ppm_months(array $rows, array $rg): array {
    $out = [];
    for ($m = new DateTimeImmutable(substr($rg['to'], 0, 7) . '-01', ppm_tz()); $m->format('Y-m') >= substr($rg['from'], 0, 7); $m = $m->modify('-1 month')) {
        $out[$m->format('Y-m')] = ['label' => $m->format('F Y'), 'rows' => [], 'total' => [], 'n' => 0];
    }
    foreach ($rows as $t) {
        $k = ppm_local($t['ts'], 'Y-m');
        if (!isset($out[$k])) continue;
        $cur = (string)($t['currency'] ?: 'USD');
        $out[$k]['rows'][] = $t; $out[$k]['n']++;
        $out[$k]['total'][$cur] = round(($out[$k]['total'][$cur] ?? 0) - (float)$t['amount'], 2); // money out is negative at PayPal
    }
    return $out;
}

/* ---------- bank name + last 4 from PayPal's transfer e-mails ---------- */
function ppbank_parse(string $content): ?array {
    $h = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $content);
    $t = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/tr|/td|/th|/h\d|/li)\b[^>]*>#i', "\n", (string)$h)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = (string)preg_replace('/[ \t\x{00a0}\x{200b}\x{200c}\x{034f}]+/u', ' ', $t);
    if (!preg_match('/Transaction ID:?\s*([A-Z0-9]{12,20})\b/i', $t, $id)) return null;
    if (!preg_match('/Bank account\s*\n\s*([^\n]+?)\s*,?\s*x-?\s*(\d{4})\b/i', $t, $b)) return null;
    $amt = preg_match('/Total amount transferred\s*\n?\s*[^\d\n]{0,4}([\d,]+\.\d{2})\s*([A-Z]{3})?/i', $t, $a) ? [(float)str_replace(',', '', $a[1]), (string)($a[2] ?? '')] : [null, ''];
    return ['txn' => strtoupper($id[1]), 'bank' => trim(rtrim(trim($b[1]), ',')), 'last4' => $b[2], 'amount' => $amt[0], 'currency' => $amt[1]];
}
function ppbank_scan(int $cid, bool $full = false): array {
    if (!company_imap_configured($cid)) return ['ok' => false, 'error' => 'No inbox connected for this company.'];
    $full = $full || setting_get($cid, 'ppbank_full', '') !== '1';
    $since = $full ? strtotime('-13 months') : time() - 14 * 86400;
    $done = $full ? [] : (json_decode((string)setting_get($cid, 'ppbank_uids', ''), true) ?: []); // a full read re-reads every e-mail
    $c = imap_connect_for_company($cid, 20);
    $found = 0; $read = 0; $new = 0;
    try {
        foreach ($c->listFromSubjects('paypal', ['transfer', 'withdraw'], $since, 600) as $it) {
            $uid = (int)$it['uid'];
            if ($uid > 0 && isset($done[$uid])) continue;
            $msg = $c->fetchMessage((int)$it['seq'], 'INBOX', false); $read++;
            if (($p = ppbank_parse((string)$msg['content'])) !== null) {
                $ins = db()->prepare(sql_insert_ignore() . ' pp_bank_mail (company_id, txn_id, bank, last4, amount, currency, mail_at, created_at) VALUES (?,?,?,?,?,?,?,?)');
                $ins->execute([$cid, $p['txn'], mb_substr($p['bank'], 0, 180), $p['last4'], $p['amount'], $p['currency'], gmdate('c', (int)$msg['date'] ?: time()), gmdate('c')]);
                $found++; $new += $ins->rowCount();
            }
            if ($uid > 0) $done[$uid] = 1;
        }
    } finally { $c->close(); }
    if (count($done) > 3000) $done = array_slice($done, -3000, null, true);
    setting_set($cid, 'ppbank_uids', json_encode($done));
    setting_set($cid, 'ppbank_scan_at', (string)time());
    if ($full) setting_set($cid, 'ppbank_full', '1');
    return ['ok' => true, 'read' => $read, 'found' => $found, 'new' => $new];
}
function ppbank_scan_due(): bool {
    if (!pp_on_primary_host()) return false;
    foreach (db()->query('SELECT id FROM companies WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (company_imap_configured((int)$id) && paypal_configured((int)$id) && time() - (int)setting_get((int)$id, 'ppbank_scan_at', '0') >= PPBANK_SCAN_EVERY) return true;
    }
    return false;
}
function ppbank_scan_run(int $max = 1): array {
    $out = [];
    foreach (db()->query('SELECT id FROM companies WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $id = (int)$id;
        if (count($out) >= $max) break;
        if (!company_imap_configured($id) || !paypal_configured($id) || time() - (int)setting_get($id, 'ppbank_scan_at', '0') < PPBANK_SCAN_EVERY) continue;
        setting_set($id, 'ppbank_scan_at', (string)time());
        try { $out[$id] = ppbank_scan($id); } catch (Throwable $e) { $out[$id] = ['ok' => false, 'error' => $e->getMessage()]; }
    }
    return $out;
}
function ppbank_map(int $cid): array {
    $s = db()->prepare('SELECT txn_id, bank, last4 FROM pp_bank_mail WHERE company_id=?'); $s->execute([$cid]);
    $m = [];
    foreach ($s->fetchAll() as $r) $m[strtoupper((string)$r['txn_id'])] = ['bank' => (string)$r['bank'], 'last4' => (string)$r['last4']];
    return $m;
}
