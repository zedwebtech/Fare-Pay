<?php
// Real-network readiness check (no money moves, no settings changed): PayPal sign-in live + sandbox, sandbox order
// create, PayPal webhook target, saved Authorize.Net / NMI credentials, endpoint + key checks. Run from the app folder.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = $argv[1] ?? 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['HTTPS'] = 'on';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/publicpay.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

foreach (db()->query('SELECT * FROM companies WHERE enabled=1 ORDER BY id')->fetchAll() as $co) {
    $cid = (int)$co['id']; echo "== {$co['name']} (mode " . company_mode($cid) . ")\n";
    foreach (['live', 'test'] as $m) {
        if ((string)setting_get($cid, 'paypal_client_id_' . $m, '') === '') { echo "     PayPal $m: no keys saved\n"; continue; }
        $v = paypal_validate($cid, $m); ok($v['ok'], "PayPal $m sign-in: " . $v['message']);
    }
    if ((string)setting_get($cid, 'paypal_client_id_test', '') !== '') {
        try {
            $sb = gw_endpoint_base_paypal('test');
            [, $tr] = gw_curl('POST', $sb . '/v1/oauth2/token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], 'grant_type=client_credentials', setting_get($cid, 'paypal_client_id_test', '') . ':' . setting_get($cid, 'paypal_secret_test', ''));
            $tok = (string)(json_decode((string)$tr, true)['access_token'] ?? '');
            [, $or] = gw_curl('POST', $sb . '/v2/checkout/orders', ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], json_encode(['intent' => 'CAPTURE', 'purchase_units' => [['amount' => ['currency_code' => 'USD', 'value' => '1.00'], 'description' => 'Readiness check - never captured']]]));
            $o = json_decode((string)$or, true) ?: [];
            ok(!empty($o['id']) && ($o['status'] ?? '') === 'CREATED', 'PayPal sandbox order created (not captured, live setting untouched): ' . ($o['status'] ?? '?'));
        } catch (Throwable $e) { ok(false, 'PayPal sandbox order: ' . $e->getMessage()); }
    }
    if (function_exists('pp_webhook_check') && (string)setting_get($cid, 'paypal_client_id_' . company_mode($cid), '') !== '') {
        try { $w = pp_webhook_check($co); echo '     PayPal webhook (' . company_mode($cid) . '): ' . ($w['state'] ?? '?') . ' - ' . strip_tags((string)($w['msg'] ?? '')) . "\n"; } catch (Throwable $e) { echo '     PayPal webhook check error: ' . $e->getMessage() . "\n"; }
    }
    echo '     Card checkout: ' . (card_enabled($cid) ? 'switched ON' : 'switched OFF') . ', shown to customers: ' . (card_active($cid) ? 'YES' : 'NO') . "\n";
    foreach (['authnet' => ['Authorize.Net', 'authnet_login_id_', 'authnet_validate'], 'nmi' => ['NMI', 'nmi_security_key_', 'nmi_validate']] as $p => [$label, $key, $fn]) {
        $accts = array_merge([0], array_map(fn($a) => (int)$a['id'], gw_account_rows($cid, $p)));
        $any = false;
        foreach ($accts as $acct) foreach (['live', 'test'] as $m) {
            gw_account_use($acct);
            if ((string)gws_get($cid, $key . $m, '') === '') continue;
            $any = true; $v = $fn($cid, $m); ok($v['ok'], "$label " . ($acct ? "account #$acct " : '') . "$m credentials: " . $v['message']);
        }
        gw_account_use(0);
        if (!$any) echo "     $label: not set up (no credentials saved)" . (card_active($cid) ? '' : ' - fine while card checkout is off') . "\n";
    }
}

echo "== Authorize.Net endpoints (format check with dummy credentials)\n";
foreach (['test' => 'https://apitest.authorize.net/xml/v1/request.api', 'live' => 'https://api.authorize.net/xml/v1/request.api'] as $m => $url) {
    [$s, $raw] = gw_curl('POST', $url, ['Content-Type: application/json'], json_encode(['authenticateTestRequest' => ['merchantAuthentication' => ['name' => 'readiness00', 'transactionKey' => 'readiness0000000']]]));
    $d = json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', $raw), true) ?: [];
    $code = (string)($d['messages']['message'][0]['code'] ?? '');
    ok($s === 200 && $code === 'E00007', "Authorize.Net $m reachable + request parsed (auth-failure E00007 as expected): HTTP $s $code");
}
// Full charge request shape: the server must reach auth stage (E00007), not a format error (E00003).
$GLOBALS['PL_GW_ACCT'] = 0;
[$s, $raw] = gw_curl('POST', 'https://apitest.authorize.net/xml/v1/request.api', ['Content-Type: application/json'], json_encode(['createTransactionRequest' => ['merchantAuthentication' => ['name' => 'readiness00', 'transactionKey' => 'readiness0000000'], 'refId' => 'r1',
    'transactionRequest' => ['transactionType' => 'authCaptureTransaction', 'amount' => '1.00', 'payment' => ['creditCard' => ['cardNumber' => '4111111111111111', 'expirationDate' => '2030-12', 'cardCode' => '123']],
    'order' => ['invoiceNumber' => 'r1', 'description' => 'x'], 'customer' => ['email' => 'qa@example.com'], 'billTo' => ['firstName' => 'A', 'lastName' => 'B', 'address' => '1 Rd', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701', 'country' => 'US'], 'customerIP' => '8.8.8.8']]]));
$d = json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', $raw), true) ?: [];
ok((string)($d['messages']['message'][0]['code'] ?? '') === 'E00007', 'Authorize.Net charge request layout accepted (reaches authentication): ' . ($d['messages']['message'][0]['code'] ?? '?') . ' ' . ($d['messages']['message'][0]['text'] ?? ''));

echo "== NMI endpoint + key check (no card, nothing charged)\n";
foreach (['BOGUSKEY1234567890abcdef12345678' => 'an unknown key', '6457Thfj624V5r7WUwc5v6a68Zsd6YEm' => 'a retired key'] as $k => $what) {
    $v = nmi_validate(0, 'test', ['nmi_security_key_test' => $k]);
    ok(!$v['ok'], "NMI 'Test connection' rejects $what: " . $v['message']);
}

echo "== Server\n";
ok(extension_loaded('curl') && extension_loaded('openssl') && extension_loaded('pdo_sqlite') && extension_loaded('mbstring'), 'PHP extensions curl, openssl, pdo_sqlite, mbstring loaded (PHP ' . PHP_VERSION . ')');
ok(is_writable(__DIR__ . '/../data'), 'data folder writable');
echo ($fail === 0 ? "ALL PASSED" : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
