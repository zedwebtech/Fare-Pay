<?php
declare(strict_types=1);

/* Daily per-company sales reports + full customer-copy emails to the admin
 * mailbox (the address configured in SMTP Settings). Keeps a permanent email
 * trail of every customer and every day's settlement so nothing is ever lost. */

/* Where admin copies / reports are delivered: the "SEND COPIES TO" address if
 * set, otherwise the SMTP account itself. Returns [] when none is available. */
function admin_notify_recipients(): array {
    $out = [];
    $bcc = trim((string)global_get('admin_bcc_email', ''));
    if ($bcc !== '' && filter_var($bcc, FILTER_VALIDATE_EMAIL)) $out[$bcc] = 1;
    $copy = admin_copy_email();
    if ($copy !== '') $out[$copy] = 1;
    return array_keys($out);
}

/* Normalise any gateway card-brand string into one of the report buckets. */
function report_brand_bucket(?string $brand): string {
    $b = strtolower(trim((string)$brand));
    if ($b === '') return 'Other';
    if (str_contains($b, 'amex') || str_contains($b, 'american')) return 'American Express';
    if (str_contains($b, 'visa')) return 'Visa';
    if (str_contains($b, 'master') || $b === 'mc') return 'Master Card';
    if (str_contains($b, 'disc')) return 'Discover';
    return 'Other';
}

/* Compute one company's settlement figures for a single day (UTC, YYYY-MM-DD). */
function company_report_stats(int $cid, string $day): array {
    $brands = ['American Express', 'Visa', 'Master Card', 'Discover', 'PayPal', 'Other'];
    $z = ['charge_n' => 0, 'charge_sum' => 0.0, 'refund_n' => 0, 'refund_sum' => 0.0];
    $by = [];
    foreach ($brands as $b) $by[$b] = $z;
    $tot = $z;

    // A PayPal order goes in its own bucket; card-gateway orders bucket by brand.
    $bucket_of = function (array $r): string {
        if (strtolower(trim((string)($r['gateway'] ?? ''))) === 'paypal') return 'PayPal';
        return report_brand_bucket($r['card_brand'] ?? '');
    };

    // Charges: successfully charged orders created that day (incl. later-refunded ones).
    $cs = db()->prepare("SELECT amount*COALESCE(fx_usd,1) AS amount, card_brand, gateway FROM orders WHERE company_id=? AND status IN ('paid','refunded') AND substr(created_at,1,10)=?");
    $cs->execute([$cid, $day]);
    foreach ($cs->fetchAll() as $r) {
        $bucket = $bucket_of($r);
        $amt = (float)$r['amount'];
        $by[$bucket]['charge_n']++; $by[$bucket]['charge_sum'] += $amt;
        $tot['charge_n']++; $tot['charge_sum'] += $amt;
    }
    // Refunds: orders refunded that day.
    $rs = db()->prepare("SELECT (COALESCE(refunded_amount,0)+0)*COALESCE(fx_usd,1) AS refunded_amount, card_brand, gateway FROM orders WHERE company_id=? AND CAST(refunded_amount AS REAL)>0 AND substr(COALESCE(refunded_at,''),1,10)=?");
    $rs->execute([$cid, $day]);
    foreach ($rs->fetchAll() as $r) {
        $bucket = $bucket_of($r);
        $amt = (float)$r['refunded_amount'];
        $by[$bucket]['refund_n']++; $by[$bucket]['refund_sum'] += $amt;
        $tot['refund_n']++; $tot['refund_sum'] += $amt;
    }
    return ['totals' => $tot, 'by_brand' => $by, 'settled' => $tot['charge_sum'] - $tot['refund_sum']];
}

