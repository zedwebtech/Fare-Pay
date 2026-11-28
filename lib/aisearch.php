<?php
declare(strict_types=1);

/* "Ask FARE PAY AI": find any customer from a name, email, phone, card ending, transaction / order /
 * invoice / receipt / dispute number or a plain question, and show the whole customer profile.
 * Admin sees every company; staff only their own companies + prefixes (no PayPal-direct data). */

const AIS_PAID = ['paid', 'partially_refunded', 'refunded', 'disputed'];
const AIS_MAX_CUSTOMERS = 10;

function ais_stop_words(): array {
    static $w = null;
    return $w ??= array_flip(explode(' ', 'find show search look lookup up get give list tell me my us the a an of for with by to from in on at is are was were did does do has have had who whom what which when where how '
        . 'customer customers client clients buyer person details detail info information profile history record records everything all any about '
        . 'payment payments paid pay transaction transactions txn txns order orders invoice invoices receipt receipts id ids number numbers no num ref reference '
        . 'phone mobile cell tel telephone email mail address name named called card ending last four digits amount amounts dollars usd total '
        . 'please can could would you i we he she they his her their them it this that these those and or not link links sent status '
        . 'ai fare farepay paytraq today yesterday week month year days day ago recent latest new paypal stripe gateway portal company companies '
        . 'failed failure declined decline pending refunded refund refunds disputed dispute disputes chargeback chargebacks successful success done made llc inc'));
}

function ais_empty_terms(): array {
    return ['names' => [], 'emails' => [], 'phones' => [], 'ids' => [], 'last4' => [], 'amounts' => [], 'status' => '', 'from' => '', 'to' => '', 'company' => 0];
}

/* Digits-only form of a phone column (works on SQLite and MySQL). */
function ais_digits_sql(string $col): string {
    $e = "COALESCE($col,'')";
    foreach ([' ', '-', '(', ')', '+', '.'] as $ch) $e = "REPLACE($e,'$ch','')";
    return $e;
}
function ais_phone_key(string $p): string {
    $d = preg_replace('/\D+/', '', $p);
    return strlen($d) > 10 ? substr($d, -10) : $d;
}

/* Pattern reading of the question: exact identifiers never depend on the AI. */
function ais_extract(string $q, array $companies): array {
    $t = ais_empty_terms();
    $rest = ' ' . $q . ' ';
    foreach ($companies as $c) {
        $full = trim((string)$c['name']); $short = trim(preg_replace('/\b(LLC|INC|LTD|CORP|CO)\.?$/i', '', $full));
        foreach (array_unique([$full, $short]) as $n) {
            if (mb_strlen($n) >= 4 && mb_stripos($rest, $n) !== false) { $t['company'] = (int)$c['id']; $rest = str_ireplace($n, ' ', $rest); break 2; }
        }
    }
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $rest, $m)) { $t['emails'] = array_map('strtolower', $m[0]); $rest = str_replace($m[0], ' ', $rest); }
    if (preg_match_all('/(?:ending(?:\s+in)?|last\s*(?:4|four)(?:\s*digits)?|card|[*x]{2,})\s*[:#]?\s*(\d{4})\b/i', $rest, $m)) { $t['last4'] = $m[1]; $rest = str_replace($m[0], ' ', $rest); }
    if (preg_match_all('/(?:\$|usd\s*)\s?(\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?)|\b(\d+\.\d{2})\b/i', $rest, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) { $t['amounts'][] = (float)str_replace(',', '', $x[1] !== '' ? $x[1] : $x[2]); $rest = str_replace($x[0], ' ', $rest); }
    }
    if (preg_match_all('/\b(\d{4})-(\d{2})-(\d{2})\b/', $rest, $m)) {
        $ds = $m[0]; sort($ds); $t['from'] = $ds[0]; $t['to'] = end($ds); $rest = str_replace($m[0], ' ', $rest);
    }
    if (preg_match_all('/(?<![A-Z0-9])\+?\d[\d\s().\-]{5,}\d(?![A-Z0-9])/i', $rest, $m)) {
        foreach ($m[0] as $raw) {
            $d = preg_replace('/\D+/', '', $raw);
            if (strlen($d) >= 7 && strlen($d) <= 15) { $t['phones'][] = $d; $t['ids'][] = $d; $rest = str_replace($raw, ' ', $rest); }
        }
    }
    if (preg_match_all('/(?<![A-Z0-9@.])[A-Z0-9][A-Z0-9_\-]{3,}(?![A-Z0-9@])/i', $rest, $m)) {
        foreach ($m[0] as $tok) {
            if (!preg_match('/\d/', $tok) || (!str_contains($tok, '-') && strlen($tok) < 5)) continue;
            $t['ids'][] = strtoupper(trim($tok, '-_')); $rest = str_replace($tok, ' ', $rest);
        }
    }
    $low = strtolower($rest);
    foreach (['refunded' => 'refund', 'disputed' => 'chargeback|dispute', 'failed' => 'fail|declin', 'pending' => 'pending', 'paid' => '\bpaid\b|successful'] as $st => $re) {
        if (preg_match('/' . $re . '/', $low)) { $t['status'] = $st; break; }
    }
    if ($t['from'] === '') [$t['from'], $t['to']] = ais_date_words($low);
    $words = [];
    foreach (preg_split('/[^\p{L}\']+/u', $rest) as $w) {
        $w = preg_replace("/'s$/i", '', trim($w, "'"));
        if (mb_strlen($w) >= 2 && !isset(ais_stop_words()[mb_strtolower($w)]) && !preg_match('/^(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*$/i', $w)) $words[] = $w;
    }
    if ($words) $t['names'][] = implode(' ', array_slice($words, 0, 4));
    foreach (['emails', 'phones', 'ids', 'last4', 'amounts', 'names'] as $k) $t[$k] = array_values(array_unique($t[$k], SORT_REGULAR));
    return $t;
}

