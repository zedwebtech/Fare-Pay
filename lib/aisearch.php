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
function ais_narrow(array $t, string $amt, string $date, string $co, ?string $status, array &$p): array {
    $and = [];
    if ($t['amounts']) { $and[] = '(' . implode(' OR ', array_fill(0, count($t['amounts']), "ABS($amt-?)<0.005")) . ')'; foreach ($t['amounts'] as $a) $p[] = $a; }
    if ($status !== null && $t['status'] !== '') $and[] = $t['status'] === 'paid' ? "$status IN ('paid','partially_refunded','disputed')" : ($t['status'] === 'refunded' ? "$status IN ('refunded','partially_refunded')" : "$status = '" . $t['status'] . "'");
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
    $and = ais_narrow($t, 'o.amount', 'o.created_at', 'o.company_id', 'o.status', $pn);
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
    $and = ais_narrow($t, 'x.amount', 'COALESCE(x.paid_at, x.created_at)', 'x.company_id', null, $pn);
    if (!$or && (!$and || $t['status'] !== '')) return [];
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
            if ($score >= 0.72) $out[(string)$cand] = max($out[(string)$cand] ?? 0, $score);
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
    if (!$hits && !$usedAi && $q !== '' && ai_available() && !ais_has_exact($t)) {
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

/* ---------- rendering ---------- */

function ais_identity(array $c): array {
    $names = []; $emails = []; $phones = []; $addr = ''; $cos = []; $pfx = [];
    $pm = prefix_code_map();
    foreach ($c['orders'] as $o) {
        if (trim((string)$o['customer_name']) !== '') $names[] = trim(preg_replace('/\s+/', ' ', (string)$o['customer_name']));
        if (trim((string)$o['customer_email']) !== '') $emails[] = strtolower(trim((string)$o['customer_email']));
        $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
        foreach ([(string)$o['customer_phone'], (string)($b['phone'] ?? '')] as $ph) if (trim($ph) !== '') $phones[ais_phone_key($ph)] = trim($ph);
        if ($addr === '') $addr = trim(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')) . ', ' . trim(($b['city'] ?? '') . ' ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '') . ' ' . ($b['country'] ?? '')), ', ');
        $cos[(int)$o['company_id']] = (string)$o['company_name'];
        if (!empty($o['pfx']) && isset($pm[(int)$o['pfx']])) $pfx[$pm[(int)$o['pfx']]] = true;
    }
    foreach ($c['direct'] as $x) {
        if (trim((string)$x['payer_name']) !== '') $names[] = trim((string)$x['payer_name']);
        if (trim((string)$x['payer_email']) !== '') $emails[] = strtolower(trim((string)$x['payer_email']));
        if (trim((string)$x['phone']) !== '') $phones[ais_phone_key((string)$x['phone'])] = trim((string)$x['phone']);
        if ($addr === '') { $a = json_decode((string)($x['address_json'] ?? ''), true) ?: []; $addr = trim(implode(', ', array_filter(array_map('strval', [$a['address1'] ?? '', $a['city'] ?? '', trim(($a['state'] ?? '') . ' ' . ($a['zip'] ?? '')), $a['country'] ?? '']))), ', '); }
        $cos[(int)$x['company_id']] = (string)$x['company_name'];
    }
    foreach ($c['sends'] as $s) {
        if (trim((string)$s['customer_name']) !== '') $names[] = trim((string)$s['customer_name']);
        $emails[] = strtolower(trim((string)$s['customer_email']));
        $cos[(int)$s['company_id']] = (string)$s['company_name'];
    }
    $name = $names[0] ?? (str_starts_with($c['key'], 'n:') ? substr($c['key'], 2) : 'Customer');
    return ['name' => $name, 'aka' => array_values(array_diff(array_unique(array_map(fn($n) => mb_convert_case($n, MB_CASE_TITLE), $names)), [mb_convert_case($name, MB_CASE_TITLE)])),
        'emails' => array_values(array_unique(array_filter($emails))), 'phones' => array_values($phones), 'address' => $addr, 'companies' => $cos, 'prefixes' => array_keys($pfx)];
}