/* Screenshot-style plain settlement report email. */
function company_daily_report_html(array $company, array $st, string $day): string {
    $cur = 'USD';
    $tot = $st['totals'];
    $line = fn(string $l) => '<div style="margin:0">' . $l . '</div>';
    $dash = '<span style="letter-spacing:-1px">' . str_repeat('&#9552;', 3) . '</span>';
    $o = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#111;line-height:1.7;max-width:640px">';
    $o .= $line('A total of <b>' . money($st['settled'], $cur) . '</b> has been settled for your account ' . h($company['name']) . '.');
    $o .= '<div style="height:14px"></div>';
    $o .= $line('Report date: <b>' . h(date('F j, Y', strtotime($day))) . '</b>');
    $o .= '<div style="height:8px"></div>';
    $o .= $line('Total No. of Charges: ' . (int)$tot['charge_n']);
    $o .= $line('Total Charges: ' . money((float)$tot['charge_sum'], $cur));
    $o .= '<div style="height:8px"></div>';
    $o .= $line('Total No. of Refunds: ' . (int)$tot['refund_n']);
    $o .= $line('Total Refunds: ' . money((float)$tot['refund_sum'], $cur));
    $o .= '<div style="height:14px"></div>';
    $o .= $line('Listed below are the totals broken down by payment types:');
    $o .= '<div style="height:10px"></div>';
    foreach (['American Express', 'Visa', 'Master Card', 'Discover', 'PayPal'] as $b) {
        $d = $st['by_brand'][$b];
        $o .= $line($dash . ' ' . h($b) . ' ' . $dash);
        $o .= $line('No. of Charges: ' . (int)$d['charge_n']);
        $o .= $line('Total Charges: ' . money((float)$d['charge_sum'], $cur));
        $o .= '<div style="height:6px"></div>';
        $o .= $line('No. of Refunds: ' . (int)$d['refund_n']);
        $o .= $line('Total Refunds: ' . money((float)$d['refund_sum'], $cur));
        $o .= '<div style="height:12px"></div>';
    }
    // Show "Other" only when it actually has activity.
    $ot = $st['by_brand']['Other'];
    if ($ot['charge_n'] > 0 || $ot['refund_n'] > 0) {
        $o .= $line($dash . ' Other ' . $dash);
        $o .= $line('No. of Charges: ' . (int)$ot['charge_n']);
        $o .= $line('Total Charges: ' . money((float)$ot['charge_sum'], $cur));
        $o .= '<div style="height:6px"></div>';
        $o .= $line('No. of Refunds: ' . (int)$ot['refund_n']);
        $o .= $line('Total Refunds: ' . money((float)$ot['refund_sum'], $cur));
        $o .= '<div style="height:12px"></div>';
    }
    $o .= $line('You can retrieve additional information about the transactions by logging into your Merchant Control Panel.');
    $o .= '</div>';
    return brand_email($company, $o, ['kicker' => 'Daily sales report', 'title' => date('F j, Y', strtotime($day)), 'hero' => h(money($st['settled'], $cur)), 'heroLabel' => 'Settled today',
        'preheader' => 'Daily sales report - ' . $company['name'] . ' - ' . money($st['settled'], $cur) . ' settled']);
}

/* Build + enqueue one company's daily report. Idempotent per (company, day)
 * unless $force. Sends to the company email (if set) and the admin mailbox. */
function send_company_daily_report(int $cid, string $day, bool $force = false): array {
    $company = company_by_id($cid);
    if (!$company) return ['ok' => false, 'error' => 'company not found'];
    $flag = 'report_sent_' . $cid . '_' . $day;
    if (!$force && (string)global_get($flag, '') === '1') return ['ok' => true, 'error' => 'already sent'];

    $st = company_report_stats($cid, $day);
    $html = company_daily_report_html($company, $st, $day);
    $subject = 'Daily Sales Report - ' . $company['name'] . ' - ' . date('M j, Y', strtotime($day));

    $recips = [];
    $coEmail = trim((string)($company['email'] ?? ''));
    if ($coEmail !== '' && filter_var($coEmail, FILTER_VALIDATE_EMAIL)) $recips[$coEmail] = (string)$company['name'];
    foreach (admin_notify_recipients() as $a) { if (!isset($recips[$a])) $recips[$a] = '' . brand_name() . ' Admin'; }
    if (!$recips) return ['ok' => false, 'error' => 'no recipient email configured'];

    foreach ($recips as $email => $name) {
        mailer_enqueue($email, $name, $subject, $html, [], '', 'report-co' . $cid . '-' . $day);
    }
    global_set($flag, '1');
    mail_queue_drain_incremental();
    return ['ok' => true, 'error' => '', 'recipients' => array_keys($recips)];
}