function ais_date_words(string $low): array {
    $today = new DateTimeImmutable('today');
    if (str_contains($low, 'yesterday')) { $d = $today->modify('-1 day')->format('Y-m-d'); return [$d, $d]; }
    if (str_contains($low, 'today')) { $d = $today->format('Y-m-d'); return [$d, $d]; }
    if (preg_match('/last\s+(7|30|90)\s+days/', $low, $m)) return [$today->modify('-' . ((int)$m[1] - 1) . ' days')->format('Y-m-d'), $today->format('Y-m-d')];
    if (str_contains($low, 'last week')) return [$today->modify('-13 days')->format('Y-m-d'), $today->modify('-7 days')->format('Y-m-d')];
    if (str_contains($low, 'this week')) return [$today->modify('-6 days')->format('Y-m-d'), $today->format('Y-m-d')];
    if (str_contains($low, 'last month')) { $s = $today->modify('first day of last month'); return [$s->format('Y-m-d'), $s->modify('last day of this month')->format('Y-m-d')]; }
    if (str_contains($low, 'this month')) return [$today->modify('first day of this month')->format('Y-m-d'), $today->format('Y-m-d')];
    if (preg_match('/\b(january|february|march|april|june|july|august|september|october|november|december)\b/', $low, $m)) {
        $s = new DateTimeImmutable('first day of ' . $m[1] . ' ' . $today->format('Y'));
        if ($s > $today) $s = $s->modify('-1 year');
        return [$s->format('Y-m-d'), $s->modify('last day of this month')->format('Y-m-d')];
    }
    return ['', ''];
}

