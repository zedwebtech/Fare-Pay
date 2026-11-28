<?php
declare(strict_types=1);

/* ---------- Output / escaping ---------- */
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/* Canonical terms & conditions the customer acknowledges when submitting feedback.
 * Kept in one place so the checkbox shown to the customer and the copy stored as
 * proof on the feedback record / PDFs are always identical. */
function feedback_terms_text(string $niche = 'digital'): string {
    if (niche_is_booking(niche_clean($niche))) return 'I understand and agree to the terms & conditions. I confirm that my ' . ($niche === 'ticket' ? 'booking' : 'car rental reservation') . ' has been confirmed to me, that I am happy and satisfied with it, and that I will not dispute or charge back this payment at any point in the future.';
    return 'I understand and agree to the terms & conditions of service. I confirm that the services have already been fully delivered to me, that I am happy and satisfied with them, and that I will not dispute or charge back this payment at any point in the future.';
}

/* Short phrase describing how the customer paid, for the confirmation statement:
 * e.g. "my Visa card ending in 4242" or "my PayPal account". */
function payment_source_phrase(array $order): string {
    $last4 = trim((string)($order['card_last4'] ?? ''));
    if ($last4 !== '') {
        $brand = ucfirst(strtolower(trim((string)($order['card_brand'] ?? ''))));
        return 'my '.($brand !== '' ? $brand.' ' : '').'card ending in '.$last4;
    }
    if ((string)($order['gateway'] ?? '') === 'paypal') return 'my PayPal account';
    return 'the payment method I used';
}

/* ---------- PCI-safe credit-card display helpers ---------- */
/* Detect the card brand from a full/partial card number (digits only). */
function card_brand_from_number(string $digits): string {
    $d = preg_replace('/\D+/', '', $digits);
    if ($d === '') return '';
    if (preg_match('/^4/', $d)) return 'VISA';
    if (preg_match('/^3[47]/', $d)) return 'AMEX';
    if (preg_match('/^(5[1-5]|2(2[2-9]|[3-6][0-9]|7[01]|720))/', $d)) return 'MASTERCARD';
    if (preg_match('/^(6011|65|64[4-9]|622)/', $d)) return 'DISCOVER';
    if (preg_match('/^3(0[0-5]|[68])/', $d)) return 'DINERS';
    if (preg_match('/^35(2[89]|[3-8][0-9])/', $d)) return 'JCB';
    return '';
}

/* PCI-compliant masked PAN, e.g. "523686******1234" (first 6 + last 4). Uses the
 * stored first6 + last4 when both exist (card checkout); falls back to a masked
 * last-4 ("******1234") when only the last 4 are known (PayPal card). Returns ''
 * when neither is available. */
function card_masked_pan(array $order): string {
    $first6 = preg_replace('/\D+/', '', (string)($order['card_first6'] ?? ''));
    $last4  = preg_replace('/\D+/', '', (string)($order['card_last4'] ?? ''));
    if ($last4 === '') return '';
    if ($first6 !== '') {
        $brand = strtoupper(trim((string)($order['card_brand'] ?? '')));
        $total = ($brand === 'AMEX') ? 15 : 16;
        $stars = max(1, $total - strlen($first6) - strlen($last4));
        return $first6 . str_repeat('*', $stars) . $last4;
    }
    return str_repeat('*', 6) . $last4;
}

/* Normalise a stored expiry (YYYY-MM or MM/YY) to a MM/YY display string. */
function card_exp_display(string $exp): string {
    $exp = trim($exp);
    if (preg_match('/^(\d{4})-(\d{2})$/', $exp, $m)) return $m[2] . '/' . substr($m[1], -2);
    if (preg_match('#^(\d{1,2})\s*/\s*(\d{2,4})$#', $exp, $m)) return str_pad($m[1], 2, '0', STR_PAD_LEFT) . '/' . substr($m[2], -2);
    return $exp;
}

/* Full ASCII-safe card label for detail views / PDFs / emails, e.g.
 * "VISA 523686******1234 Exp 12/25". Returns "PayPal account" for PayPal balance
 * payments and '' when no card/source is known. */
function card_full_label(array $order): string {
    $pan = card_masked_pan($order);
    if ($pan === '') return ((string)($order['gateway'] ?? '') === 'paypal') ? 'PayPal account' : '';
    $brand = strtoupper(trim((string)($order['card_brand'] ?? '')));
    $exp = trim((string)($order['card_exp'] ?? ''));
    $label = ($brand !== '' ? $brand . ' ' : '') . $pan;
    if ($exp !== '') $label .= ' Exp ' . card_exp_display($exp);
    return $label;
}

/* Full confirmation the customer acknowledges: their name, the amount, the exact
 * card / PayPal used, that services were received, and a no-dispute promise.
 * $name overrides the stored customer name (e.g. the signature just typed). */
function feedback_terms_text_for_order(array $order, string $name = ''): string {
    return payment_authorization_line($order, $name)."\n\n".company_terms_text((int)($order['company_id'] ?? 0), (string)($order['gateway'] ?? ''), (int)($order['gw_account_id'] ?? 0));
}

/* Short one-line authorization the customer ticks (name + amount + merchant +
 * card/PayPal). The merchant name comes from the GATEWAY config (PayPal business
 * account name / card merchant name), not the dashboard company name. */
function payment_authorization_line(array $order, string $name = ''): string {
    $name = trim($name !== '' ? $name : (string)($order['customer_name'] ?? ''));
    $lead = $name !== '' ? 'I, '.$name.', ' : 'I ';
    $amount = money((float)($order['amount'] ?? 0), (string)($order['currency'] ?? DEFAULT_CURRENCY));
    $merchant = gateway_merchant_name($order);
    $to = $merchant !== '' ? ' to '.$merchant : '';
    return $lead.'confirm that I knowingly authorized and made this payment of '.$amount.$to.' using '.payment_source_phrase($order)
        .', '.niche_text(niche_of_cid((int)($order['company_id'] ?? 0)), 'auth_received').', and that I have read and agree to the Terms & Conditions of Service and will not dispute or charge back this payment.';
}

/* Merchant/business name as configured on the payment GATEWAY used for this
 * order: PayPal Business Account Name for PayPal, or the card gateway's
 * Merchant/Company Name for card payments. Falls back to the other gateway's
 * name, then the company name, so it is never blank. */
function gateway_merchant_name(array $order): string {
    $cid = (int)($order['company_id'] ?? 0);
    $g = (string)($order['gateway'] ?? '');
    if ($g === 'paypal') {
        $name = trim((string)setting_get($cid, 'paypal_business_name', ''));
        if ($name === '') $name = card_business_name($cid);
    } else {
        // Card payment: the name of the gateway ACCOUNT that took THIS payment (the snapshot
        // taken at payment time if that account has since been removed).
        $acct = (int)($order['gw_account_id'] ?? 0);
        $name = $acct > 0 && gw_account_get($cid, $acct) ? card_business_name($cid, $g, $acct) : '';
        if ($name === '' && trim((string)($order['gw_account_name'] ?? '')) !== '') $name = trim(explode(' · ', (string)$order['gw_account_name'])[0]);
        if ($name === '') $name = card_business_name($cid, is_card_provider($g) ? $g : '', 0);
        if ($name === '') $name = trim((string)setting_get($cid, 'paypal_business_name', ''));
    }
    if ($name === '' && $cid > 0) { $c = company_by_id($cid); $name = trim((string)($c['name'] ?? '')); }
    return $name;
}

/* Elegant, comprehensive default Terms & Conditions for digital / professional
 * services - written to strengthen dispute / chargeback defence. */
