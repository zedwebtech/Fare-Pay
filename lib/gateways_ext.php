<?php
declare(strict_types=1);

/**
 * Extended payment gateway adapters: Stripe (Elements + PaymentIntents),
 * QuickBooks Payments (OAuth2 + card charge), and a generic Custom REST gateway.
 * Implemented from the verified Stripe & QuickBooks integration playbooks.
 * All calls are raw REST over cURL with per-company credentials, matching the
 * pattern used by the Authorize.Net / NMI / PayPal adapters in gateways.php.
 */

/* =====================================================================
 * STRIPE  (PaymentIntents + Elements, merchant-supplied keys)
 * ===================================================================== */
function stripe_secret(int $cid, ?string $mode = null): string {
    $mode = $mode ?: gw_mode($cid);
    return trim((string)gws_get($cid, 'stripe_sk_' . $mode, ''));
}
function stripe_publishable(int $cid, ?string $mode = null): string {
    $mode = $mode ?: gw_mode($cid);
    return trim((string)gws_get($cid, 'stripe_pk_' . $mode, ''));
}
function stripe_configured(int $cid): bool {
    $mode = gw_mode($cid);
    return stripe_secret($cid, $mode) !== '' && stripe_publishable($cid, $mode) !== '';
}

/* Minor-unit (cents) amount. Zero-decimal currencies are charged as whole units. */
function stripe_amount_minor(float $amount, string $currency): int {
    $zeroDecimal = ['bif','clp','djf','gnf','jpy','kmf','krw','mga','pyg','rwf','ugx','vnd','vuv','xaf','xof','xpf'];
    if (in_array(strtolower($currency), $zeroDecimal, true)) return (int)round($amount);
    return (int)round($amount * 100);
}

/* Authenticated Stripe REST call with a merchant secret key. */
function stripe_request(string $secret, string $method, string $path, array $data = [], ?string $idempotencyKey = null): array {
    $headers = ['Authorization: Bearer ' . $secret, 'Content-Type: application/x-www-form-urlencoded'];
    if ($idempotencyKey !== null) $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    $body = $data ? http_build_query($data, '', '&', PHP_QUERY_RFC3986) : null;
    [$status, $raw] = gw_curl($method, 'https://api.stripe.com' . $path, $headers, $body);
    $json = json_decode((string)$raw, true);
    return [$status, is_array($json) ? $json : []];
}