/* AI reading of a free-text question (names, ids, dates, status). Empty array when no AI is set up. */
function ais_ai_terms(string $q, array $companies): array {
    if (!ai_available()) return [];
    $names = implode('; ', array_map(fn($c) => (string)$c['name'], $companies));
    $system = 'You turn a payments-portal staff member\'s search request into JSON search terms. Reply with ONLY one JSON object, no prose: '
        . '{"names":[],"emails":[],"phones":[],"ids":[],"card_last4":[],"amounts":[],"status":"","date_from":"","date_to":"","company":""}. '
        . 'names = customer names exactly as written (fix only obvious typos of common first names). ids = any transaction ID, order ID, invoice, receipt, '
        . 'dispute or reference number. status = one of paid, failed, pending, refunded, disputed, or "". Dates as YYYY-MM-DD; today is '
        . date('Y-m-d') . '. company = one of these names if mentioned: ' . $names . '. Never invent values that are not in the request.';
    $raw = ai_generate('Search request: ' . $q, $system, 0.0, 15);
    if (!preg_match('/\{.*\}/s', $raw, $m)) return [];
    $j = json_decode($m[0], true);
    if (!is_array($j)) return [];
    $t = ais_empty_terms();
    $list = fn($k) => array_values(array_filter(array_map(fn($v) => trim((string)$v), (array)($j[$k] ?? [])), fn($v) => $v !== ''));
    $t['names'] = array_map(fn($n) => mb_substr($n, 0, 60), $list('names'));
    $t['emails'] = array_map('strtolower', array_filter($list('emails'), fn($e) => str_contains($e, '@')));
    $t['phones'] = array_values(array_filter(array_map(fn($p) => preg_replace('/\D+/', '', $p), $list('phones')), fn($d) => strlen($d) >= 7));
    $t['ids'] = array_map('strtoupper', array_filter($list('ids'), fn($i) => strlen($i) >= 4));
    $t['last4'] = array_values(array_filter($list('card_last4'), fn($d) => preg_match('/^\d{4}$/', $d)));
    $t['amounts'] = array_map('floatval', array_filter($list('amounts'), 'is_numeric'));
    $t['status'] = in_array($j['status'] ?? '', ['paid', 'failed', 'pending', 'refunded', 'disputed'], true) ? (string)$j['status'] : '';
    foreach (['from' => 'date_from', 'to' => 'date_to'] as $k => $src) $t[$k] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($j[$src] ?? '')) ? (string)$j[$src] : '';
    foreach ($companies as $c) if (($j['company'] ?? '') !== '' && strcasecmp(trim((string)$j['company']), (string)$c['name']) === 0) $t['company'] = (int)$c['id'];
    return $t;
}

function ais_merge(array $a, array $b): array {
    if (!empty($b['names'])) $a['names'] = [];
    foreach (['names', 'emails', 'phones', 'ids', 'last4', 'amounts'] as $k) $a[$k] = array_values(array_unique(array_merge($a[$k], $b[$k] ?? []), SORT_REGULAR));
    foreach (['status', 'from', 'to'] as $k) if (($a[$k] ?? '') === '' && ($b[$k] ?? '') !== '') $a[$k] = $b[$k];
    if (!$a['company'] && !empty($b['company'])) $a['company'] = $b['company'];
    return $a;
}

function ais_has_terms(array $t): bool {
    return $t['names'] || $t['emails'] || $t['phones'] || $t['ids'] || $t['last4'] || $t['amounts'] || $t['status'] !== '' || $t['from'] !== '' || $t['company'];
}
function ais_has_exact(array $t): bool { return $t['emails'] || $t['phones'] || $t['ids'] || $t['last4']; }

/* What the signed-in user may see. */
function ais_scope(?array $staff): array {
    if (!$staff) return ['sid' => 0, 'cids' => null, 'pfx' => null];
    return ['sid' => (int)$staff['id'], 'cids' => staff_company_ids((int)$staff['id']), 'pfx' => staff_prefix_ids((int)$staff['id'])];
}
function ais_companies(array $sc): array {
    if ($sc['cids'] === null) return db()->query('SELECT id,name FROM companies ORDER BY name')->fetchAll();
    if (!$sc['cids']) return [];
    $st = db()->prepare('SELECT id,name FROM companies WHERE id IN (' . implode(',', array_fill(0, count($sc['cids']), '?')) . ') ORDER BY name');
    $st->execute($sc['cids']);
    return $st->fetchAll();
}
function ais_order_scope(array $sc, array &$p): string {
    if ($sc['cids'] === null) return '1=1';
    if (!$sc['cids'] || !$sc['pfx']) return '0=1';
    foreach ($sc['cids'] as $c) $p[] = $c;
    foreach ($sc['pfx'] as $x) $p[] = $x;
    return 'o.company_id IN (' . implode(',', array_fill(0, count($sc['cids']), '?')) . ') AND CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) IN (' . implode(',', array_fill(0, count($sc['pfx']), '?')) . ')';
}
function ais_like_words(string $col, string $name, array &$p): string {
    $w = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($name))), fn($x) => $x !== ''));
    foreach ($w as $x) { $p[] = $x . '%'; $p[] = '% ' . $x . '%'; }
    return $w ? '(' . implode(' AND ', array_fill(0, count($w), "(LOWER(COALESCE($col,'')) LIKE ? OR LOWER(COALESCE($col,'')) LIKE ?)")) . ')' : '0=1';
}