function digital_services_terms(): string {
    return implode("\n", [
        '1. Authorization. By completing this payment I confirm that I am the authorized holder of the payment method used, that the information I provided is accurate, and that I knowingly and voluntarily authorized this specific charge for the exact amount shown.',
        '2. Nature of the Services. The services purchased are digital and/or professional services delivered electronically. I understand they are non-tangible, custom or time-based deliverables provided specifically for me and cannot be "returned".',
        '3. Delivery & Acceptance. I confirm that the services have been rendered, delivered and/or made available to me, and that I have reviewed and accepted them as satisfactory at the time of this confirmation.',
        '4. No Chargeback / No Dispute. Because the services have already been delivered and accepted, this payment is final. I waive any right to initiate a chargeback, reversal or payment dispute, and I agree not to contest this charge with my card issuer, bank or PayPal.',
        '5. Refunds. Any refund is governed solely by the merchant\'s refund policy and, where applicable, will be issued by the merchant directly - not through a chargeback.',
        '6. Electronic Records & Signature. I agree that my typed electronic signature and this acknowledgement are legally binding, and that this record - together with the transaction details, IP address, device and timestamp captured - may be used as evidence of my authorization and acceptance.',
        '7. Resolve With The Merchant First. If I have any concern about this charge or the services, I agree to contact the merchant first and allow a reasonable opportunity to resolve it before involving my payment provider.',
    ]);
}

/* Company Terms for a given gateway: card gateways use `terms_conditions_card`,
 * PayPal uses `terms_conditions_paypal`; falls back to the legacy company-wide
 * `terms_conditions`, then the strong built-in default. */
/* Company Terms for a given gateway: card providers use `terms_conditions_card_<provider>`
 * (each provider can carry its own billing name), then the shared `terms_conditions_card`;
 * PayPal uses `terms_conditions_paypal`; falls back to the legacy company-wide
 * `terms_conditions`, then the strong built-in default. 'card' = the active card provider. */
function company_terms_text(int $cid, string $gateway = '', int $acct = 0): string {
    $t = '';
    if ($gateway !== 'paypal') {
        // Each gateway account has its own terms (billed under its own name). Without an
        // account (legacy "any gateway" callers) the default account's terms apply.
        if ($acct <= 0) { $d = gw_default_account($cid); $acct = $d ? (int)$d['id'] : 0; $gateway = $d ? (string)$d['provider'] : $gateway; }
        $prov = is_card_provider($gateway) ? $gateway : card_provider($cid);
        if ($acct > 0) $t = trim((string)setting_get($cid, gws_key($acct, 'terms_conditions_card_' . $prov), ''));
        // Another account without its own terms must not inherit a different billing name.
        if ($t === '' && $acct > 0 && ($d2 = gw_default_account($cid)) && (int)$d2['id'] !== $acct) return niche_default_terms(niche_of_cid($cid));
    }
    if ($t === '') {
        $key = ($gateway === 'paypal') ? 'terms_conditions_paypal' : 'terms_conditions_card';
        $t = trim((string)setting_get($cid, $key, ''));
    }
    if ($t === '') $t = trim((string)setting_get($cid, 'terms_conditions', ''));
    return $t !== '' ? $t : niche_default_terms(niche_of_cid($cid));
}

/* Full country-name -> ISO 3166-1 alpha-2 map (matches the checkout country
 * dropdown in assets/geo.js). Used to auto-fill PayPal Card Fields billing. */
function country_iso_map(): array {
    return [
        'Afghanistan'=>'AF','Albania'=>'AL','Algeria'=>'DZ','Andorra'=>'AD','Angola'=>'AO','Antigua and Barbuda'=>'AG','Argentina'=>'AR','Armenia'=>'AM','Australia'=>'AU','Austria'=>'AT','Azerbaijan'=>'AZ','Bahamas'=>'BS','Bahrain'=>'BH','Bangladesh'=>'BD','Barbados'=>'BB','Belarus'=>'BY','Belgium'=>'BE','Belize'=>'BZ','Benin'=>'BJ','Bhutan'=>'BT','Bolivia'=>'BO','Bosnia and Herzegovina'=>'BA','Botswana'=>'BW','Brazil'=>'BR','Brunei'=>'BN','Bulgaria'=>'BG','Burkina Faso'=>'BF','Burundi'=>'BI','Cambodia'=>'KH','Cameroon'=>'CM','Canada'=>'CA','Cape Verde'=>'CV','Central African Republic'=>'CF','Chad'=>'TD','Chile'=>'CL','China'=>'CN','Colombia'=>'CO','Comoros'=>'KM','Congo'=>'CG','Costa Rica'=>'CR','Croatia'=>'HR','Cuba'=>'CU','Cyprus'=>'CY','Czechia'=>'CZ','Denmark'=>'DK','Djibouti'=>'DJ','Dominica'=>'DM','Dominican Republic'=>'DO','Ecuador'=>'EC','Egypt'=>'EG','El Salvador'=>'SV','Equatorial Guinea'=>'GQ','Eritrea'=>'ER','Estonia'=>'EE','Eswatini'=>'SZ','Ethiopia'=>'ET','Fiji'=>'FJ','Finland'=>'FI','France'=>'FR','Gabon'=>'GA','Gambia'=>'GM','Georgia'=>'GE','Germany'=>'DE','Ghana'=>'GH','Greece'=>'GR','Grenada'=>'GD','Guatemala'=>'GT','Guinea'=>'GN','Guinea-Bissau'=>'GW','Guyana'=>'GY','Haiti'=>'HT','Honduras'=>'HN','Hungary'=>'HU','Iceland'=>'IS','India'=>'IN','Indonesia'=>'ID','Iran'=>'IR','Iraq'=>'IQ','Ireland'=>'IE','Israel'=>'IL','Italy'=>'IT','Ivory Coast'=>'CI','Jamaica'=>'JM','Japan'=>'JP','Jordan'=>'JO','Kazakhstan'=>'KZ','Kenya'=>'KE','Kiribati'=>'KI','Kuwait'=>'KW','Kyrgyzstan'=>'KG','Laos'=>'LA','Latvia'=>'LV','Lebanon'=>'LB','Lesotho'=>'LS','Liberia'=>'LR','Libya'=>'LY','Liechtenstein'=>'LI','Lithuania'=>'LT','Luxembourg'=>'LU','Madagascar'=>'MG','Malawi'=>'MW','Malaysia'=>'MY','Maldives'=>'MV','Mali'=>'ML','Malta'=>'MT','Marshall Islands'=>'MH','Mauritania'=>'MR','Mauritius'=>'MU','Mexico'=>'MX','Micronesia'=>'FM','Moldova'=>'MD','Monaco'=>'MC','Mongolia'=>'MN','Montenegro'=>'ME','Morocco'=>'MA','Mozambique'=>'MZ','Myanmar'=>'MM','Namibia'=>'NA','Nauru'=>'NR','Nepal'=>'NP','Netherlands'=>'NL','New Zealand'=>'NZ','Nicaragua'=>'NI','Niger'=>'NE','Nigeria'=>'NG','North Korea'=>'KP','North Macedonia'=>'MK','Norway'=>'NO','Oman'=>'OM','Pakistan'=>'PK','Palau'=>'PW','Palestine'=>'PS','Panama'=>'PA','Papua New Guinea'=>'PG','Paraguay'=>'PY','Peru'=>'PE','Philippines'=>'PH','Poland'=>'PL','Portugal'=>'PT','Qatar'=>'QA','Romania'=>'RO','Russia'=>'RU','Rwanda'=>'RW','Saint Kitts and Nevis'=>'KN','Saint Lucia'=>'LC','Saint Vincent and the Grenadines'=>'VC','Samoa'=>'WS','San Marino'=>'SM','Sao Tome and Principe'=>'ST','Saudi Arabia'=>'SA','Senegal'=>'SN','Serbia'=>'RS','Seychelles'=>'SC','Sierra Leone'=>'SL','Singapore'=>'SG','Slovakia'=>'SK','Slovenia'=>'SI','Solomon Islands'=>'SB','Somalia'=>'SO','South Africa'=>'ZA','South Korea'=>'KR','South Sudan'=>'SS','Spain'=>'ES','Sri Lanka'=>'LK','Sudan'=>'SD','Suriname'=>'SR','Sweden'=>'SE','Switzerland'=>'CH','Syria'=>'SY','Taiwan'=>'TW','Tajikistan'=>'TJ','Tanzania'=>'TZ','Thailand'=>'TH','Timor-Leste'=>'TL','Togo'=>'TG','Tonga'=>'TO','Trinidad and Tobago'=>'TT','Tunisia'=>'TN','Turkey'=>'TR','Turkmenistan'=>'TM','Tuvalu'=>'TV','Uganda'=>'UG','Ukraine'=>'UA','United Arab Emirates'=>'AE','United Kingdom'=>'GB','United States'=>'US','Uruguay'=>'UY','Uzbekistan'=>'UZ','Vanuatu'=>'VU','Vatican City'=>'VA','Venezuela'=>'VE','Vietnam'=>'VN','Yemen'=>'YE','Zambia'=>'ZM','Zimbabwe'=>'ZW',
    ];
}