function stripe_validate(int $cid, string $mode, array $ov = []): array {
    $secret = gw_cred($ov, $cid, 'stripe_sk_' . $mode);
    $pk = gw_cred($ov, $cid, 'stripe_pk_' . $mode);
    if ($secret === '') return ['ok' => false, 'message' => 'Enter the Secret key first.'];
    // Enforce key/mode pairing so a live key is never used in test mode and vice-versa.
    $wantLive = $mode === 'live';
    if ($wantLive && strpos($secret, 'sk_live_') !== 0 && strpos($secret, 'rk_live_') !== 0) {
        return ['ok' => false, 'message' => 'This is not a LIVE secret key (expected sk_live_… or rk_live_…).'];
    }
    if (!$wantLive && strpos($secret, 'sk_test_') !== 0 && strpos($secret, 'rk_test_') !== 0) {
        return ['ok' => false, 'message' => 'This is not a TEST secret key (expected sk_test_… or rk_test_…).'];
    }
    if ($pk !== '') {
        if ($wantLive && strpos($pk, 'pk_live_') !== 0) return ['ok' => false, 'message' => 'Publishable key must be a LIVE key (pk_live_…).'];
        if (!$wantLive && strpos($pk, 'pk_test_') !== 0) return ['ok' => false, 'message' => 'Publishable key must be a TEST key (pk_test_…).'];
    }
    try {
        [$s, $data] = stripe_request($secret, 'GET', '/v1/account');
        if ($s >= 200 && $s < 300 && !empty($data['id'])) return ['ok' => true, 'message' => 'Stripe credentials valid (account ' . $data['id'] . ').'];
        return ['ok' => false, 'message' => 'Stripe: ' . ($data['error']['message'] ?? 'invalid credentials.')];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

/* Create (or reuse, via idempotency) a PaymentIntent for a pending order. */
function stripe_create_intent(int $cid, array $order): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $secret = stripe_secret($cid, $mode);
    if ($secret === '') return ['ok' => false, 'message' => 'Stripe is not configured.'];
    $idem = 'pi:' . $cid . ':' . $order['uid'];
    $data = [
        'amount'   => stripe_amount_minor((float)$order['amount'], (string)$order['currency']),
        'currency' => strtolower((string)$order['currency']),
        'automatic_payment_methods[enabled]' => 'true',
        'metadata[order_uid]' => (string)$order['uid'],
        'metadata[company_id]' => (string)$cid,
        'description' => mb_substr((string)($order['description'] ?? '') ?: 'Order ' . substr((string)$order['uid'], 0, 12), 0, 1000),
    ];
    if (!empty($order['customer_email'])) $data['receipt_email'] = (string)$order['customer_email'];
    try {
        [$s, $d] = stripe_request($secret, 'POST', '/v1/payment_intents', $data, $idem);
        if ($s >= 200 && $s < 300 && !empty($d['id'])) {
            return ['ok' => true, 'id' => $d['id'], 'client_secret' => $d['client_secret'], 'status' => $d['status'] ?? ''];
        }
        return ['ok' => false, 'message' => 'Stripe: ' . ($d['error']['message'] ?? 'could not start the payment.')];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

/* Retrieve a PaymentIntent (source of truth for "paid"). */
function stripe_retrieve_intent(int $cid, string $piId, ?string $mode = null): array {
    $mode = $mode ?: gw_mode($cid);
    $secret = stripe_secret($cid, $mode);
    if ($secret === '' || $piId === '') return ['ok' => false];
    try {
        [$s, $d] = stripe_request($secret, 'GET', '/v1/payment_intents/' . rawurlencode($piId) . '?expand[]=latest_charge&expand[]=latest_charge.balance_transaction');
        if ($s >= 200 && $s < 300 && !empty($d['id'])) return ['ok' => true, 'pi' => $d];
        return ['ok' => false, 'message' => $d['error']['message'] ?? 'not found'];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

/* Card brand + last4 from a succeeded PaymentIntent's latest charge. */
function stripe_card_details(array $pi): array {
    $charge = $pi['latest_charge'] ?? null;
    $pmd = is_array($charge) ? ($charge['payment_method_details']['card'] ?? []) : ($pi['charges']['data'][0]['payment_method_details']['card'] ?? []);
    return [
        'brand' => (string)($pmd['brand'] ?? ''),
        'last4' => (string)($pmd['last4'] ?? ''),
        'exp'   => isset($pmd['exp_month']) ? str_pad((string)$pmd['exp_month'], 2, '0', STR_PAD_LEFT) . '/' . substr((string)($pmd['exp_year'] ?? ''), -2) : '',
    ];
}

function stripe_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $secret = stripe_secret($cid, $mode);
    $pi = (string)($order['txn_id'] ?? '');
    if ($secret === '' || $pi === '') return ['ok' => false, 'transaction_id' => null, 'message' => 'No Stripe payment on record.', 'raw' => []];
    // txn_id may hold the PaymentIntent (pi_…) or the charge (ch_…) id.
    $data = [(strpos($pi, 'ch_') === 0 ? 'charge' : 'payment_intent') => $pi, 'metadata[order_uid]' => (string)$order['uid']];
    if ($amount !== null && abs($amount - (float)$order['amount']) >= 0.005) {
        $data['amount'] = stripe_amount_minor($amount, (string)$order['currency']);
    }
    $idem = 'refund:' . $cid . ':' . $order['uid'] . ':' . ($amount !== null ? (string)round($amount, 2) : 'full');
    try {
        [$s, $d] = stripe_request($secret, 'POST', '/v1/refunds', $data, $idem);
        $ok = $s >= 200 && $s < 300 && in_array(($d['status'] ?? ''), ['succeeded', 'pending'], true);
        return ['ok' => $ok, 'transaction_id' => $d['id'] ?? null,
            'message' => $ok ? 'Refunded via Stripe' : ('Stripe: ' . ($d['error']['message'] ?? ($d['status'] ?? 'refund failed'))), 'raw' => $d];
    } catch (Throwable $e) { return ['ok' => false, 'transaction_id' => null, 'message' => $e->getMessage(), 'raw' => []]; }
}

/* Verify a Stripe webhook signature header against the endpoint signing secret. */
function stripe_verify_webhook(string $payload, string $sigHeader, string $secret, int $tolerance = 300): bool {
    if ($secret === '' || $sigHeader === '') return false;
    $timestamp = null; $v1 = [];
    foreach (explode(',', $sigHeader) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) continue;
        if ($kv[0] === 't') $timestamp = (int)$kv[1];
        if ($kv[0] === 'v1') $v1[] = $kv[1];
    }
    if (!$timestamp || abs(time() - $timestamp) > $tolerance || !$v1) return false;
    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    foreach ($v1 as $sig) { if (hash_equals($expected, $sig)) return true; }
    return false;
}

/* =====================================================================
 * QUICKBOOKS PAYMENTS  (Intuit OAuth2 + card charge)
 * ===================================================================== */
const QB_OAUTH_AUTHORIZE = 'https://appcenter.intuit.com/connect/oauth2';
const QB_OAUTH_TOKEN     = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

function qb_payments_base(string $mode): string {
    return $mode === 'live'
        ? 'https://api.intuit.com/quickbooks/v4/payments'
        : 'https://sandbox.api.intuit.com/quickbooks/v4/payments';
}
function qb_client_id(int $cid, string $mode): string { return trim((string)gws_get($cid, 'qb_client_id_' . $mode, '')); }
function qb_client_secret(int $cid, string $mode): string { return trim((string)gws_get($cid, 'qb_client_secret_' . $mode, '')); }
function qb_redirect_uri(): string { return rtrim(base_url(), '/') . '/admin/quickbooks/callback'; }

function qb_connected(int $cid, string $mode): bool {
    return trim((string)gws_get($cid, 'qb_refresh_token_' . $mode, '')) !== ''
        && trim((string)gws_get($cid, 'qb_realm_id_' . $mode, '')) !== '';
}
function qb_configured(int $cid): bool { return qb_connected($cid, gw_mode($cid)); }

function qb_authorize_url(int $cid, string $mode, string $state): string {
    return QB_OAUTH_AUTHORIZE . '?' . http_build_query([
        'client_id'     => qb_client_id($cid, $mode),
        'response_type' => 'code',
        'scope'         => 'com.intuit.quickbooks.payment',
        'redirect_uri'  => qb_redirect_uri(),
        'state'         => $state,
    ], '', '&', PHP_QUERY_RFC3986);
}

function qb_token_call(int $cid, string $mode, array $form): array {
    $basic = base64_encode(qb_client_id($cid, $mode) . ':' . qb_client_secret($cid, $mode));
    [$status, $raw] = gw_curl('POST', QB_OAUTH_TOKEN,
        ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', 'Authorization: Basic ' . $basic],
        http_build_query($form, '', '&', PHP_QUERY_RFC3986));
    $json = json_decode((string)$raw, true);
    return [$status, is_array($json) ? $json : []];
}

/* Persist tokens atomically after an authorize / refresh. */
function qb_store_tokens(int $cid, string $mode, array $tok, ?string $realmId = null): void {
    if (!empty($tok['access_token']))  gws_set($cid, 'qb_access_token_' . $mode, (string)$tok['access_token']);
    if (!empty($tok['refresh_token'])) gws_set($cid, 'qb_refresh_token_' . $mode, (string)$tok['refresh_token']);
    if (isset($tok['expires_in']))     gws_set($cid, 'qb_token_expires_' . $mode, (string)(time() + (int)$tok['expires_in'] - 60));
    if ($realmId !== null && $realmId !== '') gws_set($cid, 'qb_realm_id_' . $mode, $realmId);
}

function qb_exchange_code(int $cid, string $mode, string $code): array {
    return qb_token_call($cid, $mode, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => qb_redirect_uri()]);
}

/* Return a valid access token, refreshing (with rotation) when expired. */
function qb_access_token(int $cid, string $mode): string {
    $exp = (int)gws_get($cid, 'qb_token_expires_' . $mode, '0');
    $token = trim((string)gws_get($cid, 'qb_access_token_' . $mode, ''));
    if ($token !== '' && time() < $exp) return $token;
    $refresh = trim((string)gws_get($cid, 'qb_refresh_token_' . $mode, ''));
    if ($refresh === '') return '';
    [$s, $tok] = qb_token_call($cid, $mode, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
    if ($s >= 200 && $s < 300 && !empty($tok['access_token'])) {
        qb_store_tokens($cid, $mode, $tok);
        return (string)$tok['access_token'];
    }
    // invalid_grant => refresh token dead; force reconnect.
    if (($tok['error'] ?? '') === 'invalid_grant') {
        gws_set($cid, 'qb_refresh_token_' . $mode, '');
    }
    return '';
}

function qb_payments_request(int $cid, string $mode, string $method, string $path, ?array $body = null, ?string $requestId = null): array {
    $token = qb_access_token($cid, $mode);
    if ($token === '') return [401, ['error' => 'not_connected']];
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token];
    if ($requestId !== null) $headers[] = 'Request-Id: ' . $requestId;
    [$status, $raw] = gw_curl($method, qb_payments_base($mode) . $path, $headers, $body !== null ? json_encode($body) : null);
    $json = json_decode((string)$raw, true);
    return [$status, is_array($json) ? $json : []];
}

function qb_validate(int $cid, string $mode, array $ov = []): array {
    if (qb_client_id($cid, $mode) === '' || qb_client_secret($cid, $mode) === '') {
        return ['ok' => false, 'message' => 'Enter the Client ID and Client Secret, then Save.'];
    }
    if (!qb_connected($cid, $mode)) return ['ok' => false, 'message' => 'Not connected yet. Click "Connect to QuickBooks".'];
    try {
        [$s, $d] = qb_payments_request($cid, $mode, 'GET', '/charges');
        if ($s === 401) return ['ok' => false, 'message' => 'QuickBooks connection expired - please reconnect.'];
        if ($s >= 200 && $s < 300) return ['ok' => true, 'message' => 'QuickBooks Payments connected & authorized.'];
        return ['ok' => false, 'message' => 'QuickBooks: ' . (($d['errors'][0]['message'] ?? $d['error'] ?? 'validation failed'))];
    } catch (Throwable $e) { return ['ok' => false, 'message' => $e->getMessage()]; }
}

/* Charge a card through QuickBooks Payments (raw card, capture immediately). */
function qb_charge(int $cid, array $order, array $card, array $billing): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    [$mm, $yyyy] = qb_split_expiry((string)$card['expiry']);
    $body = [
        'amount'   => number_format((float)$order['amount'], 2, '.', ''),
        'currency' => strtoupper((string)($order['currency'] ?: 'USD')),
        'capture'  => true,
        'card'     => [
            'number'   => preg_replace('/\D+/', '', (string)$card['number']),
            'expMonth' => $mm,
            'expYear'  => $yyyy,
            'cvc'      => preg_replace('/\D+/', '', (string)$card['cvv']),
            'name'     => trim((string)($billing['first_name'] ?? '') . ' ' . (string)($billing['last_name'] ?? '')),
            'address'  => [
                'streetAddress' => substr((string)($billing['address1'] ?? ''), 0, 255),
                'city'          => substr((string)($billing['city'] ?? ''), 0, 255),
                'region'        => substr(gw_billing_state($billing), 0, 255),
                'country'       => country_to_iso2((string)($billing['country'] ?? 'US')) ?: 'US',
                'postalCode'    => substr((string)($billing['zip'] ?? ''), 0, 30),
            ],
        ],
    ];
    // Stable Request-Id per order => a retry never double-charges (max 50 chars).
    $requestId = substr('pl-' . $order['uid'], 0, 50);
    [$s, $d] = qb_payments_request($cid, $mode, 'POST', '/charges', $body, $requestId);
    if ($s === 401) return ['approved' => false, 'status' => 'error', 'transaction_id' => null, 'message' => 'QuickBooks connection expired. Please reconnect in the admin panel.', 'raw' => $d];
    $status = strtoupper((string)($d['status'] ?? ''));
    $approved = in_array($status, ['CAPTURED', 'SUCCEEDED', 'AUTHORIZED'], true);
    $msg = $approved ? 'Approved'
        : ($d['errors'][0]['message'] ?? ($d['errors'][0]['detail'] ?? ($status !== '' ? 'Payment ' . strtolower($status) : 'Payment declined.')));
    return [
        'approved' => $approved,
        'status'   => $approved ? 'approved' : ($status === 'DECLINED' ? 'declined' : 'error'),
        'transaction_id' => $d['id'] ?? null,
        'auth_code' => $d['authCode'] ?? null,
        'message'  => $msg,
        'raw'      => $d,
    ];
}

function qb_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    $mode = gw_mode($cid);
    $chargeId = (string)($order['txn_id'] ?? '');
    if ($chargeId === '') return ['ok' => false, 'transaction_id' => null, 'message' => 'No QuickBooks charge on record.', 'raw' => []];
    $body = [];
    if ($amount !== null && abs($amount - (float)$order['amount']) >= 0.005) {
        $body['amount'] = number_format($amount, 2, '.', '');
    }
    $requestId = substr('plr-' . $order['uid'] . '-' . ($amount !== null ? (string)round($amount, 2) : 'full'), 0, 50);
    [$s, $d] = qb_payments_request($cid, $mode, 'POST', '/charges/' . rawurlencode($chargeId) . '/refunds', $body ?: new stdClass(), $requestId);
    $status = strtoupper((string)($d['status'] ?? ''));
    $ok = $s >= 200 && $s < 300 && in_array($status, ['ISSUED', 'SUCCEEDED', 'CAPTURED'], true);
    return ['ok' => $ok, 'transaction_id' => $d['id'] ?? null,
        'message' => $ok ? 'Refunded via QuickBooks' : ('QuickBooks: ' . ($d['errors'][0]['message'] ?? ($status ?: 'refund failed'))), 'raw' => $d];
}

