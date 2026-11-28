<?php
declare(strict_types=1);

/**
 * Payment gateway adapters (raw REST via cURL, per-company credentials).
 * Implemented from the verified PayPal Orders v2 and Authorize.Net / NMI playbooks.
 */

function gw_endpoint_base_paypal(string $mode): string {
    return $mode === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
}

function gw_curl(string $method, string $url, array $headers = [], ?string $body = null, ?string $basicAuth = null): array {
    // Test hook: scripts/selftest_gateways_mock.php swaps the network call for canned replies.
    if (isset($GLOBALS['PL_GW_CURL_MOCK']) && is_callable($GLOBALS['PL_GW_CURL_MOCK'])) return ($GLOBALS['PL_GW_CURL_MOCK'])($method, $url, $headers, $body);
    // Retry once when the request never reached the gateway, or when repeating it is harmless
    // (lookups, PayPal calls carrying a PayPal-Request-Id, sign-in) - a charge is never sent twice.
    $safeRepeat = $method === 'GET' || preg_grep('/^PayPal-Request-Id:/i', $headers) || substr($url, -16) === '/v1/oauth2/token';
    for ($try = 1; ; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($basicAuth !== null) curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        if ($raw !== false) {
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$status, $raw];
        }
        $err = curl_error($ch);
        $sent = (int)curl_getinfo($ch, CURLINFO_REQUEST_SIZE) > 0;
        $timedOut = curl_errno($ch) === 28;
        curl_close($ch);
        if ($try < 2 && (!$sent || ($safeRepeat && !$timedOut))) { error_log('[farepay gw-retry] ' . $err); usleep(400000); continue; }
        throw new RuntimeException('Network error contacting payment gateway: ' . $err);
    }
}

/* =====================================================================
 * AUTHORIZE.NET  (JSON createTransactionRequest -> authCaptureTransaction)
 * ===================================================================== */
