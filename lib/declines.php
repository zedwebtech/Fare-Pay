<?php
declare(strict_types=1);

/**
 * Decline explainer: turns the gateway's raw answer stored on an order (PayPal processor
 * response / error issue, NMI response code, Authorize.Net reason code, Stripe decline code)
 * into the exact reason, who declined it (bank / PayPal risk / merchant account setting /
 * customer) and what to do so the retry goes through. Works for old orders too (reads `raw`).
 */

/* [short reason, kind] - kind drives the customer advice (see decline_customer_simple). */
function decline_paypal_codes(): array {
    return [
        '0000' => ['Approved', 'ok'], '00N7' => ['Security code (CVV) check failed - retry with the CVV', 'cvv'],
        '0100' => ['Bank asked for a voice authorization (referral)', 'call'], '0390' => ['Card account not found', 'card_invalid'],
        '0500' => ['Do Not Honor - the bank refused the card', 'call'], '0580' => ['Bank marked the transaction unauthorized', 'call'],
        '0800' => ['Bank response error - reversal required', 'temp'], '0880' => ['Card cryptographic check failed', 'other_card'],
        '0890' => ['Unacceptable PIN', 'other_card'], '0960' => ['Bank system malfunction', 'temp'], '0R00' => ['Payment cancelled', 'retry'],
        '1000' => ['Only a partial amount was authorized', 'funds'], '10BR' => ['Issuer rejected the transaction', 'call'],
        '1300' => ['Invalid data format sent to the bank', 'fix'], '1310' => ['Invalid amount', 'fix'],
        '1312' => ['Invalid transaction for this card / issuer', 'not_allowed'], '1317' => ['Invalid capture date', 'retry'],
        '1320' => ['Currency not accepted by the card', 'not_allowed'], '1330' => ['Invalid card account', 'card_invalid'],
        '1335' => ['Invalid account for recurring payments', 'card_invalid'], '1340' => ['Invalid terminal (merchant set-up)', 'account'],
        '1350' => ['Invalid merchant (merchant account set-up)', 'account'], '1352' => ['Card account restricted or inactive', 'card_invalid'],
        '1360' => ['Bad processing code', 'account'], '1370' => ['Business category (MCC) not allowed for this card', 'not_allowed'],
        '1380' => ['Invalid expiry date', 'expiry'], '1382' => ['Invalid security code (CVV)', 'cvv'],
        '1384' => ['Invalid transaction life cycle', 'retry'], '1390' => ['Invalid order', 'retry'], '1393' => ['Transaction cannot be completed', 'call'],
        '5100' => ['Generic decline - the bank gave no specific reason', 'call'], '5110' => ['Security code (CVV) did not match', 'cvv'],
        '5120' => ['Insufficient funds / credit limit', 'funds'], '5130' => ['Invalid PIN', 'other_card'], '5135' => ['PIN tries exceeded', 'call'],
        '5140' => ['Card closed', 'dead'], '5150' => ['Pick up card - special conditions (card blocked by the bank)', 'dead'],
        '5160' => ['Unauthorized card user', 'call'], '5170' => ['Billing address (AVS) did not match', 'avs'],
        '5180' => ['Invalid or restricted card', 'not_allowed'], '5190' => ['Billing address partially matched (soft AVS)', 'avs'],
        '5200' => ['Duplicate transaction', 'duplicate'], '5210' => ['Invalid transaction', 'call'], '5400' => ['Card expired', 'expiry'],
        '5500' => ['Incorrect PIN - re-enter', 'other_card'], '5650' => ['Bank requires 3-D Secure verification (SCA)', 'threeds'],
        '5700' => ['Transaction not permitted on this card', 'not_allowed'], '5710' => ['Too many attempts on this card', 'velocity'],
        '5800' => ['Reversal rejected', 'temp'], '5900' => ['Invalid issue', 'call'], '5910' => ['Card issuer not available', 'temp'],
        '5920' => ['Card issuer temporarily not available', 'temp'], '5930' => ['Card not activated', 'call'],
        '5950' => ['Card replaced - the bank issued an updated card / number', 'updated'], '6300' => ['Account not on file', 'card_invalid'],
        '7600' => ['Approved, not captured', 'retry'], '7700' => ['3-D Secure error', 'threeds'], '7710' => ['3-D Secure verification failed', 'threeds'],
        '7800' => ['Card BIN error', 'other_card'], '7900' => ['PIN error', 'other_card'], '8000' => ['Processor system error', 'temp'],
        '8010' => ['Processor key error', 'temp'], '8020' => ['Processor configuration error (merchant account)', 'account'],
        '8030' => ['Unsupported operation', 'account'], '8100' => ['Communication error with the bank', 'temp'],
        '8110' => ['Temporary communication error', 'temp'], '8220' => ['Bank system unavailable', 'temp'],
        '9100' => ['Declined - please retry', 'temp'], '9500' => ['Suspected fraud - the bank\'s security system blocked it', 'fraud'],
        '9510' => ['Security violation - the bank\'s security system blocked it', 'fraud'], '9520' => ['Card reported lost or stolen', 'dead'],
        '9530' => ['Hold - call the card issuer', 'call'], '9540' => ['Card refused by the bank', 'call'], '9600' => ['Unrecognized bank response', 'call'],
        'PCNR' => ['Contingencies not resolved', 'threeds'], 'PCVV' => ['Security code (CVV) failure', 'cvv'], 'PP06' => ['Card account closed', 'dead'],
        'PPRN' => ['Re-attempt not permitted on this card', 'other_card'], 'PPAD' => ['Billing address check failed', 'avs'],
        'PPAB' => ['Account blocked by the card issuer', 'call'], 'PPAE' => ['American Express disabled on the merchant account', 'account'],
        'PPAG' => ['Business type not supported for this card', 'not_allowed'], 'PPAI' => ['Amount not compatible', 'fix'],
        'PPAR' => ['Authorization result declined', 'call'], 'PPAU' => ['Business category (MCC) declined', 'not_allowed'],
        'PPAV' => ['Billing address (AVS) declined by PayPal rules', 'avs'], 'PPAX' => ['Amount exceeds the card\'s allowed limit', 'funds'],
        'PPC2' => ['Security code (CVV) declined by PayPal rules', 'cvv'], 'PPCE' => ['Merchant registration incomplete', 'account'],
        'PPCO' => ['Card country not accepted', 'not_allowed'], 'PPCR' => ['Credit error', 'call'], 'PPCT' => ['Card type not supported', 'other_card'],
        'PPCU' => ['Currency not valid for this card', 'not_allowed'], 'PPD3' => ['3-D Secure error', 'threeds'], 'PPDC' => ['Currency conversion not supported', 'not_allowed'],
        'PPDI' => ['Diners card rejected', 'other_card'], 'PPDV' => ['Authorization message declined', 'call'],
        'PPDT' => ['Too many declines on this card - decline threshold reached', 'velocity'], 'PPEF' => ['Card expired', 'expiry'],
        'PPEL' => ['Card used too often in a short time (frequency limit)', 'velocity'], 'PPER' => ['PayPal internal error', 'temp'],
        'PPEX' => ['Expiry date invalid', 'expiry'], 'PPFE' => ['Card already saved', 'retry'], 'PPFI' => ['Invalid card', 'card_invalid'],
        'PPFR' => ['Card restricted', 'not_allowed'], 'PPFV' => ['Card details failed validation', 'fix'], 'PPH1' => ['Processor error', 'temp'],
        'PPIF' => ['Duplicate request', 'retry'], 'PPII' => ['Invalid input', 'fix'], 'PPIM' => ['ID mismatch', 'retry'],
        'PPLR' => ['Late reversal', 'temp'], 'PPMB' => ['Missing business data', 'account'], 'PPMC' => ['Mastercard blocked for this merchant', 'account'],
        'PPNC' => ['Not supported', 'other_card'], 'PPNL' => ['Card network frequency limit reached', 'velocity'], 'PPNM' => ['No merchant ID found', 'account'],
        'PPNT' => ['Network error', 'temp'], 'PPPH' => ['Phone number required', 'fix'], 'PPPI' => ['Invalid product', 'account'],
        'PPPM' => ['Invalid payment method', 'other_card'], 'PPQC' => ['Quasi-cash not supported', 'not_allowed'], 'PPRR' => ['Merchant not registered', 'account'],
        'PPSC' => ['Declined by PayPal risk score', 'paypal_risk'], 'PPSD' => ['Declined (status description)', 'call'], 'PPSE' => ['American Express denied', 'other_card'],
        'PPTT' => ['Transaction type not supported', 'account'], 'PPUA' => ['User not authorized', 'account'], 'PPUC' => ['Currency not supported', 'not_allowed'],
        'PPVC' => ['Currency validation failed', 'fix'], 'PPVE' => ['Validation error', 'fix'], 'PPVT' => ['Virtual terminal not supported', 'account'],
    ];
}
/* PayPal error "issue" names (no processor response). */
function decline_paypal_issues(): array {
    return [
        'INSTRUMENT_DECLINED' => ['The card issuer declined the card', 'call'],
        'PAYMENT_DENIED' => ['The card\'s bank did not approve it - PayPal does not pass on the bank\'s exact reason', 'masked'],
        'TRANSACTION_REFUSED' => ['The card\'s bank refused it - PayPal does not pass on the bank\'s exact reason', 'masked'],
        'PAYEE_BLOCKED_TRANSACTION' => ['Blocked by the merchant PayPal account\'s settings / fraud rules', 'account'],
        'PAYEE_ACCOUNT_RESTRICTED' => ['The merchant PayPal account is restricted', 'account'],
        'PAYEE_ACCOUNT_LOCKED_OR_CLOSED' => ['The merchant PayPal account is locked or closed', 'account'],
        'PAYER_ACCOUNT_RESTRICTED' => ['The buyer\'s PayPal account is restricted', 'other_card'],
        'PAYER_ACCOUNT_LOCKED_OR_CLOSED' => ['The buyer\'s PayPal account is locked or closed', 'other_card'],
        'PAYER_CANNOT_PAY' => ['PayPal says this buyer cannot pay with this method', 'other_card'],
        'PAYER_ACTION_REQUIRED' => ['The bank verification (3-D Secure) was not completed', 'threeds'],
        'ORDER_NOT_APPROVED' => ['The buyer did not finish approving the payment', 'retry'],
        'CARD_EXPIRED' => ['Card expired', 'expiry'], 'CARD_CLOSED' => ['Card closed', 'dead'],
        'MAX_NUMBER_OF_PAYMENT_ATTEMPTS_EXCEEDED' => ['Too many payment attempts', 'velocity'],
        'COMPLIANCE_VIOLATION' => ['Blocked for compliance reasons', 'paypal_risk'],
        'DUPLICATE_INVOICE_ID' => ['Duplicate invoice id (merchant account setting)', 'account'],
        'REDIRECT_PAYER_FOR_ALTERNATE_FUNDING' => ['PayPal asked the buyer to choose another funding source', 'other_card'],
        'DECLINED' => ['The card issuer declined the card', 'call'],
    ];
}
function decline_nmi_codes(): array {
    return [
        '100' => ['Approved', 'ok'], '200' => ['Declined by the bank', 'call'], '201' => ['Do Not Honor', 'call'], '202' => ['Insufficient funds', 'funds'],
        '203' => ['Over limit', 'funds'], '204' => ['Transaction not allowed on this card', 'not_allowed'], '220' => ['Incorrect payment information', 'fix'],
        '221' => ['No such card issuer', 'card_invalid'], '222' => ['No card number on file with the issuer', 'card_invalid'], '223' => ['Card expired', 'expiry'],
        '224' => ['Invalid expiration date', 'expiry'], '225' => ['Invalid security code (CVV)', 'cvv'], '226' => ['Invalid PIN', 'other_card'],
        '240' => ['Call the card issuer for further information', 'call'], '250' => ['Pick up card', 'dead'], '251' => ['Lost card', 'dead'],
        '252' => ['Stolen card', 'dead'], '253' => ['Card flagged by the bank as fraudulent', 'dead'], '260' => ['Declined with further instructions available', 'call'],
        '261' => ['Declined - stop all recurring payments', 'other_card'], '262' => ['Declined - stop this recurring program', 'other_card'],
        '263' => ['Declined - update cardholder data', 'updated'], '264' => ['Declined - retry in a few days', 'temp'],
        '300' => ['Rejected by the gateway (merchant fraud / filter settings)', 'account'], '400' => ['Processor error', 'temp'],
        '410' => ['Invalid merchant configuration', 'account'], '411' => ['Merchant account is inactive', 'account'], '420' => ['Communication error', 'temp'],
        '421' => ['Communication error with the issuer', 'temp'], '430' => ['Duplicate transaction at the processor', 'duplicate'],
        '440' => ['Processor format error', 'fix'], '441' => ['Invalid transaction information', 'fix'], '460' => ['Processor feature not available', 'account'],
        '461' => ['Card type not supported by the merchant account', 'other_card'],
    ];
}
function decline_authnet_codes(): array {
    return [
        '1' => ['Approved', 'ok'], '2' => ['Declined by the bank', 'call'], '3' => ['Bank referral - call the issuer', 'call'], '4' => ['Pick up card', 'dead'],
        '5' => ['Invalid amount', 'fix'], '6' => ['Invalid card number', 'fix'], '7' => ['Invalid expiration date', 'expiry'], '8' => ['Card expired', 'expiry'],
        '11' => ['Duplicate transaction (Authorize.Net duplicate window)', 'duplicate'], '13' => ['Invalid API login (merchant account)', 'account'],
        '17' => ['Card type not accepted by the merchant account', 'other_card'], '27' => ['Billing address (AVS) mismatch', 'avs'],
        '28' => ['Card type not accepted by the merchant account', 'other_card'], '37' => ['Invalid card number', 'fix'],
        '44' => ['Declined by the merchant\'s CVV filter (Authorize.Net setting)', 'cvv'], '45' => ['Declined by the merchant\'s AVS/CVV filter (Authorize.Net setting)', 'avs'],
        '65' => ['Declined by the merchant\'s CVV filter (Authorize.Net setting)', 'cvv'], '78' => ['Invalid security code (CVV)', 'cvv'],
        '127' => ['Billing address (AVS) mismatch - auto-voided', 'avs'], '141' => ['Declined by fraud detection', 'account'], '145' => ['Declined by fraud detection', 'account'],
        '165' => ['Security code (CVV) mismatch - auto-voided', 'cvv'], '250' => ['Blocked by the Authorize.Net fraud filter (blocked IP)', 'account'],
        '251' => ['Declined by the Authorize.Net Fraud Detection Suite filter', 'account'], '252' => ['Held for review by fraud filters', 'account'],
        '253' => ['Held for review by fraud filters', 'account'], '254' => ['Declined after fraud review', 'account'],
    ];
}
function decline_stripe_codes(): array {
    return [
        'insufficient_funds' => ['Insufficient funds', 'funds'], 'lost_card' => ['Card reported lost', 'dead'], 'stolen_card' => ['Card reported stolen', 'dead'],
        'pickup_card' => ['Pick up card', 'dead'], 'fraudulent' => ['Suspected fraud (bank)', 'fraud'], 'do_not_honor' => ['Do Not Honor', 'call'],
        'generic_decline' => ['Generic decline - no reason given by the bank', 'call'], 'card_velocity_exceeded' => ['Card limit / velocity exceeded', 'velocity'],
        'expired_card' => ['Card expired', 'expiry'], 'incorrect_cvc' => ['Security code (CVV) incorrect', 'cvv'], 'invalid_cvc' => ['Security code (CVV) invalid', 'cvv'],
        'incorrect_zip' => ['ZIP / postal code did not match', 'avs'], 'incorrect_number' => ['Card number incorrect', 'fix'], 'invalid_expiry_year' => ['Expiry year invalid', 'expiry'],
        'processing_error' => ['Processing error', 'temp'], 'try_again_later' => ['Bank asked to try again later', 'temp'], 'authentication_required' => ['3-D Secure authentication required', 'threeds'],
        'card_not_supported' => ['Card not supported for this purchase', 'not_allowed'], 'currency_not_supported' => ['Currency not supported by the card', 'not_allowed'],
        'transaction_not_allowed' => ['Transaction not allowed on this card', 'not_allowed'], 'restricted_card' => ['Restricted card', 'not_allowed'],
        'call_issuer' => ['Call the card issuer', 'call'], 'security_violation' => ['Security violation (bank)', 'fraud'], 'withdrawal_count_limit_exceeded' => ['Card limit exceeded', 'funds'],
        'duplicate_transaction' => ['Duplicate transaction', 'duplicate'], 'merchant_blacklist' => ['Blocked by the merchant Stripe Radar rules', 'account'],
    ];
}
function decline_avs_text(string $c): array {
    $c = strtoupper(trim($c));
    $m = ['Y' => ['address + ZIP match', true], 'X' => ['address + ZIP match', true], 'D' => ['address + ZIP match', true], 'F' => ['address + ZIP match', true], 'M' => ['address + ZIP match', true],
          'A' => ['address matches, ZIP does not', false], 'B' => ['address matches, ZIP not checked', null], 'Z' => ['ZIP matches, address does not', false],
          'W' => ['ZIP matches, address does not', false], 'P' => ['ZIP matches, address not checked', null], 'N' => ['no match', false],
          'C' => ['no match', false], 'U' => ['not available', null], 'R' => ['retry - bank system unavailable', null], 'S' => ['not supported by bank', null],
          'G' => ['not supported (non-US bank)', null], 'I' => ['not verified (international)', null], 'E' => ['not allowed for this card type', null], 'L' => ['name + ZIP match', true]];
    return $c === '' ? [] : ['code' => $c, 'text' => $m[$c][0] ?? 'code ' . $c, 'ok' => $m[$c][1] ?? null];
}
function decline_cvv_text(string $c): array {
    $c = strtoupper(trim($c));
    $m = ['M' => ['match', true], 'N' => ['no match', false], 'P' => ['not processed', null], 'S' => ['not on card / not sent', null], 'U' => ['issuer not certified', null],
          'X' => ['no response', null], 'E' => ['error', null], 'I' => ['not verified', null], 'D' => ['flagged suspicious by the bank', false], '0' => ['match', true], '1' => ['no match', false]];
    return $c === '' ? [] : ['code' => $c, 'text' => $m[$c][0] ?? 'code ' . $c, 'ok' => $m[$c][1] ?? null];
}