// Returns [MM, YYYY] from MM/YY, MM/YYYY, YYYY-MM or MMYY.
function qb_split_expiry(string $exp): array {
    return card_expiry_parts($exp) ?? ['01', '2030'];
}

/* =====================================================================
 * CUSTOM  (generic REST gateway configured by the merchant)
 * ===================================================================== */
function custom_endpoint(int $cid, string $mode): string { return trim((string)gws_get($cid, 'custom_endpoint_' . $mode, '')); }
function custom_secret(int $cid, string $mode): string { return trim((string)gws_get($cid, 'custom_secret_' . $mode, '')); }
function custom_configured(int $cid): bool { return custom_endpoint($cid, gw_mode($cid)) !== ''; }

/* POST a normalized JSON payment to the merchant's endpoint. Success is decided
 * by HTTP 2xx AND a truthy success flag in the JSON reply. The endpoint controls
 * the shape via three optional settings: a Bearer secret, a success json-path
 * key and the value that means "approved". */
function custom_charge(int $cid, array $order, array $card, array $billing): array {
    gw_account_from_order($order);
    $mode = custom_mode_for($cid);
    $url = custom_endpoint($cid, $mode);
    if ($url === '') return ['approved' => false, 'status' => 'error', 'transaction_id' => null, 'message' => 'Custom gateway is not configured.', 'raw' => []];
    $secret = custom_secret($cid, $mode);
    $digits = preg_replace('/\D+/', '', (string)$card['number']);
    $payload = [
        'mode'     => $mode,
        'amount'   => number_format((float)$order['amount'], 2, '.', ''),
        'currency' => strtoupper((string)($order['currency'] ?: 'USD')),
        'reference'=> (string)$order['uid'],
        'card'     => [
            'number' => $digits,
            'expiry' => (string)$card['expiry'],
            'cvv'    => preg_replace('/\D+/', '', (string)$card['cvv']),
        ],
        'customer' => [
            'name'  => trim((string)($billing['first_name'] ?? '') . ' ' . (string)($billing['last_name'] ?? '')),
            'email' => (string)($billing['email'] ?? ''),
            'phone' => (string)($billing['phone'] ?? ''),
        ],
        'billing'  => [
            'address1' => (string)($billing['address1'] ?? ''),
            'address2' => (string)($billing['address2'] ?? ''),
            'city'     => (string)($billing['city'] ?? ''),
            'state'    => gw_billing_state($billing),
            'zip'      => (string)($billing['zip'] ?? ''),
            'country'  => (string)($billing['country'] ?? ''),
        ],
    ];
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'Idempotency-Key: ' . (string)$order['uid']];
    if ($secret !== '') $headers[] = 'Authorization: Bearer ' . $secret;
    // A network failure is NOT a decline: let the caller keep the order pending and alert the
    // merchant (the endpoint may have captured the charge even though no reply arrived).
    [$status, $raw] = gw_curl('POST', $url, $headers, json_encode($payload));
    $d = json_decode((string)$raw, true);
    if (!is_array($d)) $d = ['_raw' => (string)$raw];
    $successKey = trim((string)gws_get($cid, 'custom_success_key_' . $mode, 'status')) ?: 'status';
    $successVal = trim((string)gws_get($cid, 'custom_success_value_' . $mode, 'approved')) ?: 'approved';
    $actual = (string)($d[$successKey] ?? '');
    $approved = ($status >= 200 && $status < 300) && (strcasecmp($actual, $successVal) === 0 || in_array(strtolower($actual), ['success', 'approved', 'paid', 'ok', 'completed', 'true', '1'], true) || ($actual === '' && !empty($d['success'])));
    $txn = (string)($d['transaction_id'] ?? ($d['id'] ?? ($d['reference'] ?? '')));
    $msg = (string)($d['message'] ?? ($d['error'] ?? ($approved ? 'Approved' : 'Payment declined.')));
    return ['approved' => $approved, 'status' => $approved ? 'approved' : 'declined',
        'transaction_id' => $txn !== '' ? $txn : null, 'message' => $msg, 'raw' => $d];
}

