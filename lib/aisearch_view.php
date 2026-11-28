<?php
declare(strict_types=1);

/* Ask FARE PAY AI: profile cards, the dashboard bar and the search window. */

function ais_identity(array $c): array {
    $names = []; $emails = []; $phones = []; $addr = ''; $cos = []; $pfx = [];
    $pm = prefix_code_map();
    foreach ($c['orders'] as $o) {
        if (trim((string)$o['customer_name']) !== '') $names[] = trim(preg_replace('/\s+/', ' ', (string)$o['customer_name']));
        if (trim((string)$o['customer_email']) !== '') $emails[] = strtolower(trim((string)$o['customer_email']));
        $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
        foreach ([(string)$o['customer_phone'], (string)($b['phone'] ?? '')] as $ph) if (trim($ph) !== '') $phones[ais_phone_key($ph)] = trim($ph);
        if ($addr === '') $addr = trim(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')) . ', ' . trim(($b['city'] ?? '') . ' ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '') . ' ' . ($b['country'] ?? '')), ', ');
        $cos[(int)$o['company_id']] = (string)$o['company_name'];
        if (!empty($o['pfx']) && isset($pm[(int)$o['pfx']])) $pfx[$pm[(int)$o['pfx']]] = true;
    }
    foreach ($c['direct'] as $x) {
        if (trim((string)$x['payer_name']) !== '') $names[] = trim((string)$x['payer_name']);
        if (trim((string)$x['payer_email']) !== '') $emails[] = strtolower(trim((string)$x['payer_email']));
        if (trim((string)$x['phone']) !== '') $phones[ais_phone_key((string)$x['phone'])] = trim((string)$x['phone']);
        if ($addr === '') { $a = json_decode((string)($x['address_json'] ?? ''), true) ?: []; $addr = trim(implode(', ', array_filter(array_map('strval', [$a['address1'] ?? '', $a['city'] ?? '', trim(($a['state'] ?? '') . ' ' . ($a['zip'] ?? '')), $a['country'] ?? '']))), ', '); }
        $cos[(int)$x['company_id']] = (string)$x['company_name'];
    }
    foreach ($c['sends'] as $s) {
        if (trim((string)$s['customer_name']) !== '') $names[] = trim((string)$s['customer_name']);
        $emails[] = strtolower(trim((string)$s['customer_email']));
        $cos[(int)$s['company_id']] = (string)$s['company_name'];
    }
    $name = $names[0] ?? (str_starts_with($c['key'], 'n:') ? substr($c['key'], 2) : 'Customer');
    return ['name' => $name, 'aka' => array_values(array_diff(array_unique(array_map(fn($n) => mb_convert_case($n, MB_CASE_TITLE), $names)), [mb_convert_case($name, MB_CASE_TITLE)])),
        'emails' => array_values(array_unique(array_filter($emails))), 'phones' => array_values($phones), 'address' => $addr, 'companies' => $cos, 'prefixes' => array_keys($pfx)];
}

function ais_stats(array $c): array {
    $paid = []; $paidN = 0; $failN = 0; $pendN = 0; $refund = []; $cb = 0; $dates = [];
    foreach ($c['orders'] as $o) {
        $s = (string)$o['status']; $cur = (string)($o['currency'] ?: 'USD'); $dates[] = (string)$o['created_at'];
        if (in_array($s, AIS_PAID, true)) { $paidN++; $paid[$cur] = ($paid[$cur] ?? 0) + (float)$o['amount']; }
        if ($s === 'failed') $failN++;
        if ($s === 'pending') $pendN++;
        if ((float)$o['refunded_amount'] > 0) $refund[$cur] = ($refund[$cur] ?? 0) + (float)$o['refunded_amount'];
        if ($s === 'disputed' || trim((string)$o['dispute_id']) !== '') $cb++;
    }
    foreach ($c['direct'] as $x) {
        $cur = (string)($x['currency'] ?: 'USD'); $dates[] = (string)($x['paid_at'] ?: $x['created_at']);
        if ((float)$x['amount'] > 0) { $paidN++; $paid[$cur] = ($paid[$cur] ?? 0) + (float)$x['amount']; }
        if ((float)$x['refunded_amount'] > 0) $refund[$cur] = ($refund[$cur] ?? 0) + (float)$x['refunded_amount'];
        if (trim((string)$x['dispute_state']) !== '') $cb++;
    }
    $cb = max($cb, count($c['disputes']));
    $fmt = fn(array $m) => $m ? implode(' + ', array_map(fn($cur, $v) => money($v, $cur), array_keys($m), $m)) : money(0);
    sort($dates);
    return ['paid_n' => $paidN, 'paid' => $fmt($paid), 'refund' => $fmt($refund), 'refund_any' => (bool)$refund, 'cb' => $cb, 'fail' => $failN, 'pend' => $pendN,
        'first' => $dates[0] ?? '', 'last' => $dates ? end($dates) : ''];
}