/* Filters that narrow (amount / status / dates / company) - they become the search itself when nothing else was typed. */
function ais_status_sql(string $st, bool $direct): string {
    if ($direct) return ['paid' => "x.status IN ('completed','partially_refunded','disputed')", 'refunded' => "x.status IN ('refunded','partially_refunded')",
        'disputed' => "(x.status='disputed' OR COALESCE(x.dispute_state,'')<>'')"][$st] ?? '0=1';
    return ['paid' => "o.status IN ('paid','partially_refunded','disputed')", 'refunded' => "o.status IN ('refunded','partially_refunded')"][$st]
        ?? (in_array($st, ['failed', 'pending', 'disputed'], true) ? "o.status = '$st'" : '0=1');
}

function ais_narrow(array $t, string $amt, string $date, string $co, bool $direct, array &$p): array {
    $and = [];
    if ($t['amounts']) { $and[] = '(' . implode(' OR ', array_fill(0, count($t['amounts']), "ABS($amt-?)<0.005")) . ')'; foreach ($t['amounts'] as $a) $p[] = $a; }
    if ($t['status'] !== '') $and[] = ais_status_sql($t['status'], $direct);
    if ($t['from'] !== '') { $and[] = "date($date) >= date(?)"; $p[] = $t['from']; }
    if ($t['to'] !== '') { $and[] = "date($date) <= date(?)"; $p[] = $t['to']; }
    if ($t['company']) { $and[] = "$co = ?"; $p[] = (int)$t['company']; }
    return $and;
}

/* Portal orders that match: returns [uid => customer key]. */
function ais_order_hits(array $t, array $sc): array {
    $p = []; $or = [];
    foreach ($t['emails'] as $e) { $or[] = 'LOWER(o.customer_email) LIKE ?'; $p[] = '%' . $e . '%'; }
    foreach ($t['phones'] as $ph) { $d = ais_phone_key($ph); $or[] = '(' . ais_digits_sql('o.customer_phone') . ' LIKE ? OR o.billing_json LIKE ?)'; $p[] = '%' . $d . '%'; $p[] = '%' . $d . '%'; }
    foreach ($t['ids'] as $id) {
        $id = strtoupper($id); $long = strlen($id) >= 5;
        $or[] = "(UPPER(o.uid)=? OR UPPER(COALESCE(o.txn_id,''))=? OR UPPER(COALESCE(o.invoice_no,''))=? OR UPPER(COALESCE(o.refund_txn,''))=? OR UPPER(COALESCE(o.refund_txns,'')) LIKE ? OR UPPER(COALESCE(o.dispute_id,''))=?"
            . " OR EXISTS (SELECT 1 FROM documents d WHERE d.order_uid=o.uid AND UPPER(d.doc_number)=?)"
            . ($long ? " OR UPPER(COALESCE(o.invoice_no,'')) LIKE ? OR UPPER(COALESCE(o.txn_id,'')) LIKE ? OR EXISTS (SELECT 1 FROM documents d2 WHERE d2.order_uid=o.uid AND UPPER(d2.doc_number) LIKE ?)" : '')
            . " OR o.link_id IN (SELECT id FROM payment_links WHERE UPPER(token)=?) OR o.link_id IN (SELECT link_id FROM link_sends WHERE UPPER(uid)=? OR UPPER(COALESCE(short_code,''))=?)"
            . " OR o.uid IN (SELECT order_uid FROM paypal_disputes WHERE UPPER(COALESCE(dispute_id,''))=? OR UPPER(COALESCE(txn_ids,'')) LIKE ?))";
        array_push($p, $id, $id, $id, $id, '%' . $id . '%', $id, $id);
        if ($long) array_push($p, '%' . $id, '%' . $id . '%', '%' . $id);
        array_push($p, $id, $id, $id, $id, '%' . $id . '%');
        if ($long && preg_match('/[A-Z]/', $id) && !str_contains($id, '-')) { $or[] = 'LOWER(o.customer_email) LIKE ?'; $p[] = '%' . strtolower($id) . '%'; }
    }
    foreach ($t['last4'] as $l) { $or[] = 'o.card_last4 = ?'; $p[] = $l; }
    foreach ($t['names'] as $n) $or[] = ais_like_words('o.customer_name', $n, $p);
    $pn = [];
    $and = ais_narrow($t, 'o.amount', 'o.created_at', 'o.company_id', false, $pn);
    if (!$or && !$and) return [];
    $ps = [];
    $where = ais_order_scope($sc, $ps) . ' AND ' . sql_visible_orders('o') . ($or ? ' AND (' . implode(' OR ', $or) . ')' : '') . ($and ? ' AND ' . implode(' AND ', $and) : '');
    $st = db()->prepare('SELECT o.uid, o.customer_email, o.customer_name, o.created_at FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE ' . $where . ' ORDER BY o.created_at DESC LIMIT 300');
    $st->execute(array_merge($ps, $p, $pn));
    $hits = [];
    foreach ($st->fetchAll() as $r) $hits[(string)$r['uid']] = [ais_key((string)$r['customer_email'], (string)$r['customer_name']), (string)$r['created_at']];
    return $hits;
}