/* "JPMORGAN CHASE BANK, N.A." -> "JPMorgan Chase Bank, N.A."; drops a cut-off "(CANADA BRANC" tail. */
function decline_issuer_name(string $s): string {
    $s = trim(preg_replace('/\s*\([^)]*$/', '', trim($s)));
    $lower = ['of', 'the', 'and', 'de', 'la', 'del', 'du', 'des', 'for', 'y'];
    $title = ['one', 'new', 'inc', 'ltd', 'bay', 'old', 'pay', 'big', 'red', 'sun', 'ann', 'all', 'mid', 'art'];
    $out = [];
    foreach (preg_split('/(\s+|[-\/&(),])/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $w) {
        $l = strtolower($w);
        if ($w === '' || !preg_match('/[a-z]/i', $w)) { $out[] = $w; continue; }
        if ($l === 'jpmorgan') $out[] = 'JPMorgan';
        elseif ($out && in_array($l, $lower, true)) $out[] = $l;
        elseif (str_contains($w, '.') || (strlen($w) <= 3 && !in_array($l, $title, true) && !in_array($l, $lower, true))) $out[] = strtoupper($w);
        else $out[] = ucfirst($l);
    }
    return implode('', $out);
}

/* Customer wording for each kind: [short reason, what to do]. Plain and brief - never names
 * the gateway or explains who is (not) responsible. */
function decline_customer_simple(string $kind): array {
    $approve = 'Please contact your bank to approve this payment, then press Retry Payment.';
    return [
        'fraud'       => ['Your bank blocked this payment as a security precaution.', $approve],
        'call'        => ['Your bank declined this payment.', $approve],
        'masked'      => ['Your card\'s bank did not approve this payment. Nothing was charged.', $approve],
        'funds'       => ['Your bank declined this payment due to insufficient funds or credit limit.', 'Please use another card, or contact your bank, then press Retry Payment.'],
        'cvv'         => ['The security code (CVV) entered is incorrect.', 'Please press Retry Payment and enter the CVV exactly as printed on your card.'],
        'avs'         => ['The billing address does not match the address your bank has on file.', 'Please press Retry Payment and enter your billing address and ZIP code exactly as on your card statement.'],
        'expiry'      => ['The card has expired or the expiry date is incorrect.', 'Please check the expiry date, or use another card.'],
        'dead'        => ['This card can no longer be used (blocked, lost or closed).', 'Please use another card.'],
        'other_card'  => ['This card cannot be used for this payment.', 'Please use another card.'],
        'not_allowed' => ['Your bank does not allow this type of payment on this card.', 'Please ask your bank to allow online payments on the card, or use another card.'],
        'card_invalid'=> ['Your bank reports this card is invalid or not active.', 'Please contact your bank, or use another card.'],
        'updated'     => ['Your bank has issued a new card for this account.', 'Please use your new card.'],
        'velocity'    => ['This card was tried too many times in a short time.', 'Please wait a little or contact your bank to approve it, then press Retry Payment.'],
        'threeds'     => ['The bank verification step was not completed.', 'Please press Retry Payment and approve the payment when your bank asks.'],
        'temp'        => ['Your bank could not be reached right now.', 'Please wait a minute and press Retry Payment.'],
        'duplicate'   => ['This looks like a duplicate of a payment you just made.', 'Please check your bank statement before trying again.'],
        'paypal_risk' => ['Your card was not approved by the card security check. Nothing was charged.', 'Check that your name, billing address and ZIP code match your card statement exactly, then press Retry Payment - or use a different card.'],
        'processor'   => ['Your card was not approved by the card security check. Nothing was charged.', 'Check that your name, billing address and ZIP code match your card statement exactly, then press Retry Payment - or use a different card.'],
        'account'     => ['This payment could not be processed right now.', 'Please try again in a few minutes, or use another card.'],
        'fix'         => ['Some card details were not accepted.', 'Please press Retry Payment and re-enter your card number, expiry date and CVV.'],
        'retry'       => ['The payment was not completed.', 'Please press Retry Payment to try again.'],
    ][$kind] ?? ['Your bank declined this payment.', $approve];
}

/* Who declined it, by kind: bank (red), PayPal risk (red), merchant account setting (amber), not finished (slate). */
function decline_kind_source(string $kind): string {
    if ($kind === 'ok') return 'approved';
    if ($kind === 'account') return 'account';
    if ($kind === 'paypal_risk' || $kind === 'processor') return 'processor';
    if ($kind === 'masked') return 'bank';
    if (in_array($kind, ['retry', 'threeds'], true)) return 'customer';
    return 'bank';
}

/* Main entry: explain one order's outcome. */
function decline_info(array $o): array {
    $gw = strtolower((string)($o['gateway'] ?? ''));
    $raw = json_decode((string)($o['raw'] ?? ''), true);
    $raw = is_array($raw) ? $raw : [];
    return decline_explain($gw, $raw, (string)($o['error_message'] ?? ''), $o);
}
function decline_explain(string $gw, array $raw, string $fallback, array $o = []): array {
    $r = ['code' => '', 'gw_text' => '', 'ref' => '', 'card' => '', 'brand' => '', 'last4' => '', 'card_type' => '', 'issuer' => '', 'avs' => [], 'cvv' => [], 'advice' => '', 'threeds' => '', 'kind' => '', 'reason' => '', 'gateway' => $gw];
    if ($gw === 'paypal') {
        $card = $raw['payment_source']['card'] ?? [];
        if ($card) {
            $r['brand'] = decline_brand_name((string)($card['brand'] ?? ''));
            $r['last4'] = (string)($card['last_digits'] ?? '');
            $r['card_type'] = strtolower((string)($card['type'] ?? ''));
            $r['card'] = trim($r['brand'] . ' ' . ($r['last4'] !== '' ? "\u{2022}\u{2022}\u{2022}\u{2022} " . $r['last4'] : ''));
            $r['issuer'] = decline_issuer_name((string)($card['bin_details']['issuing_bank'] ?? ''));
            $ar = $card['authentication_result'] ?? [];
            if ($ar) $r['threeds'] = 'liability shift ' . strtolower((string)($ar['liability_shift'] ?? '-')) . (isset($ar['three_d_secure']['authentication_status']) ? ', auth ' . $ar['three_d_secure']['authentication_status'] : '');
        }
        $cap = $raw['purchase_units'][0]['payments']['captures'][0] ?? ($raw['purchase_units'][0]['payments']['authorizations'][0] ?? (isset($raw['processor_response']) ? $raw : []));
        $pr = $cap['processor_response'] ?? [];
        $r['ref'] = (string)($cap['id'] ?? ($raw['debug_id'] ?? ''));
        if ($pr) {
            $r['code'] = (string)($pr['response_code'] ?? '');
            $r['avs'] = decline_avs_text((string)($pr['avs_code'] ?? ''));
            $r['cvv'] = decline_cvv_text((string)($pr['cvv_code'] ?? ''));
            $adv = (string)($pr['payment_advice_code'] ?? '');
            $advTxt = ['01' => 'new card details available', '02' => 'try again later', '03' => 'do not try this card again', '21' => 'stop recurring payments'][$adv] ?? '';
            $r['advice'] = $advTxt === '' ? '' : $adv . ' - ' . $advTxt;
        }
        $issue = strtoupper((string)($raw['details'][0]['issue'] ?? ''));
        $capSt = strtoupper((string)($cap['status'] ?? ''));
        if ($r['code'] !== '' && $r['code'] !== '0000' && isset(decline_paypal_codes()[$r['code']])) {
            [$r['reason'], $r['kind']] = decline_paypal_codes()[$r['code']];
            $r['gw_text'] = $r['code'];
        } elseif ($capSt === 'COMPLETED' || $r['code'] === '0000') {
            $r['kind'] = 'ok'; $r['reason'] = 'Approved';
        } elseif ($issue !== '') {
            [$r['reason'], $r['kind']] = decline_paypal_issues()[$issue] ?? [(string)($raw['details'][0]['description'] ?? $issue), 'call'];
            $r['gw_text'] = $issue; $r['code'] = $issue;
            if ($r['ref'] === '') $r['ref'] = (string)($raw['debug_id'] ?? '');
        } elseif ($capSt === 'DECLINED') {
            $r['kind'] = 'call'; $r['reason'] = $r['code'] !== '' ? 'Declined by the bank (code ' . $r['code'] . ')' : 'The card issuer declined the card'; $r['gw_text'] = $r['code'] ?: 'DECLINED';
        }
    } elseif ($gw === 'nmi') {
        $code = (string)($raw['response_code'] ?? '');
        $r['code'] = $code; $r['gw_text'] = (string)($raw['responsetext'] ?? ''); $r['ref'] = (string)($raw['transactionid'] ?? '');
        $r['avs'] = decline_avs_text((string)($raw['avsresponse'] ?? '')); $r['cvv'] = decline_cvv_text((string)($raw['cvvresponse'] ?? ''));
        if ($code !== '') [$r['reason'], $r['kind']] = decline_nmi_codes()[$code] ?? [($r['gw_text'] ?: 'Declined (code ' . $code . ')'), (int)$code >= 300 ? 'temp' : 'call'];
    } elseif ($gw === 'authnet') {
        $tr = $raw['transactionResponse'] ?? [];
        $rc = (string)($tr['responseCode'] ?? '');
        $err = $tr['errors'][0] ?? ($raw['messages']['message'][0] ?? []);
        $code = (string)($err['errorCode'] ?? ($err['code'] ?? ''));
        $r['code'] = $code; $r['gw_text'] = (string)($err['errorText'] ?? ($err['text'] ?? '')); $r['ref'] = (string)($tr['transId'] ?? '');
        $r['avs'] = decline_avs_text((string)($tr['avsResultCode'] ?? '')); $r['cvv'] = decline_cvv_text((string)($tr['cvvResultCode'] ?? ''));
        if (!empty($tr['accountNumber'])) { $r['brand'] = decline_brand_name((string)($tr['accountType'] ?? '')); $r['last4'] = substr((string)$tr['accountNumber'], -4); $r['card'] = trim($r['brand'] . " \u{2022}\u{2022}\u{2022}\u{2022} " . $r['last4']); }
        if ($rc === '1') { $r['kind'] = 'ok'; $r['reason'] = 'Approved'; }
        elseif ($code !== '') [$r['reason'], $r['kind']] = decline_authnet_codes()[$code] ?? [($r['gw_text'] ?: 'Declined (code ' . $code . ')'), 'call'];
    } elseif ($gw === 'stripe') {
        $le = $raw['last_payment_error'] ?? ($raw['error'] ?? []);
        $dc = (string)($le['decline_code'] ?? ($le['code'] ?? ''));
        $r['code'] = $dc; $r['gw_text'] = (string)($le['message'] ?? ''); $r['ref'] = (string)($raw['id'] ?? '');
        $cd = $le['payment_method']['card'] ?? [];
        if ($cd) { $r['brand'] = decline_brand_name((string)($cd['brand'] ?? '')); $r['last4'] = (string)($cd['last4'] ?? ''); $r['card_type'] = strtolower((string)($cd['funding'] ?? '')); $r['card'] = trim($r['brand'] . " \u{2022}\u{2022}\u{2022}\u{2022} " . $r['last4']); $r['cvv'] = decline_cvv_text(($cd['checks']['cvc_check'] ?? '') === 'pass' ? 'M' : (($cd['checks']['cvc_check'] ?? '') === 'fail' ? 'N' : '')); }
        if ($dc !== '') [$r['reason'], $r['kind']] = decline_stripe_codes()[$dc] ?? [($r['gw_text'] ?: $dc), 'call'];
        elseif (($raw['status'] ?? '') === 'succeeded') { $r['kind'] = 'ok'; $r['reason'] = 'Approved'; }
    } elseif ($raw && ($o['status'] ?? '') === 'failed') {
        // Gateways without their own parser (QuickBooks, custom): use the gateway's own message.
        $msg = trim((string)($raw['message'] ?? ($raw['errors'][0]['message'] ?? ($raw['errors'][0]['detail'] ?? ($raw['error']['message'] ?? ($raw['response_text'] ?? ''))))));
        $code = (string)($raw['decline_code'] ?? ($raw['response_code'] ?? ($raw['errors'][0]['code'] ?? ($raw['error']['code'] ?? ''))));
        if ($msg !== '') {
            $r['gw_text'] = $msg; $r['reason'] = rtrim($msg, '. '); $r['kind'] = decline_kind_from_text($msg);
            $r['code'] = preg_match('/^[\w-]{1,16}$/', $code) ? $code : '';
            $r['ref'] = (string)($raw['transaction_id'] ?? ($raw['id'] ?? ''));
        }
    }
    $st = (string)($o['status'] ?? '');
    $r['from_gateway'] = $r['kind'] !== '';
    if ($r['kind'] === '' && $st === 'failed') {
        // Older rows / gateways without a structured answer: classify the stored message.
        $r['kind'] = decline_kind_from_text($fallback);
        $r['reason'] = $fallback !== '' ? $fallback : 'Declined';
        $r['gw_text'] = $r['gw_text'] ?: $fallback;
    }
    // Bank / brand from the card's first 6 digits (built-in lookup) when the gateway did not say.
    $bin = ($r['issuer'] === '' || $r['brand'] === '') ? bin_lookup((string)($o['card_first6'] ?? '')) : null;
    if ($bin) {
        $iss = preg_match('/HDQTRS|HEADQUARTERS|CENTER OWNED|^UNKNOWN|^N\/?A$|^TEST\b|ISSUER$|^PRIVATE LABEL/i', $bin['issuer']) ? '' : $bin['issuer'];
        if ($r['issuer'] === '' && $iss !== '') $r['issuer'] = decline_issuer_name($iss);
        if ($r['card_type'] === '') $r['card_type'] = $bin['type'];
    }
    if ($r['last4'] === '' && !empty($o['card_last4'])) $r['last4'] = (string)$o['card_last4'];
    if ($r['brand'] === '') $r['brand'] = decline_brand_name((string)($o['card_brand'] ?? '') ?: (string)($bin['brand'] ?? ''));
    if ($r['card'] === '' && $r['last4'] !== '') $r['card'] = trim($r['brand'] . " \u{2022}\u{2022}\u{2022}\u{2022} " . $r['last4']);
    $r['source'] = $r['kind'] === '' ? ($st === 'paid' ? 'approved' : 'unknown') : decline_kind_source($r['kind']);
    [$r['customer_why'], $r['customer_todo']] = decline_customer_simple($r['kind'] ?: 'call');
    $r['customer'] = $r['customer_why'] . ' ' . $r['customer_todo'];
    $r['retry_same_card'] = !in_array($r['kind'], ['dead', 'other_card', 'account'], true);
    return $r;
}

/* Kind of decline from a free-text gateway message. */
function decline_kind_from_text(string $t): string {
    $f = strtolower($t);
    foreach (['duplicate attempt' => 'duplicate', 'duplicate' => 'duplicate', 'insufficient' => 'funds', 'over limit' => 'funds', 'cvv' => 'cvv', 'security code' => 'cvv', 'cvc' => 'cvv',
        'avs' => 'avs', 'address' => 'avs', 'expired' => 'expiry', 'expiration' => 'expiry', 'fraud review' => 'account', 'stolen' => 'dead', 'lost' => 'dead', 'pick up' => 'dead',
        'fraud' => 'fraud', 'do not honor' => 'call', 'not permitted' => 'not_allowed', 'not allowed' => 'not_allowed', 'invalid card' => 'card_invalid', 'paypal declined' => 'processor'] as $k => $kind) {
        if (str_contains($f, $k)) return $kind;
    }
    return 'call';
}

/* "AMEX" / "american_express" / "MASTER_CARD" -> "American Express" / "Mastercard". */
function decline_brand_name(string $b): string {
    $k = strtoupper(preg_replace('/[^a-z]/i', '', $b));
    if ($k === '') return '';
    $map = ['AMEX' => 'American Express', 'AMERICANEXPRESS' => 'American Express', 'MASTERCARD' => 'Mastercard', 'MC' => 'Mastercard', 'VISA' => 'Visa',
        'DISCOVER' => 'Discover', 'DINERS' => 'Diners Club', 'DINERSCLUB' => 'Diners Club', 'DINERSCLUBINTERNATIONAL' => 'Diners Club', 'JCB' => 'JCB',
        'CHINAUNIONPAY' => 'UnionPay', 'UNIONPAY' => 'UnionPay', 'MAESTRO' => 'Maestro', 'ELO' => 'Elo', 'HIPER' => 'Hiper', 'RUPAY' => 'RuPay'];
    return $map[$k] ?? ucwords(strtolower(str_replace('_', ' ', trim($b))));
}

/* Everything the customer is told after a decline: which card, the exact reason, and numbered
 * steps to get the payment approved. */
function decline_customer_notice(array $d, array $company, array $o): array {
    $amt = money((float)($o['amount'] ?? 0), (string)($o['currency'] ?? 'USD'));
    $co = (string)($company['name'] ?? 'the merchant');
    $bank = $d['issuer'] !== '' ? $d['issuer'] : 'your bank';
    $card = '';
    $ct = in_array($d['card_type'], ['credit', 'debit', 'prepaid'], true) ? $d['card_type'] : '';
    if ($d['last4'] !== '' || $d['brand'] !== '') {
        $card = 'Your ' . trim(($d['brand'] !== '' ? $d['brand'] : 'card') . ' ' . ($ct !== '' && $d['brand'] !== '' ? $ct . ' card' : ($d['brand'] !== '' ? 'card' : '')))
            . ($d['last4'] !== '' ? ' ending ' . $d['last4'] : '') . ($d['issuer'] !== '' ? ', issued by ' . $d['issuer'] : '');
    }
    $kind = $d['kind'] ?: 'call';
    $bankKinds = ['call', 'fraud', 'funds', 'cvv', 'avs', 'expiry', 'dead', 'not_allowed', 'card_invalid', 'updated', 'velocity', 'threeds', 'duplicate', 'other_card'];
    $exact = '';
    if (in_array($kind, $bankKinds, true) && $d['reason'] !== '' && $d['source'] === 'bank' && !empty($d['from_gateway']) && strcasecmp(rtrim($d['reason'], '. '), rtrim($d['customer_why'], '. ')) !== 0) {
        $exact = rtrim($d['reason'], '. ') . (preg_match('/^[0-9A-Z]{3,5}$/', $d['code']) && !str_contains($d['reason'], $d['code']) ? ' (code ' . $d['code'] . ')' : '');
    }
    $retry = 'Press Retry Payment below and pay again.';
    $callBank = 'Call ' . $bank . ' on the phone number printed on the back of your card.';
    $tell = 'Tell them you are making an online payment of ' . $amt . ' to ' . $co . ' and ask them to approve it';
    $rfx = in_array($kind, ['masked', 'processor', 'paypal_risk'], true) ? array_slice(array_values(array_unique(array_filter(array_map(fn($f) => $f['fix'], decline_risk_signals($o)['flags'])))), 0, 2) : []; // the 2 most important fixes; retry advice always stays
    $noRepeat = array_filter($rfx, fn($x) => stripos($x, 'retrying') !== false) ? '' : 'Please do not try the same card many times in a row - repeated attempts can block it for a while.';
    $steps = match ($kind) {
        'call' => [$callBank, $tell . '.', $retry],
        'fraud' => [$callBank, $tell . ' and remove the security block on the card.', $retry],
        'not_allowed' => [$callBank, 'Ask them to allow online and international payments on this card for ' . $co . '.', $retry . ' Or use another card.'],
        'card_invalid' => [$callBank . ' Ask them to check that the card is active.', $retry . ' Or use another card.'],
        'velocity' => ['Wait about 30 minutes before trying this card again - or ' . lcfirst($callBank) . ' and ask them to approve the payment.', $retry],
        'funds' => ['Check the available balance or credit limit on this card.', 'Use another card, or ask ' . $bank . ' to raise the limit.', $retry],
        'cvv' => [$retry, 'Enter the security code exactly as printed on the card (3 digits on the back' . ($d['brand'] === 'American Express' ? ', or 4 digits on the front for American Express' : '') . ').'],
        'avs' => [$retry, 'Enter your billing address and ZIP code exactly as they appear on your card statement.'],
        'expiry' => ['Check the expiry date on the card - it may have expired.', $retry . ' Or use another card.'],
        'dead', 'other_card' => ['This card cannot be used for this payment. Please use a different card.', $retry],
        'updated' => ['Your bank has issued a new card for this account - please use the new card.', $retry],
        'threeds' => [$retry, 'When your bank asks you to verify (a code by SMS or in your banking app), complete that step.'],
        'temp' => ['Wait one minute.', $retry],
        'duplicate' => ['Check your bank statement first - this may be a repeat of a payment you just made.', 'Only if it was not charged: ' . lcfirst($retry)],
        'masked' => array_values(array_filter([
            $callBank,
            $tell . ' and remove any security block on the card.',
            ...$rfx,
            $retry . ' You can also use a different card.',
            ($o['gateway'] ?? '') === 'paypal' ? 'Or choose one of the other payment options on the checkout page.' : '',
            $noRepeat,
        ])),
        'processor', 'paypal_risk' => array_values(array_filter([
            ...$rfx,
            'Check that your name, billing address, ZIP code, email and phone number match your card statement exactly.',
            $retry . ' You can also use a different card.',
            ($o['gateway'] ?? '') === 'paypal' ? 'Or choose one of the other payment options on the checkout page.' : '',
            $noRepeat,
        ])),
        default => [$d['customer_todo']],
    };
    // Customers only ever hear about their card and their bank: no payment-service names, store settings or filters.
    $svc = '/paypal|authori[sz]e\.?net|\bnmi\b|stripe|braintree|processor|gateway|merchant|filter|\brules\b|setting|fare\s*pay/i';
    if ($exact !== '' && preg_match($svc, $exact)) $exact = '';
    $clean = fn(string $t): string => trim((string)preg_replace(['/,?\s*(?:or\s+)?(?:pay|paying)\s+(?:with|from)\s+a\s+paypal\s+account/i', '/\s+,/', '/\s{2,}/'], ['', ',', ' '], $t));
    $out = []; $seen = [];
    foreach ($steps as $st) {
        $st = $clean((string)$st);
        if ($st === '' || preg_match($svc, $st)) continue;
        $k = strtolower(preg_replace('/[^a-z]/i', '', $st));
        if (isset($seen[$k])) continue;
        $seen[$k] = 1; $out[] = $st;
    }
    $steps = count($out) > 6 ? array_merge(array_slice($out, 0, 5), [end($out)]) : $out; // the closing advice always stays
    if (!$steps) $steps = [$callBank, $retry . ' Or use a different card.'];
    return ['card' => $card, 'why' => $clean($d['customer_why']), 'exact' => $exact, 'steps' => $steps];
}

/* "Visa •••• 4242 · JPMorgan Chase Bank" for the customer's decline notice ('' when unknown). */
function decline_card_line(array $d): string {
    return implode(" \u{00B7} ", array_filter([trim((string)($d['card'] ?? '')), trim((string)($d['issuer'] ?? ''))]));
}

/* One short admin label: "Bank declined: Suspected fraud (9500)". */
function decline_short(array $o): string {
    $d = decline_info($o);
    if (($d['source'] ?? '') === 'approved' || $d['reason'] === '') return '';
    return decline_badge_label($d['source']) . ': ' . $d['reason'] . ($d['code'] !== '' && !str_contains($d['reason'], $d['code']) ? ' (' . $d['code'] . ')' : '');
}
function decline_badge_label(string $source): string {
    return ['bank' => 'Bank declined', 'processor' => 'PayPal declined', 'account' => 'Account setting', 'customer' => 'Not completed', 'approved' => 'Bank approved'][$source] ?? 'Declined';
}

/* Small reason pill under a Failed status in transaction lists. */
function decline_reason_chip(array $o): string {
    if ((string)($o['status'] ?? '') !== 'failed') return '';
    $d = decline_info($o);
    if ($d['reason'] === '') return '';
    $cls = $d['source'] === 'account' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-rose-50 text-rose-700 border-rose-200';
    $txt = mb_strimwidth($d['reason'], 0, 46, "\u{2026}");
    return '<span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full border whitespace-nowrap ' . $cls . '" data-testid="decline-chip-' . h((string)$o['uid']) . '" title="' . h(decline_badge_label($d['source']) . ': ' . $d['reason'] . ($d['code'] !== '' ? ' (code ' . $d['code'] . ')' : '') . ' - ' . $d['customer_todo']) . '">' . h($txt) . ($d['code'] !== '' && !str_contains($d['reason'], $d['code']) ? ' <span class="font-normal opacity-70">' . h($d['code']) . '</span>' : '') . '</span>';
}

/* "Payment Gateway Log": every attempt for this purchase in plain English (admin). */
function payment_gateway_log_html(array $o): string {
    $rows = order_retry_attempts($o); $rows[] = $o;
    usort($rows, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']) ?: ((int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0)));
    $rows = array_values(array_filter($rows, fn($a) => in_array((string)$a['status'], ['failed', 'paid', 'disputed', 'refunded', 'partially_refunded'], true) || trim((string)($a['raw'] ?? '')) !== ''));
    if (!$rows || (count($rows) === 1 && (string)$o['status'] !== 'failed' && decline_info($o)['source'] !== 'approved')) return '';
    $who = trim((string)($o['customer_name'] ?? '')) ?: 'the customer';
    $h = '<div class="mt-4 rounded-xl border border-slate-200 bg-white px-4 py-3" data-testid="gateway-log">';
    $h .= '<p class="text-sm font-bold text-slate-800">&#9776; Payment Gateway Log <span class="font-normal text-slate-400 text-xs">&mdash; every attempt by ' . h($who) . (!empty($o['customer_email']) ? ' (' . h((string)$o['customer_email']) . ')' : '') . ', in plain English</span></p><div class="mt-3 space-y-2">';
    $gwNames = ['paypal' => 'PayPal', 'nmi' => 'NMI', 'authnet' => 'Authorize.Net', 'stripe' => 'Stripe'];
    foreach ($rows as $a) {
        $d = decline_info($a);
        $src = (string)$a['status'] === 'failed' ? ($d['source'] === 'approved' || $d['source'] === 'unknown' ? 'bank' : $d['source']) : 'approved';
        $tone = ['approved' => 'border-emerald-300 bg-emerald-50/70', 'account' => 'border-amber-300 bg-amber-50/70', 'customer' => 'border-slate-300 bg-slate-50'][$src] ?? 'border-rose-300 bg-rose-50/70';
        $pill = ['approved' => 'bg-emerald-600', 'account' => 'bg-amber-500', 'customer' => 'bg-slate-500'][$src] ?? 'bg-rose-600';
        $gwn = $gwNames[(string)$a['gateway']] ?? gateway_display_name((string)$a['gateway']);
        $ref = $d['ref'] !== '' ? ' (ref ' . h($d['ref']) . ')' : '';
        $rsn = rtrim($d['reason'], '. ');
        $gt = rtrim($d['gw_text'], '. ');
        $gwTxt = '<b>' . h($rsn) . '</b>' . ($gt !== '' && $gt !== $d['code'] && $gt !== $rsn ? ' &ldquo;' . h($gt) . '&rdquo;' : '') . ($d['code'] !== '' && !str_contains($rsn, $d['code']) ? ' (code ' . h($d['code']) . ')' : '');
        $lp = (string)$a['status'] === 'failed' ? decline_later_paid($a) : null;
        $line = match ($src) {
            'approved' => 'The bank approved the payment' . $ref . '.',
            'account' => 'The payment was stopped by a setting on the merchant\'s ' . h($gwn) . ' account: ' . $gwTxt . $ref . '. This is not the customer\'s card - check the account setting below.',
            'processor' => $gwTxt . $ref . '. It was not the bank and nothing in ' . brand_name() . ' blocked it.',
            'customer' => 'The payment was not completed: ' . $gwTxt . $ref . '. Nothing was charged.',
            default => $d['kind'] === 'masked'
                ? 'Declined on the card / bank side: ' . $gwTxt . $ref . '. PayPal uses this answer when the card\'s bank or its fraud check does not approve the payment, and by privacy rules it does not share the bank\'s exact reason. Nothing in ' . brand_name() . ' blocked it.' . ($lp ? ' <b>Confirmed bank side:</b> the customer paid on a later try once the bank approved it.' : '')
                : 'The customer\'s bank' . ($d['issuer'] !== '' ? ' (' . h($d['issuer']) . ')' : '') . ' declined the card: ' . $gwTxt . $ref . '. This is on the card / bank side, not the store - nothing in ' . brand_name() . ' blocked it.',
        };
        $chips = [];
        if ($d['card'] !== '') $chips[] = ['&#128179; ' . h($d['card']), null];
        if ($d['ref'] !== '') $chips[] = ['Gateway ref ' . h($d['ref']), null];
        if ($d['code'] !== '') $chips[] = ['Gateway code ' . h($d['code']), null];
        if ($d['avs']) {
            // The AVS letter is the card bank's own answer. On an APPROVED payment a partial match is a note (amber), not an error.
            $avsOk = $d['avs']['ok'];
            if ($avsOk === false && $src === 'approved' && in_array($d['avs']['code'], ['A', 'W', 'Z'], true)) $avsOk = 'warn';
            $typedZip = trim((string)((json_decode((string)($a['billing_json'] ?? ''), true) ?: [])['zip'] ?? ''));
            $chips[] = ['AVS ' . h($d['avs']['code']) . ' &mdash; ' . h($d['avs']['text']) . ($avsOk === 'warn' ? ' (bank\'s answer)' : ''), $avsOk];
            if ($typedZip !== '' && $avsOk !== true) $chips[] = ['ZIP typed by customer: ' . h($typedZip), null];
        }
        if ($d['cvv']) $chips[] = ['CVV ' . h($d['cvv']['code']) . ' &mdash; ' . h($d['cvv']['text']), $d['cvv']['ok']];
        if ($d['advice'] !== '') $chips[] = ['Bank advice ' . h($d['advice']), str_contains($d['advice'], 'do not') ? false : null];
        if ($d['threeds'] !== '') $chips[] = ['3-D Secure: ' . h($d['threeds']), null];
        if ($lp) $chips[] = ['&#10003; Paid later ' . h(date('M j, H:i', strtotime((string)$lp['created_at']))) . ' (' . h((string)$lp['uid']) . ') - the bank approved the retry', true];
        $uid = (string)$a['uid'];
        $h .= '<div class="rounded-xl border-2 ' . $tone . ' px-3 py-2.5" data-testid="gateway-log-row-' . h($uid) . '">';
        $h .= '<div class="flex items-start gap-2 flex-wrap"><span class="text-[11px] font-bold text-white px-2 py-0.5 rounded-md ' . $pill . '" data-testid="gateway-log-source-' . h($uid) . '">' . h(decline_badge_label($src)) . '</span><span class="text-sm text-slate-800 flex-1 min-w-0">' . $line . '</span></div>';
        $h .= '<div class="mt-1 text-[11px] text-slate-500"><a class="underline font-semibold" href="/admin/company/' . (int)$a['company_id'] . '/txn/' . h($uid) . '">' . h($uid) . '</a>' . ($uid === (string)$o['uid'] ? ' <b>(this order)</b>' : '') . ' &middot; ' . h($gwn) . ' &middot; ' . h(money((float)$a['amount'], (string)$a['currency'])) . ' &middot; ' . h(date('M j, Y H:i', strtotime((string)$a['created_at']))) . ' UTC</div>';
        if ($chips) {
            $h .= '<div class="mt-1.5 flex flex-wrap gap-1">';
            foreach ($chips as [$t, $ok]) $h .= '<span class="text-[10.5px] px-1.5 py-0.5 rounded border bg-white ' . ($ok === false ? 'border-rose-200 text-rose-600' : ($ok === true ? 'border-emerald-200 text-emerald-700' : ($ok === 'warn' ? 'border-amber-200 text-amber-700' : 'border-slate-200 text-slate-600'))) . '">' . $t . '</span>';
            $h .= '</div>';
        }
        if ($src !== 'approved') {
            $todo = $src === 'account' ? decline_account_fix($a, $d) : $d['customer_todo'];
            $rf = $src === 'account' ? [] : array_values(array_unique(array_filter(array_map(fn($f) => $f['fix'], in_array($d['kind'], ['processor', 'paypal_risk', 'masked'], true) ? decline_risk_signals($a)['flags'] : []))));
            if ($rf) $todo = $d['kind'] === 'masked' ? $todo . ' ' . implode(' ', $rf) : implode(' ', $rf);
            $h .= '<p class="mt-1.5 text-xs text-slate-700" data-testid="gateway-log-reason-' . h($uid) . '">&#9432; <b>Reason:</b> ' . h(rtrim($d['reason'], '. ')) . '. <b>' . ($src === 'account' ? 'Fix' : 'Tell the customer') . ':</b> ' . h($todo) . (!$d['retry_same_card'] && $src !== 'account' ? ' <b class="text-rose-700">Do not retry this card.</b>' : '') . '</p>';
            $h .= decline_risk_html($a, $d);
        }
        $h .= '</div>';
    }
    $h .= '</div><p class="mt-2 text-[11px] text-slate-400">Green = bank approved &middot; Red = declined on the bank / card side - not ' . brand_name() . ' &middot; Amber = merchant gateway / account setting to check (an amber AVS chip on an approved payment = the bank\'s partial address answer, not an error) &middot; Grey = customer did not finish. The <i>Gateway ref</i> is the gateway\'s own transaction ID - search it in the PayPal / gateway activity to see the same answer.</p></div>';
    return $h;
}
/* What the merchant should change when its own gateway account stopped the payment. */
function decline_account_fix(array $o, array $d): string {
    $gw = (string)($o['gateway'] ?? '');
    if ($gw === 'paypal') return 'In PayPal go to Settings > Payments > Website payments / Payment receiving preferences and turn off any "block" options, and check Fraud Protection (Settings > Products & Services > Fraud Protection) for a rule that declined it; also make sure the PayPal account is not limited (Resolution Center).';
    if ($gw === 'authnet') return 'In Authorize.Net open Account > Fraud Detection Suite (and Settings > AVS / Card Code Verification) and relax or disable the filter that declined it, then ask the customer to retry.';
    if ($gw === 'nmi') return 'In NMI check Settings > Fraud / iSpy and the AVS / CVV rejection rules, and confirm the merchant account is active, then ask the customer to retry.';
    if ($gw === 'stripe') return 'In Stripe open Radar > Rules and review the rule that blocked it, then ask the customer to retry.';
    return 'Check the gateway account settings / fraud filters for the rule that declined it.';
}

/* The same customer's next successful payment after this failed attempt (same retry group, or same company + email within 7 days). */
function decline_later_paid(array $o): ?array {
    static $memo = [];
    $uid = (string)($o['uid'] ?? '');
    if (array_key_exists($uid, $memo)) return $memo[$uid];
    $ok = "status IN ('paid','disputed','refunded','partially_refunded')";
    $row = false;
    if (!empty($o['retry_group'])) {
        $st = db()->prepare("SELECT uid, created_at, gateway FROM orders WHERE retry_group=? AND $ok AND created_at>=? AND uid<>? ORDER BY created_at LIMIT 1");
        $st->execute([$o['retry_group'], (string)$o['created_at'], $uid]); $row = $st->fetch();
    }
    if (!$row && trim((string)($o['customer_email'] ?? '')) !== '') {
        $st = db()->prepare("SELECT uid, created_at, gateway FROM orders WHERE company_id=? AND lower(customer_email)=lower(?) AND $ok AND created_at>=? AND created_at<=datetime(?, '+7 days') AND uid<>? ORDER BY created_at LIMIT 1");
        $st->execute([(int)$o['company_id'], (string)$o['customer_email'], (string)$o['created_at'], (string)$o['created_at'], $uid]); $row = $st->fetch();
    }
    return $memo[$uid] = $row ?: null;
}

/* ---------- Why PayPal's risk check most likely said no (PAYMENT_DENIED gives no reason) ---------- */

/* US state name/code -> 2-letter code ('' when not a US state). */
function decline_us_state(string $s): string {
    static $m = null;
    $m ??= ['alabama'=>'AL','alaska'=>'AK','arizona'=>'AZ','arkansas'=>'AR','california'=>'CA','colorado'=>'CO','connecticut'=>'CT','delaware'=>'DE','district of columbia'=>'DC','washington dc'=>'DC','florida'=>'FL','georgia'=>'GA','hawaii'=>'HI','idaho'=>'ID','illinois'=>'IL','indiana'=>'IN','iowa'=>'IA','kansas'=>'KS','kentucky'=>'KY','louisiana'=>'LA','maine'=>'ME','maryland'=>'MD','massachusetts'=>'MA','michigan'=>'MI','minnesota'=>'MN','mississippi'=>'MS','missouri'=>'MO','montana'=>'MT','nebraska'=>'NE','nevada'=>'NV','new hampshire'=>'NH','new jersey'=>'NJ','new mexico'=>'NM','new york'=>'NY','north carolina'=>'NC','north dakota'=>'ND','ohio'=>'OH','oklahoma'=>'OK','oregon'=>'OR','pennsylvania'=>'PA','rhode island'=>'RI','south carolina'=>'SC','south dakota'=>'SD','tennessee'=>'TN','texas'=>'TX','utah'=>'UT','vermont'=>'VT','virginia'=>'VA','washington'=>'WA','west virginia'=>'WV','wisconsin'=>'WI','wyoming'=>'WY','puerto rico'=>'PR','american samoa'=>'AS','guam'=>'GU','northern mariana islands'=>'MP','u.s. virgin islands'=>'VI','us virgin islands'=>'VI','armed forces americas (aa)'=>'AA','armed forces europe (ae)'=>'AE','armed forces pacific (ap)'=>'AP'];
    $k = strtolower(trim(preg_replace('/\s+/', ' ', $s)));
    if (isset($m[$k])) return $m[$k];
    $u = strtoupper($k);
    return in_array($u, $m, true) ? $u : '';
}
/* States a US ZIP code can belong to, from its first 3 digits ([] = unknown). Border prefixes list both states. */
function decline_zip_states(string $zip): array {
    if (!preg_match('/^(\d{3})\d{2}(-?\d{4})?$/', trim($zip), $mm)) return [];
    $p = (int)$mm[1];
    $ranges = ['005-005:NY','008-008:VI','006-009:PR','090-098:AE','340-340:AA','962-966:AP','969-969:GU,MP','010-027:MA','028-029:RI','030-038:NH','039-049:ME','050-059:VT,MA','060-069:CT,NY','070-089:NJ','100-149:NY','150-196:PA','197-199:DE','200-200:DC','201-201:VA,DC','202-205:DC','206-219:MD','220-246:VA','247-268:WV','270-289:NC','290-299:SC','300-319:GA','320-349:FL','350-369:AL','370-385:TN','386-397:MS','398-399:GA','400-427:KY','430-459:OH','460-479:IN','480-499:MI','500-528:IA','530-549:WI','550-567:MN','569-569:DC','570-577:SD','580-588:ND','590-599:MT','600-629:IL','630-658:MO','660-679:KS','680-693:NE','700-714:LA','716-729:AR','730-731:OK','733-733:TX','734-749:OK','750-754:TX','755-755:TX,AR','756-799:TX','800-816:CO','820-831:WY','832-838:ID','840-847:UT','850-865:AZ','870-884:NM','885-885:TX','889-898:NV','900-961:CA','967-968:HI','970-979:OR','980-994:WA','995-999:AK'];
    foreach ($ranges as $r) { [$a, $b] = explode('-', substr($r, 0, 7)); if ($p >= (int)$a && $p <= (int)$b) return explode(',', substr($r, 8)); }
    return [];
}
function decline_country_code(string $c): string {
    $k = strtolower(trim($c));
    $m = ['united states' => 'US', 'united states of america' => 'US', 'usa' => 'US', 'us' => 'US', 'canada' => 'CA', 'united kingdom' => 'GB', 'uk' => 'GB', 'great britain' => 'GB', 'australia' => 'AU', 'india' => 'IN', 'germany' => 'DE', 'france' => 'FR', 'mexico' => 'MX', 'ireland' => 'IE', 'new zealand' => 'NZ', 'spain' => 'ES', 'italy' => 'IT', 'netherlands' => 'NL', 'puerto rico' => 'PR'];
    return $m[$k] ?? (preg_match('/^[a-z]{2}$/', $k) ? strtoupper($k) : '');
}
function decline_norm_name(string $n): string { return strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\s]/u', '', $n)))); }

/* Checks one attempt's own details for what card-risk checks react to. Returns
 * ['flags' => [['level'=>'high'|'medium', 'text'=>admin text, 'fix'=>customer fix], ...], 'passed' => [text, ...]]. */
function decline_risk_signals(array $o): array {
    static $memo = [];
    $uid = (string)($o['uid'] ?? '');
    if ($uid !== '' && isset($memo[$uid])) return $memo[$uid];
    $flags = []; $passed = [];
    $flag = function (string $lvl, string $t, string $fix) use (&$flags) { $flags[] = ['level' => $lvl, 'text' => $t, 'fix' => $fix]; };
    $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
    $ctx = json_decode((string)($o['checkout_ctx'] ?? ''), true) ?: [];
    $geo = is_array($ctx['geo'] ?? null) && ($ctx['geo']['status'] ?? '') === 'success' ? $ctx['geo'] : [];
    $raw = json_decode((string)($o['raw'] ?? ''), true) ?: [];
    $card = $raw['payment_source']['card'] ?? [];
    $first6 = substr(preg_replace('/\D/', '', (string)($o['card_first6'] ?? '') ?: (string)($card['bin_details']['bin'] ?? '')), 0, 6);
    $last4 = (string)($o['card_last4'] ?? '') ?: (string)($card['last_digits'] ?? '');
    $name = trim(preg_replace('/\s+/', ' ', (string)($o['customer_name'] ?? '') ?: trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? ''))));
    $country = decline_country_code((string)($b['country'] ?? ''));
    $state = decline_us_state((string)($b['state'] ?? ''));
    $zip = trim((string)($b['zip'] ?? ''));
    $cardTxt = trim(decline_brand_name((string)($o['card_brand'] ?? '') ?: (string)($card['brand'] ?? '')) . ($last4 !== '' ? ' ending ' . $last4 : '')) ?: 'this card';

    // 1. Same card, different cardholder names (strongest signal).
    if ($last4 !== '' && $name !== '') {
        $st = db()->prepare("SELECT customer_name, created_at, company_id FROM orders WHERE uid<>? AND card_last4=? AND (card_first6=? OR ?='' OR card_first6 IS NULL OR card_first6='') AND (lower(customer_email)=lower(?) OR card_first6=?) AND created_at>=datetime(?, '-30 days') AND created_at<=datetime(?, '+1 day') ORDER BY created_at");
        $st->execute([$uid, $last4, $first6, $first6, (string)($o['customer_email'] ?? ''), $first6 !== '' ? $first6 : '~', (string)$o['created_at'], (string)$o['created_at']]);
        $before = []; $after = [];
        foreach ($st->fetchAll() as $r) {
            $n = trim(preg_replace('/\s+/', ' ', (string)$r['customer_name']));
            if ($n === '' || decline_norm_name($n) === decline_norm_name($name)) continue;
            if (strcmp((string)$r['created_at'], (string)$o['created_at']) < 0) $before[decline_norm_name($n)] = $n; else $after[decline_norm_name($n)] = $n;
        }
        $all = array_values($before + $after);
        $fix = $all ? 'Enter the cardholder\'s name exactly as printed on the card, and use the same name every time (it was tried under a different name before).' : '';
        if ($before) $flag('high', 'The same ' . $cardTxt . ' was used earlier under a different name ("' . implode('", "', array_values($before)) . '") and now as "' . $name . '". One card used under several names is the signal fraud checks (the bank\'s and PayPal\'s) react to most.', $fix);
        elseif ($after) $flag('medium', 'The customer later retried this ' . $cardTxt . ' under another name ("' . implode('", "', array_values($after)) . '") - "' . $name . '" is probably not the name of the cardholder, and a name that does not match the card is a common reason for this decline.', $fix);
        else $passed[] = 'Same name on every attempt with this card';
    }
    // 2. US ZIP code vs state.
    if ($country === 'US' && $zip !== '') {
        $zs = decline_zip_states($zip);
        if (!preg_match('/^\d{5}([- ]?\d{4})?$/', $zip)) $flag('high', 'ZIP code "' . $zip . '" is not a valid US ZIP code.', 'Enter the 5-digit ZIP code of the card\'s billing address.');
        // ZIP-vs-state is not flagged: prefix tables are approximate (border / military ZIPs) and the bank's address check ignores the state.
        elseif ($zs) $passed[] = 'ZIP ' . $zip . ' matches ' . ($b['state'] ?? $state);
    }
    // 3. Card's issuing country vs billing country.
    $binCc = strtoupper((string)($card['bin_details']['bin_country_code'] ?? '')) ?: strtoupper((string)(bin_lookup($first6)['country'] ?? ''));
    if ($binCc !== '' && $country !== '') {
        if ($binCc !== $country) $flag('high', 'The card was issued in ' . $binCc . ' but the billing country entered is ' . (string)$b['country'] . '.', 'Enter the billing address that is registered with this card (it was issued in another country).');
        else $passed[] = 'Card issued in the billing country (' . $binCc . ')';
    }
    // 4. Where the customer actually was (IP) vs the billing address.
    if ($geo) {
        if (!empty($geo['proxy']) || !empty($geo['hosting'])) $flag('high', 'The customer paid through a VPN / proxy / data-center connection (' . trim(($geo['isp'] ?? '') . ' ' . ($geo['query'] ?? '')) . '), which risk checks treat as hiding the real location.', 'Turn off any VPN or proxy and try again from your normal internet connection.');
        $gc = strtoupper((string)($geo['countryCode'] ?? ''));
        $loc = trim(($geo['city'] ?? '') . ', ' . ($geo['regionName'] ?? '') . ', ' . ($geo['country'] ?? ''), ', ');
        if ($gc !== '' && $country !== '' && $gc !== $country) $flag('high', 'The customer was in ' . $loc . ' but entered a billing address in ' . (string)$b['country'] . '.', 'If you are paying from abroad or through a VPN, enter the card\'s real billing address and turn off any VPN.');
        elseif ($gc === 'US' && $country === 'US' && $state !== '' && ($gs = decline_us_state((string)($geo['regionName'] ?? ''))) !== '' && $gs !== $state) $flag('medium', 'The customer was in ' . $loc . ' but the billing address is in ' . (string)$b['state'] . '.', '');
        elseif ($gc !== '' && empty($geo['proxy']) && empty($geo['hosting'])) $passed[] = 'Customer\'s location (' . $loc . ') matches the billing address, no VPN';
    }
    // 5. How many times this card was tried in the last 24 hours (all companies).
    if ($last4 !== '' && $first6 !== '') {
        $st = db()->prepare("SELECT COUNT(*) n, SUM(status='failed') f, COUNT(DISTINCT company_id) c FROM orders WHERE card_last4=? AND card_first6=? AND created_at>=datetime(?, '-24 hours') AND created_at<=?");
        $st->execute([$last4, $first6, (string)$o['created_at'], (string)$o['created_at']]);
        $v = $st->fetch() ?: ['n' => 0, 'f' => 0, 'c' => 0];
        if ((int)$v['n'] >= 3) $flag('medium', 'This card was tried ' . (int)$v['n'] . ' times in 24 hours (' . (int)$v['f'] . ' declined' . ((int)$v['c'] > 1 ? ', at ' . (int)$v['c'] . ' companies' : '') . '). Repeated attempts make the risk check stricter.', 'Do not keep retrying the same card - wait about 30 minutes, or use another card.');
        elseif ((int)$v['n'] > 0) $passed[] = 'Not tried too many times (' . (int)$v['n'] . ' attempt' . ((int)$v['n'] === 1 ? '' : 's') . ' in 24h)';
    }
    // 6. Prepaid card.
    $ctype = strtolower((string)($card['type'] ?? '')) ?: (string)(bin_lookup($first6)['type'] ?? '');
    $prod = array_map('strtoupper', (array)($card['bin_details']['products'] ?? []));
    if ($ctype === 'prepaid' || in_array('PREPAID', $prod, true)) $flag('medium', 'It is a prepaid card - risk checks decline prepaid cards more often.', 'Use a regular debit or credit card instead.');
    // 7. Street address and name look complete.
    $a1 = trim((string)($b['address1'] ?? ''));
    if ($a1 !== '' && !preg_match('/\d/', $a1) && !preg_match('/p\.?\s*o\.?\s*box/i', $a1)) $flag('medium', 'The street address "' . $a1 . '" has no house number.', 'Enter the full street address with the house number, as on your card statement.');
    if ($name !== '' && (count(explode(' ', $name)) < 2 || preg_match('/\d/', $name))) $flag('medium', 'The name "' . $name . '" is not a full first and last name.', 'Enter the cardholder\'s first and last name exactly as printed on the card.');
    if (!$flags && ($a1 !== '' || $name !== '')) $passed[] = 'Full name and street address entered';
    $res = ['flags' => $flags, 'passed' => $passed, 'ref' => (string)($raw['debug_id'] ?? '')];
    if ($uid !== '') $memo[$uid] = $res;
    return $res;
}