function ais_phone_pretty(string $p): string {
    $d = preg_replace('/\D+/', '', $p);
    if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
    return strlen($d) === 10 && preg_match('/^[\d\s().\-]+$/', trim($p)) ? '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6) : $p;
}

function ais_when(string $d): string { return $d !== '' ? date('M j, Y · g:i A', strtotime($d)) : '-'; }

function ais_render(array $r, ?array $staff): string {
    $admin = $staff === null;
    $o = '<div data-testid="ais-result" data-count="' . count($r['customers']) . '">';
    $o .= ais_render_understood($r);
    if (!$r['customers']) {
        $o .= '<div class="rounded-2xl border border-dashed border-slate-300 p-8 text-center" data-testid="ais-no-results"><img src="/assets/mascots/search.webp" alt="" class="mx-auto h-16 w-auto mb-3">'
            . '<p class="font-bold text-slate-800">No customer found for &ldquo;' . h($r['q']) . '&rdquo;</p><p class="text-sm text-slate-500 mt-1">Try a full email, a phone number, an invoice or transaction number, or the customer&rsquo;s name.</p>';
        if ($r['suggest']) {
            $o .= '<p class="text-xs font-bold uppercase tracking-wide text-slate-500 mt-5 mb-2">Did you mean</p><div class="flex flex-wrap justify-center gap-2">';
            foreach ($r['suggest'] as $i => $s) $o .= '<button type="button" data-ais-example="' . h($s) . '" data-testid="ais-suggest-' . $i . '" class="rounded-full border border-sky-200 bg-sky-50 px-3 py-1.5 text-sm font-semibold text-sky-700 hover:bg-sky-100 transition-colors">' . h(mb_convert_case($s, MB_CASE_TITLE)) . '</button>';
            $o .= '</div>';
        }
        return $o . '</div></div>';
    }
    if ($r['total'] > count($r['customers'])) $o .= '<p class="text-xs text-slate-500 mb-3" data-testid="ais-more-note">Showing the ' . count($r['customers']) . ' most recent of ' . $r['total'] . ' matching customers - add an email, phone or ID to narrow it down.</p>';
    foreach ($r['customers'] as $i => $c) $o .= ais_render_customer($c, $i, $admin);
    return $o . '</div>';
}

function ais_render_understood(array $r): string {
    $t = $r['terms']; $bits = [];
    foreach ($t['names'] as $n) $bits[] = 'name &ldquo;' . h($n) . '&rdquo;';
    foreach ($t['emails'] as $e) $bits[] = 'email ' . h($e);
    foreach ($t['phones'] as $p) $bits[] = 'phone ' . h($p);
    foreach (array_diff($t['ids'], $t['phones']) as $id) $bits[] = 'ID ' . h($id);
    foreach ($t['last4'] as $l) $bits[] = 'card ending ' . h($l);
    foreach ($t['amounts'] as $a) $bits[] = 'amount ' . h(money((float)$a));
    if ($t['status'] !== '') $bits[] = h(status_label($t['status']));
    if ($t['from'] !== '') $bits[] = h($t['from'] === $t['to'] ? date('M j, Y', strtotime($t['from'])) : date('M j', strtotime($t['from'])) . ' - ' . date('M j, Y', strtotime($t['to'] ?: 'today')));
    if ($t['company']) $bits[] = h($r['companies'][$t['company']] ?? '');
    if (!$bits) return '';
    return '<div class="flex flex-wrap items-center gap-1.5 mb-4 text-xs" data-testid="ais-understood"><span class="font-bold uppercase tracking-wide text-slate-500">' . ($r['ai'] ? '&#10024; AI read it as' : 'Searched for') . '</span>'
        . implode('', array_map(fn($b) => '<span class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">' . $b . '</span>', $bits))
        . '<span class="ml-auto font-semibold text-slate-500" data-testid="ais-total">' . $r['total'] . ' customer' . ($r['total'] === 1 ? '' : 's') . ' found</span></div>';
}