/* PayPal direct payments (admin only). */
function ais_direct_hits(array $t, array $sc): array {
    if ($sc['cids'] !== null) return [];
    $p = []; $or = [];
    foreach ($t['emails'] as $e) { $or[] = 'LOWER(x.payer_email) LIKE ?'; $p[] = '%' . $e . '%'; }
    foreach ($t['phones'] as $ph) { $or[] = ais_digits_sql('x.phone') . ' LIKE ?'; $p[] = '%' . ais_phone_key($ph) . '%'; }
    foreach ($t['ids'] as $id) {
        $id = strtoupper($id);
        $or[] = "(UPPER(x.uid)=? OR UPPER(COALESCE(x.txn_id,''))=? OR UPPER(COALESCE(x.invoice_no,''))=? OR UPPER(COALESCE(x.receipt_no,''))=? OR UPPER(COALESCE(x.invoice_ref,''))=?"
            . (strlen($id) >= 5 ? " OR UPPER(COALESCE(x.invoice_no,'')) LIKE ? OR UPPER(COALESCE(x.receipt_no,'')) LIKE ?" : '') . ')';
        array_push($p, $id, $id, $id, $id, $id);
        if (strlen($id) >= 5) array_push($p, '%' . $id, '%' . $id);
    }
    foreach ($t['names'] as $n) $or[] = ais_like_words('x.payer_name', $n, $p);
    $pn = [];
    $and = ais_narrow($t, 'x.amount', 'COALESCE(x.paid_at, x.created_at)', 'x.company_id', true, $pn);
    if (!$or && !$and) return [];
    $st = db()->prepare('SELECT x.uid, x.payer_email, x.payer_name, COALESCE(x.paid_at, x.created_at) AS d FROM pp_direct x WHERE COALESCE(x.hidden,0)=0'
        . ($or ? ' AND (' . implode(' OR ', $or) . ')' : '') . ($and ? ' AND ' . implode(' AND ', $and) : '') . ' ORDER BY d DESC LIMIT 300');
    $st->execute(array_merge($p, $pn));
    $hits = [];
    foreach ($st->fetchAll() as $r) $hits['ppd:' . $r['uid']] = [ais_key((string)$r['payer_email'], (string)$r['payer_name']), (string)$r['d']];
    return $hits;
}