function authnet_charge(int $cid, array $order, array $card, array $billing): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $login = (string)gws_get($cid, 'authnet_login_id_' . $mode, '');
    $txnKey = (string)gws_get($cid, 'authnet_transaction_key_' . $mode, '');
    $endpoint = $mode === 'live'
        ? 'https://api.authorize.net/xml/v1/request.api'
        : 'https://apitest.authorize.net/xml/v1/request.api';

    // Authorize.Net expects expiry as YYYY-MM
    $exp = authnet_expiry($card['expiry']);

    $request = [
        'createTransactionRequest' => [
            'merchantAuthentication' => ['name' => $login, 'transactionKey' => $txnKey],
            'refId' => substr($order['uid'], 0, 20),
            'transactionRequest' => [
                'transactionType' => 'authCaptureTransaction',
                'amount' => number_format((float)$order['amount'], 2, '.', ''),
                'payment' => ['creditCard' => [
                    'cardNumber' => preg_replace('/\D+/', '', $card['number']),
                    'expirationDate' => $exp,
                    'cardCode' => preg_replace('/\D+/', '', $card['cvv']),
                ]],
                'order' => ['invoiceNumber' => substr($order['uid'], 0, 20), 'description' => substr((string)($order['description'] ?? 'Online payment'), 0, 255)],
                // Field ORDER matters to Authorize.Net's JSON API (XML underneath): customer -> billTo -> customerIP.
                'customer' => ['email' => substr((string)($billing['email'] ?? ($order['customer_email'] ?? '')), 0, 255)],
                'billTo' => [
                    'firstName' => substr((string)($billing['first_name'] ?? ''), 0, 50),
                    'lastName'  => substr((string)($billing['last_name'] ?? ''), 0, 50),
                    'address'   => substr((string)($billing['address1'] ?? ''), 0, 60),
                    'city'      => substr((string)($billing['city'] ?? ''), 0, 40),
                    'state'     => substr(gw_billing_state($billing), 0, 40),
                    'zip'       => substr((string)($billing['zip'] ?? ''), 0, 20),
                    'country'   => substr((string)($billing['country'] ?? ''), 0, 60),
                ],
            ],
        ],
    ];
    if (!empty($billing['phone'])) $request['createTransactionRequest']['transactionRequest']['billTo']['phoneNumber'] = substr(preg_replace('/[^0-9+\-() ]/', '', (string)$billing['phone']), 0, 25);
    // Customer IP feeds Authorize.Net's fraud filters and shows on the transaction detail (dispute evidence).
    if (!empty($billing['ip']) && filter_var((string)$billing['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $request['createTransactionRequest']['transactionRequest']['customerIP'] = (string)$billing['ip'];

    [$status, $raw] = gw_curl('POST', $endpoint,
        ['Content-Type: application/json', 'Accept: application/json'],
        json_encode($request));
    // Authorize.Net returns a BOM at the start of the body sometimes.
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    $r = json_decode($raw, true);
    if (!is_array($r)) {
        return ['approved' => false, 'status' => 'error', 'transaction_id' => null,
                'message' => 'Invalid gateway response.', 'raw' => $raw];
    }

    $tr = $r['transactionResponse'] ?? [];
    $responseCode = (string)($tr['responseCode'] ?? '3');
    $map = ['1' => 'approved', '2' => 'declined', '3' => 'error', '4' => 'held'];
    $statusStr = $map[$responseCode] ?? 'unknown';

    $msg = '';
    if (!empty($tr['messages'][0]['description'])) $msg = $tr['messages'][0]['description'];
    if (!empty($tr['errors'][0]['errorText']))     $msg = $tr['errors'][0]['errorText'];
    if ($msg === '' && !empty($r['messages']['message'][0]['text'])) $msg = $r['messages']['message'][0]['text'];
    if (($r['messages']['resultCode'] ?? '') === 'Error' && $msg === '') $msg = 'Payment could not be processed.';

    return [
        'approved' => $responseCode === '1',
        'status' => $statusStr,
        'transaction_id' => $tr['transId'] ?? null,
        'auth_code' => $tr['authCode'] ?? null,
        'message' => $msg !== '' ? $msg : ($responseCode === '1' ? 'Approved' : 'Payment declined.'),
        'raw' => $r,
    ];
}

// Parse any customer-typed expiry (MM/YY, MM / YYYY, YYYY-MM, MMYY, MMYYYY) into [MM, YYYY]; null if unreadable.
function card_expiry_parts(string $exp): ?array {
    $exp = trim($exp);
    if (preg_match('/^(\d{4})-(\d{1,2})$/', $exp, $m)) { $mm = (int)$m[2]; $yyyy = $m[1]; }
    elseif (preg_match('#^(\d{1,2})\s*[/\-\s]\s*(\d{2}|\d{4})$#', $exp, $m)) { $mm = (int)$m[1]; $yyyy = strlen($m[2]) === 2 ? '20' . $m[2] : $m[2]; }
    elseif (preg_match('/^(\d{2})(\d{2}|\d{4})$/', preg_replace('/\D+/', '', $exp), $m)) { $mm = (int)$m[1]; $yyyy = strlen($m[2]) === 2 ? '20' . $m[2] : $m[2]; }
    else return null;
    if ($mm < 1 || $mm > 12) return null;
    return [str_pad((string)$mm, 2, '0', STR_PAD_LEFT), $yyyy];
}

// Convert MM/YY or MM/YYYY or YYYY-MM to YYYY-MM
function authnet_expiry(string $exp): string {
    $p = card_expiry_parts($exp);
    return $p ? $p[1] . '-' . $p[0] : trim($exp);
}

/* =====================================================================
 * NMI  (Direct Post transact.php, type=sale)
 * ===================================================================== */
function nmi_charge(int $cid, array $order, array $card, array $billing): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $securityKey = (string)gws_get($cid, 'nmi_security_key_' . $mode, '');

    $fields = [
        'security_key' => $securityKey,
        'type' => 'sale',
        'payment' => 'creditcard',
        'ccnumber' => preg_replace('/\D+/', '', $card['number']),
        'ccexp' => nmi_expiry($card['expiry']),
        'cvv' => preg_replace('/\D+/', '', $card['cvv']),
        'amount' => number_format((float)$order['amount'], 2, '.', ''),
        'orderid' => substr($order['uid'], 0, 20),
        'currency' => $order['currency'],
        'first_name' => (string)($billing['first_name'] ?? ''),
        'last_name' => (string)($billing['last_name'] ?? ''),
        'address1' => (string)($billing['address1'] ?? ''),
        'city' => (string)($billing['city'] ?? ''),
        'state' => gw_billing_state($billing),
        'zip' => (string)($billing['zip'] ?? ''),
        'country' => (string)($billing['country'] ?? 'US'),
        'email' => (string)($billing['email'] ?? ''),
        'phone' => preg_replace('/[^0-9+]/', '', (string)($billing['phone'] ?? '')),
        'orderdescription' => substr((string)($order['description'] ?? 'Online payment'), 0, 255),
    ];
    // Customer IP for NMI's fraud tools + transaction detail (dispute evidence).
    if (!empty($billing['ip']) && filter_var((string)$billing['ip'], FILTER_VALIDATE_IP)) $fields['ipaddress'] = (string)$billing['ip'];

    [$status, $raw] = gw_curl('POST', 'https://secure.nmi.com/api/transact.php',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query($fields));

    $r = json_decode($raw, true);
    if (!is_array($r)) { parse_str($raw, $r); }

    $resp = (string)($r['response'] ?? '');
    $approved = $resp === '1';
    $statusStr = $approved ? 'approved' : ($resp === '2' ? 'declined' : 'error');

    return [
        'approved' => $approved,
        'status' => $statusStr,
        'transaction_id' => $r['transactionid'] ?? null,
        'auth_code' => $r['authcode'] ?? null,
        'message' => $r['responsetext'] ?? ($approved ? 'Approved' : 'Payment declined.'),
        'response_code' => $r['response_code'] ?? null,
        'raw' => $r,
    ];
}

// NMI classic expects MMYY
function nmi_expiry(string $exp): string {
    $p = card_expiry_parts($exp);
    return $p ? $p[0] . substr($p[1], -2) : preg_replace('/\D+/', '', $exp);
}

/* =====================================================================
 * PAYPAL  (Orders v2)
 * ===================================================================== */
function paypal_cfg(int $cid): array {
    $mode = company_mode($cid);
    return [
        'mode' => $mode,
        'base' => gw_endpoint_base_paypal($mode),
        'client_id' => (string)setting_get($cid, 'paypal_client_id_' . $mode, ''),
        'secret' => (string)setting_get($cid, 'paypal_secret_' . $mode, ''),
        'webhook_id' => (string)setting_get($cid, 'paypal_webhook_id_' . $mode, ''),
    ];
}

/* PayPal access token, reused until shortly before it expires (PayPal issues them for ~9 h).
 * Saves a sign-in round trip on every checkout call; $fresh forces a new one. */
function paypal_token(array $cfg, bool $fresh = false): string {
    static $mem = [];
    $key = 'pptok:' . substr(sha1($cfg['base'] . '|' . $cfg['client_id'] . '|' . $cfg['secret']), 0, 24);
    if (!$fresh) {
        if (isset($mem[$key]) && $mem[$key][1] > time()) return $mem[$key][0];
        $c = json_decode(dec((string)global_get($key, '')), true);
        if (is_array($c) && (int)($c['exp'] ?? 0) > time() && !empty($c['tok'])) { $mem[$key] = [(string)$c['tok'], (int)$c['exp']]; return (string)$c['tok']; }
    }
    [$status, $raw] = gw_curl('POST', $cfg['base'] . '/v1/oauth2/token',
        ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        'grant_type=client_credentials',
        $cfg['client_id'] . ':' . $cfg['secret']);
    $data = json_decode($raw, true);
    if ($status < 200 || $status >= 300 || empty($data['access_token'])) {
        throw new RuntimeException('PayPal authentication failed. Check the Client ID / Secret.');
    }
    $exp = time() + max(60, min(8 * 3600, (int)($data['expires_in'] ?? 3600) - 600));
    $mem[$key] = [(string)$data['access_token'], $exp];
    try { global_set($key, enc(json_encode(['tok' => $data['access_token'], 'exp' => $exp]))); } catch (Throwable $e) { error_log('[farepay pp-token-cache] ' . $e->getMessage()); }
    return $data['access_token'];
}

/* One PayPal REST call with the cached token; a rejected (expired / revoked) token is renewed once. */
function paypal_call(array $cfg, string $method, string $path, array $headers = [], ?string $body = null): array {
    $h = array_merge(['Content-Type: application/json'], $headers);
    $r = gw_curl($method, $cfg['base'] . $path, array_merge(['Authorization: Bearer ' . paypal_token($cfg)], $h), $body);
    if ($r[0] === 401) $r = gw_curl($method, $cfg['base'] . $path, array_merge(['Authorization: Bearer ' . paypal_token($cfg, true)], $h), $body);
    return $r;
}

/* PayPal line items. A link with a description is one item: Item ID = link title, Item name = description.
 * Without a description: the service breakdown (amounts must sum exactly to the total), else the title. */
function paypal_order_items(array $items, string $itemName, string $description, string $currency, string $val): array {
    $sku = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $itemName)), 0, 127);
    $desc = trim((string)preg_replace('/\s+/u', ' ', $description));
    $tag = fn(array $pi) => $sku !== '' ? $pi + ['sku' => $sku] : $pi;
    if ($desc !== '') return [$tag(['name' => mb_substr($desc, 0, 127), 'quantity' => '1', 'unit_amount' => ['currency_code' => $currency, 'value' => $val]])];
    $ppItems = [];
    foreach ($items as $it) {
        $nm = trim((string)($it['name'] ?? ''));
        if ($nm === '') continue;
        $ppItems[] = $tag(['name' => mb_substr($nm, 0, 127), 'quantity' => '1', 'unit_amount' => ['currency_code' => $currency, 'value' => currency_amount_str((float)($it['amount'] ?? 0), $currency)]]);
    }
    // Rounded item prices must add up to the total exactly (matters for whole-number currencies like JPY).
    if ($ppItems && abs(array_sum(array_map(fn($p) => (float)$p['unit_amount']['value'], $ppItems)) - (float)$val) > 0.0001) $ppItems = [];
    return $ppItems ?: [$tag(['name' => $sku !== '' ? $sku : 'Payment', 'quantity' => '1', 'unit_amount' => ['currency_code' => $currency, 'value' => $val]])];
}

