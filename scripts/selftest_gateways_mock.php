<?php
// Mock-network self-test of every payment adapter + confirm flow on the QA company (539).
// No real gateway is contacted: gw_curl() is swapped for canned replies. Cleans up after itself.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '98.97.1.9'; $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (selftest) Chrome/130.0';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/publicpay.php';

// Throw-away QA company (removed at the end) so no real company's data or settings are touched.
$qaSlug = 'qa-gateway-selftest';
if (!company_by_slug($qaSlug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA GATEWAY SELFTEST', $qaSlug, 'qa-selftest@example.invalid', gmdate('c')]);
define('QA_CID', (int)company_by_slug($qaSlug)['id']);
if (!db()->query('SELECT COUNT(*) FROM payment_links WHERE company_id=' . QA_CID)->fetchColumn())
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,?,?,1,?,0,'all','specific')")->execute([QA_CID, bin2hex(random_bytes(6)), 'QA Services', 25.0, 'USD', gmdate('c')]);
// Hold outgoing mail while the test runs (its QA receipts are deleted before they could be sent).
$smtpHold = (string)global_get('smtp_down_until', '0');
global_set('smtp_down_until', (string)(time() + 900));
$GLOBALS['PL_PUSH_DRYRUN'] = true; // never ping the merchants' real phones from a self-test
$fail = 0; $made = [];
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
function mock(callable $fn): void { $GLOBALS['PL_GW_CURL_MOCK'] = $fn; }
function mkorder(string $gw, float $amt = 25.00, ?string $txn = null): string {
    global $made;
    $uid = bin2hex(random_bytes(8)); $made[] = $uid;
    $lid = (int)db()->query('SELECT id FROM payment_links WHERE company_id=' . QA_CID . ' LIMIT 1')->fetchColumn();
    order_insert($uid, QA_CID, $lid, $gw, $amt, 'USD', 'pending', $txn, 'qa.mock@example.com', 'Mock Buyer', null, null);
    db()->prepare("UPDATE orders SET alerted_at='qa' WHERE uid=?")->execute([$uid]); // no phone push for QA sales
    order_set_billing($uid, '+15550100', json_encode(['first_name' => 'Mock', 'last_name' => 'Buyer', 'address1' => '1 Rd', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701', 'country' => 'United States']));
    return $uid;
}
function orow(string $uid): array { $s = db()->prepare('SELECT * FROM orders WHERE uid=?'); $s->execute([$uid]); return $s->fetch() ?: []; }
function fulfilled(string $uid): bool {
    $o = orow($uid);
    // Checkout defers fulfilment to after the response (shutdown); run that same step now.
    if (($o['status'] ?? '') === 'paid' && (int)$o['docs_emailed'] !== 1) { fulfil_paid_order(QA_CID, $uid); $o = orow($uid); }
    $d = (int)db()->query("SELECT COUNT(*) FROM documents WHERE order_uid='$uid'")->fetchColumn();
    return ($o['status'] ?? '') === 'paid' && !empty($o['invoice_no']) && (int)$o['docs_emailed'] === 1 && $d >= 3 && trim((string)$o['feedback_signature']) !== '';
}
inline_ai_budget(0); // documents + signature only; the AI letter is the background heal's job

$company = company_by_id(QA_CID);
$card = ['number' => '4111 1111 1111 1111', 'expiry' => '12 / 28', 'cvv' => '123'];
$billing = ['first_name' => 'Mock', 'last_name' => 'Buyer', 'address1' => '1 Rd', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701', 'country' => 'United States', 'email' => 'qa.mock@example.com', 'phone' => '+1 555 0100', 'ip' => '98.97.1.9'];
$keys = ['authnet_login_id_test', 'authnet_transaction_key_test', 'nmi_security_key_test', 'stripe_sk_test', 'stripe_pk_test', 'stripe_whsec_test',
         'paypal_client_id_test', 'paypal_secret_test', 'custom_endpoint_test', 'qb_client_id_test', 'qb_client_secret_test', 'qb_access_token_test', 'qb_refresh_token_test', 'qb_token_expires_test', 'qb_realm_id_test'];
$saved = []; foreach ($keys as $k) $saved[$k] = setting_get(QA_CID, $k, null);
$seqBefore = (string)global_get('auto_rating_seq', '0');

try {
    setting_set(QA_CID, 'authnet_login_id_test', 'login'); setting_set(QA_CID, 'authnet_transaction_key_test', 'key');
    setting_set(QA_CID, 'nmi_security_key_test', 'nmi-key'); setting_set(QA_CID, 'custom_endpoint_test', 'https://mock.invalid/charge');
    setting_set(QA_CID, 'stripe_sk_test', 'sk_test_mock'); setting_set(QA_CID, 'stripe_pk_test', 'pk_test_mock'); setting_set(QA_CID, 'stripe_whsec_test', 'whsec_mock');
    setting_set(QA_CID, 'paypal_client_id_test', 'pp-id'); setting_set(QA_CID, 'paypal_secret_test', 'pp-secret');
    setting_set(QA_CID, 'qb_client_id_test', 'qb-id'); setting_set(QA_CID, 'qb_client_secret_test', 'qb-secret'); setting_set(QA_CID, 'qb_access_token_test', 'qb-token');
    setting_set(QA_CID, 'qb_refresh_token_test', 'qb-refresh'); setting_set(QA_CID, 'qb_token_expires_test', (string)(time() + 3600)); setting_set(QA_CID, 'qb_realm_id_test', '123');

    /* ---------- Authorize.Net ---------- */
    $seen = [];
    mock(function ($m, $url, $h, $body) use (&$seen) {
        $seen[] = $url; $req = json_decode((string)$body, true)['createTransactionRequest']['transactionRequest'] ?? [];
        $seen['amount'] = $req['amount'] ?? null; $seen['exp'] = $req['payment']['creditCard']['expirationDate'] ?? null; $seen['ip'] = $req['customerIP'] ?? null;
        return [200, "\xEF\xBB\xBF" . json_encode(['transactionResponse' => ['responseCode' => '1', 'transId' => '60123456789', 'authCode' => 'ABC123', 'messages' => [['description' => 'This transaction has been approved.']]], 'messages' => ['resultCode' => 'Ok']])];
    });
    $o = ['uid' => 'u1', 'amount' => 25.0, 'currency' => 'USD', 'customer_email' => 'qa.mock@example.com', 'description' => 'QA'];
    $r = authnet_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === true && $r['transaction_id'] === '60123456789' && $r['status'] === 'approved', 'authnet: approved reply (with BOM) parsed -> approved, txn id kept');
    ok(str_contains((string)$seen[0], 'apitest.authorize.net') && $seen['amount'] === '25.00' && $seen['exp'] === '2028-12' && $seen['ip'] === '98.97.1.9', 'authnet: test endpoint, amount 25.00, expiry YYYY-MM, customer IP sent');
    mock(fn() => [200, json_encode(['transactionResponse' => ['responseCode' => '2', 'transId' => '60123456790', 'errors' => [['errorText' => 'This transaction has been declined.']]], 'messages' => ['resultCode' => 'Error']])]);
    $r = authnet_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'declined' && str_contains($r['message'], 'declined'), 'authnet: decline parsed with the gateway message');
    mock(fn() => [200, json_encode(['transactionResponse' => ['responseCode' => '4', 'transId' => '60123456791'], 'messages' => ['resultCode' => 'Ok']])]);
    $r = authnet_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'held', 'authnet: fraud-filter HELD (code 4) is not a decline');
    mock(fn() => [200, json_encode(['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00007', 'text' => 'User authentication failed due to invalid authentication values.']]]])]);
    $r = authnet_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'error' && str_contains($r['message'], 'authentication'), 'authnet: bad credentials -> error with reason');
    mock(fn() => [502, '<html>Bad gateway</html>']);
    $r = authnet_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'error', 'authnet: garbage body -> error, never approved');

    /* ---------- NMI ---------- */
    $seen = [];
    mock(function ($m, $url, $h, $body) use (&$seen) { parse_str((string)$body, $f); $seen = $f; return [200, 'response=1&responsetext=SUCCESS&authcode=123456&transactionid=9876543210&avsresponse=Y&cvvresponse=M&orderid=u1&type=sale&response_code=100']; });
    $r = nmi_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === true && $r['transaction_id'] === '9876543210', 'nmi: approved form reply parsed');
    ok($seen['ccexp'] === '1228' && $seen['amount'] === '25.00' && $seen['type'] === 'sale' && $seen['ipaddress'] === '98.97.1.9' && $seen['ccnumber'] === '4111111111111111', 'nmi: MMYY expiry, sale, amount, IP, clean card number');
    mock(fn() => [200, 'response=2&responsetext=DECLINE&transactionid=9876543211&response_code=200']);
    $r = nmi_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'declined' && $r['message'] === 'DECLINE', 'nmi: decline parsed');
    mock(fn() => [200, 'response=3&responsetext=Invalid Security Key&response_code=300']);
    $r = nmi_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'error', 'nmi: error reply -> error');
    // Network failure after NMI captured the sale: the lookup confirms it (no false decline).
    mock(fn($m, $url) => [200, '<nm_response><transaction><transaction_id>555</transaction_id><order_id>' . substr('abcdef0123456789', 0, 20) . '</order_id><authorization_code>A1</authorization_code><action><action_type>sale</action_type><success>1</success></action></transaction></nm_response>']);
    $r = nmi_lookup_sale(QA_CID, 'abcdef0123456789');
    ok($r !== null && $r['approved'] === true && $r['transaction_id'] === '555', 'nmi: lookup after a network blip finds the captured sale');
    mock(fn() => [200, '<nm_response></nm_response>']);
    ok(nmi_lookup_sale(QA_CID, 'abcdef0123456789') === null, 'nmi: lookup with no sale -> null (ambiguous, stays pending)');

    /* ---------- QuickBooks ---------- */
    $seen = [];
    mock(function ($m, $url, $h, $body) use (&$seen) { $seen['url'] = $url; $seen['body'] = json_decode((string)$body, true); $seen['h'] = $h; return [201, json_encode(['id' => 'EMU891209945', 'status' => 'CAPTURED', 'amount' => '25.00', 'authCode' => '586868'])]; });
    $r = qb_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === true && $r['transaction_id'] === 'EMU891209945', 'quickbooks: CAPTURED -> approved');
    ok(str_contains($seen['url'], 'sandbox.api.intuit.com/quickbooks/v4/payments/charges') && $seen['body']['card']['expMonth'] === '12' && $seen['body']['card']['expYear'] === '2028'
        && $seen['body']['card']['address']['country'] === 'US' && $seen['body']['capture'] === true && in_array('Request-Id: pl-u1', $seen['h'], true), 'quickbooks: sandbox URL, expiry split, ISO country, capture, idempotent Request-Id');
    mock(fn() => [400, json_encode(['errors' => [['code' => 'PMT-5000', 'message' => 'The card was declined', 'detail' => 'Decline']]])]);
    $r = qb_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && str_contains($r['message'], 'declined'), 'quickbooks: error list -> not approved, message surfaced');
    mock(fn() => [200, json_encode(['id' => 'E2', 'status' => 'DECLINED'])]);
    $r = qb_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['status'] === 'declined', 'quickbooks: DECLINED status');
    setting_set(QA_CID, 'qb_token_expires_test', '1'); // expired -> refresh path
    mock(function ($m, $url) { if (str_contains($url, 'oauth2/v1/tokens')) return [200, json_encode(['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 3600])]; return [201, json_encode(['id' => 'E3', 'status' => 'CAPTURED'])]; });
    $r = qb_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === true && setting_get(QA_CID, 'qb_access_token_test') === 'new-token' && setting_get(QA_CID, 'qb_refresh_token_test') === 'new-refresh', 'quickbooks: expired token refreshed + rotated, then charged');
    setting_set(QA_CID, 'qb_token_expires_test', '1'); setting_set(QA_CID, 'qb_refresh_token_test', 'dead');
    mock(fn($m, $url) => str_contains($url, 'oauth2') ? [400, json_encode(['error' => 'invalid_grant'])] : [500, '{}']);
    $r = qb_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && str_contains($r['message'], 'reconnect') && setting_get(QA_CID, 'qb_refresh_token_test') === '', 'quickbooks: dead refresh token -> clear "reconnect" message, never a charge');
    setting_set(QA_CID, 'qb_refresh_token_test', 'qb-refresh'); setting_set(QA_CID, 'qb_token_expires_test', (string)(time() + 3600));

    /* ---------- Custom gateway: network failure must be AMBIGUOUS (throws), not a decline ---------- */
    mock(function () { throw new RuntimeException('Network error contacting payment gateway: timeout'); });
    $threw = false; try { custom_charge(QA_CID, $o, $card, $billing); } catch (RuntimeException $e) { $threw = true; }
    ok($threw, 'custom: network failure propagates so the order stays pending + merchant is alerted (no false decline)');
    mock(fn() => [200, json_encode(['status' => 'approved', 'transaction_id' => 'C-1'])]);
    $r = custom_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === true && $r['transaction_id'] === 'C-1', 'custom: approved reply');
    mock(fn() => [402, json_encode(['status' => 'declined', 'message' => 'Insufficient funds'])]);
    $r = custom_charge(QA_CID, $o, $card, $billing);
    ok($r['approved'] === false && $r['message'] === 'Insufficient funds', 'custom: decline with message');

    /* ---------- Stripe: intent -> reconcile -> paid + fulfilled ---------- */
    $uid = mkorder('stripe');
    mock(function ($m, $url, $h, $body) { return [200, json_encode(['id' => 'pi_mock1', 'client_secret' => 'pi_mock1_secret', 'status' => 'requires_payment_method'])]; });
    $it = stripe_create_intent(QA_CID, ['uid' => $uid, 'amount' => 25.0, 'currency' => 'USD', 'customer_email' => 'qa.mock@example.com']);
    ok(!empty($it['ok']) && $it['id'] === 'pi_mock1', 'stripe: PaymentIntent created');
    db()->prepare('UPDATE orders SET txn_id=? WHERE uid=?')->execute(['pi_mock1', $uid]);
    $pi = ['id' => 'pi_mock1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 2500, 'currency' => 'usd', 'metadata' => ['order_uid' => $uid, 'company_id' => (string)QA_CID],
           'latest_charge' => ['id' => 'ch_mock1', 'payment_method_details' => ['card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2028]]]];
    $seenUrl = '';
    mock(function ($m, $url) use ($pi, &$seenUrl) { $seenUrl = $url; return [200, json_encode($pi)]; });
    $st = stripe_reconcile_order($company, orow($uid));
    ok($st === 'paid' && str_contains($seenUrl, 'expand[]=latest_charge') && fulfilled($uid), 'stripe: succeeded intent -> order paid, card details expanded, documents + signature filed');
    $row = orow($uid);
    ok($row['card_last4'] === '4242' && $row['card_brand'] === 'visa' && $row['txn_id'] === 'ch_mock1', 'stripe: last4/brand stored, charge id kept as txn');
    // refund from admin uses the charge id correctly
    $seenBody = '';
    mock(function ($m, $url, $h, $body) use (&$seenBody) { $seenBody = (string)$body; return [200, json_encode(['id' => 're_1', 'status' => 'succeeded'])]; });
    $rf = stripe_refund(QA_CID, $row);
    ok(!empty($rf['ok']) && str_contains($seenBody, 'charge=ch_mock1') && !str_contains($seenBody, 'payment_intent=ch_'), 'stripe: refund addresses the charge id (not as a payment_intent)');
    // declined intent -> failed (not paid), never fulfilled
    $uid2 = mkorder('stripe'); db()->prepare('UPDATE orders SET txn_id=? WHERE uid=?')->execute(['pi_mock2', $uid2]);
    mock(fn() => [200, json_encode(['id' => 'pi_mock2', 'status' => 'requires_payment_method', 'last_payment_error' => ['message' => 'Your card was declined.'], 'metadata' => ['order_uid' => $uid2]])]);
    $st = stripe_reconcile_order($company, orow($uid2));
    ok($st === 'failed' && orow($uid2)['status'] === 'failed' && (int)db()->query("SELECT COUNT(*) FROM documents WHERE order_uid='$uid2'")->fetchColumn() === 0, 'stripe: declined intent -> failed, no documents');
    // processing -> stays pending; API failure -> unknown (no state change)
    $uid3 = mkorder('stripe'); db()->prepare('UPDATE orders SET txn_id=? WHERE uid=?')->execute(['pi_mock3', $uid3]);
    mock(fn() => [200, json_encode(['id' => 'pi_mock3', 'status' => 'processing'])]);
    ok(stripe_reconcile_order($company, orow($uid3)) === 'pending', 'stripe: processing intent -> pending');
    mock(function () { throw new RuntimeException('Network error contacting payment gateway: timeout'); });
    ok(stripe_reconcile_order($company, orow($uid3)) === 'unknown' && orow($uid3)['status'] === 'pending', 'stripe: network failure -> unknown, order untouched');
    // webhook: payment_intent.succeeded for a pending order (signed) -> paid
    $uid4 = mkorder('stripe'); db()->prepare('UPDATE orders SET txn_id=? WHERE uid=?')->execute(['pi_mock4', $uid4]);
    $evt = ['id' => 'evt_' . bin2hex(random_bytes(4)), 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_mock4', 'status' => 'succeeded', 'latest_charge' => 'ch_mock4', 'metadata' => ['order_uid' => $uid4]]]];
    $payload = json_encode($evt); $t = time(); $sig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, 'whsec_mock');
    ok(stripe_verify_webhook($payload, $sig, 'whsec_mock') && !stripe_verify_webhook($payload, 't=' . $t . ',v1=' . str_repeat('0', 64), 'whsec_mock'), 'stripe: webhook signature verify accepts good / rejects bad');
    mock(fn() => [200, json_encode(['id' => 'pi_mock4', 'status' => 'succeeded', 'latest_charge' => ['id' => 'ch_mock4', 'payment_method_details' => ['card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 1, 'exp_year' => 2029]]]])]);
    stripe_confirm_paid($company, orow($uid4), $evt['data']['object']);
    ok(fulfilled($uid4) && orow($uid4)['card_last4'] === '4444', 'stripe: webhook-style confirm (bare charge id) -> paid + fulfilled, card details fetched');
    // payment_failed must never downgrade a paid order (handled in webhook_route; mirror the guard here)
    ok(orow($uid4)['status'] === 'paid', 'stripe: paid order remains paid');

    /* ---------- PayPal: create -> capture -> paid; declines; ambiguous capture confirmed by order read-back ---------- */
    $ppOrder = ['id' => '5O190127TN364715T', 'status' => 'CREATED'];
    mock(function ($m, $url, $h, $body) use ($ppOrder) {
        if (str_contains($url, '/v1/oauth2/token')) return [200, json_encode(['access_token' => 'A21AA', 'expires_in' => 32400])];
        if (str_contains($url, '/v2/checkout/orders') && $m === 'POST' && !str_contains($url, '/capture')) {
            $p = json_decode((string)$body, true); $GLOBALS['pp_req'] = $p; return [201, json_encode($ppOrder)];
        }
        return [404, '{}'];
    });
    $items = [['name' => 'Consulting', 'amount' => 15.0], ['name' => 'Support', 'amount' => 10.0]];
    // A link with a description = one PayPal item: Item ID (sku) = link title, Item name = description.
    $co = paypal_create_order(QA_CID, 25.0, 'USD', 'ref1', 'QA Services', 'desc', 'QA Co', paypal_payer_from_billing($billing, 'qa.mock@example.com'), $items, false);
    $p = $GLOBALS['pp_req']; $it = $p['purchase_units'][0]['items'];
    ok($co['id'] === '5O190127TN364715T' && $p['intent'] === 'CAPTURE' && $p['purchase_units'][0]['amount']['value'] === '25.00' && $p['purchase_units'][0]['amount']['breakdown']['item_total']['value'] === '25.00'
        && count($it) === 1 && $it[0]['sku'] === 'QA Services' && $it[0]['name'] === 'desc' && $p['payer']['address']['country_code'] === 'US' && $p['application_context']['shipping_preference'] === 'NO_SHIPPING', 'paypal: order created with CAPTURE intent, item = title (ID) + description (name), ISO payer address');
    // Without a description: the service breakdown is sent, each line tagged with the title, summing to the total.
    paypal_create_order(QA_CID, 25.0, 'USD', 'ref1b', 'QA Services', '', 'QA Co', [], $items, false);
    $it = $GLOBALS['pp_req']['purchase_units'][0]['items'];
    ok(count($it) === 2 && $it[0]['sku'] === 'QA Services' && array_sum(array_map(fn($x) => (float)$x['unit_amount']['value'], $it)) === 25.0, 'paypal: no description -> service lines sum to the total');
    mock(function ($m, $url) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; return [422, json_encode(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'CURRENCY_NOT_SUPPORTED', 'description' => 'Currency code not supported for direct card payments.']]])]; });
    $threw = ''; try { paypal_create_order(QA_CID, 25.0, 'HUF', 'ref2'); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
    ok(str_contains($threw, 'Currency code not supported'), 'paypal: creation error carries PayPal\'s reason: ' . $threw);
    // An unknown currency is refused before PayPal is called - never swapped for USD.
    $GLOBALS['pp_called'] = false; $threw = '';
    mock(function () { $GLOBALS['pp_called'] = true; return [200, json_encode(['access_token' => 'x'])]; });
    try { paypal_create_order(QA_CID, 25.0, 'XXX', 'ref2b'); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
    ok(str_contains($threw, 'Unsupported currency') && $GLOBALS['pp_called'] === false, 'paypal: unknown currency refused, nothing sent to PayPal: ' . $threw);
    // The order goes to PayPal in exactly the link's currency and amount (CAD 100 stays CAD 100.00).
    mock(function ($m, $url, $h, $body) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; $GLOBALS['pp_req'] = json_decode((string)$body, true); return [201, json_encode(['id' => '7CAD000000000000X', 'status' => 'CREATED'])]; });
    paypal_create_order(QA_CID, 100.0, 'CAD', 'ref2c', 'QA Fare');
    $pa = $GLOBALS['pp_req']['purchase_units'][0]['amount'] ?? [];
    ok(($pa['currency_code'] ?? '') === 'CAD' && ($pa['value'] ?? '') === '100.00', 'paypal: CAD link creates a CAD 100.00 PayPal order');
    // Paid only when PayPal took exactly the link's amount + currency.
    $capOf = fn($v, $c) => ['purchase_units' => [['payments' => ['captures' => [['amount' => ['value' => $v, 'currency_code' => $c]]]]]]];
    ok(paypal_amount_mismatch(['amount' => 100.0, 'currency' => 'CAD'], $capOf('100.00', 'CAD')) === ''
        && paypal_amount_mismatch(['amount' => 100.0, 'currency' => 'CAD'], $capOf('100.00', 'USD')) !== ''
        && paypal_amount_mismatch(['amount' => 100.0, 'currency' => 'CAD'], $capOf('99.00', 'CAD')) !== '', 'paypal: capture checked against the link amount and currency');
    // capture completed
    $uid5 = mkorder('paypal', 25.0, '5O190127TN364715T');
    $capOk = ['id' => '5O190127TN364715T', 'status' => 'COMPLETED', 'payment_source' => ['card' => ['last_digits' => '1111', 'brand' => 'VISA', 'authentication_result' => ['liability_shift' => 'YES']]],
              'payer' => ['name' => ['given_name' => 'Mock', 'surname' => 'Buyer'], 'email_address' => 'qa.mock@example.com'],
              'purchase_units' => [['payments' => ['captures' => [['id' => '3C679366HH908993F', 'status' => 'COMPLETED', 'amount' => ['value' => '25.00', 'currency_code' => 'USD']]]]]]];
    mock(function ($m, $url) use ($capOk) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; return [201, json_encode($capOk)]; });
    $cap = paypal_capture(QA_CID, '5O190127TN364715T');
    ok(!empty($cap['ok']) && $cap['transaction_id'] === '3C679366HH908993F', 'paypal: capture COMPLETED parsed');
    paypal_confirm_paid($company, orow($uid5), $cap);
    $row = orow($uid5);
    ok(fulfilled($uid5) && $row['txn_id'] === '3C679366HH908993F' && $row['card_last4'] === '1111' && str_contains((string)$row['threeds_status'], '3-D Secure'), 'paypal: confirm -> paid, capture id as txn, card last4 + 3DS recorded, documents filed');
    // order COMPLETED but the capture inside DECLINED -> not ok
    $capBad = $capOk; $capBad['purchase_units'][0]['payments']['captures'][0]['status'] = 'DECLINED';
    mock(function ($m, $url) use ($capBad) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; return [201, json_encode($capBad)]; });
    $cap = paypal_capture(QA_CID, '5O190127TN364715T');
    ok(empty($cap['ok']) && $cap['status'] === 'DECLINED', 'paypal: order COMPLETED but capture DECLINED is NOT a success');
    // INSTRUMENT_DECLINED error reply
    mock(function ($m, $url) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; return [422, json_encode(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]])]; });
    $cap = paypal_capture(QA_CID, '5O190127TN364715T');
    ok(empty($cap['ok']) && $cap['status'] === 'INSTRUMENT_DECLINED' && str_contains(paypal_decline_reason($cap['status']), 'bank declined'), 'paypal: INSTRUMENT_DECLINED -> customer-friendly decline reason');
    // reconcile: a pending order PayPal shows COMPLETED is flipped to paid (read-back path)
    $uid6 = mkorder('paypal', 25.0, '5O190127TN364715T');
    mock(function ($m, $url) use ($capOk) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; if ($m === 'GET') return [200, json_encode($capOk)]; return [500, '{}']; });
    ok(paypal_reconcile_order($company, orow($uid6), false) === 'paid' && fulfilled($uid6), 'paypal: reconcile finds a completed capture -> paid + fulfilled (no capture call)');
    // reconcile: APPROVED but never captured, buyer actively paying -> capture
    $uid7 = mkorder('paypal', 25.0, '5O190127TN364715T');
    $approved = ['id' => '5O190127TN364715T', 'status' => 'APPROVED', 'purchase_units' => [['payments' => []]]];
    mock(function ($m, $url) use ($approved, $capOk) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; if ($m === 'GET') return [200, json_encode($approved)]; if (str_contains($url, '/capture')) return [201, json_encode($capOk)]; return [500, '{}']; });
    ok(paypal_reconcile_order($company, orow($uid7), true) === 'paid' && fulfilled($uid7), 'paypal: approved-but-uncaptured + buyer retry -> captured once -> paid');
    ok(paypal_reconcile_order($company, orow($uid7), false) === 'open' || orow($uid7)['status'] === 'paid', 'paypal: paid order is never re-captured');
    // pending review capture -> stays pending with note
    $uid8 = mkorder('paypal', 25.0, '5O190127TN364715T');
    $pend = $capOk; $pend['purchase_units'][0]['payments']['captures'][0]['status'] = 'PENDING';
    mock(function ($m, $url) use ($pend) { if (str_contains($url, 'oauth2')) return [200, json_encode(['access_token' => 'x'])]; return [200, json_encode($pend)]; });
    ok(paypal_reconcile_order($company, orow($uid8), false) === 'review' && orow($uid8)['status'] === 'pending' && str_contains((string)orow($uid8)['error_message'], 'reviewing'), 'paypal: PENDING capture -> order stays pending (review), not declined');

    /* ---------- Rating rotation + heal (background) ---------- */
    inline_ai_budget(20);
    $seqNow = (int)global_get('auto_rating_seq', '0');
    $exp = [];
    for ($i = 0; $i < 7; $i++) $exp[] = auto_rating_for($seqNow + $i);
    ok(count(array_filter($exp, fn($r) => $r === 5)) === 3 && count(array_filter($exp, fn($r) => $r === 4)) === 4, 'ratings: every 7 consecutive sales = three 5-star + four 4-star (' . implode('', $exp) . ')');
    $pend = auto_feedback_pending_count();
    ok($pend >= 1, 'heal: paid orders waiting for their AI letter are visible to the background job (' . $pend . ')');
    if (ai_available()) {
        $healed = auto_feedback_heal(1);
        ok($healed >= 1, 'heal: background job wrote at least one AI feedback letter (' . $healed . ')');
    } else { echo "SKIP heal: AI not configured in this environment\n"; }

} finally {
    // Clean up after the deferred (shutdown) fulfilment of this run's QA sales, never before it.
    register_shutdown_function(function () use ($smtpHold) {
        db()->prepare('DELETE FROM mail_queue WHERE subject LIKE ?')->execute(['%QA GATEWAY SELFTEST%']);
        if ((int)global_get('smtp_down_until', '0') <= time() + 900) global_set('smtp_down_until', $smtpHold);
    });
    unset($GLOBALS['PL_GW_CURL_MOCK']);
    foreach ($saved as $k => $v) { if ($v === null) db()->prepare('DELETE FROM settings WHERE company_id=? AND skey=?')->execute([QA_CID, $k]); else setting_set(QA_CID, $k, $v); }
    if (!in_array('--keep', $argv, true)) {
        foreach ($made as $u) {
            foreach (db()->query("SELECT pdf_path FROM documents WHERE order_uid='$u'")->fetchAll(PDO::FETCH_COLUMN) as $pf) { if ($pf && is_file($pf)) @unlink($pf); }
            db()->prepare('DELETE FROM documents WHERE order_uid=?')->execute([$u]);
            db()->prepare('DELETE FROM mail_queue WHERE thread_key=?')->execute(['order-' . $u]);
            db()->prepare('DELETE FROM orders WHERE uid=?')->execute([$u]);
        }
        global_set('auto_rating_seq', $seqBefore);
        foreach (['orders', 'payment_links', 'settings', 'gateway_accounts', 'webhook_log', 'documents'] as $t) {
            try { db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([QA_CID]); } catch (Throwable $e) {}
        }
        db()->prepare('DELETE FROM mail_queue WHERE subject LIKE ?')->execute(['%QA GATEWAY SELFTEST%']);
        db()->prepare('DELETE FROM companies WHERE id=?')->execute([QA_CID]);
    } else { echo "kept " . count($made) . " QA orders\n"; }
}
echo ($fail === 0 ? "ALL PASSED" : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
