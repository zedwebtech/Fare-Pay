<?php
declare(strict_types=1);

/* ============================================================================
 * Review pack - the documents PayPal (or any processor) asks for while a payment is under
 * review. Three per customer, each company in its OWN layout family + brand palette:
 *   supplier    : "Provide proof of supplier"          - who supplies / produces the service
 *   txninfo     : "Provide more info about this transaction"
 *   fulfillment : "Provide proof of fulfillment"       - what was delivered, how, when, to whom
 * All built from what FARE PAY already knows (items, payer, fee/net, signed feedback, IP /
 * device, terms acceptance, e-mail trail) and saved under the customer like the receipt.
 * ========================================================================== */

/* ---------------- which documents, under which label ---------------- */
/* PayPal asks for all three; card gateways (Authorize.Net, NMI, Stripe, ...) only ever ask for proof of fulfillment. */
function review_pack_types(array $order): array {
    // Ticket Booking / Car Rental: no Proof of Supplier.
    if ((string)($order['gateway'] ?? '') !== 'paypal') return ['fulfillment'];
    return niche_is_booking(niche_of_cid((int)($order['company_id'] ?? 0))) ? ['txninfo', 'fulfillment'] : ['supplier', 'txninfo', 'fulfillment'];
}
/* "PayPal review" / "Authorize.Net · Maverick review" - the gateway (and merchant account) that is reviewing. */
function review_pack_label(array $order): string {
    $gw = gateway_display_name((string)($order['gateway'] ?? ''));
    if ((string)($order['gateway'] ?? '') === 'paypal') return 'PayPal review';
    $m = order_gateway_merchant_short($order);
    return $gw . ($m !== '' && strcasecmp($m, $gw) !== 0 ? ' · ' . $m : '') . ' review';
}
function review_pack_titles(): array {
    return ['supplier' => 'Proof of Supplier', 'txninfo' => 'More Info About This Transaction', 'fulfillment' => 'Proof of Fulfillment'];
}