function paypal_create_order(int $cid, float $amount, string $currency, string $refId, string $itemName = '', string $description = '', string $businessName = '', array $payer = [], array $items = [], bool $express = false): array {
    $cfg = paypal_cfg($cid);
    // Charge exactly the link's currency: an unknown one is refused, never swapped for USD.
    $currency = strtoupper(trim($currency));
    if (!currency_valid($currency)) throw new RuntimeException('Unsupported currency "' . $currency . '" - nothing was charged.');
    if (!($amount > 0)) throw new RuntimeException('Invalid amount - nothing was charged.');
    $val = currency_amount_str($amount, $currency);

    $ppItems = paypal_order_items($items, $itemName, $description, $currency, $val);

    $pu = [
        'reference_id' => $refId,
        'amount' => [
            'currency_code' => $currency,
            'value' => $val,
            'breakdown' => ['item_total' => ['currency_code' => $currency, 'value' => $val]],
        ],
        'items' => $ppItems,
    ];
    if ($description !== '') { $pu['description'] = mb_substr($description, 0, 127); }
    if ($businessName !== '') { $pu['soft_descriptor'] = mb_substr(preg_replace('/[^A-Za-z0-9 ]/', '', $businessName), 0, 22); }
    $payload = [
        'intent' => 'CAPTURE',
        'purchase_units' => [$pu],
        'application_context' => [
            // Express links have no checkout form, so ask PayPal to provide the
            // buyer's address on file (returned as purchase_units[].shipping).
            'shipping_preference' => $express ? 'GET_FROM_FILE' : 'NO_SHIPPING',
            'user_action' => 'PAY_NOW',
            'brand_name' => $businessName !== '' ? mb_substr($businessName, 0, 127) : null],
    ];
    $payload['application_context'] = array_filter($payload['application_context'], fn($v) => $v !== null);
    if (!empty($payer)) $payload['payer'] = $payer;
    // A customer must never be blocked by a detail PayPal refuses (a phone / postal code format,
    // an item text): if PayPal rejects the request, retry without the pre-filled buyer details,
    // then with just the amount + title. A temporary PayPal/network error is retried once.
    $tries = [$payload];
    if (!empty($payer)) { $p = $payload; unset($p['payer']); $tries[] = $p; }
    $p = end($tries);
    foreach ($p['purchase_units'][0]['items'] as $i => $it) if (isset($it['description'])) $p['purchase_units'][0]['items'][$i]['description'] = mb_substr($it['description'], 0, 127);
    $tries[] = $p;
    $tries[] = ['intent' => 'CAPTURE', 'purchase_units' => [['reference_id' => $refId, 'amount' => ['currency_code' => $currency, 'value' => $val],
        'description' => mb_substr(($itemName !== '' ? $itemName : 'Payment') . ($description !== '' ? ' - ' . $description : ''), 0, 127)]],
        'application_context' => ['shipping_preference' => $express ? 'GET_FROM_FILE' : 'NO_SHIPPING', 'user_action' => 'PAY_NOW']];
    $why = '';
    foreach ($tries as $pl) {
        $rid = bin2hex(random_bytes(16));
        for ($n = 0; $n < 2; $n++) {
            try { [$status, $raw] = paypal_call($cfg, 'POST', '/v2/checkout/orders', ['Prefer: return=representation', 'PayPal-Request-Id: ' . $rid], json_encode($pl)); }
            catch (RuntimeException $e) { $status = 0; $raw = ''; $why = $e->getMessage(); }
            if ($status === 0 || $status >= 500) { usleep(400000); continue; }
            break;
        }
        $data = json_decode((string)$raw, true);
        if ($status >= 200 && $status < 300 && !empty($data['id'])) return $data;
        $why = (string)($data['details'][0]['description'] ?? ($data['message'] ?? $why));
        $issue = strtoupper((string)($data['details'][0]['issue'] ?? ''));
        if (isset(PPST_LIVE_BAD[$issue])) { ppst_live_seen($cid, PPST_LIVE_BAD[$issue], $issue, $why); break; }
        if (!in_array($status, [400, 422], true)) break;
        error_log('[farepay pp-create] PayPal rejected the order (' . $status . ' ' . $why . ') - retrying with fewer details');
    }
    throw new RuntimeException('PayPal order creation failed.' . ($why !== '' ? ' ' . $why : ''));
}