/* Cron entry: send yesterday's report for every enabled company, once. */
function daily_reports_run(?string $day = null): array {
    $day = $day ?: gmdate('Y-m-d', time() - 86400); // yesterday (UTC)
    $sent = 0;
    foreach (db()->query('SELECT id FROM companies WHERE enabled=1')->fetchAll() as $c) {
        $r = send_company_daily_report((int)$c['id'], $day, false);
        if (!empty($r['ok']) && ($r['error'] ?? '') === '') $sent++;
    }
    return ['reports_day' => $day, 'reports_sent' => $sent];
}

/* -------- Monthly statement (1st of each month): sales, chargebacks, refunds, net per company -------- */

/* Who receives the monthly statement: the dedicated setting, else the admin copy address(es). */
function statement_recipients(): array {
    $raw = trim((string)global_get('statement_email_to', ''));
    $out = [];
    foreach (preg_split('/[,;\s]+/', $raw) as $e) { $e = trim($e); if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $out[] = $e; }
    if (!$out) $out = admin_notify_recipients();
    return array_values(array_unique($out));
}

/* Figures for one month (YYYY-MM): totals + one row per company, net = sales - chargebacks - refunds. */
function monthly_statement_stats(string $ym): array {
    $sel = sql_sale_sum('o', $ym)." sales, ".sql_cb_sum('o', $ym)." cb, ".sql_refund_sum('o', $ym)." rf, ".sql_net('o', $ym)." net,
        SUM(CASE WHEN ".sql_sale('o')." AND ".sql_sale_month('o')."='$ym' THEN 1 ELSE 0 END) sales_n,
        SUM(CASE WHEN ".sql_cb('o')." AND ".sql_cb_month('o')."='$ym' THEN 1 ELSE 0 END) cb_n,
        SUM(CASE WHEN ".sql_refund('o')." AND ".sql_refund_month('o')."='$ym' THEN 1 ELSE 0 END) rf_n";
    $tot = db()->query("SELECT $sel FROM orders o")->fetch() ?: [];
    $rows = db()->query("SELECT c.id, c.name, $sel FROM companies c LEFT JOIN orders o ON o.company_id=c.id GROUP BY c.id, c.name ORDER BY net DESC, c.name")->fetchAll();
    $prev = date('Y-m', strtotime($ym.'-01 -1 month'));
    $prevNet = (float)db()->query("SELECT ".sql_net('o', $prev)." FROM orders o")->fetchColumn();
    $num = fn(array $r) => ['sales' => (float)($r['sales'] ?? 0), 'cb' => (float)($r['cb'] ?? 0), 'rf' => (float)($r['rf'] ?? 0), 'net' => (float)($r['net'] ?? 0),
        'sales_n' => (int)($r['sales_n'] ?? 0), 'cb_n' => (int)($r['cb_n'] ?? 0), 'rf_n' => (int)($r['rf_n'] ?? 0)];
    $companies = [];
    foreach ($rows as $r) {
        $x = $num($r);
        if ($x['sales_n'] === 0 && $x['cb_n'] === 0 && $x['rf_n'] === 0) continue; // no activity that month
        $companies[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']] + $x;
    }
    return ['ym' => $ym, 'totals' => $num($tot), 'companies' => $companies, 'prev_ym' => $prev, 'prev_net' => $prevNet];
}

/* One-page HTML statement (email-safe inline styles). */
function monthly_statement_html(array $st): string {
    $ym = $st['ym']; $t = $st['totals'];
    $label = date('F Y', strtotime($ym.'-01'));
    $m = fn(float $v) => money($v);
    $neg = fn(float $v) => $v < -0.004;
    $delta = $t['net'] - $st['prev_net'];
    $deltaTxt = ($delta >= 0 ? '+' : '-').$m(abs($delta)).' vs '.date('M', strtotime($st['prev_ym'].'-01')).' ('.$m($st['prev_net']).')';
    $tile = fn(string $lab, string $val, string $sub, string $col) => '<td style="padding:0 6px 0 0;width:33%"><div style="border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;background:#fff"><div style="font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#475569;font-weight:700">'.$lab.'</div><div style="font-size:18px;font-weight:800;color:'.$col.';margin-top:4px">'.h($val).'</div><div style="font-size:11px;color:#64748b;margin-top:2px">'.h($sub).'</div></div></td>';
    $o = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#0f172a;max-width:680px;margin:0 auto;background:#f8fafc;padding:20px;border-radius:16px">';
    $o .= '<div style="margin:0 0 14px">' . brand_wordmark_email(42) . '</div>';
    $o .= '<div style="background:#0f172a;color:#fff;border-radius:14px;padding:22px 24px">';
    $o .= '<div style="font-size:11px;letter-spacing:.14em;text-transform:uppercase;color:#a5b4fc;font-weight:700">' . brand_name() . ' &middot; Monthly statement</div>';
    $o .= '<div style="font-size:22px;font-weight:800;margin-top:4px">'.h($label).'</div>';
    $o .= '<div style="font-size:11px;color:#cbd5e1;margin-top:10px;letter-spacing:.08em;text-transform:uppercase">Net revenue</div>';
    $o .= '<div style="font-size:34px;font-weight:900;color:'.($neg($t['net']) ? '#fca5a5' : '#86efac').';line-height:1.1">'.h($m($t['net'])).'</div>';
    $o .= '<div style="font-size:12px;color:#cbd5e1;margin-top:6px">'.h($deltaTxt).'</div>';
    $o .= '</div>';
    $o .= '<table style="width:100%;border-collapse:separate;border-spacing:0;margin:14px 0 6px"><tr>';
    $o .= $tile('Sales', $m($t['sales']), $t['sales_n'].' payment'.($t['sales_n'] === 1 ? '' : 's').' captured', '#059669');
    $o .= $tile('Chargebacks', ($t['cb'] > 0.004 ? '-' : '').$m($t['cb']), $t['cb_n'].' opened in '.date('M', strtotime($ym.'-01')), $t['cb'] > 0.004 ? '#e11d48' : '#94a3b8');
    $o .= $tile('Refunds', ($t['rf'] > 0.004 ? '-' : '').$m($t['rf']), $t['rf_n'].' issued in '.date('M', strtotime($ym.'-01')), $t['rf'] > 0.004 ? '#d97706' : '#94a3b8');
    $o .= '</tr></table>';
    $o .= '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-top:10px">';
    $o .= '<table style="width:100%;border-collapse:collapse;font-size:13px">';
    $o .= '<tr style="background:#f1f5f9"><th style="text-align:left;padding:9px 12px;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#64748b">Company</th><th style="text-align:right;padding:9px 12px;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#64748b">Sales</th><th style="text-align:right;padding:9px 12px;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#64748b">Chargebacks</th><th style="text-align:right;padding:9px 12px;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#64748b">Refunds</th><th style="text-align:right;padding:9px 12px;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:#64748b">Net</th></tr>';
    if (!$st['companies']) $o .= '<tr><td colspan="5" style="padding:14px 12px;color:#475569;text-align:center">No sales, chargebacks or refunds this month.</td></tr>';
    foreach ($st['companies'] as $c) {
        $o .= '<tr><td style="padding:9px 12px;border-top:1px solid #f1f5f9;font-weight:700">'.h($c['name']).'<div style="font-size:11px;color:#475569;font-weight:400">'.$c['sales_n'].' sale'.($c['sales_n'] === 1 ? '' : 's').'</div></td>';
        $o .= '<td style="padding:9px 12px;border-top:1px solid #f1f5f9;text-align:right;color:#059669">'.h($m($c['sales'])).'</td>';
        $o .= '<td style="padding:9px 12px;border-top:1px solid #f1f5f9;text-align:right;color:'.($c['cb'] > 0.004 ? '#e11d48' : '#cbd5e1').'">'.($c['cb'] > 0.004 ? '-'.h($m($c['cb'])).'<div style="font-size:11px;color:#475569">'.$c['cb_n'].'</div>' : '&mdash;').'</td>';
        $o .= '<td style="padding:9px 12px;border-top:1px solid #f1f5f9;text-align:right;color:'.($c['rf'] > 0.004 ? '#d97706' : '#cbd5e1').'">'.($c['rf'] > 0.004 ? '-'.h($m($c['rf'])).'<div style="font-size:11px;color:#475569">'.$c['rf_n'].'</div>' : '&mdash;').'</td>';
        $o .= '<td style="padding:9px 12px;border-top:1px solid #f1f5f9;text-align:right;font-weight:800;color:'.($neg($c['net']) ? '#e11d48' : '#0f172a').'">'.h($m($c['net'])).'</td></tr>';
    }
    $o .= '<tr style="background:#f8fafc"><td style="padding:10px 12px;border-top:2px solid #e2e8f0;font-weight:800">Total</td>';
    $o .= '<td style="padding:10px 12px;border-top:2px solid #e2e8f0;text-align:right;font-weight:700;color:#059669">'.h($m($t['sales'])).'</td>';
    $o .= '<td style="padding:10px 12px;border-top:2px solid #e2e8f0;text-align:right;font-weight:700;color:#e11d48">'.($t['cb'] > 0.004 ? '-'.h($m($t['cb'])) : '&mdash;').'</td>';
    $o .= '<td style="padding:10px 12px;border-top:2px solid #e2e8f0;text-align:right;font-weight:700;color:#d97706">'.($t['rf'] > 0.004 ? '-'.h($m($t['rf'])) : '&mdash;').'</td>';
    $o .= '<td style="padding:10px 12px;border-top:2px solid #e2e8f0;text-align:right;font-weight:900;color:'.($neg($t['net']) ? '#e11d48' : '#0f172a').'">'.h($m($t['net'])).'</td></tr>';
    $o .= '</table></div>';
    $o .= '<p style="font-size:11px;color:#64748b;line-height:1.6;margin:14px 2px 0">Sales count in the month they were paid. A chargeback is deducted in the month it was opened (unless won); a refund in the month it was issued - so a month can be negative. '
        . '<a href="'.h(base_url().'/admin').'" style="color:#4f46e5;font-weight:700">Open dashboard &rarr;</a></p>';
    $o .= '</div>';
    return $o;
}

/* Build + send the statement for one month (default: the month that just ended). Idempotent per
 * month unless $force. Returns ['ok','month','recipients','error']. */
function monthly_statement_send(?string $ym = null, bool $force = false): array {
    $ym = $ym ?: gmdate('Y-m', strtotime('first day of last month'));
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) return ['ok' => false, 'month' => $ym, 'recipients' => [], 'error' => 'bad month'];
    $flag = 'statement_sent_'.$ym;
    if (!$force && (string)global_get($flag, '') === '1') return ['ok' => true, 'month' => $ym, 'recipients' => [], 'error' => 'already sent'];
    if (!smtp_configured()) return ['ok' => false, 'month' => $ym, 'recipients' => [], 'error' => 'SMTP is not configured'];
    $recips = statement_recipients();
    if (!$recips) return ['ok' => false, 'month' => $ym, 'recipients' => [], 'error' => 'no recipient email configured'];
    $st = monthly_statement_stats($ym);
    $html = monthly_statement_html($st);
    $subject = 'Monthly Statement - '.date('F Y', strtotime($ym.'-01')).' - Net '.money($st['totals']['net']);
    foreach ($recips as $to) mailer_enqueue($to, '' . brand_name() . ' Admin', $subject, $html, [], '', 'statement-'.$ym);
    global_set($flag, '1');
    $rep = mail_queue_process();
    return ['ok' => true, 'month' => $ym, 'recipients' => $recips, 'error' => '', 'queue' => $rep];
}
function admin_customer_copy_html(array $company, array $order, array $link, string $invNo = '', string $rcpNo = ''): string {
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $ip = trim((string)($meta['ip'] ?? ''));
    $signed = trim((string)($order['feedback_signature'] ?? '')) !== '';
    $card = card_full_label($order);
    $bill = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $phone = trim((string)($order['customer_phone'] ?? '')) ?: trim((string)($bill['phone'] ?? ''));
    $home = trim(trim(($bill['address1'] ?? '') . ' ' . ($bill['address2'] ?? '')) . ', ' . trim(($bill['city'] ?? '') . ' ' . ($bill['state'] ?? '') . ' ' . ($bill['zip'] ?? '') . ' ' . ($bill['country'] ?? '')), ', ');
    $rows = [
        'Company' => (string)$company['name'],
        'Prefix' => order_prefix_code($order) ?: '-',
        'Customer' => (string)($order['customer_name'] ?: '-'),
        'Email' => (string)($order['customer_email'] ?: '-'),
        'Phone' => $phone !== '' ? $phone : '-',
        'Home address' => $home !== '' ? $home : '-',
        'Amount' => money((float)$order['amount'], $order['currency']),
        'Gateway' => strtoupper((string)$order['gateway']),
        'Card' => $card !== '' ? $card : '-',
        'Transaction' => (string)($order['txn_id'] ?: '-'),
        'Invoice No.' => $invNo ?: (string)($order['invoice_no'] ?? '-'),
        'Receipt No.' => $rcpNo ?: '-',
        'Status' => ucfirst((string)$order['status']),
        'Authorization signed' => $signed ? 'Yes' : 'No',
        'Customer IP' => $ip !== '' ? $ip : '-',
        'Date' => date('F j, Y g:i A', strtotime((string)$order['created_at'])) . ' UTC',
    ];
    $o = brand_email_rows($company, array_map('h', $rows));
    if ($signed) $o .= brand_email_heading($company, 'Adopted signature') . brand_email_signature($company, (string)$order['feedback_signature']);
    return brand_email($company, $o . '<p style="margin:14px 0 0;font-size:12.5px;color:#64748b">A permanent copy of this customer and all generated documents (receipt, invoice, dispute shield, IP report and feedback) is attached for your records.</p>',
        ['kicker' => 'Customer record', 'title' => (string)($order['customer_name'] ?: 'Customer'), 'hero' => h(money((float)$order['amount'], $order['currency'])), 'heroLabel' => 'Amount paid',
         'preheader' => 'Customer record - ' . $company['name'] . ' - ' . ($order['customer_name'] ?: 'customer')]);
}

/* Email the admin mailbox the full customer record + every document, once we
 * have them. Safe to call multiple times; attaches whatever exists. */
function send_admin_customer_copy(array $company, array $order, array $link, string $invNo = '', string $rcpNo = ''): void {
    $recips = admin_notify_recipients();
    if (!$recips) return;
    $atts = order_doc_attachments($company, $order, $link, $invNo, $rcpNo);
    $html = admin_customer_copy_html($company, $order, $link, $invNo, $rcpNo);
    $subject = order_thread_subject($company, $order);
    foreach ($recips as $email) {
        mailer_enqueue($email, '' . brand_name() . ' Admin', $subject, $html, $atts, '', 'order-' . (string)$order['uid']);
    }
}