/* Payment links emailed / shared to a customer. */
function ais_send_hits(array $t, array $sc): array {
    $p = []; $or = [];
    foreach ($t['emails'] as $e) { $or[] = 'LOWER(s.customer_email) LIKE ?'; $p[] = '%' . $e . '%'; }
    foreach ($t['ids'] as $id) { $or[] = "(UPPER(s.uid)=? OR UPPER(COALESCE(s.short_code,''))=?)"; array_push($p, strtoupper($id), strtoupper($id)); }
    foreach ($t['names'] as $n) $or[] = ais_like_words('s.customer_name', $n, $p);
    if (!$or) return [];
    $w = '';
    if ($sc['cids'] !== null) {
        if (!$sc['cids']) return [];
        $w = ' AND s.staff_id=? AND s.company_id IN (' . implode(',', array_fill(0, count($sc['cids']), '?')) . ')';
        $p = array_merge($p, [$sc['sid']], $sc['cids']);
    }
    $st = db()->prepare("SELECT s.uid, s.customer_email, s.customer_name, s.created_at FROM link_sends s WHERE COALESCE(s.customer_email,'')<>'' AND (" . implode(' OR ', $or) . ')' . $w . ' ORDER BY s.created_at DESC LIMIT 100');
    $st->execute($p);
    $hits = [];
    foreach ($st->fetchAll() as $r) $hits['send:' . $r['uid']] = [ais_key((string)$r['customer_email'], (string)$r['customer_name']), (string)$r['created_at']];
    return $hits;
}

function ais_key(string $email, string $name): string {
    $email = strtolower(trim($email));
    return $email !== '' ? 'e:' . $email : 'n:' . mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
}

/* Close spellings of a typed name ("Jaqueline Samuel" -> "JACQUELINE A SAMUELS"). */
function ais_fuzzy_names(array $names, array $sc): array {
    if (!$names) return [];
    $p = [];
    $sql = 'SELECT DISTINCT o.customer_name AS n FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE ' . ais_order_scope($sc, $p) . " AND COALESCE(o.customer_name,'')<>''";
    if ($sc['cids'] === null) $sql .= " UNION SELECT DISTINCT payer_name FROM pp_direct WHERE COALESCE(payer_name,'')<>'' AND COALESCE(hidden,0)=0";
    $st = db()->prepare($sql); $st->execute($p);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cand) {
        $ct = array_values(array_filter(preg_split('/\s+/', mb_strtolower((string)$cand)), fn($w) => mb_strlen($w) >= 2));
        if (!$ct) continue;
        foreach ($names as $n) {
            $qt = array_values(array_filter(preg_split('/\s+/', mb_strtolower($n)), fn($w) => mb_strlen($w) >= 2));
            if (!$qt) continue;
            $sum = 0.0;
            foreach ($qt as $w) {
                $best = 0.0;
                foreach ($ct as $c) {
                    $r = 1 - levenshtein($w, $c) / max(strlen($w), strlen($c));
                    if (metaphone($w) !== '' && metaphone($w) === metaphone($c)) $r = max($r, 0.85);
                    $best = max($best, $r);
                }
                $sum += $best;
            }
            $score = $sum / count($qt);
            $k = preg_replace('/\s+/', ' ', trim((string)$cand));
            if ($score >= 0.72) $out[$k] = max($out[$k] ?? 0, $score);
        }
    }
    arsort($out);
    return array_slice(array_keys($out), 0, 6);
}

function ais_search(string $q, ?array $staff): array {
    $sc = ais_scope($staff);
    $cos = ais_companies($sc);
    $t = ais_extract($q, $cos);
    $usedAi = false;
    $wordy = str_word_count(preg_replace('/[^\p{L}\s]/u', ' ', $q)) >= 4;
    if (!ais_has_exact($t) && $wordy) { $ai = ais_ai_terms($q, $cos); if ($ai) { $t = ais_merge($t, $ai); $usedAi = true; } }
    $hits = ais_has_terms($t) ? ais_order_hits($t, $sc) + ais_direct_hits($t, $sc) + ais_send_hits($t, $sc) : [];
    if (!$hits && !$usedAi && ai_available() && !ais_has_exact($t) && str_word_count(preg_replace('/[^\p{L}\s]/u', ' ', $q)) >= 3) {
        $ai = ais_ai_terms($q, $cos);
        if ($ai) { $t = ais_merge($t, $ai); $usedAi = true; $hits = ais_order_hits($t, $sc) + ais_direct_hits($t, $sc) + ais_send_hits($t, $sc); }
    }
    $keys = [];
    foreach ($hits as [$k, $d]) if (!isset($keys[$k]) || $keys[$k] < $d) $keys[$k] = $d;
    arsort($keys);
    $total = count($keys);
    $customers = [];
    foreach (array_slice(array_keys($keys), 0, AIS_MAX_CUSTOMERS) as $k) $customers[] = ais_profile($k, $sc, array_keys($hits));
    return ['q' => $q, 'terms' => $t, 'ai' => $usedAi, 'total' => $total, 'customers' => $customers,
        'suggest' => $customers ? [] : ais_fuzzy_names($t['names'], $sc), 'companies' => array_column($cos, 'name', 'id')];
}