function ais_stats(array $c): array {
    $paid = []; $paidN = 0; $failN = 0; $pendN = 0; $refund = []; $cb = 0; $dates = [];
    foreach ($c['orders'] as $o) {
        $s = (string)$o['status']; $cur = (string)($o['currency'] ?: 'USD'); $dates[] = (string)$o['created_at'];
        if (in_array($s, AIS_PAID, true)) { $paidN++; $paid[$cur] = ($paid[$cur] ?? 0) + (float)$o['amount']; }
        if ($s === 'failed') $failN++;
        if ($s === 'pending') $pendN++;
        if ((float)$o['refunded_amount'] > 0) $refund[$cur] = ($refund[$cur] ?? 0) + (float)$o['refunded_amount'];
        if ($s === 'disputed' || trim((string)$o['dispute_id']) !== '') $cb++;
    }
    foreach ($c['direct'] as $x) {
        $cur = (string)($x['currency'] ?: 'USD'); $dates[] = (string)($x['paid_at'] ?: $x['created_at']);
        if ((float)$x['amount'] > 0) { $paidN++; $paid[$cur] = ($paid[$cur] ?? 0) + (float)$x['amount']; }
        if ((float)$x['refunded_amount'] > 0) $refund[$cur] = ($refund[$cur] ?? 0) + (float)$x['refunded_amount'];
        if (trim((string)$x['dispute_state']) !== '') $cb++;
    }
    $cb = max($cb, count($c['disputes']));
    $fmt = fn(array $m) => $m ? implode(' + ', array_map(fn($cur, $v) => money($v, $cur), array_keys($m), $m)) : money(0);
    sort($dates);
    return ['paid_n' => $paidN, 'paid' => $fmt($paid), 'refund' => $fmt($refund), 'refund_any' => (bool)$refund, 'cb' => $cb, 'fail' => $failN, 'pend' => $pendN,
        'first' => $dates[0] ?? '', 'last' => $dates ? end($dates) : ''];
}

function ais_phone_pretty(string $p): string {
    $d = preg_replace('/\D+/', '', $p);
    if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
    return strlen($d) === 10 && preg_match('/^[\d\s().\-]+$/', trim($p)) ? '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6) : $p;
}

function ais_when(string $d): string { return $d !== '' ? date('M j, Y · g:i A', strtotime($d)) : '-'; }

function ais_render(array $r, ?array $staff): string {
    $admin = $staff === null;
    $o = '<div data-testid="ais-result" data-count="' . count($r['customers']) . '">';
    $o .= ais_render_understood($r);
    if (!$r['customers']) {
        $o .= '<div class="rounded-2xl border border-dashed border-slate-300 p-8 text-center" data-testid="ais-no-results"><img src="/assets/mascots/search.webp" alt="" class="mx-auto h-16 w-auto mb-3">'
            . '<p class="font-bold text-slate-800">No customer found for &ldquo;' . h($r['q']) . '&rdquo;</p><p class="text-sm text-slate-500 mt-1">Try a full email, a phone number, an invoice or transaction number, or the customer&rsquo;s name.</p>';
        if ($r['suggest']) {
            $o .= '<p class="text-xs font-bold uppercase tracking-wide text-slate-500 mt-5 mb-2">Did you mean</p><div class="flex flex-wrap justify-center gap-2">';
            foreach ($r['suggest'] as $i => $s) $o .= '<button type="button" data-ais-example="' . h($s) . '" data-testid="ais-suggest-' . $i . '" class="rounded-full border border-sky-200 bg-sky-50 px-3 py-1.5 text-sm font-semibold text-sky-700 hover:bg-sky-100 transition-colors">' . h(mb_convert_case($s, MB_CASE_TITLE)) . '</button>';
            $o .= '</div>';
        }
        return $o . '</div></div>';
    }
    if ($r['total'] > count($r['customers'])) $o .= '<p class="text-xs text-slate-500 mb-3" data-testid="ais-more-note">Showing the ' . count($r['customers']) . ' most recent of ' . $r['total'] . ' matching customers - add an email, phone or ID to narrow it down.</p>';
    foreach ($r['customers'] as $i => $c) $o .= ais_render_customer($c, $i, $admin);
    return $o . '</div>';
}

function ais_render_understood(array $r): string {
    $t = $r['terms']; $bits = [];
    foreach ($t['names'] as $n) $bits[] = 'name &ldquo;' . h($n) . '&rdquo;';
    foreach ($t['emails'] as $e) $bits[] = 'email ' . h($e);
    foreach ($t['phones'] as $p) $bits[] = 'phone ' . h($p);
    foreach (array_diff($t['ids'], $t['phones']) as $id) $bits[] = 'ID ' . h($id);
    foreach ($t['last4'] as $l) $bits[] = 'card ending ' . h($l);
    foreach ($t['amounts'] as $a) $bits[] = 'amount ' . h(money((float)$a));
    if ($t['status'] !== '') $bits[] = h(status_label($t['status']));
    if ($t['from'] !== '') $bits[] = h($t['from'] === $t['to'] ? date('M j, Y', strtotime($t['from'])) : date('M j', strtotime($t['from'])) . ' - ' . date('M j, Y', strtotime($t['to'] ?: 'today')));
    if ($t['company']) $bits[] = h($r['companies'][$t['company']] ?? '');
    if (!$bits) return '';
    return '<div class="flex flex-wrap items-center gap-1.5 mb-4 text-xs" data-testid="ais-understood"><span class="font-bold uppercase tracking-wide text-slate-500">' . ($r['ai'] ? '&#10024; AI read it as' : 'Searched for') . '</span>'
        . implode('', array_map(fn($b) => '<span class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">' . $b . '</span>', $bits))
        . '<span class="ml-auto font-semibold text-slate-500" data-testid="ais-total">' . $r['total'] . ' customer' . ($r['total'] === 1 ? '' : 's') . ' found</span></div>';
}