function ais_render_customer(array $c, int $i, bool $admin): string {
    $id = ais_identity($c); $s = ais_stats($c);
    $ini = strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($id['name'])), 0, 2))));
    $o = '<article class="ais-card bg-white rounded-2xl border border-slate-200 p-4 sm:p-5 mb-4" data-testid="ais-customer-' . $i . '">';
    $o .= '<div class="flex flex-wrap items-start gap-3">';
    $o .= '<span class="h-12 w-12 shrink-0 rounded-2xl bg-sky-100 text-sky-700 grid place-items-center text-lg font-extrabold">' . h($ini ?: '?') . '</span>';
    $o .= '<div class="min-w-0 flex-1"><h3 class="text-lg font-extrabold text-slate-800 leading-tight break-words" data-testid="ais-customer-name-' . $i . '">' . h(mb_convert_case($id['name'], MB_CASE_TITLE)) . '</h3>';
    if ($id['aka']) $o .= '<p class="text-xs text-slate-500">Also used: ' . h(implode(', ', array_slice($id['aka'], 0, 3))) . '</p>';
    $o .= '<div class="mt-1.5 flex flex-col gap-0.5 text-sm text-slate-600">';
    foreach ($id['emails'] as $e) $o .= '<a href="mailto:' . h($e) . '" class="break-all hover:text-sky-600" data-testid="ais-email-' . $i . '">&#9993; ' . h($e) . '</a>';
    foreach ($id['phones'] as $ph) $o .= $admin
        ? '<a href="tel:' . h(preg_replace('/[^\d+]/', '', $ph)) . '" class="hover:text-sky-600" data-testid="ais-phone-' . $i . '">&#9742; ' . h(ais_phone_pretty($ph)) . '</a>'
        : '<span data-testid="ais-phone-' . $i . '">&#9742; ' . h(mask_phone($ph)) . '</span>';
    if ($admin && $id['address'] !== '') $o .= '<span class="break-words" data-testid="ais-address-' . $i . '">&#8962; ' . h($id['address']) . '</span>';
    $o .= '</div><div class="mt-2 flex flex-wrap gap-1.5">';
    foreach ($id['companies'] as $co) $o .= '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-700">' . h($co) . '</span>';
    foreach ($id['prefixes'] as $px) $o .= '<span class="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-bold text-sky-700">' . h($px) . '</span>';
    $o .= '</div></div>' . ais_render_open_links($c, $i, $admin) . '</div>';
    $o .= ais_render_stats($s, $i);
    $o .= ais_render_orders($c, $i, $admin) . ais_render_direct($c, $i) . ais_render_sends($c, $i) . ais_render_disputes($c, $i);
    return $o . '</article>';
}

function ais_render_open_links(array $c, int $i, bool $admin): string {
    $o = $c['orders'][0] ?? null;
    if ($o) {
        $url = $admin ? '/admin/company/' . (int)$o['company_id'] . '/customer/' . rawurlencode((string)$o['customer_email'])
            : '/staff/company/' . (int)$o['company_id'] . '/customers?email=' . rawurlencode((string)$o['customer_email']);
        if (trim((string)$o['customer_email']) === '') $url = $admin ? '/admin/customers/' . rawurlencode((string)$o['uid']) : '/staff/company/' . (int)$o['company_id'] . '/transactions?name=' . rawurlencode((string)$o['customer_name']);
    } elseif ($c['direct']) {
        $x = $c['direct'][0]; $url = '/admin/company/' . (int)$x['company_id'] . '/direct/' . rawurlencode((string)$x['uid']);
    } else return '';
    return '<a href="' . h($url) . '" class="order-last w-full justify-center sm:order-none sm:w-auto shrink-0 inline-flex items-center gap-1 rounded-full border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-700 hover:border-sky-300 hover:text-sky-700 transition-colors" data-testid="ais-open-customer-' . $i . '">Open customer page &rarr;</a>';
}

function ais_render_stats(array $s, int $i): string {
    $cell = fn(string $l, string $v, string $tid, string $cls = 'text-slate-800') => '<div class="rounded-xl bg-slate-50 px-3 py-2"><div class="text-[10px] font-bold uppercase tracking-wide text-slate-500">' . $l . '</div><div class="mt-0.5 font-extrabold ' . $cls . ' break-words" data-testid="' . $tid . '">' . $v . '</div></div>';
    return '<div class="mt-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2">'
        . $cell('Paid', $s['paid_n'] . ' &middot; ' . h($s['paid']), 'ais-stat-paid-' . $i, 'text-emerald-700')
        . $cell('Refunded', h($s['refund']), 'ais-stat-refund-' . $i, $s['refund_any'] ? 'text-amber-700' : 'text-slate-800')
        . $cell('Chargebacks', (string)$s['cb'], 'ais-stat-cb-' . $i, $s['cb'] ? 'text-rose-600' : 'text-slate-800')
        . $cell('Failed / pending', $s['fail'] . ' / ' . $s['pend'], 'ais-stat-fail-' . $i)
        . $cell('First seen', h($s['first'] !== '' ? date('M j, Y', strtotime($s['first'])) : '-'), 'ais-stat-first-' . $i)
        . $cell('Last activity', h($s['last'] !== '' ? date('M j, Y', strtotime($s['last'])) : '-'), 'ais-stat-last-' . $i)
        . '</div>';
}