/* Everything known about one customer, inside the user's scope. */
function ais_profile(string $key, array $sc, array $matched): array {
    $byEmail = str_starts_with($key, 'e:'); $val = substr($key, 2);
    $p = [];
    $where = ais_order_scope($sc, $p) . ' AND ' . sql_visible_orders('o') . ($byEmail ? ' AND LOWER(o.customer_email)=?' : " AND COALESCE(o.customer_email,'')='' AND LOWER(TRIM(o.customer_name))=?");
    $p[] = $val;
    $st = db()->prepare('SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS pfx, c.name AS company_name, pl.title AS link_title FROM orders o JOIN companies c ON c.id=o.company_id'
        . ' LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email LEFT JOIN payment_links pl ON pl.id=o.link_id WHERE ' . $where . ' ORDER BY o.created_at DESC LIMIT 100');
    $st->execute($p);
    $orders = $st->fetchAll();
    $direct = [];
    if ($sc['cids'] === null && $byEmail) {
        $st = db()->prepare('SELECT x.*, c.name AS company_name FROM pp_direct x JOIN companies c ON c.id=x.company_id WHERE COALESCE(x.hidden,0)=0 AND LOWER(x.payer_email)=? ORDER BY COALESCE(x.paid_at, x.created_at) DESC LIMIT 100');
        $st->execute([$val]); $direct = $st->fetchAll();
    }
    $sends = [];
    if ($byEmail) {
        $ps = [$val]; $w = '';
        if ($sc['cids'] !== null) { $w = ' AND s.staff_id=? AND s.company_id IN (' . ($sc['cids'] ? implode(',', array_fill(0, count($sc['cids']), '?')) : '0') . ')'; $ps = array_merge($ps, [$sc['sid']], $sc['cids']); }
        $st = db()->prepare('SELECT s.*, c.name AS company_name, (SELECT MAX(po.status IN (\'paid\',\'partially_refunded\',\'refunded\',\'disputed\')) FROM orders po WHERE po.link_id=s.link_id) AS paid FROM link_sends s JOIN companies c ON c.id=s.company_id WHERE LOWER(s.customer_email)=?' . $w . ' ORDER BY s.created_at DESC LIMIT 50');
        $st->execute($ps); $sends = $st->fetchAll();
    }
    $disputes = [];
    if ($orders) {
        $uids = array_column($orders, 'uid');
        $st = db()->prepare('SELECT * FROM paypal_disputes WHERE order_uid IN (' . implode(',', array_fill(0, count($uids), '?')) . ') ORDER BY opened_at DESC');
        $st->execute($uids); $disputes = $st->fetchAll();
    }
    $docs = [];
    if ($orders) {
        $uids = array_column($orders, 'uid');
        $st = db()->prepare('SELECT order_uid, type, doc_number FROM documents WHERE order_uid IN (' . implode(',', array_fill(0, count($uids), '?')) . ') ORDER BY id');
        $st->execute($uids);
        foreach ($st->fetchAll() as $d) $docs[(string)$d['order_uid']][(string)$d['type']] = (string)$d['doc_number'];
    }
    return ['key' => $key, 'orders' => $orders, 'direct' => $direct, 'sends' => $sends, 'disputes' => $disputes, 'docs' => $docs, 'matched' => array_flip($matched)];
}

/* POST /admin/ai-search, /staff/ai-search */
function ais_endpoint(?array $staff): void {
    csrf_check();
    $q = trim(mb_substr((string)($_POST['q'] ?? ''), 0, 300));
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    if ($q === '') { echo json_encode(['ok' => false, 'html' => '']); return; }
    $r = ais_search($q, $staff);
    echo json_encode(['ok' => true, 'count' => count($r['customers']), 'total' => $r['total'], 'ai' => $r['ai'], 'html' => ais_render($r, $staff)]);
}