/* The money PayPal really took, [value, currency], from a capture / order reply or a capture webhook. */
function paypal_captured_amount(array $raw): ?array {
    $a = $raw['purchase_units'][0]['payments']['captures'][0]['amount'] ?? ($raw['amount'] ?? null);
    if (!is_array($a) || !isset($a['value'], $a['currency_code'])) return null;
    return [(float)$a['value'], strtoupper((string)$a['currency_code'])];
}
/* '' when PayPal took exactly the order's amount in the order's currency, else what differs. */
function paypal_amount_mismatch(array $order, array $raw): string {
    $got = paypal_captured_amount($raw);
    if ($got === null) return '';
    $want = strtoupper(trim((string)($order['currency'] ?? '')));
    if ($got[1] === $want && abs($got[0] - (float)$order['amount']) < 0.005) return '';
    return 'PayPal took ' . currency_amount_str($got[0], $got[1]) . ' ' . $got[1] . ' but the link is ' . currency_amount_str((float)$order['amount'], $want) . ' ' . $want;
}

function paypal_capture(int $cid, string $orderId): array {
    if (!preg_match('/^[A-Z0-9]+$/i', $orderId)) throw new InvalidArgumentException('Bad order id');
    $cfg = paypal_cfg($cid);
    [$status, $raw] = paypal_call($cfg, 'POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture',
        ['Prefer: return=representation', 'PayPal-Request-Id: capture-' . $orderId], '{}');
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = [];
    // PayPal marks the ORDER "COMPLETED" even when the actual card capture inside
    // it was DECLINED. A payment is only truly successful when the individual
    // CAPTURE's own status is COMPLETED - so we must check both.
    $capture = $data['purchase_units'][0]['payments']['captures'][0] ?? [];
    $captureStatus = strtoupper((string)($capture['status'] ?? ''));
    $orderCompleted = strtoupper((string)($data['status'] ?? '')) === 'COMPLETED';
    $captureCompleted = $captureStatus === 'COMPLETED';
    $txn = $capture['id'] ?? null;
    // Error replies (HTTP 4xx) carry the reason in details[].issue, e.g. INSTRUMENT_DECLINED.
    $issue = strtoupper((string)($data['details'][0]['issue'] ?? ''));
    if (isset(PPST_LIVE_BAD[$issue])) ppst_live_seen($cid, PPST_LIVE_BAD[$issue], $issue, (string)($data['details'][0]['description'] ?? ''));
    elseif ($status >= 200 && $status < 300 && $captureCompleted) ppst_live_seen($cid, 'ok', '', 'A customer payment was captured.');
    return [
        'ok' => ($status >= 200 && $status < 300 && $orderCompleted && $captureCompleted),
        'status' => $captureStatus !== '' ? $captureStatus : ($issue !== '' ? $issue : strtoupper((string)($data['status'] ?? 'UNKNOWN'))),
        'transaction_id' => $txn,
        'raw' => $data,
    ];
}