/* ---------------- data helpers ---------------- */
function ppdoc_items(array $company, array $order, array $link): array {
    $items = !empty($order['items_json']) ? (json_decode((string)$order['items_json'], true) ?: []) : [];
    if (!$items) {
        $items = order_line_items($company, $link, (float)$order['amount']);
        try { db()->prepare('UPDATE orders SET items_json=? WHERE uid=?')->execute([json_encode($items), (string)$order['uid']]); } catch (\Throwable $e) {}
    }
    return $items;
}
/* What the customer paid with, as PayPal reported it (payer name / e-mail / id / country). */
function ppdoc_payer(array $order): array {
    $raw = json_decode((string)($order['raw'] ?? ''), true) ?: [];
    $p = $raw['payer'] ?? [];
    $src = $raw['payment_source']['paypal'] ?? ($raw['payment_source']['card'] ?? []);
    $name = trim(((string)($p['name']['given_name'] ?? ($src['name']['given_name'] ?? ''))) . ' ' . ((string)($p['name']['surname'] ?? ($src['name']['surname'] ?? ''))));
    $cap = $raw['purchase_units'][0]['payments']['captures'][0] ?? (isset($raw['seller_receivable_breakdown']) ? $raw : []);
    return [
        'name' => $name, 'email' => (string)($p['email_address'] ?? ($src['email_address'] ?? '')), 'payer_id' => (string)($p['payer_id'] ?? ($src['account_id'] ?? '')),
        'country' => (string)($p['address']['country_code'] ?? ($src['address']['country_code'] ?? '')), 'status' => (string)($src['account_status'] ?? ''),
        'order_id' => (string)($raw['id'] ?? ''), 'capture_id' => (string)($cap['id'] ?? ''), 'capture_status' => (string)($cap['status'] ?? ''),
        'create_time' => (string)($raw['create_time'] ?? ($cap['create_time'] ?? '')), 'update_time' => (string)($cap['update_time'] ?? ($raw['update_time'] ?? '')),
        'seller_protection' => (string)($cap['seller_protection']['status'] ?? ''),
        'card_brand' => (string)($raw['payment_source']['card']['brand'] ?? ''), 'card_last' => (string)($raw['payment_source']['card']['last_digits'] ?? ''),
    ];
}
/* E-mails FARE PAY sent to the CUSTOMER about this order (internal company / admin copies stay out). */
function ppdoc_mail_trail(array $order): array {
    $uid = (string)$order['uid']; $inv = (string)($order['invoice_no'] ?? ''); $cust = strtolower(trim((string)($order['customer_email'] ?? '')));
    if ($cust === '') return [];
    try {
        $st = db()->prepare("SELECT to_email, subject, status, created_at, sent_at FROM mail_queue WHERE LOWER(to_email)=? AND (thread_key=? OR subject LIKE ? " . ($inv !== '' ? "OR subject LIKE ?" : '') . ") ORDER BY id LIMIT 30");
        $params = [$cust, 'order-' . $uid, '%' . $uid . '%']; if ($inv !== '') $params[] = '%' . $inv . '%';
        $st->execute($params);
        return $st->fetchAll();
    } catch (\Throwable $e) { return []; }
}
function ppdoc_fmt(string $iso, string $fmt = 'M j, Y g:i A'): string { $t = strtotime($iso); return $t ? date($fmt, $t) . ' UTC' : ''; }
/* Everything the three documents share about one order. */
function ppdoc_context(array $company, array $order, array $link): array {
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $cctx = json_decode((string)($order['checkout_ctx'] ?? ''), true) ?: [];
    $termsText = trim((string)($meta['terms_text'] ?? ''));
    $accepted = !empty($meta['terms_accepted']) || $termsText !== '';
    $sig = trim((string)($order['feedback_signature'] ?? ''));
    $acceptedAt = (string)($meta['terms_accepted_at'] ?? ($meta['time'] ?? ''));
    $g = $meta['geo'] ?? [];
    return [
        'items' => ppdoc_items($company, $order, $link), 'meta' => $meta, 'cctx' => $cctx, 'pp' => ppdoc_payer($order),
        'gw' => gateway_display_name((string)$order['gateway']), 'review' => review_pack_label($order), 'accepted' => $accepted, 'sig' => $sig, 'signed' => $sig !== '' || $accepted,
        'accepted_at' => $acceptedAt, 'accepted_local' => sig_local_time($meta),
        'loc' => trim(implode(', ', array_filter([(string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')])), ', '),
        'ctx_rows' => feedback_context_rows($meta), 'checkout_rows' => feedback_context_rows($cctx),
        'services' => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($company['services'] ?? ''))))),
        'niche' => company_niche($company), 'direct' => !empty($order['ppd']), // paid straight into PayPal (lib/ppdirect.php): no FARE PAY checkout data
    ];
}
/* Chronological story of the payment - what a reviewer wants to see at a glance. */
function ppdoc_timeline(array $company, array $order, array $link, array $c): array {
    $pp = $c['pp']; $gw = $c['gw'];
    $t = [];
    if (!empty($link['created_at']) && strtotime((string)$link['created_at']) >= strtotime((string)$order['created_at']) - 30 * 86400) $t[] = [$link['created_at'], 'Payment request issued', 'Payment link "' . (string)($link['title'] ?? 'Payment') . '" created by ' . $company['name'] . ' and sent to the customer.'];
    $t[] = [(string)$order['created_at'], 'Customer paid', ($c['direct'] ? 'The customer paid directly to the merchant\'s PayPal account - ' . ppd_type_label((string)($order['ppd']['event_code'] ?? '')) . ', ' . ppd_instrument_label($order['ppd']) : 'Checkout completed by the customer through ' . $gw) . ($pp['email'] !== '' ? ' (payer ' . $pp['email'] . ')' : '') . ' for ' . money((float)$order['amount'], (string)$order['currency']) . '.'];
    $t[] = [(string)$order['created_at'], niche_text($c['niche'], 'tl_title'), niche_text($c['niche'], 'tl_body', ['cust' => (string)($order['customer_email'] ?: $order['customer_name'])])];
    if (order_hold_released($order)) {
        $t[] = [(string)$order['created_at'], 'PayPal review (hold)', 'PayPal placed the payment under its own security review; funds were not yet available to the merchant.'];
        $t[] = [(string)$order['hold_released_at'], 'Hold released', 'PayPal released the payment to the merchant\'s balance after ' . hold_duration_label(strtotime((string)$order['created_at']) ?: time(), strtotime((string)$order['hold_released_at']) ?: time()) . '.'];
    }
    foreach (ppdoc_mail_trail($order) as $m) {
        if ((string)$m['status'] === 'sent') { $t[] = [(string)($m['sent_at'] ?: $m['created_at']), 'Receipt & invoice e-mailed to the customer', 'Sent to ' . $m['to_email'] . ' - "' . $m['subject'] . '".']; break; }
    }
    if ($c['accepted_at'] !== '' || $c['sig'] !== '') {
        $t[] = [$c['accepted_at'] !== '' ? $c['accepted_at'] : (string)$order['created_at'], 'Customer confirmed delivery & satisfaction', 'The customer electronically signed the satisfaction confirmation' . ($c['sig'] !== '' ? ' as "' . $c['sig'] . '"' : '') . (($c['meta']['ip'] ?? '') !== '' ? ' from IP ' . $c['meta']['ip'] : '') . ($c['loc'] !== '' ? ' (' . $c['loc'] . ')' : '') . ' and accepted the terms of service.'];
    }
    if ((string)$order['status'] === 'refunded') $t[] = [(string)($order['refunded_at'] ?? $order['created_at']), 'Refunded', 'Refund of ' . money((float)($order['refunded_amount'] ?? $order['amount']), (string)$order['currency']) . ' issued to the customer.'];
    if ((string)$order['status'] === 'disputed') $t[] = [(string)($order['dispute_opened_at'] ?? $order['created_at']), 'Dispute opened', 'A dispute / chargeback was raised; this record forms part of the merchant\'s evidence.'];
    usort($t, fn($a, $b) => strcmp((string)$a[0], (string)$b[0]));
    return $t;
}

/* ---------------- shared content blocks ---------------- */
function ppdoc_kv(string $rows): string { return $rows !== '' ? '<table class="kv">' . $rows . '</table>' : ''; }
function ppdoc_row(string $k, string $v): string { return trim($v) !== '' ? '<tr><td class="k">' . h($k) . '</td><td class="v">' . h($v) . '</td></tr>' : ''; }
function ppdoc_items_table(array $items, array $order, array $company): string {
    $n = company_niche($company);
    $h = '<table class="items"><tr><th style="width:55%">' . h(niche_text($n, 'item_col')) . '</th><th>Type</th><th class="r">Amount</th></tr>';
    foreach ($items as $it) { $a = (float)($it['amount'] ?? 0); $d = trim((string)($it['description'] ?? '')); $h .= '<tr><td><b>' . h((string)($it['name'] ?? 'Service')) . '</b>' . ($d !== '' ? '<div class="muted">' . h($d) . '</div>' : '') . '<div class="muted">' . h(niche_text($n, 'item_sub', ['name' => (string)$company['name']])) . '</div></td><td>' . h(niche_text($n, 'item_type')) . '</td><td class="r">' . h(money($a, (string)$order['currency'])) . '</td></tr>'; }
    $h .= '<tr class="tot"><td colspan="2" class="r">Total charged</td><td class="r">' . h(money((float)$order['amount'], (string)$order['currency'])) . '</td></tr></table>';
    return $h;
}
function ppdoc_timeline_table(array $events): string {
    $tl = ''; foreach ($events as $e) $tl .= '<tr><td class="when">' . h(ppdoc_fmt((string)$e[0], 'M j, Y g:i A')) . '</td><td class="what">' . h($e[1]) . '</td><td>' . h($e[2]) . '</td></tr>';
    return '<table class="tl">' . $tl . '</table>';
}
function ppdoc_trail_table(array $trail): string {
    if (!$trail) return '';
    $tr = ''; foreach ($trail as $m) $tr .= '<tr><td class="when">' . h(ppdoc_fmt((string)($m['sent_at'] ?: $m['created_at']), 'M j, Y g:i A')) . '</td><td class="what">' . h((string)$m['to_email']) . '</td><td>' . h((string)$m['subject']) . ' <span class="muted">(' . h((string)$m['status']) . ')</span></td></tr>';
    return '<table class="tl">' . $tr . '</table>';
}
function ppdoc_feedback_block(array $order, array $c, string $ink): string {
    $raw = trim((string)($order['feedback_text'] ?? ''));
    $rating = 0; if (preg_match('/^\[(\d)\/5\]/', $raw, $mm)) { $rating = (int)$mm[1]; $raw = trim(preg_replace('/^\[\d\/5\]\s*/', '', $raw)); }
    if ($raw === '' && $c['sig'] === '' && !$c['meta']) return '<div class="box muted">The customer has not signed the satisfaction confirmation yet - the device / IP evidence comes from the checkout.</div>';
    $paras = '';
    foreach (preg_split('/\n+/', $raw) as $p) { $p = trim($p); if ($p !== '') $paras .= '<p>' . h($p) . '</p>'; }
    $stars = $rating > 0 ? '<div class="stars">' . str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating) . '</div>' : '';
    return '<div class="box quote">' . $stars . $paras . ($c['sig'] !== '' ? '<div class="signed"><span class="muted">Electronically signed,</span><br>' . signature_html($c['sig'], company_sig_spec((int)$order['company_id']), 34, false, $ink) . sig_stamp_html($c['meta'], '#94a3b8') . '</div>' : '') . '</div>';
}
function ppdoc_acceptance_box(array $c): string {
    return '<div class="' . ($c['accepted'] ? 'ok' : 'box') . '">' . ($c['accepted'] ? '<b>&#10003; Terms of service accepted by the customer' . ($c['accepted_local'] !== '' ? ' on ' . h($c['accepted_local']) : '') . '</b> - ' . h(niche_text((string)($c['niche'] ?? 'digital'), 'accept_tail')) : 'No explicit terms acceptance recorded yet.') . '</div>';
}
function ppdoc_docs_on_file(array $order, array $c, array $extra = []): string {
    if ($c['direct']) { $rows = ppdoc_row('Invoice', (string)($order['invoice_no'] ?? '')) . ppdoc_row('Receipt', (string)($order['receipt_no'] ?? '')) . ppdoc_row('Dispute Shield', 'Available - PayPal transaction & payer evidence') . ppdoc_row('Service completion record', 'Available - merchant statement of delivery'); foreach ($extra as $k => $v) $rows .= ppdoc_row($k, $v); return ppdoc_kv($rows); }
    $rows = ppdoc_row('Invoice', (string)($order['invoice_no'] ?? '')) . ppdoc_row('Receipt', (string)($order['receipt_no'] ?? ''))
        . ppdoc_row('Dispute Shield', $c['signed'] ? 'Available - terms acceptance, signed feedback and IP evidence' : 'Available - transaction details and checkout evidence (customer confirmation not signed yet)')
        . ppdoc_row('IP / device report', $c['ctx_rows'] !== '' ? 'Available - captured at signature time' : ($c['checkout_rows'] !== '' ? 'Available - captured at checkout' : ''));
    foreach ($extra as $k => $v) $rows .= ppdoc_row($k, $v);
    return ppdoc_kv($rows);
}
function ppdoc_evidence_section(array $c): string {
    $h = '';
    if ($c['ctx_rows'] !== '') $h .= '<p class="lbl">At the signed confirmation</p>' . ppdoc_kv($c['ctx_rows']);
    if ($c['checkout_rows'] !== '') $h .= '<p class="lbl"' . ($h !== '' ? ' style="margin-top:8px"' : '') . '>At checkout (payment)</p>' . ppdoc_kv($c['checkout_rows']);
    if ($h === '') return '<div class="box muted">Not captured yet.</div>';
    $ip1 = trim((string)($c['meta']['ip'] ?? '')); $ip2 = trim((string)($c['cctx']['ip'] ?? ''));
    if ($ip1 !== '' && $ip2 !== '') $h .= $ip1 === $ip2 ? '<div class="ok" style="margin-top:8px">&#10003; The same IP address (' . h($ip1) . ') was used to pay and to confirm delivery - consistent with one and the same customer.</div>' : '<div class="box muted" style="margin-top:8px">Different IP addresses at checkout (' . h($ip2) . ') and at confirmation (' . h($ip1) . ') - both are shown above.</div>';
    return $h;
}

