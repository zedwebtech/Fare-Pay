<?php
declare(strict_types=1);
/* Invoice + receipt layout families (10 + 10) rendered from a per-company design spec
 * (lib/designs.php). Dompdf-safe HTML: tables for layout, position:fixed for frames,
 * embedded fonts, pre-faded logo watermark. */

function doc_ctx(array $company, array $order, array $link, array $items, array $spec): array {
    $cur = $order['currency'];
    $amount = (float)$order['amount'];
    if (!$items) $items = [['name' => $link['title'] ?? 'Payment', 'amount' => $amount]];
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $p = $spec['pal'];
    [$headCss, $headFam] = design_head_font_css((string)($spec['head_font'] ?? 'Sans'));
    $m = fn($v) => h(money((float)$v, $cur));
    $sub = 0.0; foreach ($items as $it) $sub += (float)($it['amount'] ?? 0);
    if ($sub <= 0) $sub = $amount;
    $custCity = trim(trim(($b['city'] ?? '') . ', ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '')), ', ');
    $billTo = '<b style="color:#0f172a">' . h($order['customer_name'] ?: 'Customer') . '</b><br>'
        . (($order['customer_email'] ?? '') !== '' ? h($order['customer_email']) . '<br>' : '')
        . (trim((string)($order['customer_phone'] ?? '')) !== '' ? 'Tel: ' . h($order['customer_phone']) . '<br>' : '')
        . (trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')) !== '' ? h(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? ''))) . '<br>' : '')
        . ($custCity !== '' ? h($custCity) . '<br>' : '') . h($b['country'] ?? '');
    $cName = h(gateway_merchant_name($order) ?: (string)($company['name'] ?? ''));
    $compBlock = (trim((string)($company['address'] ?? '')) !== '' ? h($company['address']) . '<br>' : '')
        . (trim((string)($company['phone'] ?? '')) !== '' ? 'Tel: ' . h($company['phone']) . '<br>' : '')
        . (trim((string)($company['email'] ?? '')) !== '' ? h($company['email']) : '');
    $card = card_line_doc($order);
    $payMeta = '<b>PAID</b> &middot; ' . h(strtoupper((string)$order['gateway'])) . ($card !== '' ? '<br>Card: ' . h($card) : '')
        . '<br>Txn ID: ' . h($order['txn_id'] ?: 'n/a') . '<br>Order No: ' . h($order['uid']);
    $tag = trim((string)($spec['tagline'] ?? ''));
    return [
        'cur' => $cur, 'amount' => $amount, 'sub' => $sub, 'items' => $items, 'm' => $m, 'p' => $p, 'headCss' => $headCss, 'headFam' => $headFam,
        'billTo' => $billTo, 'cName' => $cName, 'compBlock' => $compBlock, 'payMeta' => $payMeta, 'card' => $card,
        'date' => date('F j, Y', strtotime($order['created_at'])), 'dateTime' => date('F j, Y g:i A', strtotime($order['created_at'])),
        'desc' => h((string)($link['description'] ?? '')), 'logo' => trim((string)($company['logo'] ?? '')),
        'wm' => design_watermark_css($spec, $company),
        'tag' => $tag !== '' ? h($tag) : 'Thank you for your business.',
        'initial' => strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$company['name']) ?: 'C', 0, 1)),
    ];
}
function doc_logo(array $company, string $maxH, bool $chip = false, string $extra = ''): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (strpos($logo, 'data:image') !== 0) return '';
    $img = '<img src="' . $logo . '" style="max-height:' . $maxH . ';max-width:170px;display:block;' . $extra . '">';
    return $chip ? '<span style="display:inline-block;background:#fff;border-radius:9px;padding:6px 10px;margin-bottom:10px;">' . $img . '</span>' : '<div style="margin-bottom:10px;">' . $img . '</div>';
}
function doc_rows(array $c, string $style, bool $numbered = false): string {
    $r = ''; $i = 0; $m = $c['m'];
    foreach ($c['items'] as $it) {
        $amt = (float)($it['amount'] ?? 0); $i++;
        $cell = 'padding:10px 12px;' . $style . ($i % 2 ? '' : 'background:#f8fafc;');
        $num = $numbered ? '<td style="' . $cell . 'width:40px;color:' . $c['p']['pri'] . ';font-weight:bold;font-size:15px">' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . '</td>' : '';
        $r .= '<tr>' . $num . '<td style="' . $cell . '"><b style="color:#0f172a">' . h($it['name']) . '</b>' . ($c['desc'] !== '' ? '<div style="color:#94a3b8;font-size:10px;margin-top:2px">' . $c['desc'] . '</div>' : '') . '</td>'
            . '<td style="' . $cell . 'text-align:center;color:#64748b">1</td><td style="' . $cell . 'text-align:right;color:#64748b">' . $m($amt) . '</td>'
            . '<td style="' . $cell . 'text-align:right;font-weight:bold;color:#0f172a">' . $m($amt) . '</td></tr>';
    }
    return $r;
}
function doc_head_row(string $cellStyle, bool $numbered = false): string {
    return '<tr>' . ($numbered ? '<td style="' . $cellStyle . 'width:40px">#</td>' : '') . '<td style="' . $cellStyle . '">Description</td><td style="' . $cellStyle . 'text-align:center;width:50px">Qty</td><td style="' . $cellStyle . 'text-align:right;width:110px">Unit Price</td><td style="' . $cellStyle . 'text-align:right;width:120px">Amount</td></tr>';
}
/* Two-column item table (description + amount) for layouts with a narrow content column. */
function doc_items_narrow(array $c, string $headBg, string $headColor = '#fff'): string {
    $m = $c['m']; $hd = 'padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:' . $headColor . ';background:' . $headBg . ';';
    $rows = '';
    foreach ($c['items'] as $it) { $amt = (float)($it['amount'] ?? 0);
        $rows .= '<tr><td style="padding:10px 12px;border-bottom:1px solid #eef2f7"><b style="color:#0f172a">' . h($it['name']) . '</b>' . ($c['desc'] !== '' ? '<div style="color:#94a3b8;font-size:10px;margin-top:2px">' . $c['desc'] . '</div>' : '') . '<div class="mut">Qty 1 &middot; Unit ' . $m($amt) . '</div></td><td style="padding:10px 12px;border-bottom:1px solid #eef2f7;text-align:right;font-weight:bold;color:#0f172a;width:120px;vertical-align:top">' . $m($amt) . '</td></tr>'; }
    return '<table style="margin-top:22px"><thead><tr><td style="text-align:left;' . $hd . '">Description</td><td style="text-align:right;width:120px;' . $hd . '">Amount</td></tr></thead><tbody>' . $rows . '</tbody></table>';
}
function doc_totals_box(array $c, string $bg): string {
    $m = $c['m'];
    return '<table style="width:100%;border:1px solid #e8edf3;border-radius:10px;overflow:hidden;border-collapse:collapse">'
        . '<tr><td style="padding:7px 16px;color:#64748b">Subtotal</td><td style="padding:7px 16px;text-align:right;color:#334155">' . $m($c['sub']) . '</td></tr>'
        . '<tr><td style="padding:12px 16px;background:' . $bg . ';color:#fff;font-weight:bold;font-size:15px">Total</td><td style="padding:12px 16px;background:' . $bg . ';color:#fff;font-weight:bold;font-size:15px;text-align:right">' . $m($c['amount']) . '</td></tr>'
        . '<tr><td style="padding:7px 16px;color:#64748b">Balance Due</td><td style="padding:7px 16px;text-align:right;color:#16a34a;font-weight:bold">' . $m(0) . '</td></tr></table>';
}
function doc_signoff(array $order, array $c): string {
    $sig = signature_for_order($order, 30);
    return '<table style="width:100%;margin-top:24px;border-collapse:collapse"><tr>'
        . '<td style="vertical-align:bottom"><div style="font-family:' . $c['headFam'] . ';font-size:22px;color:' . $c['p']['pri'] . ';line-height:1">Thank you</div><div style="font-size:10px;color:#94a3b8;margin-top:3px">for your business</div></td>'
        . '<td style="vertical-align:bottom;text-align:right;width:44%">' . ($sig !== '' ? $sig . '<div style="border-top:1px solid #cbd5e1;margin-top:3px;padding-top:3px;font-size:9px;color:#94a3b8;letter-spacing:.5px">AUTHORISED SIGNATURE</div>' : '') . '</td></tr></table>';
}
function doc_seal(array $order, string $color, bool $round = false): string {
    $date = date('M j, Y', strtotime($order['created_at'] ?? 'now'));
    if ($round) return '<div style="display:inline-block;transform:rotate(-14deg);border:4px solid ' . $color . ';color:' . $color . ';border-radius:50%;width:96px;height:96px;text-align:center;"><div style="font-size:22px;font-weight:bold;letter-spacing:3px;margin-top:26px;line-height:1">PAID</div><div style="font-size:8px;letter-spacing:1px;margin-top:4px">' . h($date) . '</div></div>';
    return paid_seal_html($order, $color);
}
function doc_shell(array $c, string $extraCss, string $body, string $bodyStyle = 'margin:0;padding:40px 46px'): string {
    return '<!doctype html><html><head><meta charset="utf-8"><style>' . $c['headCss'] . '
    body{font-family:\'DejaVu Sans\',sans-serif;color:#1f2937;font-size:11.5px;' . $bodyStyle . ';' . $c['wm'] . '}
    table{width:100%;border-collapse:collapse}
    .mut{color:#6b7280;font-size:10.5px;line-height:1.6}
    .lbl{font-size:9.5px;font-weight:bold;letter-spacing:.8px;text-transform:uppercase;color:' . $c['p']['dark'] . ';margin-bottom:5px}
    .hf{font-family:' . $c['headFam'] . '}
    ' . $extraCss . '</style></head><body>' . $body . '</body></html>';
}

/* =============================== INVOICES =============================== */
function invoice_html_v2(array $company, array $order, array $link, string $invoiceNo, array $items, array $spec): string {
    $c = doc_ctx($company, $order, $link, $items, $spec);
    $p = $c['p']; $pri = $p['pri']; $dark = $p['dark']; $soft = $p['soft']; $acc = $p['accent'];
    $m = $c['m']; $consent = signed_consent_block($order, true); $signoff = doc_signoff($order, $c);
    $th = 'color:#fff;text-align:left;padding:10px 12px;font-size:9.5px;letter-spacing:.7px;text-transform:uppercase;font-weight:bold;';
    $meta = fn(string $align = 'right') => '<table style="width:auto;' . ($align === 'right' ? 'margin-left:auto' : '') . '"><tr><td class="mut" style="text-align:' . $align . '">Invoice No.</td><td style="text-align:right;font-weight:bold;padding-left:12px">#' . h($invoiceNo) . '</td></tr>'
        . '<tr><td class="mut" style="text-align:' . $align . '">Date</td><td style="text-align:right;font-weight:bold;padding-left:12px">' . h($c['date']) . '</td></tr>'
        . '<tr><td class="mut" style="text-align:' . $align . '">Order No.</td><td style="text-align:right;font-weight:bold;padding-left:12px">' . h($order['uid']) . '</td></tr></table>';

    switch ($spec['family']) {
    case 'aurora':
        $body = '<div style="background:' . $pri . ';margin:-40px -46px 0;padding:32px 46px 26px;color:#fff"><table><tr><td style="vertical-align:top">' . doc_logo($company, '46px', true) . '<div class="hf" style="font-size:22px;font-weight:bold">' . $c['cName'] . '</div><div style="font-size:10.5px;line-height:1.6;opacity:.92">' . $c['compBlock'] . '</div></td>'
            . '<td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:44px;letter-spacing:4px;line-height:1">INVOICE</div><div style="font-size:11px;margin-top:8px;opacity:.95">#' . h($invoiceNo) . '<br>' . h($c['date']) . '</div></td></tr></table></div>'
            . '<div style="background:' . $acc . ';height:6px;margin:0 -46px 22px"></div>'
            . '<table><tr><td style="width:55%;vertical-align:top;padding-right:12px"><div style="background:' . $soft . ';border-radius:12px;padding:13px 15px"><div class="lbl">Bill To</div><div class="mut">' . $c['billTo'] . '</div></div></td>'
            . '<td style="width:45%;vertical-align:top"><div style="background:' . $soft . ';border-radius:12px;padding:13px 15px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div></td></tr></table>'
            . '<table style="margin-top:20px;border:1px solid #eef2f7;border-radius:10px;overflow:hidden"><thead>' . doc_head_row($th . 'background:' . $pri) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:48%">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:28px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'sidebar':
        $side = '<div style="position:fixed;top:0;left:0;width:228px;height:100%;background:' . $dark . ';color:#fff;padding:34px 22px;z-index:1">' . doc_logo($company, '44px', true)
            . '<div class="hf" style="font-size:19px;font-weight:bold;line-height:1.2">' . $c['cName'] . '</div><div style="font-size:10px;line-height:1.7;opacity:.85;margin-top:6px">' . $c['compBlock'] . '</div>'
            . '<div style="margin-top:28px;border-top:1px solid rgba(255,255,255,.25);padding-top:14px"><div style="font-size:9px;letter-spacing:1px;text-transform:uppercase;opacity:.7">Invoice No.</div><div style="font-weight:bold;font-size:13px">#' . h($invoiceNo) . '</div>'
            . '<div style="font-size:9px;letter-spacing:1px;text-transform:uppercase;opacity:.7;margin-top:10px">Date</div><div style="font-weight:bold">' . h($c['date']) . '</div>'
            . '<div style="font-size:9px;letter-spacing:1px;text-transform:uppercase;opacity:.7;margin-top:10px">Order No.</div><div style="font-weight:bold">' . h($order['uid']) . '</div></div>'
            . '<div style="position:absolute;bottom:34px;left:22px;right:22px"><div style="font-size:9px;letter-spacing:1px;text-transform:uppercase;opacity:.7">Total Paid</div><div class="hf" style="font-size:26px;font-weight:bold;color:#fff">' . $m($c['amount']) . '</div><div style="font-size:10px;opacity:.8;margin-top:2px">Balance due ' . $m(0) . '</div></div></div>';
        $body = $side . '<div><div class="hf" style="font-size:40px;color:' . $pri . ';letter-spacing:2px;line-height:1">INVOICE</div>'
            . '<div style="margin-top:22px"><div class="lbl">Billed To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></div>'
            . '<div style="margin-top:14px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div>'
            . doc_items_narrow($c, $soft, $dark)
            . '<table style="margin-top:14px"><tr><td style="width:50%">' . doc_seal($order, $pri) . '</td><td style="width:50%;text-align:right"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div class="hf" style="font-size:24px;font-weight:bold;color:' . $pri . ';margin-top:4px">' . $m($c['amount']) . '</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div></div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 44px 40px 274px');

    case 'ledger':
        $cell = 'padding:9px 12px;border-bottom:1px solid #e5e7eb;border-right:1px solid #e5e7eb;';
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '50px') . '<div class="hf" style="font-size:24px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td>'
            . '<td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:40px;color:' . $pri . ';font-style:italic;line-height:1">Invoice</div>' . $meta() . '</td></tr></table>'
            . '<div style="border-top:3px solid ' . $dark . ';border-bottom:1px solid ' . $dark . ';height:3px;margin:16px 0 20px"></div>'
            . '<table><tr><td style="width:50%;vertical-align:top"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top"><div class="lbl">Payment Record</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px;border:1px solid #e5e7eb"><thead>' . doc_head_row('text-align:left;padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:' . $dark . ';background:' . $soft . ';border-bottom:2px solid ' . $dark . ';border-right:1px solid #e5e7eb;') . '</thead><tbody>' . doc_rows($c, $cell) . '</tbody></table>'
            . '<table style="margin-top:14px"><tr><td style="width:56%;vertical-align:top">' . doc_seal($order, $dark) . '</td><td style="width:44%"><table><tr><td style="padding:6px 0;color:#64748b;border-bottom:1px solid #e5e7eb">Subtotal</td><td style="padding:6px 0;text-align:right;border-bottom:1px solid #e5e7eb">' . $m($c['sub']) . '</td></tr>'
            . '<tr><td class="hf" style="padding:10px 0;font-size:18px;font-weight:bold;color:' . $dark . ';border-bottom:3px double ' . $dark . '">Total</td><td class="hf" style="padding:10px 0;text-align:right;font-size:18px;font-weight:bold;color:' . $pri . ';border-bottom:3px double ' . $dark . '">' . $m($c['amount']) . '</td></tr></table></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:28px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px;text-align:center;font-style:italic">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 50px');

    case 'ribbon':
        $rib = '<div style="position:fixed;top:34px;right:-62px;width:260px;transform:rotate(45deg);background:' . $pri . ';color:#fff;text-align:center;font-weight:bold;letter-spacing:5px;font-size:13px;padding:8px 0;z-index:2">PAID</div>';
        $body = $rib . '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td></tr></table>'
            . '<div style="margin-top:26px;border-top:2px solid ' . $pri . ';border-bottom:1px solid ' . $acc . ';padding:14px 0"><table><tr><td style="vertical-align:bottom"><div class="lbl">Invoice</div><div class="hf" style="font-size:38px;line-height:1;color:' . $pri . ';letter-spacing:1px">#' . h($invoiceNo) . '</div></td>'
            . '<td style="text-align:right;vertical-align:bottom"><div class="mut">Issued ' . h($c['date']) . '<br>Order ' . h($order['uid']) . '</div></td></tr></table></div>'
            . '<table style="margin-top:18px"><tr><td style="width:50%;vertical-align:top;border-left:3px solid ' . $pri . ';padding-left:12px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top;border-left:3px solid ' . $acc . ';padding-left:12px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px"><thead>' . doc_head_row('text-align:left;padding:8px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:#64748b;border-bottom:1px solid ' . $pri . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:8px"><tr><td style="width:56%"></td><td style="width:44%"><div style="background:' . $pri . ';color:#fff;border-radius:8px;padding:12px 16px"><table style="color:#fff"><tr><td style="font-size:10px;opacity:.85">Subtotal</td><td style="text-align:right;font-size:10px;opacity:.85">' . $m($c['sub']) . '</td></tr><tr><td class="hf" style="font-size:18px;font-weight:bold;padding-top:4px">Total Paid</td><td class="hf" style="text-align:right;font-size:18px;font-weight:bold;padding-top:4px">' . $m($c['amount']) . '</td></tr></table></div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'minimal':
        $rows = '';
        foreach ($c['items'] as $it) { $amt = (float)($it['amount'] ?? 0);
            $rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #edf0f4"><b style="color:#0f172a">' . h($it['name']) . '</b>' . ($c['desc'] !== '' ? '<div style="color:#9aa3af;font-size:10px;margin-top:2px">' . $c['desc'] . '</div>' : '') . '</td><td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:center;color:#64748b;width:12%">1</td><td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:right;color:#64748b;width:20%">' . $m($amt) . '</td><td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:right;font-weight:bold;color:#0f172a;width:20%">' . $m($amt) . '</td></tr>'; }
        $hd = 'color:#94a3b8;font-size:9.5px;letter-spacing:1px;text-transform:uppercase;font-weight:bold;padding-bottom:8px;border-bottom:1.5px solid #0f172a;';
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div style="font-size:16px;font-weight:bold;color:#0f172a;letter-spacing:.5px">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td>'
            . '<td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:13px;letter-spacing:6px;color:' . $pri . ';text-transform:uppercase">Invoice</div><div style="display:inline-block;width:34px;height:2px;background:' . $pri . ';margin-top:8px"></div><div class="mut" style="margin-top:10px">No. <b style="color:#334155">#' . h($invoiceNo) . '</b><br>' . h($c['date']) . '<br>Order ' . h($order['uid']) . '</div></td></tr></table>'
            . '<div style="margin-top:40px"><div class="lbl" style="color:' . $pri . '">Billed To</div><div style="color:#334155;font-size:11.5px;line-height:1.6">' . $c['billTo'] . '</div></div>'
            . '<table style="margin-top:30px"><tr><td style="' . $hd . 'width:48%">Description</td><td style="' . $hd . 'text-align:center">Qty</td><td style="' . $hd . 'text-align:right">Unit Price</td><td style="' . $hd . 'text-align:right">Amount</td></tr>' . $rows . '</table>'
            . '<table style="margin-top:22px"><tr><td style="width:55%;vertical-align:top"><div class="lbl" style="color:' . $pri . '">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td><td style="width:45%;vertical-align:top;text-align:right"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div class="hf" style="font-size:42px;font-weight:bold;color:#0f172a;line-height:1;margin-top:8px">' . $m($c['amount']) . '</div><div style="font-size:10px;color:' . $pri . ';letter-spacing:2px;text-transform:uppercase;margin-top:6px">Paid in full</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:44px;color:#b4bcc8;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:56px 60px');

    case 'blocks':
        $blk = fn($t, $x, $col) => '<td style="width:33%;vertical-align:top;padding:0 5px"><div style="background:' . $soft . ';border-top:4px solid ' . $col . ';border-radius:0 0 10px 10px;padding:12px 14px;min-height:92px"><div class="lbl">' . $t . '</div><div class="mut">' . $x . '</div></div></td>';
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top"><span class="hf" style="display:inline-block;background:' . $dark . ';color:#fff;letter-spacing:4px;padding:10px 22px;border-radius:8px;font-size:16px">INVOICE</span></td></tr></table>'
            . '<table style="margin-top:22px;margin-left:-5px;margin-right:-5px;width:auto"><tr>' . $blk('Bill To', $c['billTo'], $pri) . $blk('Invoice Details', 'No. <b>#' . h($invoiceNo) . '</b><br>Date: ' . h($c['date']) . '<br>Order: ' . h($order['uid']), $acc) . $blk('From', $c['compBlock'], $dark) . '</tr></table>'
            . '<table style="margin-top:22px;border-radius:10px;overflow:hidden"><thead>' . doc_head_row($th . 'background:' . $dark) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:top"><div style="background:' . $soft . ';border-radius:10px;padding:12px 14px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div>' . '<div style="margin-top:10px">' . doc_seal($order, $pri) . '</div></td><td style="width:4%"></td><td style="width:44%;vertical-align:top">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;background:' . $soft . ';border-radius:8px;padding:8px 12px;color:#6b7280;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'monogram':
        $spec2 = $spec; $spec2['wm'] = 'monogram'; $c['wm'] = design_watermark_css($spec2, $company);
        $foot = '<div style="position:fixed;bottom:0;left:0;width:100%;background:' . $pri . ';color:#fff;padding:12px 46px;font-size:10px;z-index:1"><table style="color:#fff"><tr><td>' . $c['cName'] . ' &middot; ' . strip_tags(str_replace('<br>', ' &middot; ', $c['compBlock'])) . '</td><td style="text-align:right">' . $c['tag'] . '</td></tr></table></div>';
        $body = $foot . '<table><tr><td style="vertical-align:top">' . doc_logo($company, '46px') . '<div class="hf" style="font-size:21px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td>'
            . '<td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:46px;color:' . $pri . ';line-height:1;letter-spacing:2px">INVOICE</div>' . $meta() . '</td></tr></table>'
            . '<table style="margin-top:26px"><tr><td style="width:50%;vertical-align:top"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px"><thead>' . doc_head_row('text-align:left;padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:#fff;background:' . $pri . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">' . doc_seal($order, $acc) . '</td><td style="width:48%">' . doc_totals_box($c, $dark) . '</td></tr></table>' . $signoff . $consent;
        return doc_shell($c, '', $body, 'margin:0;padding:40px 46px 70px');

    case 'split':
        $body = '<div style="background:' . $pri . ';margin:-34px -40px 0;padding:40px 40px 150px;color:#fff"><table style="color:#fff"><tr><td>' . doc_logo($company, '44px', true) . '<div class="hf" style="font-size:22px;font-weight:bold">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:40px;letter-spacing:3px;line-height:1">INVOICE</div><div style="font-size:11px;margin-top:6px;opacity:.9">#' . h($invoiceNo) . ' &middot; ' . h($c['date']) . '</div></td></tr></table></div>'
            . '<div style="background:#fff;border-radius:16px;border:1px solid #e5e7eb;padding:24px 26px;margin-top:-130px">'
            . '<table><tr><td style="width:50%;vertical-align:top"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top"><div class="lbl">From</div><div class="mut">' . $c['compBlock'] . '</div><div class="lbl" style="margin-top:10px">Order No.</div><div class="mut">' . h($order['uid']) . '</div></td></tr></table>'
            . '<table style="margin-top:20px;border:1px solid #eef2f7;border-radius:10px;overflow:hidden"><thead>' . doc_head_row($th . 'background:' . $dark) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div><div style="margin-top:10px">' . doc_seal($order, $pri) . '</div></td><td style="width:48%">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent . '</div>'
            . '<div style="margin-top:18px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:34px 40px');

    case 'outline':
        $frame = '<div style="position:fixed;top:16px;left:16px;right:16px;bottom:16px;border:3px double ' . $pri . ';z-index:0"></div>';
        $body = $frame . '<div style="text-align:center">' . doc_logo($company, '54px', false, 'margin:0 auto;') . '<div class="hf" style="font-size:26px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div><div class="mut">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div>'
            . '<div class="hf" style="font-size:15px;letter-spacing:8px;color:' . $pri . ';margin:18px 0 4px;text-transform:uppercase">Invoice</div><div class="mut">No. <b style="color:#334155">#' . h($invoiceNo) . '</b> &middot; ' . h($c['date']) . ' &middot; Order ' . h($order['uid']) . '</div></div>'
            . '<div style="border-top:1px solid ' . $pri . ';margin:20px 60px"></div>'
            . '<table><tr><td style="width:50%;vertical-align:top;padding-right:14px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top;padding-left:14px;border-left:1px solid #e5e7eb"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px"><thead>' . doc_head_row('text-align:left;padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:' . $dark . ';border-top:1px solid ' . $pri . ';border-bottom:1px solid ' . $pri . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:18px"><tr><td style="width:50%;vertical-align:middle;text-align:center">' . doc_seal($order, $pri, true) . '</td><td style="width:50%;text-align:right;vertical-align:middle"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div class="hf" style="font-size:30px;font-weight:bold;color:' . $pri . ';margin-top:6px">' . $m($c['amount']) . '</div><div class="mut">Balance due ' . $m(0) . '</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:24px;color:#9ca3af;font-size:10px;text-align:center;letter-spacing:1px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:48px 54px');

    case 'corner':
        $tri = '<div style="position:fixed;top:-170px;right:-170px;width:340px;height:340px;background:' . $pri . ';transform:rotate(45deg);z-index:0"></div><div style="position:fixed;top:-150px;right:-230px;width:340px;height:340px;background:' . $acc . ';transform:rotate(45deg);z-index:0;opacity:.55"></div>';
        $body = $tri . '<table><tr><td style="vertical-align:top;width:60%">' . doc_logo($company, '50px') . '<div class="hf" style="font-size:24px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td></td></tr></table>'
            . '<div style="margin-top:34px"><table><tr><td style="vertical-align:bottom"><div class="hf" style="font-size:46px;color:' . $pri . ';line-height:1;letter-spacing:3px">INVOICE</div></td><td style="text-align:right;vertical-align:bottom">' . $meta() . '</td></tr></table></div>'
            . '<table style="margin-top:22px"><tr><td style="width:50%;vertical-align:top"><div style="border-top:3px solid ' . $pri . ';padding-top:10px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></div></td><td style="width:4%"></td><td style="width:46%;vertical-align:top"><div style="border-top:3px solid ' . $acc . ';padding-top:10px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div></td></tr></table>'
            . '<table style="margin-top:22px"><thead>' . doc_head_row('text-align:left;padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:' . $dark . ';background:' . $soft . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:48%"><div style="border-right:6px solid ' . $pri . ';padding-right:14px;text-align:right"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div class="hf" style="font-size:30px;font-weight:bold;color:#0f172a;margin-top:4px">' . $m($c['amount']) . '</div><div style="font-size:10px;color:' . $pri . ';letter-spacing:2px;text-transform:uppercase">Total paid</div></div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'vertical':
        $spine = '<div style="position:fixed;top:0;left:0;width:56px;height:100%;background:' . $soft . ';border-right:2px solid ' . $pri . ';z-index:0"></div><div class="hf" style="position:fixed;top:330px;left:-112px;width:300px;transform:rotate(-90deg);text-align:center;font-size:40px;letter-spacing:10px;color:' . $pri . ';z-index:1">INVOICE</div>';
        $body = $spine . '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="text-align:right;vertical-align:top"><div style="display:inline-block;background:' . $pri . ';color:#fff;border-radius:8px;padding:10px 16px;text-align:left"><div style="font-size:9px;letter-spacing:1.5px;text-transform:uppercase;opacity:.85">Invoice No.</div><div class="hf" style="font-size:18px;font-weight:bold">#' . h($invoiceNo) . '</div></div><div class="mut" style="margin-top:8px">' . h($c['date']) . '<br>Order ' . h($order['uid']) . '</div></td></tr></table>'
            . '<table style="margin-top:28px"><tr><td style="width:50%;vertical-align:top"><div class="lbl">Billed To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:24px"><thead>' . doc_head_row('text-align:left;padding:8px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:#64748b;border-bottom:2px solid ' . $pri . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:48%">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 46px 44px 96px');

    case 'pastel':
        $col = '<div style="position:fixed;top:0;left:0;width:176px;height:100%;background:' . $soft . ';padding:36px 16px;z-index:0">' . doc_logo($company, '46px', true)
            . '<div class="hf" style="font-size:18px;font-weight:bold;color:' . $dark . ';line-height:1.2">' . $c['cName'] . '</div><div class="mut" style="margin-top:6px">' . $c['compBlock'] . '</div>'
            . '<div style="margin-top:26px;border-top:1px solid ' . $acc . ';padding-top:14px"><div class="lbl">Invoice No.</div><div style="font-weight:bold;color:#0f172a">#' . h($invoiceNo) . '</div><div class="lbl" style="margin-top:10px">Date</div><div style="font-weight:bold;color:#0f172a">' . h($c['date']) . '</div><div class="lbl" style="margin-top:10px">Order No.</div><div style="font-weight:bold;color:#0f172a">' . h($order['uid']) . '</div></div>'
            . '<div style="margin-top:22px;border-top:1px solid ' . $acc . ';padding-top:14px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div>'
            . '<div style="position:absolute;bottom:34px;left:20px;right:20px">' . doc_seal($order, $pri) . '</div></div>';
        $body = $col . '<div class="hf" style="font-size:44px;color:' . $pri . ';line-height:1;letter-spacing:1px">Invoice</div><div style="width:60px;height:4px;background:' . $acc . ';margin:12px 0 24px"></div>'
            . '<div class="lbl">Billed To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div>'
            . doc_items_narrow($c, $dark)
            . '<table style="margin-top:14px"><tr><td style="width:40%"></td><td style="width:60%">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 40px 44px 232px');

    case 'boxed':
        $body = '<div style="border:1.5px solid ' . $pri . ';border-radius:16px;overflow:hidden">'
            . '<div style="background:' . $pri . ';color:#fff;padding:20px 24px"><table style="color:#fff"><tr><td style="vertical-align:middle">' . doc_logo($company, '42px', true, 'margin:0;') . '</td><td style="vertical-align:middle;padding-left:14px"><div class="hf" style="font-size:20px;font-weight:bold">' . $c['cName'] . '</div><div style="font-size:10px;opacity:.9">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div></td><td style="text-align:right;vertical-align:middle"><div class="hf" style="font-size:30px;letter-spacing:4px;line-height:1">INVOICE</div><div style="font-size:10.5px;opacity:.95;margin-top:4px">#' . h($invoiceNo) . ' &middot; ' . h($c['date']) . '</div></td></tr></table></div>'
            . '<div style="padding:20px 24px"><table><tr><td style="width:50%;vertical-align:top;padding-right:12px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top;border-left:1px solid ' . $soft . ';padding-left:14px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '<br>Order No: ' . h($order['uid']) . '</div></td></tr></table>'
            . '<table style="margin-top:18px"><thead>' . doc_head_row('text-align:left;padding:9px 12px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:' . $dark . ';background:' . $soft . ';border-radius:8px;') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:18px"><tr><td style="width:50%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:50%;text-align:right;vertical-align:middle"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><span class="hf" style="display:inline-block;background:' . $dark . ';color:#fff;font-weight:bold;font-size:22px;padding:10px 26px;border-radius:30px;margin-top:6px">Total ' . $m($c['amount']) . '</span></td></tr></table>' . $signoff . $consent . '</div></div>'
            . '<div style="margin-top:14px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:36px 40px');

    case 'timeline':
        $list = ''; $i = 0;
        foreach ($c['items'] as $it) { $i++; $amt = (float)($it['amount'] ?? 0);
            $list .= '<table style="margin-bottom:2px"><tr><td style="width:44px;vertical-align:top;padding:0"><div style="width:28px;height:28px;border-radius:50%;background:' . $pri . ';color:#fff;text-align:center;font-weight:bold;font-size:12px;line-height:28px">' . $i . '</div>' . ($i < count($c['items']) ? '<div style="width:2px;height:26px;background:' . $soft . ';margin:2px 0 0 13px"></div>' : '') . '</td>'
                . '<td style="vertical-align:top;padding:4px 0 10px"><b style="color:#0f172a;font-size:12.5px">' . h($it['name']) . '</b>' . ($c['desc'] !== '' ? '<div style="color:#94a3b8;font-size:10px;margin-top:2px">' . $c['desc'] . '</div>' : '') . '<div class="mut">Qty 1 &middot; Unit ' . $m($amt) . '</div></td><td style="text-align:right;vertical-align:top;padding:4px 0;font-weight:bold;color:#0f172a;font-size:13px;width:110px">' . $m($amt) . '</td></tr></table>'; }
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="text-align:right;vertical-align:top"><span style="display:inline-block;background:' . $soft . ';color:' . $dark . ';border-radius:10px;padding:10px 16px;text-align:left"><span style="font-size:9px;letter-spacing:1.5px;text-transform:uppercase;color:' . $pri . '">Invoice</span><br><span class="hf" style="font-size:20px;font-weight:bold">#' . h($invoiceNo) . '</span></span><div class="mut" style="margin-top:8px">' . h($c['date']) . ' &middot; Order ' . h($order['uid']) . '</div></td></tr></table>'
            . '<div style="height:3px;background:' . $pri . ';margin:22px 0 20px"></div>'
            . '<table><tr><td style="width:58%;vertical-align:top;padding-right:18px"><div class="lbl">Billed To</div><div class="mut" style="font-size:11.5px;margin-bottom:18px">' . $c['billTo'] . '</div><div class="lbl">Items</div>' . $list . '</td>'
            . '<td style="width:42%;vertical-align:top"><div style="background:' . $dark . ';color:#fff;border-radius:14px;padding:18px 20px"><div style="font-size:9px;letter-spacing:1.5px;text-transform:uppercase;opacity:.8">Total paid</div><div class="hf" style="font-size:32px;font-weight:bold;margin-top:2px">' . $m($c['amount']) . '</div><div style="font-size:10px;opacity:.85;margin-top:4px">Subtotal ' . $m($c['sub']) . ' &middot; Balance due ' . $m(0) . '</div><div style="border-top:1px solid rgba(255,255,255,.25);margin-top:14px;padding-top:12px;font-size:10.5px;line-height:1.7">' . str_replace('color:#64748b', 'color:#fff', $c['payMeta']) . '</div></div><div style="margin-top:14px;text-align:center">' . doc_seal($order, $pri) . '</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'duotone':
        $body = '<div style="background:' . $soft . ';margin:-40px -46px 0;padding:40px 46px 30px"><table><tr><td style="width:55%;vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div><div style="margin-top:18px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></div></td>'
            . '<td style="width:45%;vertical-align:top;text-align:right"><div class="hf" style="font-size:14px;letter-spacing:6px;color:' . $pri . ';text-transform:uppercase">Invoice</div><div class="hf" style="font-size:52px;font-weight:bold;color:' . $pri . ';line-height:1;margin-top:10px">' . $m($c['amount']) . '</div><div class="mut" style="margin-top:10px">#' . h($invoiceNo) . '<br>' . h($c['date']) . '<br>Order ' . h($order['uid']) . '</div></td></tr></table></div>'
            . '<div style="height:5px;background:' . $pri . ';margin:0 -46px"></div>'
            . '<table style="margin-top:24px"><thead>' . doc_head_row($th . 'background:' . $dark) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:50%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td><td style="width:50%;vertical-align:top;text-align:right"><div class="mut">Subtotal ' . $m($c['sub']) . ' &middot; Balance due ' . $m(0) . '</div><div style="margin-top:8px">' . doc_seal($order, $pri) . '</div></td></tr></table>' . $signoff . $consent
            . '<div style="position:fixed;bottom:0;left:0;width:100%;background:' . $dark . ';color:#fff;padding:10px 46px;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 46px 60px');

    case 'stub':
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:40px;color:' . $pri . ';line-height:1;letter-spacing:2px">INVOICE</div>' . $meta() . '</td></tr></table>'
            . '<table style="margin-top:24px"><tr><td style="width:50%;vertical-align:top"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:50%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px"><thead>' . doc_head_row($th . 'background:' . $pri) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:12px"><tr><td style="width:56%"></td><td style="width:44%">' . doc_totals_box($c, $dark) . '</td></tr></table>' . $signoff
            . '<div style="margin-top:16px;color:#94a3b8;font-size:14px;line-height:1;margin-bottom:-8px">&#9986;</div><table><tr><td style="border-top:2px dashed #cbd5e1;padding:0;font-size:0;line-height:0">&nbsp;</td></tr></table>'
            . '<div style="margin-top:12px;background:' . $soft . ';border-radius:12px;padding:10px 18px;page-break-inside:avoid"><table><tr><td style="vertical-align:top;width:30%"><div class="lbl">Payment stub</div><div style="font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">Invoice #' . h($invoiceNo) . ' &middot; ' . h($c['date']) . '</div></td><td style="vertical-align:top;width:30%"><div class="lbl">Customer</div><div style="font-weight:bold;color:#0f172a">' . h($order['customer_name'] ?: 'Customer') . '</div><div class="mut">Order ' . h($order['uid']) . '</div></td><td style="vertical-align:middle;width:18%;text-align:center">' . doc_seal($order, $pri) . '</td><td style="vertical-align:top;width:22%;text-align:right"><div class="lbl">Amount paid</div><div class="hf" style="font-size:24px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></td></tr></table></div>' . $consent
            . '<div style="margin-top:18px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'swiss':
        $lab = 'font-size:9px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase;color:#0f172a;border-top:1.5px solid #0f172a;padding-top:6px;margin-bottom:6px';
        $body = '<table><tr><td style="vertical-align:top;width:70%"><div class="hf" style="font-size:58px;line-height:.95;color:#0f172a;letter-spacing:-1px">Invoice</div><div class="mut" style="margin-top:10px;letter-spacing:1px;text-transform:uppercase">No. ' . h($invoiceNo) . ' &nbsp;/&nbsp; ' . h($c['date']) . ' &nbsp;/&nbsp; Order ' . h($order['uid']) . '</div></td><td style="vertical-align:top;text-align:right"><div style="display:inline-block;width:64px;height:64px;background:' . $pri . '"></div></td></tr></table>'
            . '<table style="margin-top:34px"><tr><td style="width:33%;vertical-align:top;padding-right:16px"><div style="' . $lab . '">From</div>' . doc_logo($company, '36px') . '<div style="font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="width:33%;vertical-align:top;padding-right:16px"><div style="' . $lab . '">Billed to</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:34%;vertical-align:top"><div style="' . $lab . '">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:30px"><thead>' . doc_head_row('text-align:left;padding:8px 0 8px 12px;font-size:9px;letter-spacing:1.5px;text-transform:uppercase;font-weight:bold;color:#0f172a;border-top:3px solid #0f172a;border-bottom:1px solid #0f172a;') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #e5e7eb;') . '</tbody></table>'
            . '<table style="margin-top:14px"><tr><td style="width:50%;vertical-align:bottom">' . doc_seal($order, '#0f172a') . '</td><td style="width:50%;text-align:right;vertical-align:bottom"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div class="hf" style="font-size:44px;color:' . $pri . ';line-height:1;margin-top:6px;letter-spacing:-1px">' . $m($c['amount']) . '</div><div style="font-size:9px;letter-spacing:2px;text-transform:uppercase;color:#0f172a;margin-top:6px">Total paid &middot; Balance ' . $m(0) . '</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:30px;border-top:1.5px solid #0f172a;padding-top:8px;color:#64748b;font-size:10px;letter-spacing:.5px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:50px 54px');

    case 'diagonal':
        $slash = '<div style="position:fixed;top:-90px;left:-80px;width:1000px;height:230px;background:' . $pri . ';transform:rotate(-6deg);z-index:0"></div><div style="position:fixed;top:118px;left:-80px;width:1000px;height:12px;background:' . $acc . ';transform:rotate(-6deg);z-index:0"></div>';
        $body = $slash . '<table style="color:#fff;position:relative;z-index:1"><tr><td style="vertical-align:top">' . doc_logo($company, '44px', true) . '<div class="hf" style="font-size:22px;font-weight:bold;color:#fff">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:40px;letter-spacing:3px;line-height:1;color:#fff">INVOICE</div><div style="font-size:11px;margin-top:6px;color:#fff">#' . h($invoiceNo) . ' &middot; ' . h($c['date']) . '</div></td></tr></table>'
            . '<table style="margin-top:70px"><tr><td style="width:33%;vertical-align:top;padding-right:12px"><div class="lbl">From</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="width:33%;vertical-align:top;padding-right:12px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:34%;vertical-align:top"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:22px;border-radius:10px;overflow:hidden"><thead>' . doc_head_row($th . 'background:' . $dark) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:48%">' . doc_totals_box($c, $pri) . '</td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:26px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:34px 46px 40px');

    case 'badge':
        $badge = $c['logo'] !== '' ? '<div style="display:inline-block;width:92px;height:92px;border-radius:50%;background:' . $soft . ';border:3px solid ' . $pri . ';text-align:center;line-height:82px">' . str_replace('display:block;', 'display:inline-block;vertical-align:middle;', doc_logo($company, '54px', false, 'margin:0 auto;max-width:68px;')) . '</div>'
            : '<div class="hf" style="display:inline-block;width:92px;height:92px;border-radius:50%;background:' . $pri . ';color:#fff;font-size:46px;font-weight:bold;line-height:92px;text-align:center">' . $c['initial'] . '</div>';
        $chip = fn($t) => $t !== '' ? '<span style="display:inline-block;background:' . $soft . ';color:' . $dark . ';border-radius:20px;padding:4px 12px;font-size:10px;margin:0 3px">' . $t . '</span>' : '';
        $body = '<div style="text-align:center">' . $badge . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a;margin-top:8px">' . $c['cName'] . '</div><div style="margin-top:4px">' . $chip(h($company['phone'] ?? '')) . $chip(h($company['email'] ?? '')) . '</div>'
            . '<div style="margin-top:12px"><span class="hf" style="display:inline-block;background:' . $pri . ';color:#fff;letter-spacing:5px;padding:8px 26px;border-radius:30px;font-size:13px">INVOICE</span></div><div class="mut" style="margin-top:8px">No. <b style="color:#334155">#' . h($invoiceNo) . '</b> &middot; ' . h($c['date']) . ' &middot; Order ' . h($order['uid']) . '</div></div>'
            . '<table style="margin-top:18px"><tr><td style="width:50%;vertical-align:top;padding-right:14px"><div style="background:' . $soft . ';border-radius:14px;padding:12px 16px"><div class="lbl">Bill To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></div></td><td style="width:50%;vertical-align:top"><div style="background:' . $soft . ';border-radius:14px;padding:12px 16px"><div class="lbl">Payment</div><div class="mut">' . $c['payMeta'] . '</div></div></td></tr></table>'
            . '<table style="margin-top:18px"><thead>' . doc_head_row('text-align:left;padding:9px 14px;font-size:9.5px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;color:#fff;background:' . $pri . ';') . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #eef2f7;') . '</tbody></table>'
            . '<table style="margin-top:16px"><tr><td style="width:40%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:60%;text-align:right;vertical-align:middle"><div class="mut">Subtotal ' . $m($c['sub']) . ' &middot; Balance due ' . $m(0) . '</div><span class="hf" style="display:inline-block;background:' . $dark . ';color:#fff;font-size:22px;font-weight:bold;padding:10px 28px;border-radius:40px;margin-top:6px">Total paid ' . $m($c['amount']) . '</span></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:18px;color:#9ca3af;font-size:10px;text-align:center">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:34px 50px');

    default: // editorial
        $hd = 'text-align:left;padding:8px 12px;font-size:9.5px;letter-spacing:1px;text-transform:uppercase;font-weight:bold;color:#0f172a;border-bottom:2px solid #0f172a;';
        $body = '<table><tr><td style="vertical-align:bottom"><div class="hf" style="font-size:64px;line-height:.9;color:' . $pri . ';letter-spacing:2px">INVOICE</div><div style="font-size:11px;color:#64748b;margin-top:8px;letter-spacing:2px;text-transform:uppercase">No. ' . h($invoiceNo) . ' &nbsp;&middot;&nbsp; ' . h($c['date']) . '</div></td><td style="text-align:right;vertical-align:top">' . doc_logo($company, '50px', false, 'margin-left:auto;') . '<div class="hf" style="font-size:18px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div></td></tr></table>'
            . '<div style="border-top:4px solid #0f172a;margin:18px 0 16px"></div>'
            . '<table><tr><td style="width:33%;vertical-align:top;padding-right:12px"><div class="lbl" style="color:' . $pri . '">Billed To</div><div class="mut" style="font-size:11.5px">' . $c['billTo'] . '</div></td><td style="width:33%;vertical-align:top;padding-right:12px"><div class="lbl" style="color:' . $pri . '">Issued By</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="width:34%;vertical-align:top"><div class="lbl" style="color:' . $pri . '">Payment</div><div class="mut">' . $c['payMeta'] . '</div></td></tr></table>'
            . '<table style="margin-top:24px"><thead>' . doc_head_row($hd, true) . '</thead><tbody>' . doc_rows($c, 'border-bottom:1px solid #e5e7eb;', true) . '</tbody></table>'
            . '<table style="margin-top:12px"><tr><td style="width:50%;vertical-align:middle">' . doc_seal($order, $pri) . '</td><td style="width:50%;text-align:right"><div class="mut">Subtotal ' . $m($c['sub']) . '</div><div style="border-top:2px solid #0f172a;margin:8px 0 0 40%;padding-top:8px"><span class="hf" style="font-size:34px;color:#0f172a;line-height:1">' . $m($c['amount']) . '</span></div><div style="font-size:10px;color:' . $pri . ';letter-spacing:2px;text-transform:uppercase;margin-top:4px">Total paid</div></td></tr></table>' . $signoff . $consent
            . '<div style="margin-top:30px;font-family:' . $c['headFam'] . ';font-style:italic;color:#64748b;font-size:12px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 48px');
    }
}