function custom_refund(int $cid, array $order, ?float $amount = null): array {
    gw_account_from_order($order);
    $mode = custom_mode_for($cid);
    $base = custom_endpoint($cid, $mode);
    if ($base === '') return ['ok' => false, 'transaction_id' => null, 'message' => 'Custom gateway is not configured.', 'raw' => []];
    $url = rtrim($base, '/') . '/refund';
    $secret = custom_secret($cid, $mode);
    $payload = ['reference' => (string)$order['uid'], 'transaction_id' => (string)($order['txn_id'] ?? ''),
        'amount' => number_format($amount !== null ? $amount : (float)$order['amount'], 2, '.', '')];
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'Idempotency-Key: refund-' . (string)$order['uid']];
    if ($secret !== '') $headers[] = 'Authorization: Bearer ' . $secret;
    try {
        [$status, $raw] = gw_curl('POST', $url, $headers, json_encode($payload));
        $d = json_decode((string)$raw, true); if (!is_array($d)) $d = [];
        $actual = strtolower((string)($d['status'] ?? ''));
        $ok = $status >= 200 && $status < 300 && (in_array($actual, ['refunded', 'success', 'ok', 'approved'], true) || !empty($d['success']));
        return ['ok' => $ok, 'transaction_id' => $d['transaction_id'] ?? ($d['id'] ?? null),
            'message' => $ok ? 'Refunded via custom gateway' : ('Custom gateway: ' . ($d['message'] ?? ($d['error'] ?? 'refund failed'))), 'raw' => $d];
    } catch (Throwable $e) { return ['ok' => false, 'transaction_id' => null, 'message' => $e->getMessage(), 'raw' => []]; }
}