/* ---------------- 1. Proof of supplier ---------------- */
function supplier_info_html(array $company, array $order, array $link, string $docNo): string {
    $c = ppdoc_context($company, $order, $link); $pp = $c['pp']; $gw = $c['gw']; $name = (string)$company['name'];
    $txn = (string)($pp['capture_id'] ?: $order['txn_id']);
    $supplier = ppdoc_row('Legal / trading name', $name) . ppdoc_row('Business address', (string)($company['address'] ?? '')) . ppdoc_row('E-mail', (string)($company['email'] ?? '')) . ppdoc_row('Phone', (string)($company['phone'] ?? ''))
        . ppdoc_row('Role in this transaction', 'Direct supplier and service provider - the services are produced in-house by ' . $name . '\'s own team') . ppdoc_row('Third-party supplier / drop-shipper', 'None - no goods are purchased from or shipped by any third party') . ppdoc_row('Type of goods / services', 'Digital and professional services (intangible, custom or time-based deliverables)') . ppdoc_row('Delivery method', 'Electronic / remote - delivered by e-mail, online access or remote session; no physical shipment');
    $nature = '<div class="box">' . h($name) . ' provides digital and professional services' . ($c['services'] ? ', including: <b>' . h(implode(', ', array_slice($c['services'], 0, 10))) . (count($c['services']) > 10 ? ', &hellip;' : '') . '</b>' : '') . '. Work is scoped with the customer, produced by the company\'s own staff and delivered electronically. Because the deliverables are intangible there is no inventory, no purchase order to a third party and no tracking number - delivery is evidenced by ' . ($c['direct'] ? 'the delivery record and PayPal\'s own record of the payer and the payment' : 'the customer\'s written confirmation of receipt and satisfaction and the technical trail captured at that moment') . '.</div>';
    $sold = ppdoc_items_table($c['items'], $order, $company) . ppdoc_kv(ppdoc_row($c['direct'] ? 'PayPal subject' : 'Payment request', (string)($link['title'] ?? 'Payment')) . ppdoc_row('Description', (string)($link['description'] ?? '')) . ppdoc_row('Paid via', $gw . ($txn !== '' ? ' - transaction ' . $txn : '')) . ppdoc_row('Customer', trim((string)($order['customer_name'] ?? '')) . ((string)($order['customer_email'] ?? '') !== '' ? ' <' . $order['customer_email'] . '>' : '')));
    $doc = [
        'type' => 'supplier', 'title' => 'Supplier Information', 'kicker' => 'Statement of supplier & service provider', 'docNo' => $docNo, 'badge' => 'Direct supplier',
        'facts' => [['Transaction', $txn], ['Amount', money((float)$order['amount'], (string)$order['currency'])], ['Paid on', date('M j, Y', strtotime((string)$order['created_at']))]],
        'intro' => 'This statement confirms that <b>' . h($name) . '</b> is the supplier of record for transaction <b>' . h($txn) . '</b> of ' . h(money((float)$order['amount'], (string)$order['currency'])) . ' paid on ' . h(date('F j, Y', strtotime((string)$order['created_at']))) . '. The company sells digital / professional services that its own team produces and delivers electronically; no upstream supplier, manufacturer, wholesaler or shipping carrier is involved in this sale.',
        'sections' => [
            ['Supplier (the merchant)', ppdoc_kv($supplier)],
            ['Nature of business', $nature],
            ['Services supplied in this transaction', $sold],
            ...($c['direct'] ? [['PayPal payment evidence', ppd_evidence_block($order)]] : [
            ['Proof of delivery & customer acceptance', ppdoc_acceptance_box($c) . '<div style="height:8px"></div>' . ppdoc_feedback_block($order, $c, '%INK%')],
            ['Device, location & IP captured at acceptance', ppdoc_kv($c['ctx_rows']) ?: ppdoc_kv($c['checkout_rows']) ?: '<div class="box muted">Not captured yet.</div>']]),
            ['Supporting documents on file', ppdoc_docs_on_file($order, $c)],
        ],
        'decl' => 'I confirm that ' . h($name) . ' is the sole supplier of the services in this transaction, that no third-party supplier was involved, and that the services were delivered electronically to the customer named above. The information in this document is true and taken from the merchant\'s own records.',
        'foot' => 'Supplier information',
    ];
    return ppdoc_render($company, $order, $doc);
}

/* ---------------- 2. More information about this transaction ---------------- */
function txn_info_html(array $company, array $order, array $link, string $docNo): string {
    $c = ppdoc_context($company, $order, $link); $pp = $c['pp']; $gw = $c['gw']; $name = (string)$company['name'];
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $fi = order_fee_info($order);
    $status = ucfirst((string)$order['status']);
    if (order_hold_released($order)) $status .= ' (PayPal hold released ' . date('M j, Y', strtotime((string)$order['hold_released_at'])) . ')';
    if ($att = order_retry_attempts($order)) $status .= ' - completed after ' . count($att) . ' earlier attempt' . (count($att) === 1 ? '' : 's') . ' that did not go through';
    $txn = (string)($pp['capture_id'] ?: $order['txn_id']);
    $txnRows = ppdoc_row('Merchant order reference', (string)$order['uid']) . ppdoc_row('Invoice No.', (string)($order['invoice_no'] ?? '')) . ppdoc_row('Receipt No.', (string)($order['receipt_no'] ?? ''))
        . ppdoc_row('Payment processor', $gw . (order_gateway_merchant_short($order) !== '' ? ' - ' . order_gateway_merchant_short($order) : ''))
        . ppdoc_row($order['gateway'] === 'paypal' ? 'PayPal transaction ID' : 'Gateway transaction ID', $txn)
        . ($pp['order_id'] !== '' && $pp['order_id'] !== ($pp['capture_id'] ?: '') ? ppdoc_row('PayPal order ID', $pp['order_id']) : '')
        . ppdoc_row('Date & time of payment', ppdoc_fmt((string)$order['created_at'], 'F j, Y g:i A'))
        . ppdoc_row('Amount charged', money((float)$order['amount'], (string)$order['currency']))
        . ($fi['fee'] !== null ? ppdoc_row('Processing fee', money((float)$fi['fee'], (string)$order['currency']) . ($fi['reported'] ? '' : ' (estimated)')) . ppdoc_row('Net received by merchant', money((float)$fi['net'], (string)$order['currency'])) : '')
        . ppdoc_row('Status', $status) . ($c['direct'] ? ppdoc_row('PayPal seller protection', ppd_protection_label((string)$order['ppd']['protection'])) : ($pp['seller_protection'] !== '' ? ppdoc_row('PayPal seller protection', $pp['seller_protection']) : '')) . ppdoc_row('Card used', card_line_doc($order)) . ppdoc_row('Card verification', (string)($order['threeds_status'] ?? ''));
    $home = trim(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')) . ', ' . trim(($b['city'] ?? '') . ' ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '') . ' ' . ($b['country'] ?? '')), ', ');
    $custRows = ppdoc_row('Customer name', (string)($order['customer_name'] ?? '')) . ppdoc_row('E-mail', (string)($order['customer_email'] ?? '')) . ppdoc_row('Phone', (string)($order['customer_phone'] ?? '')) . ppdoc_row('Billing address', $home)
        . ($c['direct'] ? ppdoc_row('Paid with', ppd_instrument_label($order['ppd'])) . ppdoc_row('Account', ppd_account_label($order['ppd'])) . ppdoc_row('Country', ppd_country_name((string)$order['ppd']['payer_country'])) : ppdoc_row('PayPal account holder', $pp['name']) . ppdoc_row('PayPal account e-mail', $pp['email']) . ppdoc_row('PayPal payer ID', $pp['payer_id']) . ppdoc_row('PayPal account country', $pp['country']) . ppdoc_row('PayPal account status', $pp['status']));
    $match = !$c['direct'] && $pp['email'] !== '' && (string)($order['customer_email'] ?? '') !== '' ? (strcasecmp(trim($pp['email']), trim((string)$order['customer_email'])) === 0 ? '<div class="ok" style="margin-top:8px">&#10003; The e-mail the customer gave at checkout matches the PayPal account that paid.</div>' : '<div class="box muted" style="margin-top:8px">The checkout e-mail differs from the PayPal account e-mail - both are shown above.</div>') : '';
    $sold = ppdoc_items_table($c['items'], $order, $company) . ppdoc_kv(ppdoc_row($c['direct'] ? 'PayPal subject' : 'Payment request', (string)($link['title'] ?? 'Payment')) . ppdoc_row('Description given to the customer', (string)($link['description'] ?? '')) . ppdoc_row(niche_text($c['niche'], 'txn_delivered_label'), niche_text($c['niche'], 'txn_delivered', ['name' => $name])));
    $sections = [
        ['Transaction', ppdoc_kv($txnRows)],
        ['Customer / buyer', ppdoc_kv($custRows) . $match],
        ['What was purchased', $sold],
        ['Timeline', ppdoc_timeline_table(ppdoc_timeline($company, $order, $link, $c))],
        ...($c['direct'] ? [['PayPal payment evidence', ppd_evidence_block($order)], ['After the payment', ppd_after_block($order['ppd'])]] : [
        ['Customer\'s written confirmation of delivery & satisfaction', ppdoc_feedback_block($order, $c, '%INK%')],
        ['Device, location & IP evidence', ppdoc_evidence_section($c)]]),
    ];
    if ($tr = ppdoc_trail_table(ppdoc_mail_trail($order))) $sections[] = ['Communication trail (e-mails sent to the customer)', $tr];
    $doc = [
        'type' => 'txninfo', 'title' => 'Transaction Information', 'kicker' => 'Complete record of this transaction', 'docNo' => $docNo, 'badge' => ucfirst((string)$order['status']),
        'facts' => [['Transaction', $txn], ['Amount', money((float)$order['amount'], (string)$order['currency'])], ['Paid on', date('M j, Y', strtotime((string)$order['created_at']))]],
        'intro' => 'This record documents transaction <b>' . h($txn) . '</b> in full: what was sold, who bought it, how and when it was paid, ' . niche_text($c['niche'], 'txn_how') . ($c['direct'] ? ' and PayPal\'s own record of the payer - all taken from ' . h($name) . '\'s PayPal account and records.' : ', and the customer\'s own written acceptance - all taken from ' . h($name) . '\'s payment records.'),
        'sections' => $sections,
        'decl' => 'The above is a complete and accurate account of this transaction from the merchant\'s records. Supporting PDFs (' . niche_text($c['niche'], 'txn_docs') . ') are available on request.',
        'foot' => 'Transaction information',
    ];
    return ppdoc_render($company, $order, $doc);
}