/* =============================== RECEIPTS =============================== */
function receipt_html_v2(array $company, array $order, array $link, string $receiptNo, array $items, array $spec, bool $withConsent): string {
    $c = doc_ctx($company, $order, $link, $items, $spec);
    // Receipts are short: shift the page watermark up; card-style receipts carry it on the card itself.
    $cardFam = in_array($spec['family'] ?? '', ['ticket', 'grid', 'split', 'compact', 'boarding', 'folder'], true);
    $wmCard = $cardFam ? design_watermark_css($spec, $company, -140) : '';
    $c['wm'] = $cardFam ? '' : design_watermark_css($spec, $company, -190);
    $p = $c['p']; $pri = $p['pri']; $dark = $p['dark']; $soft = $p['soft']; $acc = $p['accent'];
    $m = $c['m']; $consent = $withConsent ? signed_consent_block($order, true) : '';
    $detail = ['Receipt No.' => h($receiptNo), 'Order No.' => h($order['uid']), 'Date' => h($c['dateTime']), 'Paid To' => $c['cName'],
        'Received From' => h($order['customer_name'] ?: 'Customer'), 'Customer Email' => h($order['customer_email'] ?: '-'), 'Payment Method' => h(strtoupper((string)$order['gateway']))];
    if ($c['card'] !== '') $detail['Card'] = h($c['card']);
    $detail['Transaction ID'] = h($order['txn_id'] ?: 'n/a');
    $rows = fn(string $k = 'color:#64748b', string $v = 'text-align:right;font-weight:bold;color:#0f172a', string $pad = 'padding:9px 0;border-bottom:1px solid #eef2f7') => implode('', array_map(fn($kk, $vv) => '<tr><td style="' . $pad . ';' . $k . '">' . h($kk) . '</td><td style="' . $pad . ';' . $v . '">' . $vv . '</td></tr>', array_keys($detail), $detail));
    $itemsHtml = ''; foreach ($c['items'] as $it) $itemsHtml .= '<tr><td style="padding:6px 0;color:#334155">' . h($it['name']) . (trim((string)($it['description'] ?? '')) !== '' ? '<div style="color:#94a3b8;font-size:10px;margin-top:2px">' . h((string)$it['description']) . '</div>' : '') . '</td><td style="padding:6px 0;text-align:right;color:#0f172a">' . $m((float)$it['amount']) . '</td></tr>';
    $foot = $c['cName'] . (trim((string)($company['email'] ?? '')) !== '' ? ' &middot; ' . h($company['email']) : '') . (trim((string)($company['phone'] ?? '')) !== '' ? ' &middot; ' . h($company['phone']) : '');

    switch ($spec['family']) {
    case 'ticket':
        $body = '<div style="max-width:520px;margin:0 auto;background:#fff;' . $wmCard . 'border-radius:14px;overflow:hidden;border:2px solid ' . $pri . '">'
            . '<div style="background:' . $pri . ';color:#fff;text-align:center;padding:26px 20px">' . doc_logo($company, '42px', true, 'margin:0 auto;') . '<div style="font-size:34px;font-weight:bold">&#10003;</div><div class="hf" style="font-size:20px;letter-spacing:1px;margin-top:6px">PAYMENT RECEIPT</div><div style="font-size:11px;opacity:.9">Payment received successfully</div></div>'
            . '<div style="text-align:center;padding:20px;border-bottom:2px dashed #e2e8f0"><div style="color:#64748b;font-size:10px;text-transform:uppercase;letter-spacing:1px">Amount Paid</div><div class="hf" style="font-size:36px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></div>'
            . '<div style="padding:8px 26px 6px"><table>' . $rows() . '</table><table style="margin-top:8px;border-top:1px solid #eef2f7">' . $itemsHtml . '</table></div>' . $consent
            . '<div style="text-align:center;color:#94a3b8;font-size:10px;padding:14px">' . $foot . '<br>' . $c['tag'] . '</div></div>';
        return doc_shell($c, '', $body, 'margin:0;padding:26px 30px;background-color:#f1f5f9');

    case 'band':
        $body = '<div style="background:' . $pri . ';color:#fff;border-radius:12px;padding:18px 22px"><table style="color:#fff"><tr><td>' . doc_logo($company, '38px', true) . '<div class="hf" style="font-size:19px;font-weight:bold;letter-spacing:1px">PAYMENT RECEIPT</div><div style="font-size:11px;opacity:.9">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top;font-weight:bold">&#10003; PAID</td></tr></table></div>'
            . '<div style="background:' . $soft . ';border-radius:12px;padding:18px 20px;margin:16px 0"><div style="color:' . $dark . ';font-size:10px;text-transform:uppercase;letter-spacing:1px">Amount Paid</div><div class="hf" style="font-size:34px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></div>'
            . '<table>' . $rows() . '</table><div class="lbl" style="margin-top:14px">Items</div><table>' . $itemsHtml . '</table>' . $consent . '<div style="margin-top:20px;color:#94a3b8;font-size:10px">' . $foot . ' &mdash; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:36px 42px');

    case 'statement':
        $body = '<div style="text-align:center">' . doc_logo($company, '50px', false, 'margin:0 auto;') . '<div class="hf" style="font-size:26px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div><div class="mut">Official Payment Receipt</div>'
            . '<div class="hf" style="letter-spacing:7px;color:' . $pri . ';font-size:13px;margin:20px 0 14px">R E C E I P T</div><div class="mut">Amount Paid</div>'
            . '<div class="hf" style="font-size:40px;font-weight:bold;color:' . $pri . ';border-top:1px solid ' . $pri . ';border-bottom:1px solid ' . $pri . ';padding:14px 0;margin:10px 60px">' . $m($c['amount']) . '</div></div>'
            . '<table style="margin-top:18px">' . $rows('color:#6b7280', 'text-align:right;font-weight:bold', 'padding:8px 0;border-bottom:1px solid #e5e7eb') . '</table><table style="margin-top:10px">' . $itemsHtml . '</table>' . $consent
            . '<div style="margin-top:28px;color:#9ca3af;font-size:10px;text-align:center;font-style:italic">' . $foot . ' &mdash; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:48px 60px');

    case 'grid':
        $cells = []; foreach ($detail as $k => $v) $cells[] = '<td style="width:50%;padding:10px 12px;border:1px solid #eef2f7"><div style="color:#94a3b8;font-size:9.5px;text-transform:uppercase;letter-spacing:.5px">' . h($k) . '</div><div style="font-weight:bold;color:#0f172a">' . $v . '</div></td>';
        $grid = ''; for ($i = 0; $i < count($cells); $i += 2) $grid .= '<tr>' . $cells[$i] . ($cells[$i + 1] ?? '<td style="border:1px solid #eef2f7"></td>') . '</tr>';
        $body = '<div style="max-width:560px;margin:0 auto;background:#fff;' . $wmCard . 'border-radius:14px;overflow:hidden;border:1px solid #eef2f7">'
            . '<div style="background:' . $dark . ';color:#fff;padding:22px 24px"><table style="color:#fff"><tr><td>' . doc_logo($company, '36px', true) . '<div class="hf" style="font-size:18px;font-weight:bold;letter-spacing:1px">PAYMENT RECEIPT</div></td><td style="text-align:right;vertical-align:top">&#10003; PAID</td></tr></table></div>'
            . '<div style="color:#94a3b8;font-size:10px;text-transform:uppercase;letter-spacing:1px;margin:16px 24px 0">Amount Paid to ' . $c['cName'] . '</div><div style="margin:8px 24px 14px"><span class="hf" style="display:inline-block;background:' . $soft . ';color:' . $pri . ';font-weight:bold;font-size:26px;padding:10px 22px;border-radius:30px">' . $m($c['amount']) . '</span></div>'
            . '<table>' . $grid . '</table><div style="padding:6px 24px"><table>' . $itemsHtml . '</table></div>' . $consent . '<div style="color:#94a3b8;font-size:10px;padding:14px 24px">' . $foot . ' &middot; ' . $c['tag'] . '</div></div>';
        return doc_shell($c, '', $body, 'margin:0;padding:24px 28px;background-color:#f8fafc');

    case 'card':
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div class="hf" style="font-size:20px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">Payment receipt &middot; ' . h($receiptNo) . '</div></td><td style="text-align:right;vertical-align:top"><div class="mut">' . h($c['dateTime']) . '</div></td></tr></table>'
            . '<div style="margin:24px auto;width:360px;height:200px;background:' . $pri . ';border-radius:18px;color:#fff;padding:22px 24px;position:relative"><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;opacity:.85">Amount paid</div><div class="hf" style="font-size:38px;font-weight:bold;margin-top:4px">' . $m($c['amount']) . '</div>'
            . '<div style="position:absolute;left:24px;bottom:22px;font-size:11px;letter-spacing:1px">' . ($c['card'] !== '' ? h($c['card']) : h(strtoupper((string)$order['gateway']))) . '<br><span style="opacity:.8">' . h($order['customer_name'] ?: 'Customer') . '</span></div>'
            . '<div style="position:absolute;right:24px;bottom:22px;background:#fff;color:' . $pri . ';font-weight:bold;font-size:11px;padding:5px 12px;border-radius:20px;letter-spacing:2px">PAID</div></div>'
            . '<table>' . $rows() . '</table><table style="margin-top:10px">' . $itemsHtml . '</table>' . $consent . '<div style="margin-top:20px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 46px');

    case 'stripe':
        $stripe = '<div style="position:fixed;top:0;left:0;width:16px;height:100%;background:' . $pri . ';z-index:1"></div>';
        $body = $stripe . doc_logo($company, '46px') . '<div class="hf" style="font-size:13px;letter-spacing:5px;color:' . $pri . ';text-transform:uppercase">Payment Receipt</div><div class="hf" style="font-size:48px;font-weight:bold;color:#0f172a;line-height:1;margin-top:8px">' . $m($c['amount']) . '</div><div class="mut" style="margin-top:6px">received by <b style="color:#334155">' . $c['cName'] . '</b> on ' . h($c['dateTime']) . '</div>'
            . '<table style="margin-top:22px">' . $rows('color:#64748b', 'text-align:left;font-weight:bold;color:#0f172a;padding-left:20px', 'padding:8px 0;border-bottom:1px solid #eef2f7') . '</table><div class="lbl" style="margin-top:14px">Items</div><table>' . $itemsHtml . '</table>' . $consent
            . '<div style="margin-top:24px;color:#94a3b8;font-size:10px">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 48px 44px 60px');

    case 'stamp':
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '46px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="text-align:right;vertical-align:top">' . doc_seal($order, $pri, true) . '</td></tr></table>'
            . '<div style="margin-top:22px;border-top:1px solid #e5e7eb;padding-top:14px"><div class="lbl">Receipt</div><table><tr><td style="vertical-align:bottom"><div class="hf" style="font-size:36px;font-weight:bold;color:' . $pri . ';line-height:1">' . $m($c['amount']) . '</div></td><td style="text-align:right;vertical-align:bottom" class="mut">Receipt ' . h($receiptNo) . '<br>' . h($c['dateTime']) . '</td></tr></table></div>'
            . '<table style="margin-top:16px">' . $rows() . '</table><table style="margin-top:10px">' . $itemsHtml . '</table>' . $consent . '<div style="margin-top:24px;color:#94a3b8;font-size:10px">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body);

    case 'dark':
        $body = '<div style="color:#e2e8f0"><table style="color:#e2e8f0"><tr><td>' . doc_logo($company, '42px', true) . '<div class="hf" style="font-size:20px;font-weight:bold;color:#fff">' . $c['cName'] . '</div><div style="font-size:10.5px;color:#94a3b8">Payment receipt</div></td><td style="text-align:right;vertical-align:top;color:' . $acc . ';font-weight:bold">&#10003; PAID</td></tr></table>'
            . '<div style="margin-top:26px;border-left:4px solid ' . $acc . ';padding-left:14px"><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#94a3b8">Amount paid</div><div class="hf" style="font-size:42px;font-weight:bold;color:' . $acc . ';line-height:1.1">' . $m($c['amount']) . '</div></div>'
            . '<table style="margin-top:22px">' . $rows('color:#94a3b8', 'text-align:right;font-weight:bold;color:#f8fafc', 'padding:9px 0;border-bottom:1px solid #1e293b') . '</table><table style="margin-top:10px;color:#cbd5e1">' . str_replace(['color:#334155', 'color:#0f172a'], ['color:#cbd5e1', 'color:#f8fafc'], $itemsHtml) . '</table>'
            . ($consent !== '' ? '<div style="background:#fff;border-radius:10px;margin-top:16px;padding-top:1px">' . $consent . '</div>' : '') . '<div style="margin-top:24px;color:#64748b;font-size:10px">' . $foot . ' &middot; ' . $c['tag'] . '</div></div>';
        return doc_shell($c, 'html{background-color:#0f172a}', $body, 'margin:0;padding:40px 46px;background-color:#0f172a');

    case 'split':
        $body = '<div style="background:' . $pri . ';margin:-30px -36px 0;padding:34px 36px 120px;color:#fff;text-align:center">' . doc_logo($company, '42px', true, 'margin:0 auto;') . '<div class="hf" style="font-size:20px;font-weight:bold;letter-spacing:1px">PAYMENT RECEIPT</div><div style="font-size:11px;opacity:.9">' . $c['cName'] . '</div></div>'
            . '<div style="max-width:540px;margin:-100px auto 0;background:#fff;' . $wmCard . 'border-radius:16px;border:1px solid #e5e7eb;padding:22px 26px"><div style="text-align:center;border-bottom:1px dashed #e2e8f0;padding-bottom:14px"><div style="color:#64748b;font-size:10px;text-transform:uppercase;letter-spacing:1px">Amount Paid</div><div class="hf" style="font-size:36px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></div>'
            . '<table style="margin-top:8px">' . $rows() . '</table><table style="margin-top:8px">' . $itemsHtml . '</table>' . $consent . '</div><div style="margin-top:16px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:30px 36px');

    case 'boarding':
        $bars = ''; foreach (str_split(md5((string)$order['uid'])) as $ch) { $w = 1 + (hexdec($ch) % 3); $bars .= '<div style="display:inline-block;width:' . $w . 'px;height:38px;background:#0f172a;margin-right:2px"></div>'; }
        $body = '<div style="max-width:620px;margin:0 auto;background:#fff;' . $wmCard . 'border-radius:16px;overflow:hidden;border:1px solid #e5e7eb"><table><tr>'
            . '<td style="width:66%;vertical-align:top;padding:0"><div style="background:' . $pri . ';color:#fff;padding:16px 22px"><table style="color:#fff"><tr><td>' . doc_logo($company, '34px', true) . '<div class="hf" style="font-size:17px;font-weight:bold;letter-spacing:1px">PAYMENT RECEIPT</div></td><td style="text-align:right;vertical-align:top;font-size:10px;letter-spacing:1px">' . $c['cName'] . '</td></tr></table></div>'
            . '<div style="padding:16px 22px"><div style="color:#64748b;font-size:10px;text-transform:uppercase;letter-spacing:1px">Amount paid</div><div class="hf" style="font-size:34px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div><table style="margin-top:8px">' . $rows() . '</table><table style="margin-top:8px">' . $itemsHtml . '</table></div></td>'
            . '<td style="width:34%;vertical-align:top;padding:0;border-left:2px dashed #cbd5e1;background:' . $soft . '"><div style="padding:16px 18px"><div style="color:' . $dark . ';font-size:10px;text-transform:uppercase;letter-spacing:1px">Stub</div><div style="font-weight:bold;color:#0f172a;margin-top:4px">' . h($receiptNo) . '</div><div class="mut">' . h($c['dateTime']) . '</div><div style="margin:14px 0">' . doc_seal($order, $pri, true) . '</div><div class="mut">' . h($order['customer_name'] ?: 'Customer') . '<br>Order ' . h($order['uid']) . '</div><div style="margin-top:14px;line-height:0;white-space:nowrap;overflow:hidden">' . $bars . '</div><div style="font-family:Courier,monospace;font-size:9px;color:#64748b;margin-top:4px;letter-spacing:2px">' . strtoupper(h($order['uid'])) . '</div></div></td></tr></table>' . $consent . '</div>'
            . '<div style="margin-top:14px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:30px 30px;background-color:#f1f5f9');

    case 'folder':
        $body = '<div style="max-width:580px;margin:0 auto"><div style="display:inline-block;background:' . $pri . ';color:#fff;border-radius:10px 10px 0 0;padding:8px 22px;font-weight:bold;letter-spacing:3px;font-size:11px">RECEIPT</div>'
            . '<div style="background:#fff;' . $wmCard . 'border:1px solid #e5e7eb;border-top:4px solid ' . $pri . ';border-radius:0 14px 14px 14px;padding:22px 26px"><table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div class="hf" style="font-size:20px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div></td>'
            . '<td style="text-align:right;vertical-align:top"><div style="display:inline-block;width:120px;height:120px;border-radius:50%;border:4px solid ' . $pri . ';text-align:center;color:' . $pri . '"><div style="font-size:9px;letter-spacing:1.5px;text-transform:uppercase;margin-top:32px;color:#64748b">Paid</div><div class="hf" style="font-size:20px;font-weight:bold;line-height:1.1">' . $m($c['amount']) . '</div></div></td></tr></table>'
            . '<table style="margin-top:14px">' . $rows() . '</table><table style="margin-top:8px">' . $itemsHtml . '</table>' . $consent . '</div>'
            . '<div style="margin-top:14px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div></div>';
        return doc_shell($c, '', $body, 'margin:0;padding:34px 36px;background-color:#f8fafc');

    case 'ruled':
        $ln = fn($lab, $val) => '<table style="margin-top:12px"><tr><td style="width:120px;color:#64748b;font-size:11px;padding-bottom:4px;vertical-align:bottom">' . $lab . '</td><td style="border-bottom:1px solid #94a3b8;padding:0 6px 4px;vertical-align:bottom;font-family:' . $c['headFam'] . ';font-size:14px;color:#0f172a">' . $val . '</td></tr></table>';
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . $c['compBlock'] . '</div></td><td style="text-align:right;vertical-align:top"><div class="hf" style="font-size:30px;letter-spacing:4px;color:' . $pri . ';line-height:1">RECEIPT</div><div style="display:inline-block;margin-top:8px;border:2px solid ' . $pri . ';color:' . $pri . ';font-weight:bold;padding:4px 12px;border-radius:6px;font-size:12px">No. ' . h($receiptNo) . '</div><div class="mut" style="margin-top:6px">' . h($c['dateTime']) . '</div></td></tr></table>'
            . '<div style="margin-top:14px">' . $ln('Received from', h($order['customer_name'] ?: 'Customer') . ($order['customer_email'] ? ' <span style="font-family:\'DejaVu Sans\';font-size:10px;color:#64748b">(' . h($order['customer_email']) . ')</span>' : ''))
            . $ln('The sum of', $m($c['amount']) . ' <span style="font-family:\'DejaVu Sans\';font-size:10px;color:#64748b">in full settlement</span>')
            . $ln('For', h(order_items_summary($c['items'])))
            . $ln('Paid by', h(strtoupper((string)$order['gateway'])) . ($c['card'] !== '' ? ' &middot; ' . h($c['card']) : '') . ' <span style="font-family:\'DejaVu Sans\';font-size:10px;color:#64748b">Txn ' . h($order['txn_id'] ?: 'n/a') . ' &middot; Order ' . h($order['uid']) . '</span>') . '</div>'
            . '<table style="margin-top:22px"><tr><td style="width:50%;vertical-align:bottom">' . doc_seal($order, $pri) . '</td><td style="width:50%;text-align:right;vertical-align:bottom"><div style="display:inline-block;border:2px solid #0f172a;padding:8px 18px;text-align:center"><div style="font-size:9px;letter-spacing:2px;text-transform:uppercase;color:#64748b">Amount</div><div class="hf" style="font-size:26px;font-weight:bold;color:#0f172a">' . $m($c['amount']) . '</div></div></td></tr></table>' . $consent
            . '<div style="margin-top:26px;color:#94a3b8;font-size:10px">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 50px');

    case 'checkbadge':
        $cells = ''; $i = 0; foreach ($detail as $k => $v) { $cells .= ($i % 2 === 0 ? '<tr>' : '') . '<td style="width:50%;padding:6px 5px"><div style="background:' . $soft . ';border-radius:10px;padding:9px 12px"><div style="color:#94a3b8;font-size:9.5px;text-transform:uppercase;letter-spacing:.5px">' . h($k) . '</div><div style="font-weight:bold;color:#0f172a">' . $v . '</div></div></td>' . ($i % 2 === 1 ? '</tr>' : ''); $i++; }
        if ($i % 2 === 1) $cells .= '<td></td></tr>';
        $body = '<div style="text-align:center">' . doc_logo($company, '44px', false, 'margin:0 auto;') . '<div style="display:inline-block;width:92px;height:92px;border-radius:50%;border:6px solid ' . $pri . ';color:' . $pri . ';font-size:50px;font-weight:bold;line-height:84px;margin-top:6px">&#10003;</div>'
            . '<div class="hf" style="font-size:22px;font-weight:bold;color:#0f172a;margin-top:12px">Payment Successful</div><div class="mut">' . $c['cName'] . ' received your payment on ' . h($c['dateTime']) . '</div><div class="hf" style="font-size:42px;font-weight:bold;color:' . $pri . ';margin-top:8px">' . $m($c['amount']) . '</div></div>'
            . '<table style="margin:18px -5px 0;width:auto">' . $cells . '</table><div style="padding:0 5px"><div class="lbl" style="margin-top:14px">Items</div><table>' . $itemsHtml . '</table></div>' . $consent
            . '<div style="margin-top:22px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 48px');

    case 'sideband':
        $side = '<div style="position:fixed;top:0;left:0;width:200px;height:100%;background:' . $pri . ';color:#fff;padding:36px 22px;z-index:1">' . doc_logo($company, '42px', true) . '<div class="hf" style="font-size:16px;font-weight:bold;letter-spacing:1px;line-height:1.3">PAYMENT<br>RECEIPT</div><div style="font-size:10px;opacity:.85;margin-top:6px">' . $c['cName'] . '</div>'
            . '<div style="margin-top:30px;border-top:1px solid rgba(255,255,255,.3);padding-top:14px"><div style="font-size:9px;letter-spacing:1.5px;text-transform:uppercase;opacity:.8">Amount paid</div><div class="hf" style="font-size:28px;font-weight:bold;line-height:1.1">' . $m($c['amount']) . '</div></div>'
            . '<div style="margin-top:22px;display:inline-block;border:2px solid #fff;border-radius:6px;padding:4px 12px;font-weight:bold;letter-spacing:3px;font-size:12px">PAID</div>'
            . '<div style="position:absolute;bottom:34px;left:22px;right:22px;font-size:9.5px;opacity:.85;line-height:1.6">' . $c['compBlock'] . '</div></div>';
        $body = $side . '<div class="mut">Receipt <b style="color:#0f172a">' . h($receiptNo) . '</b> &middot; ' . h($c['dateTime']) . '</div><div class="hf" style="font-size:26px;font-weight:bold;color:#0f172a;margin-top:6px">Thank you, ' . h(explode(' ', trim((string)($order['customer_name'] ?: 'Customer')))[0]) . '.</div><div class="mut">Your payment has been received and recorded.</div>'
            . '<table style="margin-top:18px">' . $rows() . '</table><div class="lbl" style="margin-top:14px">Items</div><table>' . $itemsHtml . '</table>' . $consent . '<div style="margin-top:22px;color:#94a3b8;font-size:10px">' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 44px 40px 244px');

    case 'steps':
        $step = fn($n, $t, $last = false) => '<td style="text-align:center;vertical-align:top;width:33%;position:relative"><div style="display:inline-block;width:30px;height:30px;border-radius:50%;background:' . $pri . ';color:#fff;font-weight:bold;line-height:30px;font-size:13px">&#10003;</div><div style="font-size:10px;color:#334155;font-weight:bold;margin-top:6px">' . $t . '</div></td>' . ($last ? '' : '<td style="width:1%;vertical-align:top;padding-top:14px"><div style="width:60px;height:2px;background:' . $acc . ';margin-left:-30px;margin-right:-30px"></div></td>');
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div class="hf" style="font-size:20px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top" class="mut">Receipt <b style="color:#0f172a">' . h($receiptNo) . '</b><br>' . h($c['dateTime']) . '</td></tr></table>'
            . '<div style="background:' . $soft . ';border-radius:14px;padding:16px 10px;margin-top:20px"><table><tr>' . $step(1, 'Payment received') . $step(2, 'Processed securely') . $step(3, 'Receipt issued', true) . '</tr></table></div>'
            . '<div style="text-align:center;margin-top:20px"><div style="color:#64748b;font-size:10px;text-transform:uppercase;letter-spacing:1px">Amount paid</div><div class="hf" style="font-size:40px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></div>'
            . '<table style="margin-top:14px">' . $rows() . '</table><div class="lbl" style="margin-top:14px">Items</div><table>' . $itemsHtml . '</table>' . $consent . '<div style="margin-top:22px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 46px');

    case 'tag':
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '44px') . '<div class="hf" style="font-size:20px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div></td><td style="text-align:right;vertical-align:top" class="mut">Receipt <b style="color:#0f172a">' . h($receiptNo) . '</b><br>' . h($c['dateTime']) . '</td></tr></table>'
            . '<div style="margin:30px auto 10px;width:400px"><div style="transform:rotate(-3deg);background:' . $pri . ';color:#fff;border-radius:14px;padding:20px 24px 20px 70px;position:relative"><div style="position:absolute;left:26px;top:38px;width:26px;height:26px;border-radius:50%;background:#fff"></div><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;opacity:.85">Amount paid</div><div class="hf" style="font-size:36px;font-weight:bold;line-height:1.1">' . $m($c['amount']) . '</div><div style="font-size:10px;opacity:.9;margin-top:4px">' . h($order['customer_name'] ?: 'Customer') . ' &middot; ' . h(strtoupper((string)$order['gateway'])) . ($c['card'] !== '' ? ' ' . h($c['card']) : '') . '</div><div style="position:absolute;right:20px;top:22px;border:2px solid #fff;border-radius:6px;padding:3px 10px;font-weight:bold;letter-spacing:3px;font-size:11px">PAID</div></div></div>'
            . '<table style="margin-top:22px"><tr><td style="width:50%;vertical-align:top;padding-right:16px"><table>' . $rows() . '</table></td><td style="width:50%;vertical-align:top;padding-left:16px;border-left:1px solid #eef2f7"><div class="lbl">Items</div><table>' . $itemsHtml . '</table><div style="margin-top:14px">' . doc_seal($order, $acc) . '</div></td></tr></table>' . $consent
            . '<div style="margin-top:22px;color:#94a3b8;font-size:10px;text-align:center">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:40px 46px');

    case 'letter':
        $first = h(explode(' ', trim((string)($order['customer_name'] ?: 'Customer')))[0]);
        $body = '<table><tr><td style="vertical-align:top">' . doc_logo($company, '48px') . '<div class="hf" style="font-size:22px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div></td><td style="text-align:right;vertical-align:top" class="mut">' . $c['compBlock'] . '</td></tr></table>'
            . '<div style="border-top:2px solid ' . $pri . ';margin:16px 0 26px"></div>'
            . '<div class="mut">' . h($c['date']) . '</div><div class="mut" style="margin-top:2px">Receipt ' . h($receiptNo) . ' &middot; Order ' . h($order['uid']) . '</div>'
            . '<div style="font-size:13px;color:#0f172a;margin-top:22px;line-height:1.8">Dear ' . $first . ',<br><br>This letter confirms that <b>' . $c['cName'] . '</b> received your payment of <b class="hf" style="color:' . $pri . ';font-size:15px">' . $m($c['amount']) . '</b> on ' . h($c['dateTime']) . ' via ' . h(strtoupper((string)$order['gateway'])) . ($c['card'] !== '' ? ' (' . h($c['card']) . ')' : '') . ', transaction ' . h($order['txn_id'] ?: 'n/a') . '.<br>The payment covers: <b>' . implode('</b>, <b>', array_map(fn($it) => h(order_items_summary([$it])), $c['items'])) . '</b>.<br><br>Please keep this receipt for your records. We appreciate your business and look forward to serving you again.</div>'
            . '<table style="margin-top:26px"><tr><td style="width:50%;vertical-align:bottom"><div class="hf" style="font-size:22px;color:' . $pri . '">With thanks,</div><div style="font-weight:bold;color:#0f172a;margin-top:6px">' . $c['cName'] . '</div></td><td style="width:50%;text-align:right;vertical-align:bottom">' . doc_seal($order, $pri) . '</td></tr></table>'
            . '<table style="margin-top:22px;background:' . $soft . ';border-radius:12px"><tr><td style="padding:12px 16px"><table>' . $rows('color:#64748b;font-size:10.5px', 'text-align:right;font-weight:bold;color:#0f172a;font-size:10.5px', 'padding:4px 0') . '</table></td></tr></table>' . $consent
            . '<div style="margin-top:22px;color:#94a3b8;font-size:10px">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:48px 56px');

    case 'frame':
        $corner = fn($pos) => '<div style="position:fixed;' . $pos . ';width:18px;height:18px;background:' . $pri . ';z-index:0"></div>';
        $fr = '<div style="position:fixed;top:22px;left:22px;right:22px;bottom:22px;border:1px solid ' . $pri . ';z-index:0"></div><div style="position:fixed;top:28px;left:28px;right:28px;bottom:28px;border:1px solid ' . $acc . ';z-index:0"></div>' . $corner('top:14px;left:14px') . $corner('top:14px;right:14px') . $corner('bottom:14px;left:14px') . $corner('bottom:14px;right:14px');
        $body = $fr . '<div style="text-align:center">' . doc_logo($company, '50px', false, 'margin:0 auto;') . '<div class="hf" style="font-size:26px;font-weight:bold;color:' . $dark . '">' . $c['cName'] . '</div><div class="mut">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div>'
            . '<div class="hf" style="letter-spacing:8px;color:' . $pri . ';font-size:14px;margin:26px 0 10px">RECEIPT</div><div class="mut">No. ' . h($receiptNo) . ' &middot; ' . h($c['dateTime']) . '</div>'
            . '<table style="margin:18px auto 0;width:300px"><tr><td style="border-top:1px solid ' . $pri . ';border-bottom:1px solid ' . $pri . ';padding:12px 0;text-align:center"><div class="mut">Amount paid</div><div class="hf" style="font-size:36px;font-weight:bold;color:' . $pri . '">' . $m($c['amount']) . '</div></td></tr></table></div>'
            . '<table style="margin-top:20px"><tr><td style="width:50%;vertical-align:top;padding-right:18px"><table>' . $rows('color:#6b7280', 'text-align:right;font-weight:bold', 'padding:7px 0;border-bottom:1px solid #e5e7eb') . '</table></td><td style="width:50%;vertical-align:top;padding-left:18px"><div class="lbl">Items</div><table>' . $itemsHtml . '</table><div style="margin-top:16px;text-align:center">' . doc_seal($order, $pri, true) . '</div></td></tr></table>' . $consent
            . '<div style="margin-top:22px;color:#9ca3af;font-size:10px;text-align:center;font-style:italic">' . $foot . ' &mdash; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:54px 60px');

    case 'modern':
        $pill = fn($k, $v) => '<tr><td style="padding:5px 0;width:45%"><span style="display:inline-block;background:' . $soft . ';color:' . $dark . ';border-radius:20px;padding:3px 10px;font-size:9.5px;letter-spacing:.5px;text-transform:uppercase">' . h($k) . '</span></td><td style="padding:5px 0;font-weight:bold;color:#0f172a">' . $v . '</td></tr>';
        $pills = ''; foreach ($detail as $k => $v) $pills .= $pill($k, $v);
        $body = '<table><tr><td style="vertical-align:top;width:62%"><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:' . $pri . '">Payment receipt</div><div class="hf" style="font-size:54px;font-weight:bold;color:#0f172a;line-height:1;margin-top:6px">' . $m($c['amount']) . '</div><div class="mut" style="margin-top:8px">Paid to <b style="color:#334155">' . $c['cName'] . '</b> &middot; ' . h($c['dateTime']) . '</div></td><td style="text-align:right;vertical-align:top">' . doc_logo($company, '50px', false, 'margin-left:auto;') . '<span style="display:inline-block;background:' . $pri . ';color:#fff;border-radius:6px;padding:4px 12px;font-weight:bold;letter-spacing:3px;font-size:11px">PAID</span></td></tr></table>'
            . '<div style="height:3px;background:' . $pri . ';margin:22px 0 16px;width:120px"></div>'
            . '<table>' . $pills . '</table><div class="lbl" style="margin-top:16px">Items</div><table>' . $itemsHtml . '</table>' . $consent
            . '<div style="margin-top:24px;color:#94a3b8;font-size:10px;text-align:right">' . $foot . ' &middot; ' . $c['tag'] . '</div>';
        return doc_shell($c, '', $body, 'margin:0;padding:44px 48px');

    default: // compact
        $mono = 'font-family:Courier,monospace;';
        $body = '<div style="max-width:380px;margin:0 auto;border:1px solid #e5e7eb;border-radius:8px;padding:22px 22px 16px;background:#fff;' . $wmCard . '">'
            . '<div style="text-align:center">' . doc_logo($company, '40px', false, 'margin:0 auto;') . '<div class="hf" style="font-size:17px;font-weight:bold;color:#0f172a">' . $c['cName'] . '</div><div class="mut">' . str_replace('<br>', ' &middot; ', $c['compBlock']) . '</div></div>'
            . '<div style="border-top:1px dashed #cbd5e1;border-bottom:1px dashed #cbd5e1;margin:14px 0;padding:10px 0;text-align:center"><div style="font-size:10px;letter-spacing:3px;color:' . $pri . ';text-transform:uppercase">Payment Receipt</div><div class="hf" style="font-size:32px;font-weight:bold;color:#0f172a">' . $m($c['amount']) . '</div><div style="' . $mono . 'font-size:10px;color:#64748b">' . h($receiptNo) . ' / ' . h($order['uid']) . '</div></div>'
            . '<table style="' . $mono . 'font-size:10.5px">' . $rows('color:#64748b', 'text-align:right;color:#0f172a', 'padding:5px 0') . '</table><div style="border-top:1px dashed #cbd5e1;margin-top:8px;padding-top:6px"><table style="' . $mono . 'font-size:10.5px">' . $itemsHtml . '</table></div>'
            . '<div style="margin-top:14px;text-align:center;background:' . $pri . ';color:#fff;font-weight:bold;letter-spacing:4px;padding:7px;border-radius:4px;font-size:11px">PAID</div>' . $consent
            . '<div style="margin-top:14px;color:#94a3b8;font-size:9.5px;text-align:center">' . $c['tag'] . '</div></div>';
        return doc_shell($c, '', $body, 'margin:0;padding:30px 30px;background-color:#f8fafc');
    }
}