/* Custom gateway reads its mode from the company mode (test/live). */
function custom_mode_for(int $cid): string { return gw_mode($cid); }

function custom_validate(int $cid, string $mode, array $ov = []): array {
    $url = gw_cred($ov, $cid, 'custom_endpoint_' . $mode);
    if ($url === '') return ['ok' => false, 'message' => 'Enter the gateway endpoint URL first.'];
    $host = (string)parse_url($url, PHP_URL_HOST);
    $local = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    if (!filter_var($url, FILTER_VALIDATE_URL) || (strpos($url, 'https://') !== 0 && !$local)) {
        return ['ok' => false, 'message' => 'Endpoint must be a valid HTTPS URL.'];
    }
    return ['ok' => true, 'message' => 'Endpoint looks valid. A live test charge will confirm end-to-end.'];
}

/* True if the given card provider has credentials saved in EITHER mode. Used to
 * show a "Saved" badge so each gateway's setup is clearly independent. */
function card_provider_has_creds(int $cid, string $provider): bool {
    foreach (gw_accounts($cid, $provider) as $a) {
        $has = gw_with_account((int)$a['id'], function () use ($cid, $provider) {
            foreach (['test', 'live'] as $m) {
                switch ($provider) {
                    case 'authnet':
                        if (trim((string)gws_get($cid, 'authnet_login_id_' . $m, '')) !== '' && trim((string)gws_get($cid, 'authnet_transaction_key_' . $m, '')) !== '') return true;
                        break;
                    case 'nmi':
                        if (trim((string)gws_get($cid, 'nmi_security_key_' . $m, '')) !== '') return true;
                        break;
                    case 'stripe':
                        if (trim((string)gws_get($cid, 'stripe_sk_' . $m, '')) !== '' && trim((string)gws_get($cid, 'stripe_pk_' . $m, '')) !== '') return true;
                        break;
                    case 'quickbooks':
                        if (qb_connected($cid, $m)) return true;
                        break;
                    case 'custom':
                        if (trim((string)gws_get($cid, 'custom_endpoint_' . $m, '')) !== '') return true;
                        break;
                }
            }
            return false;
        });
        if ($has) return true;
    }
    return false;
}