/* ---------------- 3. Proof of fulfillment ---------------- */
function fulfillment_html(array $company, array $order, array $link, string $docNo): string {
    $c = ppdoc_context($company, $order, $link); $pp = $c['pp']; $gw = $c['gw']; $name = (string)$company['name'];
    $txn = (string)($pp['capture_id'] ?: $order['txn_id']);
    $paidAt = (string)$order['created_at'];
    $confirmed = $c['accepted_at'] !== '' ? $c['accepted_at'] : '';
    $to = trim((string)($order['customer_name'] ?? '')) . ((string)($order['customer_email'] ?? '') !== '' ? ' <' . $order['customer_email'] . '>' : '');
    $n = $c['niche']; $book = niche_is_booking($n);
    $status = $c['direct'] ? 'Delivered - paid directly in PayPal' : niche_text($n, $c['signed'] ? 'ff_status_signed' : 'ff_status_pending');
    $summary = ppdoc_row('Fulfillment status', $status) . ppdoc_row('Merchant order reference', (string)$order['uid']) . ppdoc_row($order['gateway'] === 'paypal' ? 'PayPal transaction ID' : 'Gateway transaction ID', $txn)
        . ppdoc_row('Order placed & paid', ppdoc_fmt($paidAt, 'F j, Y g:i A')) . ppdoc_row(niche_text($n, 'ff_on_label'), ppdoc_fmt($paidAt, 'F j, Y') . niche_text($n, 'ff_on_suffix'))
        . ($confirmed !== '' ? ppdoc_row('Completion confirmed by the customer', $c['accepted_local'] !== '' ? $c['accepted_local'] : ppdoc_fmt($confirmed, 'F j, Y g:i A')) : '')
        . ppdoc_row('Delivered to', $to) . ppdoc_row('Delivery method', niche_text($n, 'ff_method', ['name' => $name]))
        . ppdoc_row('Shipping carrier / tracking number', niche_text($n, 'ff_ship'))
        . ppdoc_row('Amount', money((float)$order['amount'], (string)$order['currency']));
    $confirmation = ppdoc_acceptance_box($c) . '<div style="height:8px"></div>' . ppdoc_feedback_block($order, $c, '%INK%');
    $ledger = ppdoc_timeline_table(ppdoc_timeline($company, $order, $link, $c));
    $why = $book ? '<div class="box">' . h(niche_text($n, 'ff_why', ['name' => $name])) . '</div>' : '<div class="box">' . h($name) . ' sells intangible digital and professional services' . ($c['services'] ? ' such as <b>' . h(implode(', ', array_slice($c['services'], 0, 6))) . '</b>' : '') . '. Because nothing is shipped, there is no carrier tracking number. Fulfillment is instead evidenced by ' . ($c['direct'] ? '(a) the delivery record above, (b) PayPal\'s own record of the payer and the payment, (c) the merchant\'s service completion record and (d) the invoice and receipt for this payment' : '(a) the delivery record above, (b) the customer\'s own electronically signed confirmation that the service was received and is satisfactory, (c) the IP address, device and location captured when the customer paid and when they confirmed, and (d) the receipt / invoice e-mailed to the customer') . ' - the standard evidence of fulfillment for intangible goods and services.</div>';
    $sections = [
        ['Fulfillment summary', ppdoc_kv($summary)],
        [niche_text($n, 'ff_what'), ppdoc_items_table($c['items'], $order, $company) . ppdoc_kv(ppdoc_row($c['direct'] ? 'PayPal subject' : 'Payment request', (string)($link['title'] ?? 'Payment')) . ppdoc_row('Description given to the customer', (string)($link['description'] ?? '')))],
        ['Why there is no tracking number', $why],
        ['Fulfillment ledger', $ledger],
        ...($c['direct'] ? [['PayPal payment evidence', ppd_evidence_block($order)]] : [
        ['Customer\'s confirmation of receipt & satisfaction', $confirmation],
        ['Delivery evidence - device, location & IP', ppdoc_evidence_section($c)]]),
    ];
    if ($tr = ppdoc_trail_table(ppdoc_mail_trail($order))) $sections[] = ['Customer communications (e-mails sent to the customer)', $tr];
    $sections[] = ['Supporting documents on file', ppdoc_docs_on_file($order, $c, $book ? ['Transaction information' => 'Available - full transaction record'] : ['Supplier information' => 'Available - proof that ' . $name . ' is the direct supplier', 'Transaction information' => 'Available - full transaction record'])];
    $confTxt = $confirmed !== '' ? '; the customer confirmed receipt and satisfaction in writing on <b>' . h(date('F j, Y', strtotime($confirmed))) . '</b>' : '';
    $confDecl = $confirmed !== '' ? ', and that the customer confirmed receipt and satisfaction on ' . h(date('F j, Y', strtotime($confirmed))) : '';
    $doc = [
        'type' => 'fulfillment', 'title' => 'Proof of Fulfillment', 'kicker' => 'Delivery & completion record', 'docNo' => $docNo, 'badge' => 'Fulfilled · ' . date('M j, Y', strtotime($confirmed !== '' ? $confirmed : $paidAt)),
        'facts' => [['Transaction', $txn], [$book ? 'Booked' : 'Delivered', date('M j, Y', strtotime($paidAt))], $c['direct'] ? ['Paid via', 'PayPal'] : ['Confirmed', $confirmed !== '' ? date('M j, Y', strtotime($confirmed)) : 'Pending']],
        'intro' => $book ? niche_text($n, 'ff_intro', ['txn' => h($txn), 'name' => h($name), 'date' => h(date('F j, Y', strtotime($paidAt))), 'confirmed' => $confTxt]) : 'This record documents the fulfillment of transaction <b>' . h($txn) . '</b>. The order was for intangible digital / professional services supplied directly by <b>' . h($name) . '</b> and delivered electronically to the customer on <b>' . h(date('F j, Y', strtotime($paidAt))) . '</b>' . ($confirmed !== '' ? '; the customer confirmed receipt and satisfaction in writing on <b>' . h(date('F j, Y', strtotime($confirmed))) . '</b>' : '') . '. It contains the delivery details' . ($c['direct'] ? ' and PayPal\'s record of the payment.' : ', the customer\'s own confirmation and the technical evidence behind it.'),
        'sections' => $sections,
        'decl' => $book ? niche_text($n, 'ff_decl', ['name' => h($name), 'date' => h(date('F j, Y', strtotime($paidAt))), 'confirmed' => $confDecl]) : 'We confirm that the services listed above were delivered in full by ' . h($name) . ' to the customer named in this record on ' . h(date('F j, Y', strtotime($paidAt))) . ($confirmed !== '' ? ', and that the customer confirmed receipt and satisfaction on ' . h(date('F j, Y', strtotime($confirmed))) : '') . '. No physical goods were shipped; the information in this document is true and taken from the merchant\'s own records.',
        'foot' => 'Proof of fulfillment',
    ];
    return ppdoc_render($company, $order, $doc);
}