/* Short, stable version stamp for a given terms text (for dispute citations). */
function terms_version_of(string $terms): string {
    return strtoupper(substr(sha1(trim($terms)), 0, 8));
}


function redirect(string $path): void {
    header('Location: ' . $path);
    exit;
}

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/* ---------- Base URL (external, via proxy headers) ---------- */
function base_url(): string {
    $proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ($_SERVER['REQUEST_SCHEME'] ?? 'https');
    $host  = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
    // If multiple forwarded hosts, take the first.
    $host = trim(explode(',', $host)[0]);
    return rtrim($proto . '://' . $host, '/');
}

/* ---------- Background work without blocking the visitor ----------
 * Finish the HTTP response for the client so work can continue in this process.
 * Returns true when the SAPI supports it (PHP-FPM, LiteSpeed); false otherwise. */
function request_finish_for_client(): bool {
    if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); return true; }
    if (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); return true; }
    return false;
}
/* Fire-and-forget HTTPS request to our own site (e.g. /cron?...): the work runs in a
 * separate PHP process so this page never waits on SMTP/PDF/push. Used on hosts
 * (Apache mod_php / CGI) where the response cannot be finished early. */
function background_kick(string $pathWithQuery): bool {
    $u = parse_url(base_url());
    $host = (string)($u['host'] ?? '');
    if ($host === '' || $host === 'localhost') return false;
    $https = (($u['scheme'] ?? 'https') === 'https');
    $port = (int)($u['port'] ?? ($https ? 443 : 80));
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $fp = @stream_socket_client(($https ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 2.0, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { error_log('[farepay bg] kick failed: ' . $errstr); return false; }
    stream_set_timeout($fp, 1);
    fwrite($fp, "GET {$pathWithQuery} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\nUser-Agent: FARE PAY-bg\r\n\r\n");
    fflush($fp);
    usleep(150000); // let the server read the request before we hang up
    fclose($fp);
    return true;
}

/* ---------- CSRF ---------- */
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}
function csrf_check(): void {
    $tok = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals(csrf_token(), (string)$tok)) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
}

/* ---------- Flash messages ---------- */
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}
function flash_take(): array {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- Slug ---------- */
function slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim($text, '-');
    return $text !== '' ? $text : 'company';
}

/* ---------- Money ---------- */
function money(float $amount, string $currency = DEFAULT_CURRENCY): string {
    $currency = strtoupper($currency ?: DEFAULT_CURRENCY);
    $sym = $currency === 'USD' ? '$' : '';
    $neg = $amount < -0.004;
    return ($neg ? '-' : '') . $sym . number_format(abs($amount), currency_decimals($currency)) . ($sym === '' ? ' ' . $currency : '');
}

/* ---------- Net revenue accounting ----------
 * A captured sale counts +amount in the month it was paid. A chargeback counts -amount in the
 * month it was OPENED (dispute_opened_at), unless the dispute was won. A refund (full or partial)
 * counts -refunded_amount in the month it was ISSUED (refunded_at). So all-time net revenue
 * = sales - chargebacks - refunds, and a month with no sales but a chargeback/refund is negative. */
function sql_sale(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "{$p}status IN ('paid','disputed','refunded','partially_refunded')"; }
function sql_cb(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "({$p}status='disputed' AND COALESCE({$p}dispute_outcome,'') <> 'won')"; }
function sql_sale_month(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "substr({$p}created_at,1,7)"; }
function sql_cb_month(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "substr(COALESCE(NULLIF({$p}dispute_opened_at,''),{$p}created_at),1,7)"; }
function sql_cb_day(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "substr(COALESCE(NULLIF({$p}dispute_opened_at,''),{$p}created_at),1,10)"; }
/* refunded_amount is stored as text ('30.00'); "+0" makes it numeric on SQLite and MySQL alike. */
function sql_refunded(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "(COALESCE({$p}refunded_amount,0)+0)"; }
/* Amount a chargeback takes back: the part of the sale that was not already refunded. */
function sql_cb_amt(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "(({$p}amount - ".sql_refunded($a).")*".sql_fx($a).")"; }
/* Totals are in USD: a non-USD sale counts at its stored rate (fx_usd, USD per 1 unit). */
function sql_fx(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "COALESCE({$p}fx_usd, CASE WHEN COALESCE({$p}currency,'USD') IN ('USD','') THEN 1 ELSE 0 END)"; } // non-USD without a rate yet counts 0, never 1:1
function sql_amt(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "({$p}amount*".sql_fx($a).")"; }
/* Refund amount: the recorded refunded_amount, or the full sale when an order was simply
 * marked Refunded without an amount. */
function sql_refund_amt(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "((CASE WHEN {$p}status='refunded' AND ".sql_refunded($a)." <= 0 THEN {$p}amount ELSE ".sql_refunded($a)." END)*".sql_fx($a).")"; }
function sql_refund(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "({$p}status IN ('refunded','partially_refunded','disputed') AND ".sql_refund_amt($a)." > 0)"; }
function sql_refund_month(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "substr(COALESCE(NULLIF({$p}refunded_at,''),{$p}created_at),1,7)"; }
function sql_refund_day(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return "substr(COALESCE(NULLIF({$p}refunded_at,''),{$p}created_at),1,10)"; }
/* SUM expressions. $ym = 'YYYY-MM' limits each to the month the event belongs to. */
function sql_sale_sum(string $a = '', string $ym = ''): string { $p = $a !== '' ? $a.'.' : ''; $m = $ym !== '' ? " AND ".sql_sale_month($a)."='$ym'" : ''; return "COALESCE(SUM(CASE WHEN ".sql_sale($a).$m." THEN ".sql_amt($a)." ELSE 0 END),0)"; }
function sql_cb_sum(string $a = '', string $ym = ''): string { $m = $ym !== '' ? " AND ".sql_cb_month($a)."='$ym'" : ''; return "COALESCE(SUM(CASE WHEN ".sql_cb($a).$m." THEN ".sql_cb_amt($a)." ELSE 0 END),0)"; }
function sql_refund_sum(string $a = '', string $ym = ''): string { $m = $ym !== '' ? " AND ".sql_refund_month($a)."='$ym'" : ''; return "COALESCE(SUM(CASE WHEN ".sql_refund($a).$m." THEN ".sql_refund_amt($a)." ELSE 0 END),0)"; }
/* SUM expression = net revenue of the rows in scope (sales minus chargebacks minus refunds). */
function sql_net(string $a = '', string $ym = ''): string { return sql_sale_sum($a, $ym)." - ".sql_cb_sum($a, $ym)." - ".sql_refund_sum($a, $ym); }
/* Small red/amber note listing what was deducted, for KPI sub-labels ('' when nothing). */
function deduction_note(float $cb, float $rf, string $lead = ' &middot; ', bool $minus = true): string {
    $parts = []; $sg = $minus ? '-' : '';
    if ($cb > 0.004) $parts[] = '<span class="text-rose-600 font-semibold">'.$sg.h(money($cb)).' chargebacks</span>';
    if ($rf > 0.004) $parts[] = '<span class="text-amber-600 font-semibold">'.$sg.h(money($rf)).' refunds</span>';
    return $parts ? $lead.implode(' &middot; ', $parts) : '';
}
/* PHP twin of sql_net() for one order row: what this order contributes to all-time net revenue. */
function order_net_amount(array $o): float {
    $s = (string)($o['status'] ?? '');
    if (!in_array($s, ['paid','disputed','refunded','partially_refunded'], true)) return 0.0;
    $amt = (float)($o['amount'] ?? 0);
    $rf = $s === 'paid' ? 0.0 : (float)($o['refunded_amount'] ?? 0);
    if ($s === 'refunded' && $rf <= 0) $rf = $amt;
    $cb = ($s === 'disputed' && strtolower((string)($o['dispute_outcome'] ?? '')) !== 'won') ? $amt - $rf : 0.0;
    $fx = (float)($o['fx_usd'] ?? 0) > 0 ? (float)$o['fx_usd'] : (currency_is_usd((string)($o['currency'] ?? '')) ? 1.0 : 0.0);
    return round(($amt - $rf - $cb) * $fx, 2);
}