function ais_render_customer(array $c, int $i, bool $admin): string {
    $id = ais_identity($c); $s = ais_stats($c);
    $ini = strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($id['name'])), 0, 2))));
    $o = '<article class="ais-card bg-white rounded-2xl border border-slate-200 p-4 sm:p-5 mb-4" data-testid="ais-customer-' . $i . '">';
    $o .= '<div class="flex flex-wrap items-start gap-3">';
    $o .= '<span class="h-12 w-12 shrink-0 rounded-2xl bg-sky-100 text-sky-700 grid place-items-center text-lg font-extrabold">' . h($ini ?: '?') . '</span>';
    $o .= '<div class="min-w-0 flex-1"><h3 class="text-lg font-extrabold text-slate-800 leading-tight break-words" data-testid="ais-customer-name-' . $i . '">' . h(mb_convert_case($id['name'], MB_CASE_TITLE)) . '</h3>';
    if ($id['aka']) $o .= '<p class="text-xs text-slate-500">Also used: ' . h(implode(', ', array_slice($id['aka'], 0, 3))) . '</p>';
    $o .= '<div class="mt-1.5 flex flex-col gap-0.5 text-sm text-slate-600">';
    foreach ($id['emails'] as $e) $o .= '<a href="mailto:' . h($e) . '" class="break-all hover:text-sky-600" data-testid="ais-email-' . $i . '">&#9993; ' . h($e) . '</a>';
    foreach ($id['phones'] as $ph) $o .= '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $ph)) . '" class="hover:text-sky-600" data-testid="ais-phone-' . $i . '">&#9742; ' . h(ais_phone_pretty($ph)) . '</a>';
    if ($id['address'] !== '') $o .= '<span class="break-words">&#8962; ' . h($id['address']) . '</span>';
    $o .= '</div><div class="mt-2 flex flex-wrap gap-1.5">';
    foreach ($id['companies'] as $co) $o .= '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-700">' . h($co) . '</span>';
    foreach ($id['prefixes'] as $px) $o .= '<span class="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-bold text-sky-700">' . h($px) . '</span>';
    $o .= '</div></div>' . ais_render_open_links($c, $i, $admin) . '</div>';
    $o .= ais_render_stats($s, $i);
    $o .= ais_render_orders($c, $i, $admin) . ais_render_direct($c, $i) . ais_render_sends($c, $i) . ais_render_disputes($c, $i);
    return $o . '</article>';
}

function ais_render_open_links(array $c, int $i, bool $admin): string {
    $o = $c['orders'][0] ?? null;
    if ($o) {
        $url = $admin ? '/admin/company/' . (int)$o['company_id'] . '/customer/' . rawurlencode((string)$o['customer_email'])
            : '/staff/company/' . (int)$o['company_id'] . '/customers?email=' . rawurlencode((string)$o['customer_email']);
        if (trim((string)$o['customer_email']) === '') $url = $admin ? '/admin/customers/' . rawurlencode((string)$o['uid']) : '/staff/company/' . (int)$o['company_id'] . '/transactions?name=' . rawurlencode((string)$o['customer_name']);
    } elseif ($c['direct']) {
        $x = $c['direct'][0]; $url = '/admin/company/' . (int)$x['company_id'] . '/direct/' . rawurlencode((string)$x['uid']);
    } else return '';
    return '<a href="' . h($url) . '" class="shrink-0 inline-flex items-center gap-1 rounded-full border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-sky-300 hover:text-sky-700 transition-colors" data-testid="ais-open-customer-' . $i . '">Open customer page &rarr;</a>';
}

