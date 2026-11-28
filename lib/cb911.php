<?php
declare(strict_types=1);

/* Chargebacks911 merchant API v2: pulls pre-chargeback alerts (Ethoca / Verifi) and their outcomes.
 * Credentials (API username + password) are issued by the Chargebacks911 account manager.
 * Basic auth -> GET /auth?grant_type=client_credentials -> bearer token (~1 h); GET /merchants -> client id;
 * GET /clients/{id}/alerts?date_start&date_end&per_page&page. Polled every 10 min on the live host. */

const CB911_API = 'https://api.chargebacks911.com/v2';
const CB911_SYNC_INTERVAL = 600;

function cb911_configured(int $cid): bool {
    return trim((string)setting_get($cid, 'cba_cb911_api_user', '')) !== '' && (string)setting_get($cid, 'cba_cb911_api_pass', '') !== '';
}

function cb911_http(string $method, string $url, array $headers): array {
    if (isset($GLOBALS['PL_CB911_MOCK'])) return ($GLOBALS['PL_CB911_MOCK'])($method, $url, $headers); // self-tests only
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Chargebacks911 could not be reached: ' . $err);
    return [$code, (string)$raw];
}

function cb911_token(int $cid, bool $fresh = false): string {
    if (!$fresh && (int)setting_get($cid, 'cba_cb911_api_token_exp', '0') > time() + 60) {
        $t = (string)setting_get($cid, 'cba_cb911_api_token', '');
        if ($t !== '') return $t;
    }
    $basic = base64_encode(trim((string)setting_get($cid, 'cba_cb911_api_user', '')) . ':' . (string)setting_get($cid, 'cba_cb911_api_pass', ''));
    [$code, $raw] = cb911_http('GET', CB911_API . '/auth?grant_type=client_credentials', ['Authorization: Basic ' . $basic]);
    $j = json_decode($raw, true);
    $tok = (string)($j['data']['accessToken'] ?? '');
    if (in_array($code, [401, 403], true)) throw new RuntimeException('Chargebacks911 rejected the API username / password (HTTP ' . $code . '). Check them with your Chargebacks911 account manager.');
    if ($code !== 200 || $tok === '') throw new RuntimeException('Chargebacks911 sign-in failed (HTTP ' . $code . ').');
    setting_set($cid, 'cba_cb911_api_token', $tok);
    setting_set($cid, 'cba_cb911_api_token_exp', (string)(time() + 3300));
    return $tok;
}

/* Authenticated GET returning the decoded JSON body; one retry with a new token after a 401. */
function cb911_get(int $cid, string $path, array $query = []): array {
    $url = CB911_API . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
    for ($try = 0; $try < 2; $try++) {
        [$code, $raw] = cb911_http('GET', $url, ['Authorization: Bearer ' . cb911_token($cid, $try > 0)]);
        if ($code === 401 && $try === 0) continue;
        $j = json_decode($raw, true);
        if ($code >= 200 && $code < 300 && is_array($j)) return $j;
        throw new RuntimeException('Chargebacks911 ' . $path . ' failed (HTTP ' . $code . ')' . (is_array($j) && !empty($j['message']) ? ': ' . mb_substr((string)$j['message'], 0, 120) : ''));
    }
    throw new RuntimeException('Chargebacks911 sign-in expired.');
}

function cb911_client_id(int $cid): string {
    $id = (string)setting_get($cid, 'cba_cb911_client_id', '');
    if ($id !== '') return $id;
    $j = cb911_get($cid, 'merchants');
    $id = (string)($j['data'][0]['id'] ?? '');
    if ($id === '') throw new RuntimeException('Chargebacks911 returned no merchant account for these credentials.');
    setting_set($cid, 'cba_cb911_client_id', $id);
    setting_set($cid, 'cba_cb911_client_name', mb_substr((string)($j['data'][0]['name'] ?? ($j['data'][0]['company'] ?? '')), 0, 120));
    return $id;
}