/* ---------- Human-readable byte size ---------- */
function size_human(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    $units = ['KB', 'MB', 'GB'];
    $n = $bytes / 1024; $i = 0;
    while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
    return number_format($n, $n >= 100 ? 0 : 1) . ' ' . $units[$i];
}


/* ---------- Encryption for secrets at rest ---------- */
function app_key(): string {
    $file = DATA_DIR . '/secret.key';
    if (!is_file($file)) {
        file_put_contents($file, random_bytes(32));
        @chmod($file, 0600);
    }
    return file_get_contents($file);
}

/* Platform brand shown across the panel, emails and documents (Admin -> SMTP & Alerts -> Brand name). */
function brand_name(): string {
    static $b = null;
    if ($b === null) { try { $b = trim((string)global_get('brand_name', '')); } catch (\Throwable $e) { $b = ''; } }
    return $b !== '' ? $b : 'FARE PAY';
}

/* Brand as a file-name prefix, e.g. "fare-pay" (used for every download). */
function brand_file_slug(): string {
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(brand_name())), '-') ?: 'fare-pay';
}

/* Value from the server environment, else from backend/.env ('' when unset). */
function app_env(string $key): string {
    $v = (string)(getenv($key) ?: '');
    if ($v !== '' || !is_file(APP_ROOT . '/backend/.env')) return trim($v);
    foreach (file(APP_ROOT . '/backend/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (strncmp($line, $key . '=', strlen($key) + 1) === 0) return trim(trim(substr($line, strlen($key) + 1)), '"\'');
    }
    return '';
}

/* Secret used to authenticate platform cron webhook calls. Read from
 * backend/.env (WEBHOOK_CRON_SECRET) - the same value the scheduler sends as a
 * Bearer token. Cached per request. Returns '' when not configured. */
function webhook_cron_secret(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $cached = (string)(getenv('WEBHOOK_CRON_SECRET') ?: '');
    if ($cached === '') {
        $envFile = APP_ROOT . '/backend/.env';
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (strncmp($line, 'WEBHOOK_CRON_SECRET=', 20) === 0) {
                    $cached = trim(substr($line, 20));
                    break;
                }
            }
        }
    }
    // Portable fallback: stored in the DB (travels with every backup, so the
    // cron works on a self-hosted server too via a cPanel cron hitting /cron/backup).
    if ($cached === '') {
        try { $cached = (string)global_get('backup_cron_secret', ''); }
        catch (\Throwable $e) { $cached = ''; }
    }
    return $cached;
}

function enc(string $plain): string {
    if ($plain === '') return '';
    $iv = random_bytes(16);
    $ct = openssl_encrypt($plain, 'aes-256-cbc', app_key(), OPENSSL_RAW_DATA, $iv);
    return 'enc:' . base64_encode($iv . $ct);
}
function dec(string $stored): string {
    if ($stored === '') return '';
    if (strpos($stored, 'enc:') !== 0) return $stored; // plaintext fallback
    $blob = base64_decode(substr($stored, 4));
    if ($blob === false || strlen($blob) < 17) return '';
    $iv = substr($blob, 0, 16);
    $ct = substr($blob, 16);
    $pt = openssl_decrypt($ct, 'aes-256-cbc', app_key(), OPENSSL_RAW_DATA, $iv);
    return $pt === false ? '' : $pt;
}
// Mask a secret for display (show only last 4).
function mask_secret(string $s): string {
    $s = trim($s);
    if ($s === '') return '';
    if (strlen($s) <= 4) return str_repeat('*', strlen($s));
    return str_repeat('*', 4) . ' ' . substr($s, -4);
}

/* ---------- Auth ---------- */
function is_admin(): bool { return !empty($_SESSION['admin_id']); }
function is_staff(): bool { return !empty($_SESSION['staff_id']); }
function require_admin(): void {
    if (is_staff() && !is_admin()) redirect('/staff');
    if (!is_admin()) redirect('/admin/login');
}
/* Returns the enabled staff row for the current session, or redirects to login. */
function require_staff(): array {
    $s = current_staff();
    if (!$s) redirect('/admin/login');
    return $s;
}
function current_staff(): ?array {
    if (empty($_SESSION['staff_id'])) return null;
    $st = db()->prepare('SELECT * FROM staff_users WHERE id=? AND enabled=1');
    $st->execute([(int)$_SESSION['staff_id']]);
    $row = $st->fetch();
    if (!$row) { unset($_SESSION['staff_id']); return null; }
    if (!staff_ip_allowed($row)) { unset($_SESSION['staff_id']); $_SESSION['staff_ip_blocked'] = access_client_ip() ?: 'unknown'; return null; }
    return $row;
}
function staff_company_ids(int $sid): array {
    $st = db()->prepare('SELECT company_id FROM staff_companies WHERE staff_id=?');
    $st->execute([$sid]);
    return array_map('intval', array_column($st->fetchAll(), 'company_id'));
}
function staff_prefix_ids(int $sid): array {
    $st = db()->prepare('SELECT prefix_id FROM staff_prefixes WHERE staff_id=?');
    $st->execute([$sid]);
    return array_map('intval', array_column($st->fetchAll(), 'prefix_id'));
}
function staff_can_company(int $sid, int $cid): bool {
    return in_array($cid, staff_company_ids($sid), true);
}

/* The prefix every sale through this staff member's links is tagged with. Each user has
 * their OWN prefix: the first one assigned, else one created from the username. A code that
 * already belongs to another user is never reused (GEEK -> GEEK2, GEEK3 ...). */
function staff_primary_prefix_id(int $sid): int {
    $ids = staff_prefix_ids($sid);
    if ($ids) return $ids[0];
    $u = db()->prepare('SELECT username FROM staff_users WHERE id=?'); $u->execute([$sid]);
    $username = (string)($u->fetchColumn() ?: '');
    if ($username === '') return 0;
    $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '', $username), 0, 10)) ?: ('U'.$sid);
    $pid = 0;
    for ($n = 1; $n < 100; $n++) {
        $code = $n === 1 ? $base : $base.$n;
        $ex = db()->prepare('SELECT id FROM prefixes WHERE company_id=0 AND code=?'); $ex->execute([$code]);
        $found = (int)($ex->fetchColumn() ?: 0);
        if ($found > 0) {
            $own = db()->prepare('SELECT staff_id FROM staff_prefixes WHERE prefix_id=? AND staff_id<>? LIMIT 1'); $own->execute([$found, $sid]);
            if ($own->fetchColumn()) continue;           // taken by someone else -> try next code
            db()->prepare('UPDATE prefixes SET deleted=0 WHERE id=?')->execute([$found]);
            $pid = $found;
        } else {
            db()->prepare('INSERT INTO prefixes (company_id,code,label,deleted,created_at) VALUES (0,?,?,0,?)')->execute([$code, $username, gmdate('c')]);
            $pid = (int)db()->lastInsertId();
        }
        break;
    }
    if ($pid <= 0) return 0;
    db()->prepare(sql_insert_ignore().' staff_prefixes (staff_id,prefix_id) VALUES (?,?)')->execute([$sid, $pid]);
    return $pid;
}