function ais_render_stats(array $s, int $i): string {
    $cell = fn(string $l, string $v, string $tid, string $cls = 'text-slate-800') => '<div class="rounded-xl bg-slate-50 px-3 py-2"><div class="text-[10px] font-bold uppercase tracking-wide text-slate-500">' . $l . '</div><div class="mt-0.5 font-extrabold ' . $cls . ' break-words" data-testid="' . $tid . '">' . $v . '</div></div>';
    return '<div class="mt-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2">'
        . $cell('Paid', $s['paid_n'] . ' &middot; ' . h($s['paid']), 'ais-stat-paid-' . $i, 'text-emerald-700')
        . $cell('Refunded', h($s['refund']), 'ais-stat-refund-' . $i, $s['refund_any'] ? 'text-amber-700' : 'text-slate-800')
        . $cell('Chargebacks', (string)$s['cb'], 'ais-stat-cb-' . $i, $s['cb'] ? 'text-rose-600' : 'text-slate-800')
        . $cell('Failed / pending', $s['fail'] . ' / ' . $s['pend'], 'ais-stat-fail-' . $i)
        . $cell('First seen', h($s['first'] !== '' ? date('M j, Y', strtotime($s['first'])) : '-'), 'ais-stat-first-' . $i)
        . $cell('Last activity', h($s['last'] !== '' ? date('M j, Y', strtotime($s['last'])) : '-'), 'ais-stat-last-' . $i)
        . '</div>';
}

function ais_section(string $title, int $n, string $tid, string $body): string {
    return '<section class="mt-5" data-testid="' . $tid . '"><h4 class="mb-2 text-xs font-extrabold uppercase tracking-wide text-slate-500">' . $title . ' <span class="text-slate-400">(' . $n . ')</span></h4><div class="flex flex-col gap-2">' . $body . '</div></section>';
}

function ais_kv(string $k, string $v): string {
    return $v === '' ? '' : '<span class="whitespace-nowrap"><span class="text-slate-500">' . $k . '</span> <span class="font-mono font-semibold text-slate-700 select-all">' . h($v) . '</span></span>';
}

function ais_render_orders(array $c, int $i, bool $admin): string {
    if (!$c['orders']) return '';
    $pm = prefix_code_map();
    $docLabel = ['invoice' => 'Invoice', 'receipt' => 'Receipt', 'fulfillment' => 'Fulfilment', 'txninfo' => 'Txn info', 'feedback_letter' => 'Feedback', 'feedback' => 'IP report', 'dispute' => 'Dispute shield'];
    $body = '';
    foreach ($c['orders'] as $o) {
        $uid = (string)$o['uid']; $cid = (int)$o['company_id']; $st = (string)$o['status'];
        $hit = isset($c['matched'][$uid]);
        $docs = $c['docs'][$uid] ?? [];
        $body .= '<div class="rounded-xl border ' . ($hit ? 'border-sky-300 ring-2 ring-sky-100' : 'border-slate-200') . ' px-3 py-2.5" data-testid="ais-txn-' . h($uid) . '"' . ($hit ? ' data-match="1"' : '') . '>';
        $body .= '<div class="flex flex-wrap items-center gap-x-3 gap-y-1">';
        $body .= '<span class="text-base font-extrabold text-slate-800">' . h(money((float)$o['amount'], (string)$o['currency'])) . '</span>';
        $body .= '<span class="rounded-full px-2 py-0.5 text-[11px] font-bold ' . status_badge_class($st) . '">' . h(status_label($st)) . '</span>' . order_status_chips($o);
        if ($hit) $body .= '<span class="rounded-full bg-sky-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-white" data-testid="ais-match-' . h($uid) . '">Match</span>';
        $body .= order_link_source_badge($o, 'ais-src-' . $uid);
        $body .= '<span class="ml-auto text-xs font-semibold text-slate-500">' . h(ais_when((string)$o['created_at'])) . '</span></div>';
        $body .= '<div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600">';
        $body .= '<span class="font-bold text-slate-700">' . h((string)$o['company_name']) . '</span>' . gateway_badge((string)$o['gateway'], $o);
        $card = card_full_label($o);
        if ($card !== '') $body .= '<span>' . h($card) . '</span>';
        if (!empty($o['pfx']) && isset($pm[(int)$o['pfx']])) $body .= '<span class="font-bold text-sky-700">' . h($pm[(int)$o['pfx']]) . '</span>';
        if (trim((string)$o['link_title']) !== '') $body .= '<span class="truncate max-w-[18rem]" title="' . h((string)$o['link_title']) . '">&#128279; ' . h((string)$o['link_title']) . '</span>';
        $body .= '</div><div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[11px]">'
            . ais_kv('Txn', (string)$o['txn_id']) . ais_kv('Order', $uid) . ais_kv('Invoice', (string)($o['invoice_no'] ?: ($docs['invoice'] ?? ''))) . ais_kv('Receipt', (string)($docs['receipt'] ?? ''))
            . ((float)$o['refunded_amount'] > 0 ? '<span class="font-semibold text-amber-700">Refunded ' . h(money((float)$o['refunded_amount'], (string)$o['currency'])) . ($o['refunded_at'] ? ' · ' . h(date('M j, Y', strtotime((string)$o['refunded_at']))) : '') . '</span>' : '')
            . (trim((string)$o['dispute_reason']) !== '' || trim((string)$o['dispute_id']) !== '' ? '<span class="font-semibold text-rose-600">Chargeback' . (trim((string)$o['dispute_reason']) !== '' ? ': ' . h((string)$o['dispute_reason']) : '') . '</span>' : '')
            . ($st === 'failed' && trim((string)$o['error_message']) !== '' ? '<span class="text-rose-600">' . h(mb_strimwidth((string)$o['error_message'], 0, 120, '…')) . '</span>' : '')
            . '</div>';
        if ($admin) {
            $links = ['<a href="/admin/company/' . $cid . '/txn/' . rawurlencode($uid) . '" class="font-bold text-sky-700 hover:underline" data-testid="ais-txn-open-' . h($uid) . '">Transaction details</a>'];
            foreach ($docLabel as $type => $lab) if (isset($docs[$type])) $links[] = '<a href="/admin/company/' . $cid . '/doc/' . rawurlencode($uid) . '/' . $type . '" target="_blank" rel="noopener" class="font-semibold text-sky-700 hover:underline">' . $lab . '</a>';
            $body .= '<div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs">' . implode('<span class="text-slate-300">&middot;</span>', $links) . '</div>';
        }
        $body .= '</div>';
    }
    return ais_section('Portal payments', count($c['orders']), 'ais-orders-' . $i, $body);
}