/* True if a SPECIFIC card gateway is fully configured for the given mode
 * (defaults to the company's current mode). Used for per-link routing and the
 * link-creation dropdown so each configured gateway appears on its own. */
function card_gateway_ready(int $cid, string $provider, ?string $mode = null): bool {
    $mode = $mode ?: gw_mode($cid);
    switch ($provider) {
        case 'authnet':
            return trim((string)gws_get($cid, 'authnet_login_id_' . $mode, '')) !== ''
                && trim((string)gws_get($cid, 'authnet_transaction_key_' . $mode, '')) !== '';
        case 'nmi':
            return trim((string)gws_get($cid, 'nmi_security_key_' . $mode, '')) !== '';
        case 'stripe':
            return trim((string)gws_get($cid, 'stripe_sk_' . $mode, '')) !== '' && trim((string)gws_get($cid, 'stripe_pk_' . $mode, '')) !== '';
        case 'quickbooks':
            return qb_connected($cid, $mode);
        case 'custom':
            return trim((string)gws_get($cid, 'custom_endpoint_' . $mode, '')) !== '';
    }
    return false;
}

/* The card providers (key => label) with at least one ready account. */
function configured_card_gateways(int $cid): array { return configured_card_providers($cid); }

/* Resolve exactly which payment method a link uses. Returns provider (specific
 * card gateway key or '' for PayPal-only), card_on, paypal_on, express. A link
 * routes through EXACTLY the gateway chosen at creation; nothing is mixed. */