/* Admin picks the user's prefix code (e.g. "DA01"). Returns an error message, or '' when set. */
function staff_set_prefix(int $sid, string $raw): string {
    $code = strtoupper(substr((string)preg_replace('/[^A-Za-z0-9]+/', '', $raw), 0, 10));
    if ($code === '') return 'The prefix can only use letters and numbers.';
    $ex = db()->prepare('SELECT id FROM prefixes WHERE company_id=0 AND code=?'); $ex->execute([$code]);
    $pid = (int)($ex->fetchColumn() ?: 0);
    if ($pid > 0) {
        $own = db()->prepare('SELECT u.username FROM staff_prefixes sp JOIN staff_users u ON u.id=sp.staff_id WHERE sp.prefix_id=? AND sp.staff_id<>? LIMIT 1'); $own->execute([$pid, $sid]);
        if (($who = $own->fetchColumn())) return 'Prefix '.$code.' already belongs to '.$who.'.';
        db()->prepare('UPDATE prefixes SET deleted=0 WHERE id=?')->execute([$pid]);
    } else {
        $u = db()->prepare('SELECT username FROM staff_users WHERE id=?'); $u->execute([$sid]);
        db()->prepare('INSERT INTO prefixes (company_id,code,label,deleted,created_at) VALUES (0,?,?,0,?)')->execute([$code, (string)$u->fetchColumn(), gmdate('c')]);
        $pid = (int)db()->lastInsertId();
    }
    db()->prepare('DELETE FROM staff_prefixes WHERE staff_id=?')->execute([$sid]);
    db()->prepare('INSERT INTO staff_prefixes (staff_id,prefix_id) VALUES (?,?)')->execute([$sid, $pid]);
    return '';
}

/* Prefix code a sale is tagged with ('' when none). */
function order_prefix_code(array $o): string {
    if ((int)($o['prefix_id'] ?? 0) > 0) { $st = db()->prepare('SELECT code FROM prefixes WHERE id=?'); $st->execute([(int)$o['prefix_id']]); }
    else { $st = db()->prepare('SELECT p.code FROM customer_prefixes cp JOIN prefixes p ON p.id=cp.prefix_id WHERE cp.company_id=? AND cp.customer_email=?'); $st->execute([(int)($o['company_id'] ?? 0), (string)($o['customer_email'] ?? '')]); }
    return (string)($st->fetchColumn() ?: '');
}

/* Who a prefix belongs to: prefix_id => staff username. */
function prefix_owner_map(): array {
    static $m = null;
    if ($m === null) { $m = []; foreach (db()->query('SELECT sp.prefix_id, u.username FROM staff_prefixes sp JOIN staff_users u ON u.id=sp.staff_id')->fetchAll() as $r) $m[(int)$r['prefix_id']] = (string)$r['username']; }
    return $m;
}

/* Create the staff member's personal (open-amount) payment link for one company and
 * one payment method (nmi / paypal / paypal_express / ...), unless it already exists.
 * $passcode !== '' protects the link with an access code from the start. */
function staff_personal_link_create(int $sid, int $cid, string $payMethod = 'all', string $passcode = ''): ?array {
    [$payMethod, $acct] = pay_method_split($payMethod); // 'authnet:7' = a specific gateway account
    $has = db()->prepare('SELECT id FROM payment_links WHERE staff_id=? AND company_id=? AND pay_method=? AND COALESCE(gw_account_id,0)=? LIMIT 1');
    $has->execute([$sid, $cid, $payMethod, $acct]);
    if ($has->fetchColumn()) return null;
    $c = company_by_id($cid);
    if (!$c) return null;
    $pid = staff_primary_prefix_id($sid);
    if ($pid <= 0) return null;
    $pcOn = $passcode !== '' ? 1 : 0;
    db()->prepare('INSERT INTO payment_links (company_id, token, title, description, amount, currency, active, open_amount, pay_method, gw_account_id, passcode_on, passcode, prefix_id, staff_id, created_at) VALUES (?,?,?,?,0,?,1,1,?,?,?,?,?,?,?)')
        ->execute([$cid, rand_token(6), 'Payment to '.$c['name'], '', DEFAULT_CURRENCY, $payMethod, $acct, $pcOn, ($pcOn ? $passcode : null), $pid, $sid, gmdate('c')]);
    $l = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $l->execute([(int)db()->lastInsertId()]);
    return $l->fetch() ?: null;
}

/* Generate the personal links a user form asked for: link_methods[cid][] = pay_method,
 * link_code_on[cid] / link_code[cid] = optional access code for the new links;
 * only for assigned companies and only for gateways that are really configured. */
function staff_personal_links_from_post(int $sid, array $companies): int {
    $made = 0;
    $req = (array)($_POST['link_methods'] ?? []);
    $codeOn = (array)($_POST['link_code_on'] ?? []);
    $codes = (array)($_POST['link_code'] ?? []);
    foreach ($companies as $cid) {
        $cid = (int)$cid; if ($cid <= 0) continue;
        $allowed = company_link_methods($cid);
        $pc = !empty($codeOn[$cid]) ? trim((string)($codes[$cid] ?? '')) : '';
        foreach (array_unique(array_map('strval', (array)($req[$cid] ?? []))) as $pm) {
            if (!isset($allowed[$pm])) continue;
            if (staff_personal_link_create($sid, $cid, $pm, $pc)) $made++;
        }
    }
    return $made;
}

/* Staff never see full phone numbers: ***-***-1234 */
function mask_phone(?string $phone): string {
    $d = preg_replace('/\D+/', '', (string)$phone);
    if ($d === '') return '-';
    return '***-***-'.substr($d, -4);
}

/* ---------- Random token ---------- */
function rand_token(int $bytes = 8): string {
    return bin2hex(random_bytes($bytes));
}

/* ---------- Client context (device / location / IP) for feedback emails ---------- */
function client_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            foreach (explode(',', (string)$_SERVER[$k]) as $cand) {
                $cand = trim($cand);
                if (filter_var($cand, FILTER_VALIDATE_IP)) return $cand;
            }
        }
    }
    return '';
}

function parse_user_agent(string $ua): array {
    $os = 'Unknown'; $browser = 'Unknown'; $device = 'Desktop';
    // OS
    if (preg_match('/Windows NT 10/i', $ua)) $os = 'Windows 10/11';
    elseif (preg_match('/Windows NT 6\.3/i', $ua)) $os = 'Windows 8.1';
    elseif (preg_match('/Windows NT 6\.1/i', $ua)) $os = 'Windows 7';
    elseif (preg_match('/Windows/i', $ua)) $os = 'Windows';
    elseif (preg_match('/iPhone|iPad|iPod/i', $ua)) { $os = 'iOS'; }
    elseif (preg_match('/Mac OS X 10[._]([0-9]+)/i', $ua, $m)) $os = 'macOS';
    elseif (preg_match('/Mac OS X/i', $ua)) $os = 'macOS';
    elseif (preg_match('/Android[ \/]?([0-9.]+)?/i', $ua, $m)) $os = 'Android' . (!empty($m[1]) ? ' ' . $m[1] : '');
    elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';
    // Browser (order matters)
    if (preg_match('/Edg(?:e|A|iOS)?\/([0-9.]+)/i', $ua, $m)) $browser = 'Microsoft Edge ' . $m[1];
    elseif (preg_match('/OPR\/([0-9.]+)/i', $ua, $m)) $browser = 'Opera ' . $m[1];
    elseif (preg_match('/SamsungBrowser\/([0-9.]+)/i', $ua, $m)) $browser = 'Samsung Internet ' . $m[1];
    elseif (preg_match('/Firefox\/([0-9.]+)/i', $ua, $m)) $browser = 'Firefox ' . $m[1];
    elseif (preg_match('/Chrome\/([0-9.]+)/i', $ua, $m)) $browser = 'Chrome ' . $m[1];
    elseif (preg_match('/Version\/([0-9.]+).*Safari/i', $ua, $m)) $browser = 'Safari ' . $m[1];
    elseif (preg_match('/Safari\/([0-9.]+)/i', $ua)) $browser = 'Safari';
    // Device
    if (preg_match('/iPad|Tablet/i', $ua)) $device = 'Tablet';
    elseif (preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone/i', $ua)) $device = 'Mobile';
    return ['os' => $os, 'browser' => $browser, 'device' => $device];
}

function ip_geolocate(string $ip): array {
    if ($ip === '' || in_array($ip, ['127.0.0.1', '::1'], true)) return [];
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return [];
    if (!function_exists('curl_init')) return [];
    // Cached per IP (the checkout page warms it while the buyer fills in the form), so the
    // payment request itself normally never waits on the lookup service.
    static $mem = [];
    if (isset($mem[$ip])) return $mem[$ip];
    try { if (($c = finance_cache_get(0, 'geo:' . $ip, 30 * 86400)) !== null) return $mem[$ip] = $c; } catch (Throwable $e) {}
    // Best-effort lookup with a tight timeout: it must never hold up or fail a payment.
    try {
        $fields = 'status,message,country,countryCode,regionName,city,zip,lat,lon,timezone,isp,org,as,query,mobile,proxy,hosting';
        $ch = curl_init('http://ip-api.com/json/' . rawurlencode($ip) . '?fields=' . $fields);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d) || ($d['status'] ?? '') !== 'success') return $mem[$ip] = [];
        try { finance_cache_set(0, 'geo:' . $ip, $d); } catch (Throwable $e) {}
        return $mem[$ip] = $d;
    } catch (Throwable $e) { return []; }
}