/* Outcome id => [name, is_refund], cached for a day. */
function cb911_outcomes(int $cid): array {
    $c = json_decode((string)setting_get($cid, 'cba_cb911_outcomes', ''), true);
    if (is_array($c) && ($c['at'] ?? 0) > time() - 86400) return $c['map'];
    $map = [];
    try {
        foreach ((cb911_get($cid, 'alert_outcomes')['data'] ?? []) as $o) $map[(string)($o['id'] ?? '')] = [(string)($o['name'] ?? ''), filter_var($o['is_refund'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    } catch (\Throwable $e) { return is_array($c) ? $c['map'] : []; }
    setting_set($cid, 'cba_cb911_outcomes', json_encode(['at' => time(), 'map' => $map]));
    return $map;
}

function cb911_alerts(int $cid, int $days): array {
    $client = cb911_client_id($cid);
    $out = [];
    for ($page = 1; $page <= 20; $page++) {
        $j = cb911_get($cid, 'clients/' . rawurlencode($client) . '/alerts', ['date_start' => gmdate('Y-m-d', time() - $days * 86400), 'date_end' => gmdate('Y-m-d', time() + 86400), 'per_page' => 500, 'page' => $page]);
        $rows = is_array($j['data'] ?? null) ? $j['data'] : [];
        $out = array_merge($out, $rows);
        if (count($rows) < 500) break;
    }
    return $out;
}

/* One API alert -> parsed fields in the same shape the e-mail reader produces. */
function cb911_parse_alert(array $a, array $outcomes): array {
    $type = ['issuer_alert' => 'Ethoca', 'ethoca' => 'Ethoca', 'dispute' => 'Verifi CDRN', 'cdrn' => 'Verifi CDRN', 'rdr' => 'Verifi RDR', 'vmpi' => 'Order Insight'][strtolower((string)($a['type'] ?? ''))] ?? ucwords(str_replace('_', ' ', (string)($a['type'] ?? '')));
    $oc = $outcomes[(string)($a['outcomeId'] ?? '')] ?? null;
    $outcome = trim((string)($a['outcome_name'] ?? ($oc[0] ?? '')));
    $already = stripos($outcome, 'already') !== false;
    $refund = !$already && (filter_var($a['isRefund'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($oc[1] ?? false) || preg_match('/^refund(ed)?$/i', $outcome) === 1);
    $card = preg_replace('/\D/', '', (string)($a['ccNum'] ?? ''));
    $email = strtolower(trim((string)($a['customerEmail'] ?? '')));
    return [
        'type' => $type, 'event' => $refund ? 'refund' : 'alert', 'already' => $already, 'outcome' => $outcome,
        'amounts' => array_values(array_filter([round((float)($a['amount'] ?? 0), 2)])), 'currency' => strtoupper((string)($a['currency_name'] ?? 'USD')) ?: 'USD',
        'last4' => strlen($card) >= 4 ? [substr($card, -4)] : [], 'txn_ids' => array_values(array_filter(array_unique([trim((string)($a['transId'] ?? '')), trim((string)($a['orderId'] ?? ''))]))),
        'emails' => filter_var($email, FILTER_VALIDATE_EMAIL) ? [$email] : [], 'case_ref' => (string)($a['id'] ?? ''),
        'customer' => trim((string)($a['customerName'] ?? trim(($a['firstName'] ?? '') . ' ' . ($a['lastName'] ?? '')))),
        'refund_id' => trim((string)($a['refundId'] ?? '')), 'when' => (string)($a['dateCreated'] ?? ($a['received'] ?? '')),
        'detail' => implode("\n", array_filter(['Outcome: ' . ($outcome !== '' ? $outcome : 'pending'), !empty($a['descriptor']) ? 'Descriptor: ' . $a['descriptor'] : '', !empty($a['mid']) ? 'MID: ' . $a['mid'] : '',
            !empty($a['issuerName']) ? 'Issuer: ' . $a['issuerName'] : '', !empty($a['reasonCode']) ? 'Reason code: ' . $a['reasonCode'] : '', !empty($a['refundDate']) ? 'Refund date: ' . $a['refundDate'] : ''])),
    ];
}

function cb911_sync_company(array $company, int $days, bool $notify): array {
    $cid = (int)$company['id'];
    $outcomes = cb911_outcomes($cid);
    $n = 0; $refunds = 0;
    foreach (cb911_alerts($cid, $days) as $a) {
        if (!is_array($a) || empty($a['id'])) continue;
        $p = cb911_parse_alert($a, $outcomes);
        [$o, $how, $strong] = cba_match_order($cid, $p);
        $amount = $o ? (float)$o['amount'] : (float)($p['amounts'][0] ?? 0);
        $ts = strtotime($p['when'] . ' UTC');
        $row = cba_upsert($company, [
            'provider' => 'cb911', 'kind' => $p['event'], 'alert_type' => $p['type'], 'order' => $o, 'strong' => $strong,
            'match_note' => ($p['already'] ? 'Already refunded before the alert - ' : '') . ($o ? 'Matched by ' . $how : 'Sale not found automatically'),
            'amount' => $amount, 'currency' => $o ? (string)$o['currency'] : $p['currency'], 'refund_amount' => $p['event'] === 'refund' ? $amount : null, 'refund_txn' => $p['refund_id'] ?: null,
            'card_last4' => $o ? (string)($o['card_last4'] ?? '') : (string)($p['last4'][0] ?? ''), 'customer' => $o ? (string)($o['customer_name'] ?? '') : $p['customer'],
            'customer_email' => $o ? (string)($o['customer_email'] ?? '') : (string)($p['emails'][0] ?? ''), 'case_ref' => $p['case_ref'], 'source' => 'api', 'mail_uid' => '',
            'subject' => 'Chargebacks911 alert #' . $p['case_ref'], 'detail' => $p['detail'], 'received_at' => $ts ? gmdate('c', $ts) : gmdate('c'),
        ], $notify);
        $n++;
        if (($row['kind'] ?? '') === 'refund') $refunds++;
    }
    setting_set($cid, 'cba_cb911_sync_last', (string)time());
    setting_set($cid, 'cba_cb911_sync_error', '');
    return ['alerts' => $n, 'refunds' => $refunds];
}

/* Background poll (cron / background job), live host only: each switched-on company every 10 min, last 10 days. */
function cb911_sync_due(): array {
    $out = [];
    if (!pp_on_primary_host()) return $out;
    foreach (db()->query('SELECT * FROM companies WHERE enabled=1')->fetchAll() as $c) {
        $cid = (int)$c['id'];
        if (!cba_cfg($cid, 'cb911')['on'] || !cb911_configured($cid)) continue;
        $last = (int)setting_get($cid, 'cba_cb911_sync_last', '0');
        if (time() - $last < CB911_SYNC_INTERVAL) continue;
        setting_set($cid, 'cba_cb911_sync_last', (string)time());
        // First sync after connecting imports history quietly (90 days); later polls alert on news only.
        try { $out[$cid] = $last === 0 ? cb911_sync_company($c, 90, false) : cb911_sync_company($c, 10, true); }
        catch (\Throwable $e) { $out[$cid] = ['error' => $e->getMessage()]; setting_set($cid, 'cba_cb911_sync_error', gmdate('c') . ' ' . $e->getMessage()); }
    }
    return $out;
}