function ais_section(string $title, int $n, string $tid, string $body): string {
    return '<section class="mt-5" data-testid="' . $tid . '"><h4 class="mb-2 text-xs font-extrabold uppercase tracking-wide text-slate-500">' . $title . ' <span class="text-slate-400">(' . $n . ')</span></h4><div class="flex flex-col gap-2">' . $body . '</div></section>';
}

function ais_kv(string $k, string $v): string {
    return $v === '' ? '' : '<span class="whitespace-nowrap"><span class="text-slate-500">' . $k . '</span> <span class="font-mono font-semibold text-slate-700 select-all">' . h($v) . '</span></span>';
}

function ais_render_orders(array $c, int $i, bool $admin): string {
    if (!$c['orders']) return '';
    $pm = prefix_code_map();
    $docLabel = ['invoice' => 'Invoice', 'receipt' => 'Receipt', 'fulfillment' => 'Fulfilment', 'txninfo' => 'Txn info', 'feedback_letter' => 'Feedback', 'feedback' => 'IP report', 'dispute' => 'Dispute shield'];
    $body = '';
    foreach ($c['orders'] as $o) {
        $uid = (string)$o['uid']; $cid = (int)$o['company_id']; $st = (string)$o['status'];
        $hit = isset($c['matched'][$uid]);
        $docs = $c['docs'][$uid] ?? [];
        $body .= '<div class="rounded-xl border ' . ($hit ? 'border-sky-300 ring-2 ring-sky-100' : 'border-slate-200') . ' px-3 py-2.5" data-testid="ais-txn-' . h($uid) . '"' . ($hit ? ' data-match="1"' : '') . '>';
        $body .= '<div class="flex flex-wrap items-center gap-x-3 gap-y-1">';
        $body .= '<span class="text-base font-extrabold text-slate-800">' . h(money((float)$o['amount'], (string)$o['currency'])) . '</span>';
        $body .= '<span class="rounded-full px-2 py-0.5 text-[11px] font-bold ' . status_badge_class($st) . '">' . h(status_label($st)) . '</span>' . order_status_chips($o);
        if ($hit) $body .= '<span class="rounded-full bg-sky-700 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-white" data-testid="ais-match-' . h($uid) . '">Match</span>';
        $body .= order_link_source_badge($o, 'ais-src-' . $uid);
        $body .= '<span class="ml-auto text-xs font-semibold text-slate-500">' . h(ais_when((string)$o['created_at'])) . '</span></div>';
        $body .= '<div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600">';
        $body .= '<span class="font-bold text-slate-700">' . h((string)$o['company_name']) . '</span>' . gateway_badge((string)$o['gateway'], $o);
        $card = card_full_label($o);
        if ($card !== '') $body .= '<span>' . h($card) . '</span>';
        if (!empty($o['pfx']) && isset($pm[(int)$o['pfx']])) $body .= '<span class="font-bold text-sky-700">' . h($pm[(int)$o['pfx']]) . '</span>';
        if (trim((string)$o['link_title']) !== '') $body .= '<span class="truncate max-w-[18rem]" title="' . h((string)$o['link_title']) . '">&#128279; ' . h((string)$o['link_title']) . '</span>';
        $body .= '</div><div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[11px]">'
            . ais_kv('Txn', (string)$o['txn_id']) . ais_kv('Order', $uid) . ais_kv('Invoice', (string)($o['invoice_no'] ?: ($docs['invoice'] ?? ''))) . ais_kv('Receipt', (string)($docs['receipt'] ?? ''))
            . ((float)$o['refunded_amount'] > 0 ? '<span class="font-semibold text-amber-700">Refunded ' . h(money((float)$o['refunded_amount'], (string)$o['currency'])) . ($o['refunded_at'] ? ' · ' . h(date('M j, Y', strtotime((string)$o['refunded_at']))) : '') . '</span>' : '')
            . (trim((string)$o['dispute_reason']) !== '' || trim((string)$o['dispute_id']) !== '' ? '<span class="font-semibold text-rose-600">Chargeback' . (trim((string)$o['dispute_reason']) !== '' ? ': ' . h((string)$o['dispute_reason']) : '') . '</span>' : '')
            . ($st === 'failed' && trim((string)$o['error_message']) !== '' ? '<span class="text-rose-600">' . h(mb_strimwidth((string)$o['error_message'], 0, 120, '…')) . '</span>' : '')
            . '</div>';
        if ($admin) {
            $links = ['<a href="/admin/company/' . $cid . '/txn/' . rawurlencode($uid) . '" class="font-bold text-sky-700 hover:underline" data-testid="ais-txn-open-' . h($uid) . '">Transaction details</a>'];
            foreach ($docLabel as $type => $lab) if (isset($docs[$type])) $links[] = '<a href="/admin/company/' . $cid . '/doc/' . rawurlencode($uid) . '/' . $type . '" target="_blank" rel="noopener" class="font-semibold text-sky-700 hover:underline">' . $lab . '</a>';
            $body .= '<div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs">' . implode('<span class="text-slate-300">&middot;</span>', $links) . '</div>';
        }
        $body .= '</div>';
    }
    return ais_section('Portal payments', count($c['orders']), 'ais-orders-' . $i, $body);
}

