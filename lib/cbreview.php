<?php
declare(strict_types=1);

/* Chargeback review: 12 months of PayPal cases per company, the files we sent PayPal for each one,
 * and which kinds of files go with won cases. Cases come from paypal_disputes (lib/disputes.php). */

const CB_REVIEW_DAYS = 365;
const CB_HISTORY_CODES = ['T1106', 'T1110', 'T1111', 'T1201', 'T1202']; // PayPal money moves that only happen on a dispute
/* kind => [label, file-name pattern, chip colours]. First match wins; images fall back to "screenshot". */
const CB_DOC_KINDS = [
    'shield'   => ['Dispute Shield', '/shield|sheild/', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'inv_mail' => ['Invoice e-mail to the customer', '/invoice.{0,12}e-?mail|e-?mail.{0,12}invoice/', 'bg-fuchsia-50 text-fuchsia-700 ring-fuchsia-200'],
    'invoice'  => ['Invoice', '/invoice|\binv\b|inv[-_ ]?\d/', 'bg-sky-50 text-sky-700 ring-sky-200'],
    'receipt'  => ['Receipt', '/receipt|rcpt/', 'bg-cyan-50 text-cyan-700 ring-cyan-200'],
    'feedback' => ['Customer feedback / review', '/feedba|fedback|feedbac|review|rating|testimonial|satisf/', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
    'ip'       => ['IP / device / location report', '/\bip\b|ip[-_ ]?(report|address|log)|device|geo|location|login/', 'bg-violet-50 text-violet-700 ring-violet-200'],
    'auth'     => ['Payment authorization / agreement', '/authori[sz]|\bautho\b|consent|agreement|contract|terms|signed|signature|policy/', 'bg-amber-50 text-amber-800 ring-amber-200'],
    'comms'    => ['E-mails / chats with the customer', '/e-?mail|\bmail\b|follow.?up|chat|message|conversation|whatsapp|sms|text|call|correspond|communication/', 'bg-pink-50 text-pink-700 ring-pink-200'],
    'delivery' => ['Proof of delivery / work done', '/deliver|fulfil|completion|complete|proof|supplier|supply|project|access|download/', 'bg-teal-50 text-teal-700 ring-teal-200'],
    'tracking' => ['Shipping / tracking', '/track|shipping|shipment|usps|fedex|\bups\b|dhl/', 'bg-orange-50 text-orange-700 ring-orange-200'],
    'txn'      => ['Transaction details', '/transaction|txn|payment|paypal|order/', 'bg-blue-50 text-blue-700 ring-blue-200'],
    'image'    => ['Screenshot / photo', '/screen.?shot|image|photo|\bimg\b/', 'bg-slate-100 text-slate-700 ring-slate-200'],
    'other'    => ['Other document', '', 'bg-slate-50 text-slate-600 ring-slate-200'],
];
const CB_NOTE_KIND = ['note', 'Written explanation (note)', 'bg-white text-slate-600 ring-slate-300'];

/* Every kind a file name points to ("Payment Receipt and Authorisation" = receipt + authorization). */
function cb_doc_kinds(string $name): array {
    $n = strtolower(preg_replace('/([a-z])([A-Z])/', '$1 $2', $name));
    $base = preg_replace('/\.[a-z0-9]{2,5}$/', '', $n);
    $out = [];
    foreach (CB_DOC_KINDS as $k => [, $re]) if ($re !== '' && preg_match($re, $base)) $out[] = $k;
    if (in_array('inv_mail', $out, true)) $out = array_values(array_diff($out, ['invoice', 'comms']));
    if (count($out) > 1) $out = array_values(array_diff($out, ['txn'])); // "payment" / "order" alone is too general
    if ($out) return $out;
    if (preg_match('/\.(png|jpe?g|gif|webp|heic|bmp)$/', $n)) return ['image'];
    // "ACME-102301-Name-...", "CTM8544-..." = the company's own invoice number
    return [preg_match('/^[a-z]{2,8}[-_ ]?\d{3,6}([-_ ]|$)/', $base) && !preg_match('/^(img|dsc|pxl|scan|doc|file)/', $base) ? 'invoice' : 'other'];
}
function cb_doc_kind(string $name): string { return cb_doc_kinds($name)[0]; }
function cb_kind_meta(string $k): array {
    if ($k === 'note') return [CB_NOTE_KIND[1], CB_NOTE_KIND[2]];
    return [CB_DOC_KINDS[$k][0] ?? 'Other document', CB_DOC_KINDS[$k][2] ?? CB_DOC_KINDS['other'][2]];
}
function cb_human(string $code): string { return $code === '' ? '' : ucfirst(strtolower(str_replace('_', ' ', $code))); }
/* PayPal's decision codes in plain words. */
function cb_decision_label(string $code): string {
    return [
        'RESOLVED_BUYER_FAVOUR' => 'Decided for the buyer', 'RESOLVED_SELLER_FAVOUR' => 'Decided for you', 'RESOLVED_WITH_PAYOUT' => 'PayPal paid the buyer itself - you kept the money',
        'CANCELED_BY_BUYER' => 'Buyer cancelled the case', 'ACCEPTED' => 'You accepted the claim', 'DENIED' => 'Claim denied',
        'INELIGIBLE_SELLER_PROTECTION_POLICY' => 'Not covered by PayPal Seller Protection', 'INELIGIBLE_BUYER_PROTECTION_POLICY' => 'Buyer not covered by PayPal Buyer Protection',
        'INVALID_DELIVERY_PROOF' => 'Proof of delivery not accepted', 'INVALID_EVIDENCE' => 'Evidence not accepted', 'OTHER_ISSUE_WITH_PROOF_OF_SHIPMENT_OR_DELIVERY' => 'Problem with the proof of delivery',
        'SELLER_ISSUED_REFUND' => 'You refunded the buyer', 'SELLER_ISSUED_CREDIT_TO_BUYER' => 'You gave the buyer a credit', 'INVALID_CHARGEBACK_SELLER_FAVOUR' => 'Card bank found the chargeback invalid',
        'ITEM_NOT_DAMAGED' => 'Service / item not faulty', 'ITEM_SERVICE_RECEIVED_BY_BUYER' => 'Buyer received the service', 'TRANSACTION_MATCHES_BUYER_SPENDING_PATTERN' => 'Payment matches the buyer\'s usual spending',
        'TRANSACTION_PROCESSED_CORRECTLY' => 'Payment was processed correctly', 'GOODWILL_PAYOUT' => 'PayPal goodwill payout to the buyer', 'PROTECTED_BY_PAYPAL' => 'Covered by PayPal Seller Protection',
        'REPRESENTED_BY_PAYPAL' => 'PayPal fought it with the card bank for you',
    ][strtoupper($code)] ?? cb_human($code);
}

/* won / lost / refunded (we gave the money back) / review (still open) / closed (other). */
function cb_result(array $d): string {
    if (strtoupper((string)($d['status'] ?? '')) !== 'RESOLVED') return 'review';
    $o = (string)($d['outcome'] ?? '');
    if ($o === 'won') return 'won';
    if ($o === 'refunded' || strtoupper((string)($d['outcome_code'] ?? '')) === 'ACCEPTED' || preg_match('/REFUND|CREDIT_TO_BUYER/', strtoupper((string)($d['outcome_reason'] ?? '')))) return 'refunded';
    return $o === 'lost' ? 'lost' : 'closed';
}
/* The seller's submissions + the kinds of files in them ('note' when a written explanation was sent). */
function cb_evidence(array $d): array {
    $ev = json_decode((string)($d['evidence_json'] ?? ''), true) ?: [];
    $kinds = []; $files = 0;
    foreach ($ev as $e) {
        if (mb_strlen(trim((string)($e['notes'] ?? ''))) >= 20) $kinds['note'] = true;
        foreach (($e['docs'] ?? []) as $x) { foreach (cb_doc_kinds((string)$x['name']) as $k) $kinds[$k] = true; $files++; }
    }
    return ['list' => $ev, 'kinds' => array_keys($kinds), 'files' => $files];
}

/* ---------- older cases: PayPal lists only 180 days of disputes, so read the money it held ---------- */
function cb_history_step(array $company, array $cfg, string $tok, int $calls = 12): array {
    $cid = (int)$company['id'];
    $st = json_decode((string)setting_get($cid, 'cbh_state', ''), true) ?: [];
    $st += ['months' => [], 'refs' => []];
    $known = [];
    foreach (db()->query('SELECT txn_ids FROM paypal_disputes WHERE company_id=' . $cid)->fetchAll(PDO::FETCH_COLUMN) as $t) foreach (explode(',', (string)$t) as $x) if (trim($x) !== '') $known[trim($x)] = true;
    $until = time() - 150 * 86400; // newer cases come from PayPal's dispute list
    $out = ['months' => 0, 'found' => 0, 'done' => true];
    for ($m = strtotime(gmdate('Y-m-01', time() - CB_REVIEW_DAYS * 86400) . 'T00:00:00Z'); $m < $until; $m = strtotime(gmdate('Y-m-01', $m) . 'T00:00:00Z +1 month')) {
        $ym = gmdate('Y-m', $m); $mEnd = strtotime(gmdate('Y-m-t', $m) . 'T23:59:59Z');
        if (isset($st['months'][$ym])) continue;
        $refs = []; $page = 1;
        do {
            if ($calls-- <= 0) { $out['done'] = false; break 2; }
            $r = paypal_reporting_get($cid, '/v1/reporting/transactions?start_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $m)) . '&end_date=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', min($mEnd, time() - 60))) . '&fields=transaction_info&page_size=500&page=' . $page);
            if (empty($r['ok'])) { $out['done'] = false; $out['error'] = (string)($r['error'] ?? 'PayPal did not answer'); break 2; }
            foreach (($r['data']['transaction_details'] ?? []) as $t) {
                $i = $t['transaction_info'] ?? [];
                if (in_array((string)($i['transaction_event_code'] ?? ''), CB_HISTORY_CODES, true) && ($ref = (string)($i['paypal_reference_id'] ?? '')) !== '') $refs[$ref] = true;
            }
            $pages = (int)($r['data']['total_pages'] ?? 1); $page++;
        } while ($page <= $pages);
        foreach (array_keys($refs) as $ref) {
            if (isset($known[$ref]) || isset($st['refs'][$ref])) continue;
            if ($calls-- <= 0) { $out['done'] = false; break 2; }
            [$s, $l] = pp_api($cfg, $tok, 'GET', '/v1/customer/disputes?disputed_transaction_id=' . rawurlencode($ref));
            if ($s !== 200) continue;
            foreach (($l['items'] ?? []) as $it) {
                $did = (string)($it['dispute_id'] ?? '');
                if ($did === '' || pp_dispute_row($cid, $did)) continue;
                $calls--;
                [$s2, $full] = pp_api($cfg, $tok, 'GET', '/v1/customer/disputes/' . rawurlencode($did));
                if ($s2 === 200 && $full) { pp_dispute_apply($company, $full, true, 'history'); $out['found']++; }
            }
            $st['refs'][$ref] = 1;
        }
        if ($mEnd < $until) $st['months'][$ym] = gmdate('c'); // a month still inside the dispute-list window is read again later
        $out['months']++;
        setting_set($cid, 'cbh_state', json_encode($st));
    }
    setting_set($cid, 'cbh_state', json_encode($st + ['last' => gmdate('c')]));
    return $out;
}
/* Months of the older history read so far (for the status line). */
function cb_history_progress(int $cid): array {
    $st = json_decode((string)setting_get($cid, 'cbh_state', ''), true) ?: [];
    $need = 0; $done = 0; $until = time() - 150 * 86400;
    for ($m = strtotime(gmdate('Y-m-01', time() - CB_REVIEW_DAYS * 86400) . 'T00:00:00Z'); strtotime(gmdate('Y-m-t', $m) . 'T23:59:59Z') < $until; $m = strtotime(gmdate('Y-m-01', $m) . 'T00:00:00Z +1 month')) {
        $need++; if (isset($st['months'][gmdate('Y-m', $m)])) $done++;
    }
    return ['need' => $need, 'done' => $done];
}

/* ---------- the actual files: fetched from PayPal on first open, then served from our copy ---------- */
function cb_doc_mime(string $name): string {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'txt' => 'text/plain',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'csv' => 'text/csv', 'heic' => 'image/heic'][$ext] ?? 'application/octet-stream';
}
function cb_doc_fetch(array $company, array $row, int $i, int $j): array {
    $ev = json_decode((string)($row['evidence_json'] ?? ''), true) ?: [];
    $doc = $ev[$i]['docs'][$j] ?? null;
    if (!$doc) return ['ok' => false, 'missing' => true, 'error' => 'That file is not on this case.'];
    $name = (string)$doc['name'];
    $dir = DATA_DIR . '/cbdocs/' . (int)$company['id'];
    $path = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$row['dispute_id']) . '-' . $i . '-' . $j . '.' . (strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin');
    if (is_file($path) && filesize($path) > 0) return ['ok' => true, 'path' => $path, 'name' => $name, 'mime' => cb_doc_mime($name)];
    $url = (string)$doc['url'];
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($url === '' || parse_url($url, PHP_URL_SCHEME) !== 'https' || !preg_match('/(^|\.)paypal\.com$/', $host)) return ['ok' => false, 'error' => 'PayPal did not give a download address for this file.'];
    try { $tok = paypal_token(paypal_cfg((int)$company['id'])); } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not sign in to PayPal: ' . $e->getMessage()]; }
    [$s, $raw] = gw_curl('GET', $url, ['Authorization: Bearer ' . $tok]);
    if ((int)$s !== 200 || (string)$raw === '') return ['ok' => false, 'error' => 'PayPal did not return the file (HTTP ' . (int)$s . ').'];
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    file_put_contents($path, (string)$raw);
    return ['ok' => true, 'path' => $path, 'name' => $name, 'mime' => cb_doc_mime($name)];
}

/* ---------- the review ---------- */
function cb_review_rows(int $cid = 0): array {
    $since = gmdate('Y-m-d\TH:i:s', time() - CB_REVIEW_DAYS * 86400);
    $s = db()->prepare('SELECT d.*, c.name AS company_name, o.customer_name, o.customer_email FROM paypal_disputes d JOIN companies c ON c.id=d.company_id LEFT JOIN orders o ON o.uid=d.order_uid AND COALESCE(d.order_uid,\'\')<>\'\' WHERE d.opened_at >= ?' . ($cid > 0 ? ' AND d.company_id=' . $cid : '') . ' ORDER BY d.opened_at DESC');
    $s->execute([$since]);
    $rows = [];
    foreach ($s->fetchAll() as $d) { $d['result'] = cb_result($d); $d['ev'] = cb_evidence($d); $rows[] = $d; }
    return $rows;
}
function cb_rate(int $won, int $lost): ?float { return $won + $lost > 0 ? round(100 * $won / ($won + $lost)) : null; }
function cb_review_stats(array $rows): array {
    $blank = ['cases' => 0, 'won' => 0, 'lost' => 0, 'refunded' => 0, 'review' => 0, 'closed' => 0, 'needs' => 0, 'lost_amt' => [], 'with_docs' => 0];
    $t = $blank; $co = []; $kinds = []; $reasons = []; $why = []; $bucket = [];
    foreach ($rows as $d) {
        $r = $d['result']; $cid = (int)$d['company_id'];
        $co[$cid] = $co[$cid] ?? $blank + ['name' => (string)$d['company_name'], 'id' => $cid];
        foreach ([&$t, &$co[$cid]] as &$x) {
            $x['cases']++; $x[$r]++;
            if ($r === 'review' && in_array(strtoupper((string)$d['status']), ['WAITING_FOR_SELLER_RESPONSE', 'NEEDS_RESPONSE'], true)) $x['needs']++;
            if ($r === 'lost') $x['lost_amt'][(string)($d['currency'] ?: 'USD')] = ($x['lost_amt'][(string)($d['currency'] ?: 'USD')] ?? 0) + (float)$d['amount'];
            if ($d['ev']['list']) $x['with_docs']++;
        }
        unset($x);
        $rs = (string)($d['reason'] ?: 'OTHER');
        $reasons[$rs] = $reasons[$rs] ?? ['won' => 0, 'lost' => 0, 'refunded' => 0, 'review' => 0, 'closed' => 0];
        $reasons[$rs][$r]++;
        if (in_array($r, ['won', 'lost'], true)) {
            if (($wc = (string)$d['outcome_reason'] ?: (string)$d['outcome_code']) !== '') $why[$r][$wc] = ($why[$r][$wc] ?? 0) + 1;
            $b = $d['ev']['files'] === 0 ? '0' : ($d['ev']['files'] <= 2 ? '1-2' : ($d['ev']['files'] <= 4 ? '3-4' : '5+'));
            $bucket[$b][$r] = ($bucket[$b][$r] ?? 0) + 1;
            foreach (array_merge(array_keys(CB_DOC_KINDS), ['note']) as $k) {
                $has = in_array($k, $d['ev']['kinds'], true) ? 'with' : 'without';
                $kinds[$k][$has][$r] = ($kinds[$k][$has][$r] ?? 0) + 1;
            }
        }
    }
    return ['total' => $t, 'companies' => $co, 'kinds' => $kinds, 'reasons' => $reasons, 'why' => $why, 'buckets' => $bucket];
}