/* ---------------- design families (one per company) ---------------- */
function review_design_families(): array {
    return [
        'band'      => ['name' => 'Aurora Band',     'desc' => 'full-width colour band header, numbered circle sections, striped key/value rows'],
        'spine'     => ['name' => 'Studio Spine',    'desc' => 'dark side panel, oversized section numbers in a left gutter, serif headings'],
        'ledger'    => ['name' => 'Classic Ledger',  'desc' => 'centred letterhead, double rules, roman-numbered sections, round seal'],
        'swiss'     => ['name' => 'Swiss Grid',      'desc' => 'heavy black rules, uppercase labels, one colour square, 01 / 02 section numbers'],
        'editorial' => ['name' => 'Editorial',       'desc' => 'condensed display title, two-column lead, pull-quote confirmation'],
        'card'      => ['name' => 'Card Deck',       'desc' => 'soft tinted page, every section in a white card with a coloured top strip'],
        'outline'   => ['name' => 'Framed Outline',  'desc' => 'double frame in the brand colour, centred header, pill section titles, rotated stamp'],
        'duotone'   => ['name' => 'Duotone',         'desc' => 'tinted title block beside a dark fact panel, accent-underlined sections, dark footer bar'],
    ];
}
/* The family this company's review documents use - assigned once (first unused one), then kept. */
function company_review_family(int $cid): string {
    static $cache = [];
    $fams = review_design_families();
    if (!empty($GLOBALS['PL_REVIEW_FAMILY']) && isset($fams[$GLOBALS['PL_REVIEW_FAMILY']])) return (string)$GLOBALS['PL_REVIEW_FAMILY']; // previews / QA
    if (isset($cache[$cid])) return $cache[$cid];
    $cur = (string)setting_get($cid, 'review_design', '');
    if (isset($fams[$cur])) return $cache[$cid] = $cur;
    $taken = [];
    try { $st = db()->prepare("SELECT svalue FROM settings WHERE skey='review_design' AND company_id<>?"); $st->execute([$cid]); $taken = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true); } catch (\Throwable $e) {}
    $free = array_values(array_diff(array_keys($fams), array_keys($taken))) ?: array_keys($fams);
    $slug = (string)(db()->query('SELECT slug FROM companies WHERE id=' . $cid)->fetchColumn() ?: ('company-' . $cid));
    $pick = $free[crc32($slug . '|' . $cid) % count($free)];
    try { setting_set($cid, 'review_design', $pick); } catch (\Throwable $e) {}
    return $cache[$cid] = $pick;
}
function company_review_style(array $company): array {
    $cid = (int)$company['id'];
    $d = company_design($cid);
    $pal = $d['pal'] + ['accent' => $d['pal']['pri'], 'dark' => $d['pal']['pri'], 'soft' => '#f5f7fb'];
    $fam = company_review_family($cid);
    $headByFam = ['band' => null, 'spine' => 'Playfair', 'ledger' => 'Playfair', 'swiss' => 'Poppins', 'editorial' => 'Bebas', 'card' => null, 'outline' => 'Playfair', 'duotone' => 'Poppins'];
    $head = $headByFam[$fam] ?? ($d['v2']['inv']['head_font'] ?? 'Sans');
    if ($head === null) { $head = (string)($d['v2']['inv']['head_font'] ?? 'Poppins'); if ($head === 'Sans') $head = 'Poppins'; }
    [$hcss, $hfam] = design_head_font_css($head);
    $wm = '';
    if ($fam !== 'card' && !empty($d['v2']['inv'])) { $spec = $d['v2']['inv']; if (($spec['wm'] ?? '') === 'text') $spec['wm_text'] = strtoupper((string)$company['name']); $wm = design_watermark_css($spec, $company, 140); } // never "ORIGINAL INVOICE" on a review document
    return ['fam' => $fam, 'pal' => $pal, 'hcss' => $hcss, 'hfam' => $hfam, 'wm' => $wm, 'name' => review_design_families()[$fam]['name']];
}