function ais_render_direct(array $c, int $i): string {
    if (!$c['direct']) return '';
    $body = '';
    foreach ($c['direct'] as $x) {
        $uid = (string)$x['uid']; $cid = (int)$x['company_id']; $hit = isset($c['matched']['ppd:' . $uid]);
        $body .= '<div class="rounded-xl border ' . ($hit ? 'border-sky-300 ring-2 ring-sky-100' : 'border-slate-200') . ' px-3 py-2.5" data-testid="ais-ppd-' . h($uid) . '">';
        $body .= '<div class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="text-base font-extrabold text-slate-800">' . h(money((float)$x['amount'], (string)$x['currency'])) . '</span>'
            . '<span class="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-bold text-sky-700">PayPal direct &middot; ' . h(status_label((string)($x['status'] ?: 'completed'))) . '</span>'
            . ($hit ? '<span class="rounded-full bg-sky-700 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-white">Match</span>' : '')
            . '<span class="ml-auto text-xs font-semibold text-slate-500">' . h(ais_when((string)($x['paid_at'] ?: $x['created_at']))) . '</span></div>';
        $body .= '<div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[11px]"><span class="font-bold text-slate-700 text-xs">' . h((string)$x['company_name']) . '</span>'
            . (trim((string)$x['subject']) !== '' ? '<span class="text-xs text-slate-600">' . h(mb_strimwidth((string)$x['subject'], 0, 80, '…')) . '</span>' : '')
            . ais_kv('Txn', (string)$x['txn_id']) . ais_kv('Invoice', (string)$x['invoice_no']) . ais_kv('Receipt', (string)$x['receipt_no'])
            . ((float)$x['refunded_amount'] > 0 ? '<span class="font-semibold text-amber-700">Refunded ' . h(money((float)$x['refunded_amount'], (string)$x['currency'])) . '</span>' : '')
            . (trim((string)$x['dispute_state']) !== '' ? '<span class="font-semibold text-rose-600">Dispute: ' . h((string)$x['dispute_state']) . '</span>' : '') . '</div>';
        $body .= '<div class="mt-1.5 text-xs"><a href="/admin/company/' . $cid . '/direct/' . rawurlencode($uid) . '" class="font-bold text-sky-700 hover:underline" data-testid="ais-ppd-open-' . h($uid) . '">Payment details</a></div></div>';
    }
    return ais_section('PayPal direct payments', count($c['direct']), 'ais-direct-' . $i, $body);
}