/* Admin block under a PayPal risk decline: what was flagged, what checked out, and how to get PayPal's exact rule. */
function decline_risk_html(array $o, array $d): string {
    if (!in_array($d['kind'], ['processor', 'paypal_risk', 'masked'], true)) return '';
    $rs = decline_risk_signals($o);
    $uid = h((string)$o['uid']);
    $masked = $d['kind'] === 'masked';
    $h = '<div class="mt-2 rounded-lg border border-slate-200 bg-white px-2.5 py-2 text-xs" data-testid="risk-check-' . $uid . '"><div class="font-bold text-slate-700">&#128269; ' . ($masked ? 'What else can make the bank\'s fraud check say no' : 'What PayPal most likely reacted to') . ' <span class="font-normal text-slate-400">(' . ($masked ? 'the bank\'s exact reason is not shared' : 'PayPal does not say') . ' - checked from this attempt\'s details)</span></div>';
    if ($rs['flags']) {
        $h .= '<ul class="mt-1 space-y-0.5">';
        foreach ($rs['flags'] as $i => $f) $h .= '<li class="' . ($f['level'] === 'high' ? 'text-rose-700 font-semibold' : 'text-amber-800') . '" data-testid="risk-flag-' . $uid . '-' . $i . '">&#9888; ' . h($f['text']) . '</li>';
        $h .= '</ul>';
    } else {
        $h .= '<p class="mt-1 text-slate-600" data-testid="risk-noflag-' . $uid . '">' . ($masked
            ? 'Nothing the customer entered looks wrong - most likely the card\'s bank held it as a security precaution (common on a first or a large online payment). Ask the customer to call the bank, approve the payment, then retry.'
            : 'Nothing the customer entered looks wrong, so this was PayPal\'s own risk decision (often: first time this card pays this business, or a high amount for a debit card). Ask the customer to pay with a PayPal account or another card.') . '</p>';
    }
    if ($rs['passed']) {
        $h .= '<div class="mt-1 flex flex-wrap gap-1">';
        foreach ($rs['passed'] as $p) $h .= '<span class="px-1.5 py-0.5 rounded border border-emerald-200 text-emerald-700 bg-emerald-50/60 text-[10.5px]">&#10003; ' . h($p) . '</span>';
        $h .= '</div>';
    }
    if ($rs['ref'] !== '') $h .= '<p class="mt-1 text-slate-500" data-testid="risk-debug-' . $uid . '">' . ($masked ? 'To confirm the exact reason: ' : 'For PayPal\'s exact rule: ') . 'call PayPal Merchant Technical Support and quote <b>Debug ID ' . h($rs['ref']) . '</b> - they can look up why it was denied.</p>';
    return $h . '</div>';
}