function ppdoc_base_css(array $pal, string $hfam): string {
    $pri = $pal['pri']; $dark = $pal['dark']; $soft = $pal['soft']; $acc = $pal['accent'];
    return sig_font_css() . '
    body{font-family:"DejaVu Sans",sans-serif;color:#1f2937;font-size:11px;line-height:1.55;margin:0;padding:0}
    .wrap{padding:30px 38px 26px}
    .muted{color:#6b7280;font-size:10px}
    .lbl{font-size:9px;text-transform:uppercase;letter-spacing:1px;color:#64748b;font-weight:bold;margin:0 0 3px}
    table{width:100%;border-collapse:collapse}
    .kv td.k{color:#6b7280;padding:3.5px 8px 3.5px 0;width:34%;vertical-align:top}
    .kv td.v{color:#111827;font-weight:bold;padding:3.5px 0;vertical-align:top}
    .box{background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;page-break-inside:avoid}
    .box p{margin:0 0 7px}
    .note{background:' . $soft . ';border:1px solid #e5e7eb;border-radius:8px;padding:10px 13px;color:#1f2937;font-size:11px;margin:0 0 6px}
    .ok{background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:9px 12px;color:#065f46;font-size:10.5px}
    .items th{font-size:9px;text-transform:uppercase;letter-spacing:.6px;color:#64748b;text-align:left;padding:5px 6px;border-bottom:1px solid #e2e8f0}
    .items td{padding:6px;border-bottom:1px solid #f1f5f9;vertical-align:top}
    .items td.r,.items th.r{text-align:right;white-space:nowrap}
    .items tr.tot td{font-weight:bold;color:' . $dark . ';border-bottom:0;padding-top:8px}
    .tl td{padding:5px 6px;vertical-align:top;border-bottom:1px solid #f1f5f9}
    .tl .when{white-space:nowrap;color:#64748b;width:140px;font-size:10px}
    .tl .what{font-weight:bold;color:#111827;width:185px}
    .stars{color:#f59e0b;font-size:14px;letter-spacing:2px;margin-bottom:4px}
    .signed{margin-top:8px;border-top:1px dashed #cbd5e1;padding-top:6px}
    .sec,.card{margin-top:15px;page-break-inside:avoid}
    .sh{font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#334155;border-bottom:1px solid #e5e7eb;padding-bottom:4px;margin:0 0 7px}
    .decl{margin-top:18px;border:1px dashed #cbd5e1;border-radius:8px;padding:11px 13px;font-size:10.5px;color:#334155;page-break-inside:avoid}
    .decl table,.decl td{page-break-inside:avoid}
    .sigline{font-size:14px;font-weight:bold;color:' . $pri . ';letter-spacing:.4px;line-height:1.2}
    .sigrule{border-top:1px solid #cbd5e1;margin-top:4px;padding-top:3px}
    .foot{margin-top:22px;border-top:1px solid #e5e7eb;padding-top:8px;color:#9ca3af;font-size:9px}
    .badge{display:inline-block;border-radius:999px;padding:2px 9px;font-size:9px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;background:' . $soft . ';color:' . $dark . ';border:1px solid ' . $acc . '}
    .facts td{padding:6px 10px 6px 0;vertical-align:top}
    .facts .fl{font-size:8.5px;text-transform:uppercase;letter-spacing:1px;color:#64748b}
    .facts .fv{font-weight:bold;color:#111827;font-size:12px}';
}
function ppdoc_family_css(string $fam, array $pal, string $hfam): string {
    $pri = $pal['pri']; $dark = $pal['dark']; $soft = $pal['soft']; $acc = $pal['accent'];
    switch ($fam) {
        case 'band': return '
    .wrap{padding:0 0 26px}
    .band{background:' . $pri . ';color:#fff;padding:26px 38px 22px}
    .band .brand{font-size:16px;font-weight:bold;color:#fff}
    .band .muted{color:' . $soft . '}
    .band .title{font-size:27px;color:#fff;line-height:1.1;margin-top:6px}
    .band .kicker{font-size:9.5px;letter-spacing:2px;text-transform:uppercase;color:' . $soft . '}
    .band .pill{display:inline-block;background:#fff;color:' . $pri . ';border-radius:999px;padding:3px 11px;font-weight:bold;font-size:9.5px;margin-top:6px}
    .inner{padding:18px 38px 0}
    .facts{background:' . $soft . ';border-radius:10px;margin-bottom:4px}.facts td{padding:9px 14px}
    .sh{border:0;padding:0;margin:0 0 8px;text-transform:none;letter-spacing:0;font-size:12.5px;color:' . $dark . ';font-weight:bold}
    .num{display:inline-block;width:20px;height:20px;border-radius:50%;background:' . $pri . ';color:#fff;text-align:center;line-height:20px;font-size:10px;font-weight:bold;margin-right:7px}
    .kv tr:nth-child(odd) td{background:' . $soft . '}.kv td{padding-left:6px !important;padding-right:6px !important}
    .items th{background:' . $dark . ';color:#fff;border:0}
    .decl{border:0;border-left:4px solid ' . $pri . ';border-radius:0 8px 8px 0;background:' . $soft . '}
    .foot{border-top:2px solid ' . $pri . '}';
        case 'spine': return '
    .wrap{padding:0 0 26px}
    .top td{vertical-align:top}
    .panel{background:' . $dark . ';color:#fff;width:150px;padding:30px 16px 26px 24px}
    .panel .muted{color:' . $soft . ';font-size:9.5px}
    .panel .no{font-size:11px;font-weight:bold;color:#fff;margin-top:14px;word-break:break-all}
    .panel .vt{font-size:9px;letter-spacing:3px;text-transform:uppercase;color:' . $acc . ';margin-top:30px}
    .lead{padding:30px 38px 0 26px}
    .lead .brand{font-size:19px;color:' . $dark . ';line-height:1.15}
    .lead .title{font-size:30px;color:' . $pri . ';line-height:1.05;margin-top:16px}
    .lead .kicker{font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:#64748b;margin-top:6px}
    .inner{padding:14px 38px 0 26px}
    .srow td{vertical-align:top}
    .gut{width:44px;font-size:30px;line-height:1;color:' . $acc . ';padding-top:2px}
    .sh{border:0;border-bottom:1px solid #e5e7eb;text-transform:none;letter-spacing:0;font-size:15px;color:' . $dark . ';padding-bottom:5px}
    .items th{border-bottom:2px solid ' . $dark . ';color:' . $dark . '}
    .decl{border:0;border-top:2px solid ' . $dark . ';border-radius:0;padding:12px 0 0}
    .foot{border-top:0;color:#94a3b8}';
        case 'ledger': return '
    .wrap{padding:34px 46px 28px}
    .letter{text-align:center}
    .letter .brand{font-size:22px;letter-spacing:2px;text-transform:uppercase;color:' . $dark . ';margin-top:6px}
    .rule2{border-top:3px double ' . $dark . ';margin:12px 0 10px}
    .letter .title{font-size:23px;letter-spacing:4px;text-transform:uppercase;color:' . $pri . ';margin-top:4px}
    .letter .kicker{font-style:italic;color:#64748b;font-size:10.5px}
    .letter .no{font-size:10px;color:#64748b;margin-top:6px}
    .facts{margin-top:10px;border-top:1px solid #d1d5db;border-bottom:1px solid #d1d5db}.facts td{text-align:center}
    .sh{border:0;border-bottom:1px solid ' . $dark . ';text-transform:none;letter-spacing:.2px;font-size:14px;color:' . $dark . ';padding-bottom:3px}
    .kv td{border-bottom:1px dotted #d1d5db}
    .box{border-radius:0;background:#fff;border:1px solid #d1d5db}.note{border-radius:0;background:#fff;border:1px solid #d1d5db;font-style:italic}.ok{border-radius:0}
    .items th{color:' . $dark . ';border-bottom:2px solid ' . $dark . '}
    .decl{border:1px solid ' . $dark . ';border-radius:0;background:#fff}
    .seal{width:72px;height:72px;border:3px double ' . $pri . ';border-radius:50%;text-align:center;color:' . $pri . ';font-size:7.5px;letter-spacing:1px;text-transform:uppercase;padding-top:17px;line-height:1.3}
    .seal b{display:block;font-size:16px;letter-spacing:0;line-height:1.1}
    .foot{border-top:3px double ' . $dark . ';text-align:center}';
        case 'swiss': return '
    .wrap{padding:30px 38px 26px}
    .sq{display:inline-block;width:24px;height:24px;background:' . $pri . ';vertical-align:middle;margin-right:10px}
    .brand{font-size:14px;font-weight:bold;text-transform:uppercase;letter-spacing:.5px;color:#111;vertical-align:middle}
    .rule{border-top:4px solid #111;margin:12px 0 10px}
    .title{font-size:36px;font-weight:bold;color:#111;letter-spacing:-.5px;line-height:1}
    .kicker{font-size:9px;letter-spacing:2px;text-transform:uppercase;color:#6b7280;margin-top:6px}
    .meta{text-align:right;font-size:9px;text-transform:uppercase;letter-spacing:1px;color:#111}
    .facts{margin-top:14px}.facts td{border-top:1px solid #111;padding:7px 12px 0 0}
    .sh{border:0;border-top:2px solid #111;text-transform:uppercase;letter-spacing:1.2px;font-size:10px;color:#111;padding:7px 0 0;margin-bottom:8px}
    .sno{font-size:18px;font-weight:bold;color:' . $pri . ';margin-right:10px;vertical-align:middle}
    .kv td.k{text-transform:uppercase;font-size:8.5px;letter-spacing:.8px;color:#374151;padding-top:5px}
    .box,.note,.ok,.decl{border-radius:0}.note{background:#fff;border:1px solid #111}.box{background:#fff;border:1px solid #d1d5db}
    .items th{border-bottom:2px solid #111;color:#111}
    .badge{border-radius:0;background:#111;color:#fff;border:0}
    .decl{border:0;border-top:4px solid #111;padding:12px 0 0}
    .foot{border-top:1px solid #111;text-transform:uppercase;letter-spacing:1px;color:#111}';
        case 'editorial': return '
    .wrap{padding:30px 40px 26px}
    .over{font-size:9px;letter-spacing:2.5px;text-transform:uppercase;color:' . $pri . ';border-bottom:1px solid #111;padding-bottom:6px}
    .title{font-size:46px;line-height:.95;color:#111;margin-top:14px;letter-spacing:.5px}
    .kicker{font-size:11px;color:#6b7280;margin-top:6px;font-style:italic}
    .lead td{vertical-align:top;padding-top:14px}
    .metabox{background:' . $soft . ';border-left:3px solid ' . $acc . ';padding:10px 12px;font-size:10px}
    .metabox b{display:block;color:#111;font-size:11px}
    .sh{border:0;text-transform:none;letter-spacing:.5px;font-size:20px;color:' . $pri . ';padding:0;margin:0 0 3px}
    .shr{width:38px;border-top:3px solid ' . $acc . ';margin:0 0 9px}
    .quote{background:none;border:0;border-left:3px solid ' . $acc . ';border-radius:0;padding:4px 0 4px 16px;font-style:italic;font-size:11.5px;color:#111}
    .quote .signed{font-style:normal}
    .items th{border-bottom:2px solid #111;color:#111}
    .decl{border:0;background:' . $soft . ';border-radius:0;padding:14px 16px}
    .foot{border-top:1px solid #111;text-transform:uppercase;letter-spacing:1.5px}';
        case 'card': return '
    body{background:' . $soft . '}
    .wrap{padding:26px 34px 24px}
    .hcard{background:' . $dark . ';color:#fff;border-radius:14px;padding:22px 26px}
    .hcard .brand{font-size:16px;font-weight:bold;color:#fff}
    .hcard .muted{color:#cbd5e1}
    .hcard .title{font-size:26px;color:#fff;line-height:1.1;margin-top:8px}
    .hcard .kicker{font-size:9.5px;letter-spacing:1.5px;text-transform:uppercase;color:' . $acc . '}
    .hcard .pill{display:inline-block;background:' . $acc . ';color:#111;border-radius:999px;padding:3px 11px;font-weight:bold;font-size:9.5px;margin-top:8px}
    .facts{margin-top:10px}.facts td{background:#fff;border-radius:10px;padding:9px 12px;border:1px solid #e5e7eb}
    .card{background:#fff;border:1px solid #e5e7eb;border-radius:12px}
    .strip{height:5px;background:' . $pri . ';border-radius:12px 12px 0 0}
    .cbody{padding:12px 16px 14px}
    .sh{border:0;padding:0;margin:0 0 8px;text-transform:uppercase;letter-spacing:.8px;font-size:9.5px;color:' . $pri . ';font-weight:bold}
    .num{display:inline-block;background:' . $soft . ';color:' . $dark . ';border-radius:6px;padding:1px 7px;font-size:9.5px;font-weight:bold;margin-right:7px}
    .note{background:#fff;border:1px solid #e5e7eb;border-radius:12px;margin-top:12px}
    .box{background:' . $soft . ';border:0}
    .decl{background:#fff;border:1px dashed ' . $pri . ';border-radius:12px}
    .foot{border-top:0;text-align:center}';
        case 'outline': return '
    .wrap{padding:16px}
    .frame{border:3px double ' . $pri . ';padding:24px 30px 22px}
    .center{text-align:center}
    .center .brand{font-size:18px;font-weight:bold;color:' . $pri . ';margin-top:6px}
    .trow td{vertical-align:middle;padding:0}
    .trow .ln{border-top:1px solid ' . $pri . '}
    .trow .title{font-size:21px;letter-spacing:3px;text-transform:uppercase;color:' . $dark . ';white-space:nowrap;padding:0 14px}
    .kicker{font-size:9.5px;letter-spacing:1.5px;text-transform:uppercase;color:#64748b;margin-top:6px}
    .nopill{display:inline-block;border:1px solid ' . $pri . ';border-radius:999px;padding:2px 11px;font-size:9.5px;color:' . $pri . ';margin-top:8px}
    .facts{margin-top:12px}.facts td{text-align:center;border-top:1px solid #e5e7eb;border-bottom:1px solid #e5e7eb;padding:7px 10px}
    .sh{border:0;padding:0;margin:0 0 8px;text-transform:none;letter-spacing:0}
    .shp{display:inline-block;background:' . $pri . ';color:#fff;border-radius:999px;padding:3px 13px;font-size:9.5px;text-transform:uppercase;letter-spacing:1px;font-weight:bold}
    .items th{color:' . $dark . ';border-bottom:2px solid ' . $pri . '}
    .decl{border:1px solid ' . $pri . ';border-radius:12px;text-align:center}
    .stamp{display:inline-block;border:2px dashed ' . $pri . ';color:' . $pri . ';border-radius:8px;padding:4px 12px;font-size:11px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;transform:rotate(-6deg);margin-top:4px}
    .foot{border-top:0;text-align:center;letter-spacing:1px;text-transform:uppercase}';
        case 'duotone': default: return '
    .wrap{padding:0 0 0}
    .top td{vertical-align:top}
    .tint{background:' . $soft . ';padding:30px 30px 24px 38px}
    .tint .kicker{font-size:9.5px;letter-spacing:2px;text-transform:uppercase;color:' . $pri . ';font-weight:bold}
    .tint .title{font-size:28px;color:' . $dark . ';line-height:1.05;margin:8px 0 10px}
    .tint .brand{font-size:13px;font-weight:bold;color:#111}
    .darkp{background:' . $dark . ';color:#fff;width:200px;padding:30px 38px 24px 22px}
    .darkp .fl{color:#cbd5e1;font-size:8.5px;text-transform:uppercase;letter-spacing:1px}
    .darkp .fv{color:#fff;font-weight:bold;font-size:12px;margin-bottom:9px;word-break:break-all}
    .darkp .big{color:' . $acc . ';font-size:22px}
    .inner{padding:16px 38px 0}
    .sh{border:0;padding:0 0 2px;margin:0 0 9px;text-transform:none;letter-spacing:0;font-size:13px;color:' . $dark . ';font-weight:bold;display:inline-block;border-bottom:2px solid ' . $acc . '}
    .items th{background:' . $dark . ';color:#fff;border:0}
    .decl{border:0;border-left:4px solid ' . $acc . ';border-radius:0;background:' . $soft . '}
    .footbar{background:' . $dark . ';color:#cbd5e1;padding:9px 38px;font-size:9px;margin-top:22px}
    .foot{display:none}';
    }
}
function ppdoc_facts_table(array $facts, string $tdStyle = ''): string {
    $h = '<table class="facts"><tr>';
    foreach ($facts as $f) if (trim((string)$f[1]) !== '') $h .= '<td' . ($tdStyle !== '' ? ' style="' . $tdStyle . '"' : '') . '><div class="fl">' . h($f[0]) . '</div><div class="fv">' . h($f[1]) . '</div></td>';
    return $h . '</tr></table>';
}
function ppdoc_contact_line(array $company): string {
    return h(trim((string)($company['address'] ?? ''))) . '<br>' . h(trim((string)($company['email'] ?? ''))) . (!empty($company['phone']) ? ' &middot; ' . h((string)$company['phone']) : '');
}
function ppdoc_decl_body(array $company, string $text, string $extra = ''): string {
    return '<b>Declaration.</b> ' . $text . '<table style="margin-top:10px"><tr><td style="width:55%;vertical-align:bottom"><div class="muted" style="margin-bottom:2px">For and on behalf of</div><div class="sigline">' . h((string)$company['name']) . '</div><div class="muted sigrule">Authorised representative &middot; ' . date('F j, Y') . '</div></td><td style="text-align:right;vertical-align:bottom" class="muted">' . ($extra !== '' ? $extra : 'Contact for verification:<br><b>' . h((string)($company['email'] ?? '')) . '</b>' . (!empty($company['phone']) ? '<br>' . h((string)$company['phone']) : '')) . '</td></tr></table>';
}

/* Turn a document spec into the company's family HTML. */
function ppdoc_render(array $company, array $order, array $doc): string {
    $st = company_review_style($company); $fam = $st['fam']; $pal = $st['pal'];
    $pri = $pal['pri']; $dark = $pal['dark']; $soft = $pal['soft']; $acc = $pal['accent'];
    $css = ppdoc_base_css($pal, $st['hfam']) . ppdoc_family_css($fam, $pal, $st['hfam']) . ' .hd{font-family:' . $st['hfam'] . ';font-weight:normal}'; // display fonts ship one weight: never ask Dompdf for bold (it would fall back to DejaVu)
    $logo = fn(string $style) => doc_logo_img($company, $style);
    $name = h((string)$company['name']); $title = h($doc['title']); $kicker = h($doc['kicker']); $no = h($doc['docNo']); $badge = h((string)($doc['badge'] ?? ''));
    $prepared = date('F j, Y');
    $contact = ppdoc_contact_line($company);
    $facts = $doc['facts'] ?? [];
    $ink = in_array($fam, ['swiss', 'editorial'], true) ? '#111111' : $pri;
    $secs = ''; $i = 0; $roman = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'];
    foreach ($doc['sections'] as $s) {
        $i++; $t = h($s[0]); $body = str_replace('%INK%', $ink, $s[1]);
        switch ($fam) {
            case 'band':      $secs .= '<div class="sec"><div class="sh"><span class="num">' . $i . '</span>' . $t . '</div>' . $body . '</div>'; break;
            case 'spine':     $secs .= '<table class="sec srow"><tr><td class="gut hd">' . $i . '</td><td><div class="sh hd">' . $t . '</div>' . $body . '</td></tr></table>'; break;
            case 'ledger':    $secs .= '<div class="sec"><div class="sh hd">' . $roman[$i - 1] . '. ' . $t . '</div>' . $body . '</div>'; break;
            case 'swiss':     $secs .= '<div class="sec"><div class="sh"><span class="sno hd">' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . '</span>' . $t . '</div>' . $body . '</div>'; break;
            case 'editorial': $secs .= '<div class="sec"><div class="sh hd">' . $t . '</div><div class="shr"></div>' . $body . '</div>'; break;
            case 'card':      $secs .= '<div class="card"><div class="strip"></div><div class="cbody"><div class="sh"><span class="num">' . $i . '</span>' . $t . '</div>' . $body . '</div></div>'; break;
            case 'outline':   $secs .= '<div class="sec"><div class="sh"><span class="shp">' . $i . ' &middot; ' . $t . '</span></div>' . $body . '</div>'; break;
            default:          $secs .= '<div class="sec"><div class="sh">' . $i . '. ' . $t . '</div>' . $body . '</div>'; break;
        }
    }
    $intro = '<div class="note">' . $doc['intro'] . '</div>';
    $footTxt = $name . ' &middot; ' . h($doc['foot']) . ' &middot; ' . $no . ' &middot; order ' . h((string)$order['uid']) . ' &middot; prepared ' . $prepared;
    $declText = $doc['decl'];
    switch ($fam) {
        case 'band':
            $head = '<div class="band"><table><tr><td style="width:60%">' . ($logo('max-height:40px;max-width:150px;background:#fff;border-radius:8px;padding:5px 8px;margin-bottom:8px;') ) . '<div class="brand">' . $name . '</div><div class="muted">' . $contact . '</div></td><td style="text-align:right;vertical-align:top"><div class="kicker">' . $kicker . '</div><div class="title hd">' . $title . '</div><span class="pill">No. ' . $no . '</span>' . ($badge !== '' ? ' <span class="pill" style="background:' . $dark . ';color:#fff">' . $badge . '</span>' : '') . '</td></tr></table></div>';
            $body = $head . '<div class="inner">' . ($facts ? ppdoc_facts_table($facts) : '') . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText) . '</div><div class="foot">' . $footTxt . '</div></div>';
            break;
        case 'spine':
            $head = '<table class="top"><tr><td class="panel">' . $logo('max-height:34px;max-width:110px;background:#fff;border-radius:6px;padding:4px 6px;') . '<div class="vt">Merchant record</div><div class="muted" style="margin-top:14px">Document No.</div><div class="no">' . $no . '</div><div class="muted" style="margin-top:10px">Prepared</div><div class="no" style="margin-top:0">' . $prepared . '</div>' . ($badge !== '' ? '<div class="muted" style="margin-top:10px">Status</div><div class="no" style="margin-top:0;color:' . $acc . '">' . $badge . '</div>' : '') . '</td><td class="lead"><div class="brand hd">' . $name . '</div><div class="muted">' . $contact . '</div><div class="title hd">' . $title . '</div><div class="kicker">' . $kicker . '</div>' . ($facts ? ppdoc_facts_table($facts, 'padding-left:0') : '') . '</td></tr></table>';
            $body = $head . '<div class="inner">' . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText) . '</div><div class="foot">' . $footTxt . '</div></div>';
            break;
        case 'ledger':
            $ini = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$company['name']) ?: 'C', 0, 2));
            $head = '<div class="letter">' . $logo('max-height:46px;max-width:160px;') . '<div class="brand hd">' . $name . '</div><div class="muted">' . str_replace('<br>', ' &middot; ', $contact) . '</div><div class="rule2"></div><div class="title hd">' . $title . '</div><div class="kicker">' . $kicker . '</div><div class="no">Document No. ' . $no . ' &middot; Prepared ' . $prepared . ($badge !== '' ? ' &middot; ' . $badge : '') . '</div></div>';
            $seal = '<table><tr><td style="text-align:right"><div class="seal" style="display:inline-block"><b>' . h($ini) . '</b>Verified<br>record</div></td></tr></table>';
            $body = $head . ($facts ? ppdoc_facts_table($facts) : '') . '<div style="height:10px"></div>' . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText, $seal) . '</div><div class="foot">' . $footTxt . '</div>';
            break;
        case 'swiss':
            $head = '<table><tr><td><span class="sq"></span><span class="brand hd">' . $name . '</span></td><td class="meta">No. ' . $no . '<br>' . $prepared . ($badge !== '' ? '<br><span class="badge">' . $badge . '</span>' : '') . '</td></tr></table><div class="rule"></div><div class="title hd">' . $title . '</div><div class="kicker">' . $kicker . '</div><div class="muted" style="margin-top:8px">' . str_replace('<br>', ' &middot; ', $contact) . '</div>' . ($facts ? ppdoc_facts_table($facts) : '');
            $body = $head . '<div style="height:12px"></div>' . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText) . '</div><div class="foot">' . $footTxt . '</div>';
            break;
        case 'editorial':
            $meta = '<div class="metabox"><b>Document No. ' . $no . '</b>Prepared ' . $prepared . ($badge !== '' ? '<br><span class="badge" style="margin-top:4px">' . $badge . '</span>' : '');
            foreach ($facts as $f) if (trim((string)$f[1]) !== '') $meta .= '<div style="margin-top:6px"><span class="muted">' . h($f[0]) . '</span><br><b style="display:inline">' . h($f[1]) . '</b></div>';
            $meta .= '<div style="margin-top:8px" class="muted">' . $contact . '</div></div>';
            $head = '<table><tr><td class="over">' . $name . ' &middot; Merchant records</td><td class="over" style="text-align:right">' . $logo('max-height:30px;max-width:120px;vertical-align:bottom;') . '</td></tr></table><div class="title hd">' . $title . '</div><div class="kicker">' . $kicker . '</div><table class="lead"><tr><td style="width:64%;padding-right:18px">' . $intro . '</td><td>' . $meta . '</td></tr></table>';
            $body = $head . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText) . '</div><div class="foot">' . $footTxt . '</div>';
            break;
        case 'card':
            $head = '<div class="hcard"><table><tr><td style="width:60%">' . $logo('max-height:38px;max-width:140px;background:#fff;border-radius:8px;padding:5px 8px;margin-bottom:8px;') . '<div class="brand">' . $name . '</div><div class="muted">' . $contact . '</div></td><td style="text-align:right;vertical-align:top"><div class="kicker">' . $kicker . '</div><div class="title hd">' . $title . '</div><span class="pill">No. ' . $no . '</span>' . ($badge !== '' ? ' <span class="pill" style="background:#fff">' . $badge . '</span>' : '') . '<div class="muted" style="margin-top:6px">Prepared ' . $prepared . '</div></td></tr></table></div>';
            $body = $head . ($facts ? ppdoc_facts_table($facts) : '') . $intro . $secs . '<div class="card decl" style="margin-top:14px">' . ppdoc_decl_body($company, $declText) . '</div><div class="foot">' . $footTxt . '</div>';
            break;
        case 'outline':
            $head = '<div class="center">' . $logo('max-height:44px;max-width:150px;') . '<div class="brand hd">' . $name . '</div><div class="muted">' . str_replace('<br>', ' &middot; ', $contact) . '</div></div><table class="trow" style="margin-top:14px"><tr><td class="ln"></td><td class="title hd" style="width:1%">' . $title . '</td><td class="ln"></td></tr></table><div class="center"><div class="kicker">' . $kicker . '</div><span class="nopill">Document No. ' . $no . ' &middot; ' . $prepared . '</span>' . ($badge !== '' ? ' <span class="nopill" style="background:' . $pri . ';color:#fff">' . $badge . '</span>' : '') . '</div>' . ($facts ? ppdoc_facts_table($facts) : '');
            $stamp = '<div class="stamp">' . ($badge !== '' ? $badge : 'Confirmed') . '</div>';
            $body = '<div class="frame">' . $head . '<div style="height:10px"></div>' . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText, $stamp) . '</div><div class="foot">' . $footTxt . '</div></div>';
            break;
        default: // duotone
            $fx = ''; foreach ($facts as $k => $f) if (trim((string)$f[1]) !== '') $fx .= '<div class="fl">' . h($f[0]) . '</div><div class="fv' . ($k === 1 ? ' big' : '') . '">' . h($f[1]) . '</div>';
            $head = '<table class="top"><tr><td class="tint"><div class="kicker">' . $kicker . '</div><div class="title hd">' . $title . '</div>' . $logo('max-height:34px;max-width:130px;margin-bottom:6px;') . '<div class="brand">' . $name . '</div><div class="muted">' . $contact . '</div></td><td class="darkp"><div class="fl">Document No.</div><div class="fv">' . $no . '</div>' . $fx . '<div class="fl">Prepared</div><div class="fv">' . $prepared . '</div>' . ($badge !== '' ? '<div class="fl">Status</div><div class="fv" style="color:' . $acc . '">' . $badge . '</div>' : '') . '</td></tr></table>';
            $body = $head . '<div class="inner">' . $intro . $secs . '<div class="decl">' . ppdoc_decl_body($company, $declText) . '</div></div><div class="footbar">' . $footTxt . '</div>';
            break;
    }
    return '<!doctype html><html><head><meta charset="utf-8"><style>' . $st['hcss'] . $css . ($st['wm'] !== '' ? ' body{' . $st['wm'] . '}' : '') . '</style></head><body><div class="wrap">' . $body . '</div></body></html>';
}

/* Build (always fresh) + register one of the review documents. */
function paypal_review_document(array $company, array $order, array $link, string $type): ?array {
    if (!in_array($type, review_pack_types($order), true)) return null; // card gateways: proof of fulfillment only
    if (!in_array((string)$order['status'], ['paid', 'disputed', 'refunded', 'partially_refunded'], true)) return null;
    $cid = (int)$company['id']; $uid = (string)$order['uid'];
    $ex = db()->prepare('SELECT doc_number FROM documents WHERE order_uid=? AND company_id=? AND type=? LIMIT 1');
    $ex->execute([$uid, $cid, $type]); $row = $ex->fetch();
    $no = $row['doc_number'] ?? next_doc_number($cid, $type);
    $path = docs_dir() . '/' . $uid . '-' . $type . '.pdf';
    $html = $type === 'supplier' ? supplier_info_html($company, $order, $link, $no) : ($type === 'txninfo' ? txn_info_html($company, $order, $link, $no) : fulfillment_html($company, $order, $link, $no));
    if (!render_pdf_to_file($html, $path)) return null;
    if (!$row) {
        $ex->execute([$uid, $cid, $type]); $again = $ex->fetch(); // someone else may have registered it while we rendered
        if ($again) $no = (string)$again['doc_number'];
        else db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)')->execute([$uid, $cid, $type, $no, $path, gmdate('c')]);
    } else db()->prepare('UPDATE documents SET pdf_path=? WHERE order_uid=? AND company_id=? AND type=?')->execute([$path, $uid, $cid, $type]);
    return ['no' => $no, 'path' => $path];
}