function ais_render_sends(array $c, int $i): string {
    if (!$c['sends']) return '';
    $body = '';
    foreach ($c['sends'] as $s) {
        $state = (int)$s['paid'] ? ['Paid', 'bg-emerald-100 text-emerald-700'] : (trim((string)$s['bounced_at']) !== '' ? ['Bounced', 'bg-rose-100 text-rose-700'] : ((int)$s['open_count'] > 0 || (int)$s['view_count'] > 0 ? ['Opened', 'bg-sky-100 text-sky-700'] : ['Not opened yet', 'bg-slate-100 text-slate-600']));
        $body .= '<div class="rounded-xl border border-slate-200 px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs" data-testid="ais-send-' . h((string)$s['uid']) . '">'
            . '<span class="font-bold text-slate-800">' . h((string)($s['title'] ?: 'Payment link')) . '</span><span class="font-extrabold text-slate-800">' . ((int)$s['open_amount'] ? 'Open amount' : h(money((float)$s['amount'], (string)$s['currency']))) . '</span>'
            . '<span class="rounded-full px-2 py-0.5 text-[11px] font-bold ' . $state[1] . '">' . $state[0] . '</span>'
            . '<span class="text-slate-500">' . (link_send_is_outside($s) ? 'Shared outside the portal' : 'Emailed from the portal') . ' &middot; ' . h((string)$s['company_name']) . '</span>'
            . '<span class="ml-auto font-semibold text-slate-500">' . h(ais_when((string)($s['emailed_at'] ?: $s['created_at']))) . '</span></div>';
    }
    return ais_section('Payment links sent', count($c['sends']), 'ais-sends-' . $i, $body);
}

function ais_render_disputes(array $c, int $i): string {
    if (!$c['disputes']) return '';
    $body = '';
    foreach ($c['disputes'] as $d) {
        $body .= '<div class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs" data-testid="ais-dispute-' . (int)$d['id'] . '">'
            . '<span class="font-extrabold text-rose-700">' . h(money((float)$d['amount'], (string)($d['currency'] ?: 'USD'))) . '</span>'
            . '<span class="font-semibold text-rose-700">' . h(trim(ucfirst(strtolower(str_replace('_', ' ', (string)$d['status']))) . ' · ' . str_replace('_', ' ', (string)$d['reason']), ' ·')) . '</span>'
            . ais_kv('Case', (string)$d['dispute_id'])
            . (trim((string)$d['outcome']) !== '' ? '<span class="text-slate-600">Outcome: ' . h(str_replace('_', ' ', (string)$d['outcome'])) . '</span>' : '')
            . (trim((string)$d['due']) !== '' ? '<span class="text-slate-600">Reply by ' . h(date('M j, Y', strtotime((string)$d['due']))) . '</span>' : '')
            . '<span class="ml-auto font-semibold text-slate-500">' . h(ais_when((string)$d['opened_at'])) . '</span></div>';
    }
    return ais_section('Chargebacks &amp; disputes', count($c['disputes']), 'ais-disputes-' . $i, $body);
}

/* Example questions built from the latest sale the user can see (so "Try it" always finds someone). */
function ais_examples(?array $staff): array {
    $sc = ais_scope($staff); $p = [];
    $st = db()->prepare('SELECT o.customer_name, o.customer_phone, o.invoice_no, o.txn_id FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE '
        . ais_order_scope($sc, $p) . " AND o.status='paid' ORDER BY o.created_at DESC LIMIT 1");
    $st->execute($p);
    $o = $st->fetch() ?: [];
    $ex = [];
    $nm = trim(preg_replace('/\s+/', ' ', (string)($o['customer_name'] ?? '')));
    $w = array_values(array_filter(explode(' ', $nm), fn($x) => mb_strlen(trim($x, '.')) > 1));
    if ($w) { $who = mb_convert_case(count($w) > 1 ? $w[0] . ' ' . end($w) : $w[0], MB_CASE_TITLE); $ex[] = 'Find ' . $who . (str_ends_with(strtolower($who), 's') ? '\'' : '\'s') . ' payments'; }
    if (!empty($o['invoice_no'])) $ex[] = 'Who paid ' . $o['invoice_no'] . '?';
    $d = preg_replace('/\D+/', '', (string)($o['customer_phone'] ?? ''));
    if (strlen($d) >= 10) $ex[] = 'Look up ' . substr($d, -10, 3) . ' ' . substr($d, -7, 3) . ' ' . substr($d, -4);
    if (!empty($o['txn_id'])) $ex[] = 'Transaction ' . $o['txn_id'];
    $ex[] = 'Failed payments this month';
    if (count($ex) < 3) array_unshift($ex, 'Find payments by jane@example.com', 'Who paid invoice INV-000123?');
    return $ex;
}