function sanitize_logo_data_uri(string $s): string {
    $s = trim($s);
    if ($s === '') return '';
    if (!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#i', $s, $m)) return '';
    $b64 = substr($s, strpos($s, ',') + 1);
    $decoded = base64_decode($b64, true);
    if ($decoded === false || strlen($decoded) < 50) return '';
    if (strlen($decoded) > 3 * 1024 * 1024) return ''; // 3MB cap on the incoming upload
    // Always downscale + recompress so the logo stays tiny in the DB and in every
    // generated PDF. Keeps file sizes flat no matter how large the source image is.
    $small = downscale_logo_data_uri($decoded);
    return $small !== '' ? $small : $s;
}

/* Downscale a raw image (bytes) to a compact logo and return it as a fresh
 * data:image URI. Caps the longest edge at 256px, strips all metadata (EXIF /
 * C2PA / colour profiles) and recompresses. Transparent sources stay PNG; opaque
 * sources become JPEG. Returns '' if the image cannot be decoded. */
function downscale_logo_data_uri(string $bytes, int $maxDim = 256, int $jpegQuality = 82): string {
    if (!function_exists('imagecreatefromstring')) return '';
    $src = @imagecreatefromstring($bytes);
    if ($src === false) return '';
    $w = imagesx($src); $h = imagesy($src);
    if ($w < 1 || $h < 1) { imagedestroy($src); return ''; }

    // Detect real transparency so we only keep PNG (larger) when it is needed.
    $hasAlpha = false;
    if (function_exists('imageistruecolor') && imageistruecolor($src)) {
        $sw = min($w, 40); $sh = min($h, 40);
        for ($x = 0; $x < $sw && !$hasAlpha; $x++) {
            for ($y = 0; $y < $sh; $y++) {
                $px = (int)($x * $w / $sw); $py = (int)($y * $h / $sh);
                if ((imagecolorat($src, $px, $py) >> 24) & 0x7F) { $hasAlpha = true; break; }
            }
        }
    }

    $scale = min(1.0, $maxDim / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if ($hasAlpha) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    } else {
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

    ob_start();
    if ($hasAlpha) { imagepng($dst, null, 8); $mime = 'image/png'; }
    else { imagejpeg($dst, null, $jpegQuality); $mime = 'image/jpeg'; }
    $out = (string)ob_get_clean();
    imagedestroy($src); imagedestroy($dst);
    if ($out === '') return '';
    return 'data:' . $mime . ';base64,' . base64_encode($out);
}

function client_context(): array {
    $ip = client_ip();
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $p = parse_user_agent($ua);
    return [
        'ip' => $ip,
        'user_agent' => $ua,
        'os' => $p['os'],
        'browser' => $p['browser'],
        'device' => $p['device'],
        'geo' => ip_geolocate($ip),
        'time' => gmdate('Y-m-d H:i:s') . ' UTC',
    ];
}

/* Capture the CUSTOMER's device/IP/location context onto an order at payment time.
 * Must be called from the buyer's browser request (never a webhook). Also adopts
 * the customer's typed name as an electronic signature + full terms consent so
 * EVERY paid order has a signed authorization copy (IP proof) automatically.
 * Never clobbers a signed authorization that already exists. */
function capture_order_context(string $uid): void {
    try {
        $st = db()->prepare('SELECT * FROM orders WHERE uid=?');
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!$row) return;
        // Live browser context is only needed when nothing was captured at checkout.
        $live = trim((string)($row['checkout_ctx'] ?? '')) === '' ? client_context() : [];
        order_adopt_signature($row, $live);
    } catch (\Throwable $e) { error_log('[farepay ctx] ' . $e->getMessage()); }
}

/* ---------- One row per purchase ----------
 * A customer's repeated attempts at the same purchase show up ONCE. Attempts belong to the
 * same purchase when they are the same company + link + amount AND the same person: same
 * e-mail, OR same phone number, OR same name + same card last 4 (customers often retry with
 * another e-mail address). That identity is materialised in orders.retry_group (= id of the
 * oldest attempt of the chain) by retry_groups_refresh(), so every gateway folds alike.
 * Rules: a RESOLVED row (paid / refunded / disputed, or a PayPal payment on hold) is always
 * shown; a failed / pending attempt is shown only when it is the LATEST row of its purchase
 * and no held / released payment precedes it. Everything else folds into the shown row, which
 * carries the "N attempts · x failed · y pending" tag. */
/* SQL that identifies a PayPal "on hold / under review" order (a pending order PayPal flagged for review). */
function pl_hold_sql(string $p = 'o'): string {
    return "(COALESCE($p.raw,'') LIKE '%PENDING_REVIEW%' OR COALESCE($p.raw,'') LIKE '%RISK_REVIEW%' OR COALESCE($p.raw,'') LIKE '%PAYMENT_REVIEW%' OR lower(COALESCE($p.error_message,'')) LIKE '%review%' OR lower(COALESCE($p.error_message,'')) LIKE '%on hold%' OR lower(COALESCE($p.error_message,'')) LIKE '%under review%')";
}
/* A payment PayPal has put UNDER REVIEW / ON HOLD (security review, usually cleared within 24h)
 * must never look "failed". Detected from the review reason PayPal returns, a PENDING capture, or the note stored at capture time. */
function order_is_on_hold(array $o): bool {
    $s = (string)($o['status'] ?? '');
    if ($s === 'paid' || $s === 'refunded' || $s === 'disputed') { return false; } // already resolved
    if (array_key_exists('is_hold', $o)) return (bool)$o['is_hold'];
    $raw = (string)($o['raw'] ?? '');
    if (preg_match('/PENDING_REVIEW|RISK_REVIEW|PAYMENT_REVIEW/i', $raw)) { return true; }
    if (preg_match('/"captures"\s*:\s*\[\s*\{[^}]*"status"\s*:\s*"PENDING"/i', $raw)) { return true; }
    $err = strtolower((string)($o['error_message'] ?? ''));
    if (strpos($err, 'reviewing') !== false || strpos($err, 'on hold') !== false || strpos($err, 'under review') !== false) { return true; }
    return false;
}
function retry_identity_match(array $a, array $b): bool {
    $em = fn($r) => strtolower(trim((string)($r['customer_email'] ?? '')));
    if ($em($a) !== '' && $em($a) === $em($b)) return true;
    $ph = function ($r): string { $d = preg_replace('/\D+/', '', (string)($r['customer_phone'] ?? '')); return strlen($d) >= 10 ? substr($d, -10) : (strlen($d) >= 7 ? $d : ''); };
    if ($ph($a) !== '' && $ph($a) === $ph($b)) return true;
    $nm = fn($r) => preg_replace('/[^a-z]+/', '', strtolower((string)($r['customer_name'] ?? '')));
    $l4 = fn($r) => preg_replace('/\D+/', '', (string)($r['card_last4'] ?? ''));
    return $nm($a) !== '' && $nm($a) === $nm($b) && $l4($a) !== '' && $l4($a) === $l4($b);
}
/* Assigns retry_group to every order that has none yet (new orders, or orders whose
 * e-mail / phone / card was filled in after insert). Cheap when nothing is pending. */
function retry_groups_refresh(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $todo = db()->query("SELECT id, uid, company_id, link_id, amount, customer_email, customer_phone, customer_name, card_last4 FROM orders WHERE retry_group IS NULL ORDER BY created_at, id LIMIT 2000")->fetchAll();
        if (!$todo) return;
        $cand = db()->prepare('SELECT id, retry_group, customer_email, customer_phone, customer_name, card_last4 FROM orders WHERE company_id=? AND CAST(COALESCE(link_id,0) AS INTEGER)=? AND ABS(amount-?)<0.005 AND id<>? AND retry_group IS NOT NULL ORDER BY created_at, id');
        $set = db()->prepare('UPDATE orders SET retry_group=? WHERE id=?');
        foreach ($todo as $o) {
            $cand->execute([(int)$o['company_id'], (int)($o['link_id'] ?? 0), $o['amount'], (int)$o['id']]);
            $groups = [];
            foreach ($cand->fetchAll() as $c) if (retry_identity_match($o, $c)) $groups[(int)$c['retry_group']] = true;
            if (!$groups) { $set->execute([(int)$o['id'], (int)$o['id']]); continue; }
            $g = min(array_keys($groups));
            $set->execute([$g, (int)$o['id']]);
            if (count($groups) > 1) db()->exec('UPDATE orders SET retry_group=' . $g . ' WHERE retry_group IN (' . implode(',', array_keys($groups)) . ')');
        }
    } catch (\Throwable $e) { error_log('[farepay retry-group] ' . $e->getMessage()); }
}
function sql_retry_same_purchase(string $a, string $b): string {
    return "$b.company_id=$a.company_id AND $b.retry_group=$a.retry_group AND $b.uid<>$a.uid";
}
/* Resolved = money moved or is held: paid / refunded / disputed, or a PayPal payment on hold. */
function sql_retry_resolved(string $o = 'o'): string {
    return "($o.status IN ('paid','refunded','partially_refunded','disputed') OR ($o.status='pending' AND " . pl_hold_sql($o) . "))";
}
/* A payment PayPal held - still on hold, or released since. Later retries fold into it. */
function sql_retry_held(string $o = 'o'): string {
    return "(($o.status='pending' AND " . pl_hold_sql($o) . ") OR ($o.hold_released_at IS NOT NULL AND $o.status IN ('paid','refunded','partially_refunded','disputed')))";
}
function sql_retry_later(string $a, string $b): string { return "($b.created_at > $a.created_at OR ($b.created_at = $a.created_at AND $b.id > $a.id))"; }
/* WHERE fragment: one row per purchase (see the rules above). */
function sql_visible_orders(string $o = 'o'): string {
    retry_groups_refresh();
    $later = "EXISTS (SELECT 1 FROM orders rl WHERE " . sql_retry_same_purchase($o, 'rl') . " AND " . sql_retry_later($o, 'rl') . ")";
    $held = "EXISTS (SELECT 1 FROM orders rh WHERE " . sql_retry_same_purchase($o, 'rh') . " AND " . sql_retry_held('rh') . " AND " . sql_retry_later('rh', $o) . ")";
    return "NOT (NOT " . sql_retry_resolved($o) . " AND $o.retry_group IS NOT NULL AND ($later OR $held))";
}
/* WHERE fragment: resolved payments that absorbed at least one earlier failed / pending attempt
 * (an attempt belongs to the NEXT resolved row only, so a repeat purchase is not marked). */