function ais_render_direct(array $c, int $i): string {
    if (!$c['direct']) return '';
    $body = '';
    foreach ($c['direct'] as $x) {
        $uid = (string)$x['uid']; $cid = (int)$x['company_id']; $hit = isset($c['matched']['ppd:' . $uid]);
        $body .= '<div class="rounded-xl border ' . ($hit ? 'border-sky-300 ring-2 ring-sky-100' : 'border-slate-200') . ' px-3 py-2.5" data-testid="ais-ppd-' . h($uid) . '">';
        $body .= '<div class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="text-base font-extrabold text-slate-800">' . h(money((float)$x['amount'], (string)$x['currency'])) . '</span>'
            . '<span class="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-bold text-sky-700">PayPal direct &middot; ' . h(ucfirst(strtolower((string)($x['pp_status'] ?: $x['status'])))) . '</span>'
            . ($hit ? '<span class="rounded-full bg-sky-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-white">Match</span>' : '')
            . '<span class="ml-auto text-xs font-semibold text-slate-500">' . h(ais_when((string)($x['paid_at'] ?: $x['created_at']))) . '</span></div>';
        $body .= '<div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[11px]"><span class="font-bold text-slate-700 text-xs">' . h((string)$x['company_name']) . '</span>'
            . (trim((string)$x['subject']) !== '' ? '<span class="text-xs text-slate-600">' . h(mb_strimwidth((string)$x['subject'], 0, 80, '…')) . '</span>' : '')
            . ais_kv('Txn', (string)$x['txn_id']) . ais_kv('Invoice', (string)$x['invoice_no']) . ais_kv('Receipt', (string)$x['receipt_no'])
            . ((float)$x['refunded_amount'] > 0 ? '<span class="font-semibold text-amber-700">Refunded ' . h(money((float)$x['refunded_amount'], (string)$x['currency'])) . '</span>' : '')
            . (trim((string)$x['dispute_state']) !== '' ? '<span class="font-semibold text-rose-600">Dispute: ' . h((string)$x['dispute_state']) . '</span>' : '') . '</div>';
        $body .= '<div class="mt-1.5 text-xs"><a href="/admin/company/' . $cid . '/direct/' . rawurlencode($uid) . '" class="font-bold text-sky-700 hover:underline" data-testid="ais-ppd-open-' . h($uid) . '">Payment details</a></div></div>';
    }
    return ais_section('PayPal direct payments', count($c['direct']), 'ais-direct-' . $i, $body);
}