/* The "Ask ... AI · Try it" bar; the search window + script go to the page footer. */
function ais_bar_html(?array $staff): string {
    $ex = ais_examples($staff);
    $brand = h(brand_name()) . ' AI';
    $GLOBALS['pl_foot_extra'] = ($GLOBALS['pl_foot_extra'] ?? '') . ais_modal_html($staff, $ex, $brand);
    return '<button type="button" data-ais-open data-testid="ais-open-btn" aria-haspopup="dialog" class="ais-pill group inline-flex max-w-full items-center gap-3 rounded-full border border-slate-200 bg-white py-1.5 pl-1.5 pr-1.5 text-left transition-transform duration-200 hover:-translate-y-0.5">'
        . '<span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-sky-100"><img src="/assets/mascots/ai.webp" alt="" class="h-10 w-10 object-contain transition-transform duration-300 group-hover:-rotate-6 group-hover:scale-110"></span>'
        . '<span class="min-w-0 leading-tight"><span class="block text-sm font-extrabold text-slate-800">Ask <span class="text-sky-600">' . $brand . '</span></span>'
        . '<span class="block truncate text-xs italic text-slate-500 transition-opacity duration-300" data-ais-hint data-testid="ais-hint">&ldquo;' . h($ex[0]) . '&rdquo;</span></span>'
        . '<span class="ml-1 inline-flex shrink-0 items-center gap-1 rounded-full bg-sky-500 px-4 py-2 text-sm font-bold text-white transition-colors group-hover:bg-sky-600">Try it <span aria-hidden="true" class="transition-transform group-hover:translate-x-0.5">&rarr;</span></span>'
        . '</button>';
}

