<?php
// Self-test: buyers are never blocked by our own address heuristics; decline texts for the customer name only the bank side.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/publicpay.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$base = ['first_name' => 'A', 'last_name' => 'B', 'phone' => '5551234567', 'address1' => '1 Main St', 'city' => 'X', 'email' => 'a@b.com'];
ok(checkout_missing_field($base + ['country' => 'United States', 'state' => 'AE', 'zip' => '09123']) === '', 'US military APO ZIP 09123 with Armed Forces state is accepted');
ok(checkout_missing_field($base + ['country' => 'United States', 'state' => 'TN', 'zip' => '42223']) === '', 'Border ZIP 42223 (Fort Campbell, KY/TN) with TN is accepted (bank AVS does not use the state)');
ok(checkout_missing_field($base + ['country' => 'United States', 'state' => 'CA', 'zip' => '90210 1234']) === '', 'ZIP+4 written with a space is accepted');
ok(checkout_missing_field($base + ['country' => 'United States', 'state' => 'CA', 'zip' => '90210-1234']) === '', 'ZIP+4 with a dash is accepted');
ok(checkout_missing_field($base + ['country' => 'United Arab Emirates', 'state' => '', 'zip' => '']) === '', 'Country without postal codes needs no ZIP / state');
ok(checkout_missing_field($base + ['country' => 'United States', 'state' => 'CA', 'zip' => 'V2N 1L5']) !== '', 'A Canadian postal code under United States is still caught (clear message)');
$bad = '/paypal|fare\s*pay|pay\s*up|gateway|processor|braintree|stripe|authori[sz]e/i';
$kinds = ['fraud','call','masked','funds','cvv','avs','expiry','dead','other_card','not_allowed','card_invalid','updated','velocity','threeds','temp','duplicate','paypal_risk','processor','account','fix','retry'];
$GLOBALS['DECLINE_NO_AI'] = true;
foreach ($kinds as $k) {
    $d = ['kind' => $k, 'reason' => '', 'code' => '', 'source' => decline_kind_source($k), 'issuer' => '', 'card_type' => '', 'brand' => 'Visa', 'last4' => '4242', 'from_gateway' => false] + array_combine(['customer_why', 'customer_todo'], decline_customer_simple($k));
    $nt = decline_customer_notice($d, ['name' => 'AIR NEXAPLUS LLC'], ['amount' => 65, 'currency' => 'USD', 'gateway' => 'paypal']);
    $all = $nt['why'] . ' ' . implode(' ', $nt['steps']);
    if (preg_match($bad, $all)) ok(false, "Customer text for '$k' mentions a payment service: " . $all);
}
ok(true, 'Customer decline texts for all ' . count($kinds) . ' decline kinds name only the card / bank');
$d = ['kind' => 'zz', 'reason' => 'Billing address (AVS) declined by PayPal rules', 'code' => 'PPAV', 'source' => 'bank', 'issuer' => '', 'card_type' => '', 'brand' => '', 'last4' => '', 'from_gateway' => true, 'customer_why' => 'Your bank declined this payment.', 'customer_todo' => 'Use a regular debit or credit card, or pay with a PayPal account.'];
$nt = decline_customer_notice($d, ['name' => 'X'], ['amount' => 5, 'currency' => 'USD', 'gateway' => 'paypal']);
ok($nt['exact'] === '', 'A bank reason that names the payment service ("... by PayPal rules") is not shown to the customer');
ok(!preg_match($bad, implode(' ', $nt['steps'])) && str_contains(implode(' ', $nt['steps']), 'Use a regular debit or credit card'), 'Risk-signal advice is cleaned: ' . implode(' | ', $nt['steps']));
ok(checkout_postal_kind('SW1A  1AA') === 'GB', 'UK postcode with a double space is accepted');
ok(gw_billing_state(['state' => 'Armed Forces Europe (AE)', 'country' => 'United States']) === 'AE' && gw_billing_state(['state' => 'Guam', 'country' => 'United States']) === 'GU' && gw_billing_state(['state' => 'California', 'country' => 'United States']) === 'CA' && gw_billing_state(['state' => 'Ontario', 'country' => 'Canada']) === 'Ontario', 'US states / territories / APO are sent to the card networks as 2-letter codes');
ok(decline_zip_states('09123') === ['AE'] && decline_zip_states('00802') === ['VI'], 'Military and territory ZIPs map to the right state');
unset($GLOBALS['DECLINE_NO_AI']);
if (in_array('--ai', $argv, true)) {
    foreach ([['kind' => 'call', 'reason' => 'Do not honor', 'code' => '0005'], ['kind' => 'funds', 'reason' => 'Insufficient funds', 'code' => '5120'], ['kind' => 'masked', 'reason' => '', 'code' => '9500']] as $d) {
        $t = decline_ai_advice($d + ['source' => 'bank', 'brand' => 'Visa', 'card_type' => 'debit', 'issuer' => 'Chase'], []);
        ok($t !== '' && !preg_match($bad, $t), 'AI explanation for ' . $d['kind'] . ': ' . $t);
    }
}
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