function ais_render_sends(array $c, int $i): string {
    if (!$c['sends']) return '';
    $body = '';
    foreach ($c['sends'] as $s) {
        $state = (int)$s['paid'] ? ['Paid', 'bg-emerald-100 text-emerald-700'] : (trim((string)$s['bounced_at']) !== '' ? ['Bounced', 'bg-rose-100 text-rose-700'] : ((int)$s['open_count'] > 0 || (int)$s['view_count'] > 0 ? ['Opened', 'bg-sky-100 text-sky-700'] : ['Not opened yet', 'bg-slate-100 text-slate-600']));
        $body .= '<div class="rounded-xl border border-slate-200 px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs" data-testid="ais-send-' . h((string)$s['uid']) . '">'
            . '<span class="font-bold text-slate-800">' . h((string)($s['title'] ?: 'Payment link')) . '</span><span class="font-extrabold text-slate-800">' . ((int)$s['open_amount'] ? 'Open amount' : h(money((float)$s['amount'], (string)$s['currency']))) . '</span>'
            . '<span class="rounded-full px-2 py-0.5 text-[11px] font-bold ' . $state[1] . '">' . $state[0] . '</span>'
            . '<span class="text-slate-500">' . (link_send_is_outside($s) ? 'Shared outside the portal' : 'Emailed from the portal') . ' &middot; ' . h((string)$s['company_name']) . '</span>'
            . '<span class="ml-auto font-semibold text-slate-500">' . h(ais_when((string)($s['emailed_at'] ?: $s['created_at']))) . '</span></div>';
    }
    return ais_section('Payment links sent', count($c['sends']), 'ais-sends-' . $i, $body);
}