function ais_modal_html(?array $staff, array $ex, string $brand): string {
    $ep = $staff ? '/staff/ai-search' : '/admin/ai-search';
    $chips = '';
    foreach ($ex as $i => $e) $chips .= '<button type="button" data-ais-example="' . h($e) . '" data-testid="ais-example-' . $i . '" class="shrink-0 whitespace-nowrap rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-semibold text-slate-600 hover:border-sky-300 hover:text-sky-700 transition-colors">' . h($e) . '</button>';
    $empty = '<div class="py-10 text-center" data-testid="ais-empty"><img src="/assets/mascots/ai.webp" alt="" class="mx-auto h-24 w-auto pl-bob"><p class="mt-3 font-bold text-slate-800">Type anything about a customer</p>'
        . '<p class="mx-auto mt-1 max-w-md text-sm text-slate-500">Name, email, phone, card ending, transaction ID, order ID, invoice or receipt number - or a plain question like &ldquo;refunds last month&rdquo;.</p></div>';
    $load = '<div class="py-6" data-testid="ais-loading"><div class="mb-4 flex items-center justify-center gap-3"><img src="/assets/mascots/ai.webp" alt="" class="h-12 w-auto pl-bob"><span class="text-sm font-bold text-slate-600">Looking through payments, invoices and links<span class="ais-dots"></span></span></div>'
        . str_repeat('<div class="mb-3 h-28 animate-pulse rounded-2xl bg-slate-100"></div>', 2) . '</div>';
    $err = '<div class="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-center text-sm font-semibold text-rose-700" data-testid="ais-error">Search did not finish. Please try again.</div>';
    $cfg = json_encode(['ep' => $ep, 'csrf' => csrf_token(), 'ex' => $ex, 'empty' => $empty, 'load' => $load, 'err' => $err], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return '<style>.ais-pill{box-shadow:0 14px 34px -16px rgba(14,165,233,.6),0 2px 6px rgba(15,23,42,.06)}html.dark .ais-pill{box-shadow:0 14px 34px -16px rgba(56,189,248,.55),0 0 0 1px rgba(148,170,220,.08)}'
        . '#ais-q:focus{box-shadow:none!important;outline:none}html.dark #ais-modal .ais-backdrop{background:rgba(5,10,24,.72)}'
        . '.ais-dots::after{content:"";display:inline-block;width:1.2em;text-align:left;animation:aisDots 1.2s steps(4) infinite}@keyframes aisDots{0%{content:""}25%{content:"."}50%{content:".."}75%{content:"..."}}</style>'
        . '<div id="ais-modal" class="fixed inset-0 z-[80] hidden" role="dialog" aria-modal="true" aria-labelledby="ais-title" data-testid="ais-modal">'
        . '<div class="ais-backdrop absolute inset-0 bg-slate-900/60 backdrop-blur-sm" data-ais-close></div>'
        . '<div class="relative flex h-full w-full flex-col overflow-hidden bg-white shadow-2xl sm:mx-auto sm:mt-[5vh] sm:h-auto sm:max-h-[90vh] sm:max-w-5xl sm:rounded-3xl">'
        . '<div class="flex items-center gap-3 border-b border-slate-100 px-4 py-3 sm:px-6 sm:py-4"><img src="/assets/mascots/ai.webp" alt="" class="h-12 w-12 object-contain">'
        . '<div class="min-w-0 flex-1"><h2 id="ais-title" class="text-lg font-extrabold text-slate-800">Ask <span class="text-sky-600">' . $brand . '</span></h2>'
        . '<p class="text-xs text-slate-500">' . ($staff ? 'Searches the customers of your own prefix.' : 'Searches every company, customer, payment and document.') . ' <span class="hidden sm:inline">Shortcut: Ctrl + K</span></p></div>'
        . '<button type="button" data-ais-close data-testid="ais-close-btn" aria-label="Close" class="grid h-9 w-9 place-items-center rounded-full text-2xl leading-none text-slate-500 hover:bg-slate-100 hover:text-slate-800 transition-colors">&times;</button></div>'
        . '<form id="ais-form" class="px-4 pt-4 sm:px-6" data-testid="ais-form" autocomplete="off">'
        . '<div class="flex items-center gap-2 rounded-2xl border-2 border-slate-200 bg-white py-1.5 pl-3 pr-1.5 transition-colors focus-within:border-sky-400">'
        . '<svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0 text-sky-500" fill="currentColor" aria-hidden="true"><path d="M12 2l1.8 5.6L19.5 9l-5.7 1.6L12 16l-1.8-5.4L4.5 9l5.7-1.4z"/><path d="M19 14l.9 2.6 2.6.9-2.6.9L19 21l-.9-2.6-2.6-.9 2.6-.9z"/></svg>'
        . '<input id="ais-q" name="q" type="text" maxlength="300" enterkeyhint="search" placeholder="Ask anything - e.g. ' . h($ex[1] ?? $ex[0]) . '" class="min-w-0 flex-1 border-0 bg-transparent py-2 text-base text-slate-800 outline-none" data-testid="ais-input">'
        . '<button type="submit" class="rounded-xl bg-sky-500 px-4 py-2 text-sm font-bold text-white hover:bg-sky-600 transition-colors" data-testid="ais-submit-btn">Search</button></div>'
        . '<div class="-mx-4 mt-2.5 flex gap-1.5 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0" data-testid="ais-examples">' . $chips . '</div></form>'
        . '<div id="ais-results" class="min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-6" aria-live="polite" data-testid="ais-results">' . $empty . '</div>'
        . '</div></div>'
        . '<script>(function(){var C=' . $cfg . ',m=document.getElementById("ais-modal");if(!m)return;var f=document.getElementById("ais-form"),q=document.getElementById("ais-q"),out=document.getElementById("ais-results"),ctl=null,seq=0;'
        . 'function open(v){m.classList.remove("hidden");window.plCustOpen=true;document.documentElement.classList.add("overflow-hidden");setTimeout(function(){q.focus();q.select();},40);if(v){q.value=v;run();}}'
        . 'function close(){m.classList.add("hidden");window.plCustOpen=false;document.documentElement.classList.remove("overflow-hidden");if(ctl)ctl.abort();}'
        . 'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-ais-open]");if(b){e.preventDefault();open(b.getAttribute("data-ais-q")||"");}});'
        . 'm.addEventListener("click",function(e){if(e.target.closest("[data-ais-close]")){close();return;}var c=e.target.closest("[data-ais-example]");if(c){q.value=c.getAttribute("data-ais-example");run();}});'
        . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!m.classList.contains("hidden"))close();if((e.ctrlKey||e.metaKey)&&(e.key==="k"||e.key==="K")){e.preventDefault();open("");}});'
        . 'f.addEventListener("submit",function(e){e.preventDefault();run();});'
        . 'function run(){var v=q.value.trim();if(!v){q.focus();return;}if(ctl)ctl.abort();ctl=window.AbortController?new AbortController():null;var my=++seq;out.innerHTML=C.load;out.scrollTop=0;'
        . 'fetch(C.ep,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded","X-Requested-With":"fetch"},body:"_csrf="+encodeURIComponent(C.csrf)+"&q="+encodeURIComponent(v),signal:ctl?ctl.signal:undefined})'
        . '.then(function(r){if(!r.ok)throw new Error("HTTP "+r.status);return r.json();}).then(function(d){if(my===seq)out.innerHTML=d.html||C.empty;}).catch(function(err){if(err&&err.name==="AbortError")return;if(my===seq)out.innerHTML=C.err;});}'
        . 'var h=document.querySelector("[data-ais-hint]"),i=0;if(h&&C.ex.length>1)setInterval(function(){i=(i+1)%C.ex.length;h.style.opacity="0";setTimeout(function(){h.textContent="\u201C"+C.ex[i]+"\u201D";h.style.opacity="1";},300);},3800);'
        . '})();</script>';
}