/* A short, friendly explanation of the bank's answer for the customer, written by AI (Claude via ai_generate).
 * Only the card / bank side is described - never the store, the payment service or any company name.
 * Cached per kind of answer, so the same decline reason is instant next time; '' when AI is unavailable. */
function decline_ai_advice(array $d, array $o, bool $wait = true): string {
    if (($d['source'] ?? '') === 'approved' || !empty($GLOBALS['DECLINE_NO_AI'])) return '';
    $facts = array_filter([
        'decline type' => (string)($d['kind'] ?? ''), 'bank reason' => (string)($d['reason'] ?? ''), 'bank code' => (string)($d['code'] ?? ''),
        'card' => trim((string)($d['brand'] ?? '') . ' ' . (string)($d['card_type'] ?? '')), 'card issuer' => (string)($d['issuer'] ?? ''),
        'address check' => !empty($d['avs']) ? (string)$d['avs']['text'] : '', 'security code check' => !empty($d['cvv']) ? (string)$d['cvv']['text'] : '',
        'bank advice' => (string)($d['advice'] ?? ''), '3-D Secure' => (string)($d['threeds'] ?? ''),
    ], fn($v) => trim($v) !== '');
    $key = 'dai:' . md5(json_encode($facts));
    $c = json_decode((string)global_get($key, ''), true);
    if (is_array($c) && (($c['t'] ?? '') !== '' || time() - (int)($c['at'] ?? 0) < 900)) return (string)($c['t'] ?? '');
    if (!$wait) { register_shutdown_function(static function () use ($d, $o) { if (function_exists('request_finish_for_client')) @request_finish_for_client(); try { decline_ai_advice($d, $o); } catch (\Throwable $e) {} }); return ''; } // page never waits: written after the response, ready for the e-mail and a reload
    $txt = '';
    if (ai_available()) {
        $sys = 'You help a shopper whose card payment was just declined by their card-issuing bank. Write in plain, calm, friendly English.';
        $f = ''; foreach ($facts as $k => $v) $f .= $k . ': ' . $v . "\n";
        $prompt = "Facts about the decline (from the card network):\n" . $f . "\nWrite 2-3 short sentences (max 60 words) that (1) explain in plain words what the bank's answer means and (2) say exactly what the shopper should do to get it approved (e.g. call the number on the back of the card and approve the payment, re-enter the security code / billing address exactly as on the statement, wait before retrying, or use another card).\n"
            . "Rules: talk only about the card and the bank. Never mention PayPal, payment gateways, processors, the store, the website, any company or brand name, fraud systems of the store, or that anything was blocked by the store. Do not invent facts or codes. No greeting, no sign-off, no lists, no markdown.";
        $out = trim((string)ai_generate($prompt, $sys, 0.0, 8));
        $out = trim(preg_replace('/\s+/', ' ', strip_tags($out)), " \"'");
        if ($out !== '' && mb_strlen($out) <= 600 && !preg_match('/paypal|fare\s*pay|pay\s*up|gateway|processor|stripe|authori[sz]e\.?net|\bnmi\b|braintree|merchant/i', $out)) $txt = $out;
    }
    global_set($key, json_encode(['t' => $txt, 'at' => time()]));
    return $txt;
}

/* State as gateways expect it: US states / territories / APO-FPO as the 2-letter code, anything else unchanged. */
function gw_billing_state(array $b): string {
    $st = trim((string)($b['state'] ?? ''));
    return (decline_country_code((string)($b['country'] ?? 'US')) === 'US' && ($c = decline_us_state($st)) !== '') ? $c : $st;
}