/* Read an order back from PayPal. Used to double-check the real state whenever a
 * capture reply is missing/ambiguous, so a buyer is never told "declined" for a
 * payment PayPal actually completed. Same shape as paypal_capture(). */
/* GET /v2/payments/captures/{id}: the capture resource incl. seller_receivable_breakdown. */
function paypal_capture_details(int $cid, string $captureId): array {
    if (!preg_match('/^[A-Z0-9]+$/i', $captureId)) throw new InvalidArgumentException('Bad capture id');
    $cfg = paypal_cfg($cid);
    [$status, $raw] = paypal_call($cfg, 'GET', '/v2/payments/captures/' . rawurlencode($captureId));
    $data = json_decode($raw, true);
    if ($status !== 200 || !is_array($data)) throw new RuntimeException('PayPal capture lookup failed (HTTP ' . $status . ')');
    return $data;
}
function paypal_order_state(int $cid, string $orderId): array {
    if (!preg_match('/^[A-Z0-9]+$/i', $orderId)) throw new InvalidArgumentException('Bad order id');
    $cfg = paypal_cfg($cid);
    [$status, $raw] = paypal_call($cfg, 'GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = [];
    $capture = $data['purchase_units'][0]['payments']['captures'][0] ?? [];
    $captureStatus = strtoupper((string)($capture['status'] ?? ''));
    $orderStatus = strtoupper((string)($data['status'] ?? 'UNKNOWN'));
    return [
        'ok' => ($status === 200 && $orderStatus === 'COMPLETED' && $captureStatus === 'COMPLETED'),
        'status' => $captureStatus !== '' ? $captureStatus : $orderStatus,
        'order_status' => $orderStatus,
        'has_capture' => $capture !== [],
        'transaction_id' => $capture['id'] ?? null,
        'raw' => $data,
    ];
}

/* Look up a sale by our order uid in NMI's Query API. Only used when the charge
 * call itself failed (network error / timeout) so we never report "declined"
 * for a card NMI actually charged. Returns null when nothing conclusive exists. */
function nmi_lookup_sale(int $cid, string $orderUid): ?array {
    $mode = gw_mode($cid);
    $key = (string)gws_get($cid, 'nmi_security_key_' . $mode, '');
    if ($key === '') return null;
    $oid = substr($orderUid, 0, 20);
    [$status, $raw] = gw_curl('POST', 'https://secure.nmi.com/api/query.php',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['security_key' => $key, 'order_id' => $oid]));
    if ($status !== 200 || stripos($raw, '<transaction>') === false || !function_exists('simplexml_load_string')) return null;
    $xml = @simplexml_load_string($raw);
    if (!$xml) return null;
    foreach ($xml->transaction as $t) {
        if ((string)$t->order_id !== $oid) continue;
        foreach ($t->action as $a) {
            if ((string)$a->action_type === 'sale' && (string)$a->success === '1') {
                return [
                    'approved' => true, 'status' => 'approved',
                    'transaction_id' => (string)$t->transaction_id,
                    'auth_code' => (string)$t->authorization_code,
                    'message' => 'Approved (confirmed via NMI transaction lookup)',
                    'raw' => ['nmi_query' => json_decode(json_encode($t), true)],
                ];
            }
        }
    }
    return null;
}