function sql_paid_on_retry(string $o = 'o'): string {
    retry_groups_refresh();
    return "(" . sql_retry_resolved($o) . " AND $o.retry_group IS NOT NULL AND EXISTS (SELECT 1 FROM orders rf WHERE "
        . sql_retry_same_purchase($o, 'rf') . " AND NOT " . sql_retry_resolved('rf') . " AND " . sql_retry_later('rf', $o)
        . " AND NOT EXISTS (SELECT 1 FROM orders rs WHERE " . sql_retry_same_purchase('rf', 'rs') . " AND " . sql_retry_resolved('rs') . " AND " . sql_retry_later('rf', 'rs') . " AND " . sql_retry_later('rs', $o) . ")))";
}
/* Every order that shares its purchase with at least one other attempt, grouped by purchase,
 * oldest first (one query per request). */
function retry_attempts_index(): array {
    static $idx = null;
    if ($idx !== null) return $idx;
    retry_groups_refresh();
    $idx = [];
    $q = "SELECT id, uid, company_id, link_id, retry_group, customer_email, customer_name, customer_phone, amount, currency, status, error_message, raw, gateway, gw_account_id, card_last4, card_first6, card_exp, card_brand, threeds_status, billing_json, checkout_ctx, created_at, hold_released_at, (" . pl_hold_sql('o') . ") AS is_hold FROM orders o WHERE retry_group IN (SELECT retry_group FROM orders WHERE retry_group IS NOT NULL GROUP BY retry_group HAVING COUNT(*) > 1) ORDER BY created_at, id";
    foreach (db()->query($q)->fetchAll() as $r) $idx[(int)$r['retry_group']][] = $r;
    return $idx;
}
function retry_row_resolved(array $r): bool {
    $s = (string)($r['status'] ?? '');
    return in_array($s, ['paid', 'refunded', 'partially_refunded', 'disputed'], true) || ($s === 'pending' && order_is_on_hold($r));
}
function retry_row_held(array $r): bool {
    return (trim((string)($r['hold_released_at'] ?? '')) !== '' && retry_row_resolved($r)) || ((string)($r['status'] ?? '') === 'pending' && order_is_on_hold($r));
}
/* The other attempts folded into this (shown) row, oldest first: the failed / pending rows
 * since the previous resolved row and - for a held payment - the retries made while it was held. */