function ais_render_disputes(array $c, int $i): string {
    if (!$c['disputes']) return '';
    $body = '';
    foreach ($c['disputes'] as $d) {
        $body .= '<div class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs" data-testid="ais-dispute-' . (int)$d['id'] . '">'
            . '<span class="font-extrabold text-rose-700">' . h(money((float)$d['amount'], (string)($d['currency'] ?: 'USD'))) . '</span>'
            . '<span class="font-semibold text-rose-700">' . h(trim(ucfirst(strtolower(str_replace('_', ' ', (string)$d['status']))) . ' · ' . str_replace('_', ' ', (string)$d['reason']), ' ·')) . '</span>'
            . ais_kv('Case', (string)$d['dispute_id'])
            . (trim((string)$d['outcome']) !== '' ? '<span class="text-slate-600">Outcome: ' . h(str_replace('_', ' ', (string)$d['outcome'])) . '</span>' : '')
            . (trim((string)$d['due']) !== '' ? '<span class="text-slate-600">Reply by ' . h(date('M j, Y', strtotime((string)$d['due']))) . '</span>' : '')
            . '<span class="ml-auto font-semibold text-slate-500">' . h(ais_when((string)$d['opened_at'])) . '</span></div>';
    }
    return ais_section('Chargebacks &amp; disputes', count($c['disputes']), 'ais-disputes-' . $i, $body);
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

/* Example questions built from the latest sale the user can see (so "Try it" always finds someone). */
function ais_examples(?array $staff): array {
    $sc = ais_scope($staff); $p = [];
    $st = db()->prepare('SELECT o.customer_name, o.customer_phone, o.invoice_no, o.txn_id FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE '
        . ais_order_scope($sc, $p) . " AND o.status='paid' ORDER BY o.created_at DESC LIMIT 1");
    $st->execute($p);
    $o = $st->fetch() ?: [];
    $ex = [];
    $nm = trim(preg_replace('/\s+/', ' ', (string)($o['customer_name'] ?? '')));
    $w = array_values(array_filter(explode(' ', $nm), fn($x) => mb_strlen(trim($x, '.')) > 1));
    if ($w) { $who = mb_convert_case(count($w) > 1 ? $w[0] . ' ' . end($w) : $w[0], MB_CASE_TITLE); $ex[] = 'Find ' . $who . (str_ends_with(strtolower($who), 's') ? '\'' : '\'s') . ' payments'; }
    if (!empty($o['invoice_no'])) $ex[] = 'Who paid ' . $o['invoice_no'] . '?';
    $d = preg_replace('/\D+/', '', (string)($o['customer_phone'] ?? ''));
    if (strlen($d) >= 10) $ex[] = 'Look up ' . substr($d, -10, 3) . ' ' . substr($d, -7, 3) . ' ' . substr($d, -4);
    if (!empty($o['txn_id'])) $ex[] = 'Transaction ' . $o['txn_id'];
    $ex[] = 'Failed payments this month';
    if (count($ex) < 3) array_unshift($ex, 'Find payments by jane@example.com', 'Who paid invoice INV-000123?');
    return $ex;
}

/* The "Ask ... AI · Try it" bar; the search window + script go to the page footer. */
function ais_bar_html(?array $staff): string {
    $ex = ais_examples($staff);
    $brand = h(brand_name()) . ' AI';
    $GLOBALS['pl_foot_extra'] = ($GLOBALS['pl_foot_extra'] ?? '') . ais_modal_html($staff, $ex, $brand);
    return '<button type="button" data-ais-open data-testid="ais-open-btn" aria-haspopup="dialog" class="ais-pill group inline-flex max-w-full items-center gap-3 rounded-full border border-slate-200 bg-white py-1.5 pl-1.5 pr-1.5 text-left transition-transform duration-200 hover:-translate-y-0.5">'
        . '<span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-sky-100"><img src="/assets/mascots/ai.webp" alt="" class="h-10 w-10 object-contain transition-transform duration-300 group-hover:-rotate-6 group-hover:scale-110"></span>'
        . '<span class="min-w-0 leading-tight"><span class="block text-sm font-extrabold text-slate-800">Ask <span class="text-sky-600">' . $brand . '</span></span>'
        . '<span class="block truncate text-xs italic text-slate-500 transition-opacity duration-300" data-ais-hint data-testid="ais-hint">&ldquo;' . h($ex[0]) . '&rdquo;</span></span>'
        . '<span class="ml-1 inline-flex shrink-0 items-center gap-1 rounded-full bg-sky-500 px-4 py-2 text-sm font-bold text-white transition-colors group-hover:bg-sky-600">Try it <span aria-hidden="true" class="transition-transform group-hover:translate-x-0.5">&rarr;</span></span>'
        . '</button>';
}

function ais_modal_html(?array $staff, array $ex, string $brand): string {
    $ep = $staff ? '/staff/ai-search' : '/admin/ai-search';
    $chips = '';
    foreach ($ex as $i => $e) $chips .= '<button type="button" data-ais-example="' . h($e) . '" data-testid="ais-example-' . $i . '" class="rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-semibold text-slate-600 hover:border-sky-300 hover:text-sky-700 transition-colors">' . h($e) . '</button>';
    $empty = '<div class="py-10 text-center" data-testid="ais-empty"><img src="/assets/mascots/ai.webp" alt="" class="mx-auto h-24 w-auto pl-bob"><p class="mt-3 font-bold text-slate-800">Type anything about a customer</p>'
        . '<p class="mx-auto mt-1 max-w-md text-sm text-slate-500">Name, email, phone, card ending, transaction ID, order ID, invoice or receipt number - or a plain question like &ldquo;refunds last month&rdquo;.</p></div>';
    $load = '<div class="py-6" data-testid="ais-loading"><div class="mb-4 flex items-center justify-center gap-3"><img src="/assets/mascots/ai.webp" alt="" class="h-12 w-auto pl-bob"><span class="text-sm font-bold text-slate-600">Looking through payments, invoices and links<span class="ais-dots"></span></span></div>'
        . str_repeat('<div class="mb-3 h-28 animate-pulse rounded-2xl bg-slate-100"></div>', 2) . '</div>';
    $err = '<div class="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-center text-sm font-semibold text-rose-700" data-testid="ais-error">Search did not finish. Please try again.</div>';
    $cfg = json_encode(['ep' => $ep, 'csrf' => csrf_token(), 'ex' => $ex, 'empty' => $empty, 'load' => $load, 'err' => $err], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return '<style>.ais-pill{box-shadow:0 14px 34px -16px rgba(14,165,233,.6),0 2px 6px rgba(15,23,42,.06)}html.dark .ais-pill{box-shadow:0 14px 34px -16px rgba(56,189,248,.55),0 0 0 1px rgba(148,170,220,.08)}'
        . '#ais-q:focus{box-shadow:none!important;outline:none}html.dark #ais-modal .ais-backdrop{background:rgba(5,10,24,.72)}'
        . '.ais-dots::after{content:"";display:inline-block;width:1.2em;text-align:left;animation:aisDots 1.2s steps(4) infinite}@keyframes aisDots{0%{content:""}25%{content:"."}50%{content:".."}75%{content:"..."}}</style>'
        . '<div id="ais-modal" class="fixed inset-0 z-[80] hidden" role="dialog" aria-modal="true" aria-labelledby="ais-title" data-testid="ais-modal">'
        . '<div class="ais-backdrop absolute inset-0 bg-slate-900/60 backdrop-blur-sm" data-ais-close></div>'
        . '<div class="relative flex h-full w-full flex-col overflow-hidden bg-white shadow-2xl sm:mx-auto sm:mt-[5vh] sm:h-auto sm:max-h-[90vh] sm:max-w-5xl sm:rounded-3xl">'
        . '<div class="flex items-center gap-3 border-b border-slate-100 px-4 py-3 sm:px-6 sm:py-4"><img src="/assets/mascots/ai.webp" alt="" class="h-12 w-12 object-contain">'
        . '<div class="min-w-0 flex-1"><h2 id="ais-title" class="text-lg font-extrabold text-slate-800">Ask <span class="text-sky-600">' . $brand . '</span></h2>'
        . '<p class="text-xs text-slate-500">' . ($staff ? 'Searches the customers of your own prefix.' : 'Searches every company, customer, payment and document.') . ' <span class="hidden sm:inline">Shortcut: Ctrl + K</span></p></div>'
        . '<button type="button" data-ais-close data-testid="ais-close-btn" aria-label="Close" class="grid h-9 w-9 place-items-center rounded-full text-2xl leading-none text-slate-500 hover:bg-slate-100 hover:text-slate-800 transition-colors">&times;</button></div>'
        . '<form id="ais-form" class="px-4 pt-4 sm:px-6" data-testid="ais-form" autocomplete="off">'
        . '<div class="flex items-center gap-2 rounded-2xl border-2 border-slate-200 bg-white py-1.5 pl-3 pr-1.5 transition-colors focus-within:border-sky-400">'
        . '<svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0 text-sky-500" fill="currentColor" aria-hidden="true"><path d="M12 2l1.8 5.6L19.5 9l-5.7 1.6L12 16l-1.8-5.4L4.5 9l5.7-1.4z"/><path d="M19 14l.9 2.6 2.6.9-2.6.9L19 21l-.9-2.6-2.6-.9 2.6-.9z"/></svg>'
        . '<input id="ais-q" name="q" type="text" maxlength="300" enterkeyhint="search" placeholder="Ask anything - e.g. ' . h($ex[1] ?? $ex[0]) . '" class="min-w-0 flex-1 border-0 bg-transparent py-2 text-base text-slate-800 outline-none" data-testid="ais-input">'
        . '<button type="submit" class="rounded-xl bg-sky-500 px-4 py-2 text-sm font-bold text-white hover:bg-sky-600 transition-colors" data-testid="ais-submit-btn">Search</button></div>'
        . '<div class="mt-2.5 flex flex-wrap gap-1.5" data-testid="ais-examples">' . $chips . '</div></form>'
        . '<div id="ais-results" class="min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-6" aria-live="polite" data-testid="ais-results">' . $empty . '</div>'
        . '</div></div>'
        . '<script>(function(){var C=' . $cfg . ',m=document.getElementById("ais-modal");if(!m)return;var f=document.getElementById("ais-form"),q=document.getElementById("ais-q"),out=document.getElementById("ais-results"),ctl=null,seq=0;'
        . 'function open(v){m.classList.remove("hidden");window.plCustOpen=true;document.documentElement.classList.add("overflow-hidden");setTimeout(function(){q.focus();q.select();},40);if(v){q.value=v;run();}}'
        . 'function close(){m.classList.add("hidden");window.plCustOpen=false;document.documentElement.classList.remove("overflow-hidden");if(ctl)ctl.abort();}'
        . 'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-ais-open]");if(b){e.preventDefault();open(b.getAttribute("data-ais-q")||"");}});'
        . 'm.addEventListener("click",function(e){if(e.target.closest("[data-ais-close]")){close();return;}var c=e.target.closest("[data-ais-example]");if(c){q.value=c.getAttribute("data-ais-example");run();}});'
        . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!m.classList.contains("hidden"))close();if((e.ctrlKey||e.metaKey)&&(e.key==="k"||e.key==="K")){e.preventDefault();open("");}});'
        . 'f.addEventListener("submit",function(e){e.preventDefault();run();});'
        . 'function run(){var v=q.value.trim();if(!v){q.focus();return;}if(ctl)ctl.abort();ctl=window.AbortController?new AbortController():null;var my=++seq;out.innerHTML=C.load;out.scrollTop=0;'
        . 'fetch(C.ep,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded","X-Requested-With":"fetch"},body:"_csrf="+encodeURIComponent(C.csrf)+"&q="+encodeURIComponent(v),signal:ctl?ctl.signal:undefined})'
        . '.then(function(r){if(!r.ok)throw new Error("HTTP "+r.status);return r.json();}).then(function(d){if(my===seq)out.innerHTML=d.html||C.empty;}).catch(function(err){if(err&&err.name==="AbortError")return;if(my===seq)out.innerHTML=C.err;});}'
        . 'var h=document.querySelector("[data-ais-hint]"),i=0;if(h&&C.ex.length>1)setInterval(function(){i=(i+1)%C.ex.length;h.style.opacity="0";setTimeout(function(){h.textContent="\u201C"+C.ex[i]+"\u201D";h.style.opacity="1";},300);},3800);'
        . '})();</script>';
}