function paypal_verify_webhook(int $cid, string $rawBody, array $headers): bool {
    $cfg = paypal_cfg($cid);
    // The mode's Webhook ID first, then the other slot's (an ID saved in the wrong box still works).
    $other = trim((string)setting_get($cid, 'paypal_webhook_id_' . ($cfg['mode'] === 'live' ? 'test' : 'live'), ''));
    $ids = array_values(array_unique(array_filter([trim($cfg['webhook_id']), $other])));
    foreach ($ids as $id) { if (paypal_verify_webhook_id($cfg, $id, $rawBody, $headers)) return true; }
    return false;
}
function paypal_verify_webhook_id(array $cfg, string $webhookId, string $rawBody, array $headers): bool {
    $cfg['webhook_id'] = $webhookId;
    if ($cfg['webhook_id'] === '') return false;
    $g = function (string $n) use ($headers): string {
        foreach ($headers as $k => $v) { if (strcasecmp($k, $n) === 0) return (string)$v; }
        return '';
    };
    $event = json_decode($rawBody, true);
    if (!is_array($event)) return false;
    $payload = [
        'transmission_id' => $g('paypal-transmission-id'),
        'transmission_time' => $g('paypal-transmission-time'),
        'cert_url' => $g('paypal-cert-url'),
        'auth_algo' => $g('paypal-auth-algo'),
        'transmission_sig' => $g('paypal-transmission-sig'),
        'webhook_id' => $cfg['webhook_id'],
        'webhook_event' => $event,
    ];
    try {
        $token = paypal_token($cfg);
        [$status, $raw] = gw_curl('POST', $cfg['base'] . '/v1/notifications/verify-webhook-signature',
            ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            json_encode($payload));
        $data = json_decode($raw, true);
        return ($status === 200 && ($data['verification_status'] ?? '') === 'SUCCESS');
    } catch (Throwable $e) {
        return false;
    }
}

/* Authorize.Net webhook: X-ANET-Signature = "sha512=" + HMAC-SHA512(raw body) keyed with the
 * merchant's Signature Key used AS THE HEX STRING (that is how Authorize.Net computes it).
 * Older code hex-decoded the key first, which never matched - every notification was 401. We
 * now accept the string form (correct) and, defensively, the binary form too. */
/* The current mode's webhook key first, then the other slot's (a key saved in the wrong box still works). */
function gw_webhook_keys(int $cid, string $prefix): array {
    $mode = gw_mode($cid);
    return array_values(array_unique(array_filter([trim((string)gws_get($cid, $prefix . $mode, '')), trim((string)gws_get($cid, $prefix . ($mode === 'live' ? 'test' : 'live'), ''))])));
}
function authnet_verify_webhook(int $cid, string $rawBody, string $header): bool {
    $received = strtolower(trim(preg_replace('/^sha512=/i', '', trim($header))));
    if ($received === '') return false;
    foreach (gw_webhook_keys($cid, 'authnet_signature_key_') as $sigKey) {
        $candidates = [strtolower(hash_hmac('sha512', $rawBody, $sigKey)), strtolower(hash_hmac('sha512', $rawBody, strtoupper($sigKey)))];
        if (ctype_xdigit($sigKey) && strlen($sigKey) % 2 === 0) {
            $bin = hex2bin($sigKey);
            if ($bin !== false) $candidates[] = strtolower(hash_hmac('sha512', $rawBody, $bin));
        }
        foreach ($candidates as $c) { if (hash_equals($c, $received)) return true; }
    }
    return false;
}

/* NMI webhook: header "Webhook-Signature: t=<nonce>,s=<hex>"; s = HMAC-SHA256(signingKey,
 * "<nonce>.<raw body>") in lowercase hex. The signing key is shown in NMI -> Settings -> Webhooks
 * and stored per mode as nmi_webhook_key_<mode>. */
function nmi_verify_webhook(int $cid, string $rawBody, string $header): bool {
    if (trim($header) === '') return false;
    $nonce = ''; $sig = '';
    foreach (explode(',', $header) as $seg) {
        $kv = explode('=', trim($seg), 2);
        if (count($kv) !== 2) continue;
        if (trim($kv[0]) === 't') $nonce = trim($kv[1]);
        if (trim($kv[0]) === 's') $sig = strtolower(trim($kv[1]));
    }
    if ($nonce === '' || $sig === '') return false;
    foreach (gw_webhook_keys($cid, 'nmi_webhook_key_') as $key) { if (hash_equals(hash_hmac('sha256', $nonce . '.' . $rawBody, $key), $sig)) return true; }
    return false;
}

/* Authorize.Net getTransactionDetails (used to resolve a refund/void notification to the
 * original sale: the webhook only carries the refund's own transaction id). */