function order_retry_attempts(array $o): array {
    $k = (int)($o['retry_group'] ?? 0);
    if ($k === 0) return [];
    $rows = retry_attempts_index()[$k] ?? [];
    if (!$rows) return [];
    $uid = (string)($o['uid'] ?? '');
    $before = []; $after = []; $seen = false;
    foreach ($rows as $r) {
        if ((string)$r['uid'] === $uid) { $seen = true; continue; }
        if (!$seen) { if (retry_row_resolved($r)) $before = []; else $before[] = $r; }
        else { if (retry_row_resolved($r)) break; $after[] = $r; }
    }
    if (!$seen) return [];
    return retry_row_held($o) ? array_merge($before, $after) : $before;
}
/* [total attempts, failed, pending] for a shown row - counts include the row itself. */
function order_attempt_counts(array $o, array $att): array {
    $f = count(array_filter($att, fn($a) => (string)$a['status'] === 'failed')); $p = count($att) - $f;
    if (!retry_row_resolved($o)) { if ((string)($o['status'] ?? '') === 'failed') $f++; else $p++; }
    return [count($att) + 1, $f, $p];
}
function attempt_counts_text(int $f, int $p, string $sep = ', '): string {
    $parts = []; if ($f > 0) $parts[] = $f . ' failed'; if ($p > 0) $parts[] = $p . ' pending';
    return implode($sep, $parts);
}
/* "↻ 4 attempts · 1 failed · 3 pending" pill for a row that absorbed other attempts, '' otherwise. */
function attempts_chip(array $o): string {
    $att = order_retry_attempts($o);
    if (!$att) return '';
    [$n, $f, $p] = order_attempt_counts($o, $att);
    $ok = retry_row_resolved($o);
    $cls = $ok ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-600 border-slate-200';
    $title = $ok ? 'This customer tried ' . $n . ' times for this purchase - the earlier attempts did not complete and this payment went through. Every attempt is listed on the transaction detail.'
                 : 'This customer has tried ' . $n . ' times for this purchase so far; this row is the latest attempt. Every attempt is listed on the transaction detail.';
    return '<span class="inline-flex flex-wrap items-center gap-x-1 max-w-full text-[11px] font-semibold px-2 py-0.5 rounded-full border ' . $cls . '" data-testid="attempts-' . h((string)($o['uid'] ?? '')) . '" title="' . h($title) . '">&#8635; ' . $n . ' attempts <span class="font-normal opacity-80">&middot; ' . h(attempt_counts_text($f, $p, ' · ')) . '</span></span>';
}
/* Was this payment held by PayPal (security review) and later released? */
function order_hold_released(array $o): bool {
    return trim((string)($o['hold_released_at'] ?? '')) !== '' && in_array((string)($o['status'] ?? ''), ['paid', 'refunded', 'partially_refunded', 'disputed'], true);
}
/* "Hold released · Nov 4" pill: PayPal reviewed the payment and then released the money. */
function hold_released_chip(array $o): string {
    if (!order_hold_released($o)) return '';
    $rel = strtotime((string)$o['hold_released_at']); $from = strtotime((string)($o['created_at'] ?? ''));
    $dur = hold_duration_label($from ?: time(), $rel ?: time());
    return '<span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-teal-50 text-teal-700 border border-teal-200 whitespace-nowrap" data-testid="hold-released-' . h((string)($o['uid'] ?? '')) . '" title="PayPal put this payment on hold for review on ' . h(date('M j, H:i', $from ?: time())) . ' and released the money on ' . h(date('M j, H:i', $rel ?: time())) . ' UTC (after about ' . h($dur) . ').">&#128275; Hold released <span class="font-normal text-teal-600">&middot; ' . h(date('M j', $rel ?: time())) . ' &middot; after ' . h($dur) . '</span></span>';
}
/* "18 min" / "24 h" / "3 days" between two timestamps. */
function hold_duration_label(int $from, int $to): string {
    $m = max(0, (int)round(($to - $from) / 60));
    if ($m < 60) return $m . ' min';
    $h = (int)round($m / 60);
    return $h >= 48 ? round($h / 24) . ' days' : $h . ' h';
}
/* All secondary status pills for an order (attempts, hold released). */
// Lists show only the status + attempts; the decline reason lives in the expanded details.
function order_status_chips(array $o): string { return attempts_chip($o) . hold_released_chip($o); }
/* CSV / export status text: "Paid (3 attempts: 2 failed)" / "Paid (hold released)" for special cases. */
function order_status_export_label(array $o): string {
    $att = order_retry_attempts($o);
    $base = ucfirst((string)($o['status'] ?? ''));
    if ($att) { [$n, $f, $p] = order_attempt_counts($o, $att); $base .= ' (' . $n . ' attempts: ' . attempt_counts_text($f, $p) . ')'; }
    if (order_hold_released($o)) $base .= ' (hold released ' . date('M j', strtotime((string)$o['hold_released_at'])) . ')';
    return $base;
}

/* ---------- Gateway fee breakdown (PayPal: gross / fee / net) ---------- */
/* seller_receivable_breakdown from a stored PayPal capture (order raw or capture resource). */
function paypal_breakdown_from_raw(?string $raw): ?array {
    if ($raw === null || $raw === '' || strpos($raw, 'seller_receivable_breakdown') === false) return null;
    $j = json_decode($raw, true);
    if (!is_array($j)) return null;
    $br = $j['seller_receivable_breakdown'] ?? null;
    if (!$br) foreach (($j['purchase_units'] ?? []) as $pu) foreach (($pu['payments']['captures'] ?? []) as $cap) { if (!empty($cap['seller_receivable_breakdown'])) { $br = $cap['seller_receivable_breakdown']; break 2; } }
    if (!$br) $br = $j['resource']['seller_receivable_breakdown'] ?? null; // webhook event body
    if (!$br || !isset($br['gross_amount']['value'])) return null;
    $gross = (float)$br['gross_amount']['value'];
    $fee = (float)($br['paypal_fee']['value'] ?? 0);
    $net = isset($br['net_amount']['value']) ? (float)$br['net_amount']['value'] : round($gross - $fee, 2);
    return ['gross' => round($gross, 2), 'fee' => round($fee, 2), 'net' => round($net, 2), 'currency' => (string)($br['gross_amount']['currency_code'] ?? 'USD')];
}
/* Fee breakdown for an order: stored columns first, then the stored capture, then (optionally)
 * a live lookup at PayPal. Saves whatever it finds so it is only worked out once. */
function order_fee_breakdown(array &$o, bool $fetch = false): ?array {
    if ((string)($o['gateway'] ?? '') !== 'paypal') return null;
    if (!in_array((string)($o['status'] ?? ''), ['paid', 'refunded', 'partially_refunded', 'disputed'], true)) return null;
    $cur = (string)($o['currency'] ?? 'USD');
    if (isset($o['net_amount']) && $o['net_amount'] !== null && $o['net_amount'] !== '') {
        $fee = (float)($o['fee_amount'] ?? 0); $net = (float)$o['net_amount'];
        return ['gross' => round($net + $fee, 2), 'fee' => round($fee, 2), 'net' => round($net, 2), 'currency' => $cur];
    }
    $br = paypal_breakdown_from_raw((string)($o['raw'] ?? ''));
    if (!$br && $fetch && trim((string)($o['txn_id'] ?? '')) !== '' && function_exists('paypal_capture_details')) {
        try { $br = paypal_breakdown_from_raw(json_encode(paypal_capture_details((int)$o['company_id'], (string)$o['txn_id']))); } catch (\Throwable $e) { error_log('[farepay paypal fee] ' . $e->getMessage()); }
    }
    if (!$br) return null;
    db()->prepare('UPDATE orders SET fee_amount=?, net_amount=? WHERE uid=?')->execute([$br['fee'], $br['net'], (string)$o['uid']]);
    $o['fee_amount'] = $br['fee']; $o['net_amount'] = $br['net'];
    return $br;
}
/* One-off: fill fee/net for every PayPal payment whose capture is already stored. */
function paypal_fees_backfill(): void {
    $rows = db()->query("SELECT uid, raw FROM orders WHERE gateway='paypal' AND net_amount IS NULL AND raw LIKE '%seller_receivable_breakdown%'")->fetchAll();
    foreach ($rows as $r) {
        $br = paypal_breakdown_from_raw((string)$r['raw']);
        if ($br) db()->prepare('UPDATE orders SET fee_amount=?, net_amount=? WHERE uid=?')->execute([$br['fee'], $br['net'], (string)$r['uid']]);
    }
}
/* Admin detail block: what the customer paid, what PayPal kept and what was actually received. */
function fee_breakdown_block(array &$o): string {
    $br = order_fee_breakdown($o, true);
    if (!$br) return '';
    $cur = $br['currency'];
    $pct = $br['gross'] > 0 ? round($br['fee'] / $br['gross'] * 100, 2) : 0;
    return '<div class="mt-4 rounded-xl border border-sky-200 bg-sky-50/60 px-4 py-3" data-testid="fee-breakdown">'
        . '<p class="text-xs font-bold text-sky-800 mb-2">PayPal settlement</p>'
        . '<dl class="grid grid-cols-3 gap-3 text-sm">'
        . '<div><dt class="text-[11px] uppercase text-slate-400">Charged to customer</dt><dd class="font-semibold text-slate-800" data-testid="fee-gross">' . h(money($br['gross'], $cur)) . '</dd></div>'
        . '<div><dt class="text-[11px] uppercase text-slate-400">PayPal fee</dt><dd class="font-semibold text-rose-600" data-testid="fee-fee">&minus; ' . h(money($br['fee'], $cur)) . ' <span class="text-[11px] font-normal text-slate-400">(' . $pct . '%)</span></dd></div>'
        . '<div><dt class="text-[11px] uppercase text-slate-400">PayPal received (net)</dt><dd class="font-bold text-emerald-700" data-testid="fee-net">' . h(money($br['net'], $cur)) . '</dd></div>'
        . '</dl></div>';
}