function link_resolve(array $company, array $link): array {
    $cid = (int)$company['id'];
    $pm  = (string)($link['pay_method'] ?? 'all');
    $acct = (int)($link['gw_account_id'] ?? 0);
    gw_account_use($acct); // every gateway call for this link uses the account it was created for
    // A non-USD link is paid through PayPal only (the card gateways take USD).
    if (!currency_is_usd((string)($link['currency'] ?? 'USD'))) return ['provider'=>'', 'account'=>0, 'card_on'=>false, 'paypal_on'=>paypal_active($cid), 'express'=>$pm === 'paypal_express'];
    if (in_array($pm, GW_CARD_PROVIDERS, true)) {
        // A removed account can never take a payment (no silent fallback to another merchant).
        return ['provider'=>$pm, 'account'=>$acct, 'card_on'=>card_gateway_ready_acct($cid, $pm, $acct), 'paypal_on'=>false, 'express'=>false];
    }
    if ($pm === 'paypal')         return ['provider'=>'', 'account'=>0, 'card_on'=>false, 'paypal_on'=>paypal_active($cid), 'express'=>false];
    if ($pm === 'paypal_express') return ['provider'=>'', 'account'=>0, 'card_on'=>false, 'paypal_on'=>paypal_active($cid), 'express'=>true];
    // "Any gateway" links: the company's DEFAULT card account + PayPal if on.
    $d = gw_default_account($cid);
    $dAcct = $d ? (int)$d['id'] : 0;
    gw_account_use($dAcct);
    $cardOn = $d && card_enabled($cid) && card_gateway_ready_acct($cid, $d['provider'], $dAcct);
    return ['provider'=>$d ? (string)$d['provider'] : card_provider($cid), 'account'=>$dAcct, 'card_on'=>$cardOn, 'paypal_on'=>paypal_active($cid), 'express'=>false];
}