function authnet_transaction_details(int $cid, string $transId): ?array {
    $mode = gw_mode($cid);
    $login = (string)gws_get($cid, 'authnet_login_id_' . $mode, '');
    $txnKey = (string)gws_get($cid, 'authnet_transaction_key_' . $mode, '');
    if ($login === '' || $txnKey === '' || $transId === '') return null;
    $endpoint = $mode === 'live' ? 'https://api.authorize.net/xml/v1/request.api' : 'https://apitest.authorize.net/xml/v1/request.api';
    [$status, $raw] = gw_curl('POST', $endpoint, ['Content-Type: application/json', 'Accept: application/json'],
        json_encode(['getTransactionDetailsRequest' => ['merchantAuthentication' => ['name' => $login, 'transactionKey' => $txnKey], 'transId' => $transId]]));
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string)$raw);
    $r = json_decode($raw, true);
    return is_array($r) && isset($r['transaction']) && is_array($r['transaction']) ? $r['transaction'] : null;
}

/* =====================================================================
 * REFUNDS
 * ===================================================================== */
function authnet_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $login = (string)gws_get($cid, 'authnet_login_id_' . $mode, '');
    $txnKey = (string)gws_get($cid, 'authnet_transaction_key_' . $mode, '');
    $endpoint = $mode === 'live' ? 'https://api.authorize.net/xml/v1/request.api' : 'https://apitest.authorize.net/xml/v1/request.api';
    $last4 = (string)($order['card_last4'] ?? '');
    $exp = (string)($order['card_exp'] ?? '');
    $amt = $amount !== null ? $amount : (float)$order['amount'];
    $isFull = abs($amt - (float)$order['amount']) < 0.005;

    $doVoid = function () use ($login, $txnKey, $order, $endpoint) {
        $req = ['createTransactionRequest' => ['merchantAuthentication' => ['name' => $login, 'transactionKey' => $txnKey],
            'transactionRequest' => ['transactionType' => 'voidTransaction', 'refTransId' => (string)$order['txn_id']]]];
        [$s, $raw] = gw_curl('POST', $endpoint, ['Content-Type: application/json'], json_encode($req));
        return json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true) ?: [];
    };
    // Try refund first (settled), fall back to void (unsettled, full only)
    $result = null;
    if ($last4 !== '' && $exp !== '') {
        $req = ['createTransactionRequest' => ['merchantAuthentication' => ['name' => $login, 'transactionKey' => $txnKey],
            'transactionRequest' => ['transactionType' => 'refundTransaction',
                'amount' => number_format($amt, 2, '.', ''),
                'payment' => ['creditCard' => ['cardNumber' => $last4, 'expirationDate' => 'XXXX']],
                'refTransId' => (string)$order['txn_id']]]];
        [$s, $raw] = gw_curl('POST', $endpoint, ['Content-Type: application/json'], json_encode($req));
        $result = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true) ?: [];
        $tr = $result['transactionResponse'] ?? [];
        $err = strtolower(($tr['errors'][0]['errorText'] ?? '') . ' ' . ($result['messages']['message'][0]['text'] ?? ''));
        // Not yet settled -> Authorize.Net refuses a credit ("does not meet the criteria for issuing a credit" /
        // "has not been settled"): void the full amount instead.
        if ($isFull && ($tr['responseCode'] ?? '') !== '1' && (strpos($err, 'settle') !== false || strpos($err, 'original') !== false || strpos($err, 'criteria') !== false)) {
            $result = $doVoid();
        }
    } elseif ($isFull) {
        $result = $doVoid();
    } else {
        return ['ok' => false, 'transaction_id' => null, 'message' => 'Partial refund needs the original card on record; this transaction has none.', 'raw' => []];
    }
    $tr = $result['transactionResponse'] ?? [];
    $ok = ($tr['responseCode'] ?? '') === '1';
    $msg = $tr['messages'][0]['description'] ?? ($tr['errors'][0]['errorText'] ?? ($result['messages']['message'][0]['text'] ?? ''));
    return ['ok' => $ok, 'transaction_id' => $tr['transId'] ?? null, 'message' => $msg ?: ($ok ? 'Refunded' : 'Refund failed'), 'raw' => $result];
}

function nmi_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $securityKey = (string)gws_get($cid, 'nmi_security_key_' . $mode, '');
    $amt = $amount !== null ? $amount : (float)$order['amount'];
    $fields = ['security_key' => $securityKey, 'type' => 'refund', 'transactionid' => (string)$order['txn_id'],
        'amount' => number_format($amt, 2, '.', '')];
    [$s, $raw] = gw_curl('POST', 'https://secure.nmi.com/api/transact.php', ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields));
    $r = json_decode($raw, true); if (!is_array($r)) parse_str($raw, $r);
    $ok = ($r['response'] ?? '') === '1';
    return ['ok' => $ok, 'transaction_id' => $r['transactionid'] ?? null, 'message' => $r['responsetext'] ?? ($ok ? 'Refunded' : 'Refund failed'), 'raw' => $r];
}

function paypal_refund(int $cid, array $order, ?float $amount = null): array {
    $cfg = paypal_cfg($cid);
    $captureId = (string)$order['txn_id'];
    if ($captureId === '') return ['ok' => false, 'message' => 'No capture id on record', 'raw' => []];
    try {
        $token = paypal_token($cfg);
        $body = '{}';
        if ($amount !== null && abs($amount - (float)$order['amount']) >= 0.005) {
            $body = json_encode(['amount' => ['value' => currency_amount_str($amount, (string)($order['currency'] ?: 'USD')), 'currency_code' => strtoupper((string)($order['currency'] ?: 'USD'))]]);
        }
        [$s, $raw] = gw_curl('POST', $cfg['base'] . '/v2/payments/captures/' . rawurlencode($captureId) . '/refund',
            ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Prefer: return=representation'], $body);
        $data = json_decode($raw, true) ?: [];
        $ok = ($data['status'] ?? '') === 'COMPLETED';
        $msg = $ok ? 'Refunded' : ('PayPal: ' . ($data['status'] ?? ($data['details'][0]['description'] ?? 'failed')));
        return ['ok' => $ok, 'transaction_id' => $data['id'] ?? null, 'message' => $msg, 'raw' => $data];
    } catch (Throwable $e) {
        return ['ok' => false, 'transaction_id' => null, 'message' => $e->getMessage(), 'raw' => []];
    }
}

function gateway_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    switch ($order['gateway']) {
        case 'nmi':        return nmi_refund($cid, $order, $amount);
        case 'paypal':     return paypal_refund($cid, $order, $amount);
        case 'stripe':     return stripe_refund($cid, $order, $amount);
        case 'quickbooks': return qb_refund($cid, $order, $amount);
        case 'custom':     return custom_refund($cid, $order, $amount);
        default:           return authnet_refund($cid, $order, $amount);
    }
}

/* =====================================================================
 * CREDENTIAL VALIDATION (used by the "Validate" buttons)
 * Reads freshly-typed credentials from $ov when present, otherwise the
 * currently-saved values. This lets admins test keys before saving.
 * ===================================================================== */
function gw_cred(array $ov, int $cid, string $key): string {
    $typed = trim((string)($ov[$key] ?? ''));
    return $typed !== '' ? $typed : (string)gws_get($cid, $key, '');
}

function paypal_validate(int $cid, string $mode, array $ov = []): array {
    $base = gw_endpoint_base_paypal($mode);
    $cid_ = gw_cred($ov, $cid, 'paypal_client_id_' . $mode);
    $sec = gw_cred($ov, $cid, 'paypal_secret_' . $mode);
    if ($cid_ === '' || $sec === '') return ['ok' => false, 'message' => 'Enter Client ID and Secret first.'];
    try {
        [$s, $raw] = gw_curl('POST', $base . '/v1/oauth2/token',
            ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            'grant_type=client_credentials', $cid_ . ':' . $sec);
        $data = json_decode($raw, true) ?: [];
        return !empty($data['access_token']) ? ['ok' => true, 'message' => 'Credentials valid.'] : ['ok' => false, 'message' => $data['error_description'] ?? 'Invalid credentials.'];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

function authnet_validate(int $cid, string $mode, array $ov = []): array {
    $login = gw_cred($ov, $cid, 'authnet_login_id_' . $mode);
    $key = gw_cred($ov, $cid, 'authnet_transaction_key_' . $mode);
    if ($login === '' || $key === '') return ['ok' => false, 'message' => 'Enter API Login ID and Transaction Key first.'];
    $endpoint = $mode === 'live' ? 'https://api.authorize.net/xml/v1/request.api' : 'https://apitest.authorize.net/xml/v1/request.api';
    $req = ['authenticateTestRequest' => ['merchantAuthentication' => ['name' => $login, 'transactionKey' => $key]]];
    try {
        [$s, $raw] = gw_curl('POST', $endpoint, ['Content-Type: application/json'], json_encode($req));
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true) ?: [];
        $ok = ($data['messages']['resultCode'] ?? '') === 'Ok';
        return ['ok' => $ok, 'message' => $ok ? 'Credentials valid.' : ($data['messages']['message'][0]['text'] ?? 'Invalid credentials.')];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

function nmi_validate(int $cid, string $mode, array $ov = []): array {
    $key = gw_cred($ov, $cid, 'nmi_security_key_' . $mode);
    if ($key === '') return ['ok' => false, 'message' => 'Enter a Security Key first.'];
    try {
        [$s, $raw] = gw_curl('POST', 'https://secure.nmi.com/api/transact.php',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['security_key' => $key, 'type' => 'validate', 'payment' => 'creditcard']));
        $r = json_decode($raw, true); if (!is_array($r)) parse_str($raw, $r);
        $rc = (string)($r['response_code'] ?? '');
        // Auth errors (e.g. invalid security key) -> code 300; a missing-card error means the key itself is accepted.
        $keyBad = preg_match('/security key|api key|authenticat|permission|not authori/i', (string)($r['responsetext'] ?? '')) === 1;
        return $keyBad ? ['ok' => false, 'message' => $r['responsetext']] : ['ok' => true, 'message' => 'Security key accepted.'];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}
