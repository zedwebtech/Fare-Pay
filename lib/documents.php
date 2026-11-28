<?php
declare(strict_types=1);

use Dompdf\Dompdf;
use Dompdf\Options;

/* dompdf (and its heavy thecodingmachine/safe autoload set) is only loaded when a
 * PDF is actually rendered - never on normal page loads - to keep requests fast. */
function dompdf_boot(): void {
    static $loaded = false;
    if ($loaded) return;
    require_once APP_ROOT . '/vendor/autoload.php';
    $loaded = true;
}

/* One shared subject for every admin/company email of a single order so mail
 * clients (incl. Gmail, which weighs subject similarity) collapse them into one
 * thread. The specific document type is shown in each email's body. */
function order_thread_subject(array $company, array $order): string {
    $ref = trim((string)($order['invoice_no'] ?? '')) ?: (string)($order['uid'] ?? '');
    $cust = trim((string)($order['customer_name'] ?? '')) ?: 'Customer';
    $amt = money((float)($order['amount'] ?? 0), (string)($order['currency'] ?? 'USD'));
    return $cust . ' - ' . $amt . ' - ' . (string)$company['name'] . ' [' . $ref . ']';
}


function docs_dir(): string {
    $d = DATA_DIR . '/docs';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

/* Embeds a real cursive handwriting font (Great Vibes) as a base64 data-URI
 * @font-face so Dompdf renders a stylish signature instead of plain text.
 * Cached per-request. */
function sig_font_css(): string {
    static $css = null;
    if ($css !== null) return $css;
    $ttf = APP_ROOT . '/assets/fonts/GreatVibes-Regular.ttf';
    if (is_file($ttf)) {
        $b64 = base64_encode((string)file_get_contents($ttf));
        $css = "@font-face{font-family:'SignatureFont';font-style:normal;font-weight:normal;src:url(data:font/truetype;charset=utf-8;base64,{$b64}) format('truetype');}";
    } else {
        $css = '';
    }
    return $css;
}

/* Builds the IP / device / location proof rows (shared by the feedback letter
 * and the dispute-evidence PDF) from the captured feedback_meta. */
function feedback_context_rows(array $meta): string {
    if (!$meta) return '';
    $g = $meta['geo'] ?? [];
    $loc = trim(implode(', ', array_filter([(string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')])), ', ');
    $row = fn($k, $v) => (trim((string)$v) !== '' ? '<tr><td class="k">' . h($k) . '</td><td class="v">' . h($v) . '</td></tr>' : '');
    return $row('Submitted at', $meta['time'] ?? '')
        . $row('IP address', $meta['ip'] ?? '')
        . $row('Device', $meta['device'] ?? '')
        . $row('Operating system', $meta['os'] ?? '')
        . $row('Browser', $meta['browser'] ?? '')
        . $row('Location', $loc)
        . $row('Timezone', $g['timezone'] ?? '')
        . $row('ISP', $g['isp'] ?? '');
}

/* Format the signed/accepted UTC timestamp in the CUSTOMER's local timezone
 * (captured from their IP geolocation) for DocuSign-style authenticity, e.g.
 * "October 7, 2026 at 5:24 PM PDT (America/Vancouver)". Falls back to UTC. */
function sig_local_time(array $meta): string {
    $at = trim((string)($meta['terms_accepted_at'] ?? ''));
    if ($at === '') return '';
    try { $dt = new DateTime($at); } catch (\Throwable $e) { return ''; }
    $tz = trim((string)($meta['geo']['timezone'] ?? ''));
    if ($tz !== '') {
        try {
            $dt->setTimezone(new DateTimeZone($tz));
            return $dt->format('F j, Y \a\t g:i A T') . ' (' . $tz . ')';
        } catch (\Throwable $e) { /* unknown tz -> fall through to UTC */ }
    }
    return $dt->format('F j, Y \a\t g:i A') . ' UTC';
}

/* Split a stored Terms & Conditions string into a lead authorization statement
 * (intro) and an ordered list of individual clauses, so they can render as
 * bullet points instead of one run-on paragraph. Handles both newline-separated
 * clauses and single-blob inline-numbered ("1. ... 2. ...") terms. */
function split_terms_clauses(string $body): array {
    $body = trim($body);
    if ($body === '') return [];
    $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $body)), fn($l) => $l !== ''));
    if (count($lines) > 1) {
        return array_map(fn($l) => trim((string)preg_replace('/^\s*\d+\s*[\.\)]\s*/', '', $l)), $lines);
    }
    $one = $lines[0] ?? $body;
    $parts = array_values(array_filter(array_map('trim', preg_split('/\s+(?=\d{1,2}[\.\)]\s+)/', $one)), fn($p) => $p !== ''));
    return array_map(fn($p) => trim((string)preg_replace('/^\s*\d+\s*[\.\)]\s*/', '', $p)), $parts);
}

function terms_intro_and_clauses(string $terms): array {
    $terms = trim($terms);
    if ($terms === '') return ['intro' => '', 'clauses' => []];
    $intro = $terms; $body = '';
    if (preg_match('/^(.*?)\n\n+(.*)$/s', $terms, $m)) {
        $intro = trim($m[1]);
        $body = trim($m[2]);
    }
    $clauses = split_terms_clauses($body);
    if (!$clauses) {
        $maybe = split_terms_clauses($intro);
        if (count($maybe) > 1) { $intro = $maybe[0]; $clauses = array_slice($maybe, 1); }
    }
    return ['intro' => $intro, 'clauses' => $clauses];
}

/* Render clauses as bullet points (hanging-indent for reliable dompdf output). */
function terms_bullets_render(array $clauses, string $color = '#334155', string $size = '10.5px'): string {
    $out = '';
    foreach ($clauses as $c) {
        $c = trim((string)$c);
        if ($c === '') continue;
        $out .= '<div style="padding-left:14px;text-indent:-10px;margin:0 0 5px;line-height:1.5;page-break-inside:avoid;">&bull;&nbsp;' . h($c) . '</div>';
    }
    return $out !== '' ? '<div style="font-size:' . $size . ';color:' . $color . ';">' . $out . '</div>' : '';
}

/* DocuSign-style attribution shown directly under an adopted signature:
 * local-time signing timestamp + captured IP address. */
function sig_stamp_html(array $meta, string $color = '#94a3b8', string $extra = ''): string {
    $local = sig_local_time($meta);
    $ip = trim((string)($meta['ip'] ?? ''));
    $html = '';
    if ($local !== '') $html .= '<div style="font-size:10px;color:' . $color . ';margin-top:3px;">Electronically signed on ' . h($local) . '</div>';
    $subs = [];
    if ($ip !== '') $subs[] = 'IP address ' . h($ip);
    if ($extra !== '') $subs[] = $extra;
    if ($subs) $html .= '<div style="font-size:9.5px;color:' . $color . ';">' . implode(' &middot; ', $subs) . '</div>';
    return $html;
}


/* ===================================================================
 * PER-COMPANY DESIGN SYSTEM
 * Each company is permanently locked (by its slug) to a unique combo of
 * palette + font pairing + structural layout variant, so no two companies'
 * invoices / receipts / feedback letters look alike. New companies auto-get
 * their own combination. ================================================= */
function company_palettes(): array {
    return [
        ['pri'=>'#4f46e5','dark'=>'#3730a3','soft'=>'#eef2ff','accent'=>'#6366f1'],
        ['pri'=>'#0f766e','dark'=>'#115e59','soft'=>'#ccfbf1','accent'=>'#14b8a6'],
        ['pri'=>'#b91c1c','dark'=>'#991b1b','soft'=>'#fee2e2','accent'=>'#ef4444'],
        ['pri'=>'#c2410c','dark'=>'#9a3412','soft'=>'#ffedd5','accent'=>'#f97316'],
        ['pri'=>'#7c3aed','dark'=>'#5b21b6','soft'=>'#f3e8ff','accent'=>'#a855f7'],
        ['pri'=>'#0369a1','dark'=>'#075985','soft'=>'#e0f2fe','accent'=>'#0ea5e9'],
        ['pri'=>'#166534','dark'=>'#14532d','soft'=>'#dcfce7','accent'=>'#22c55e'],
        ['pri'=>'#be123c','dark'=>'#9f1239','soft'=>'#ffe4e6','accent'=>'#f43f5e'],
        ['pri'=>'#1d4ed8','dark'=>'#1e3a8a','soft'=>'#dbeafe','accent'=>'#3b82f6'],
        ['pri'=>'#854d0e','dark'=>'#713f12','soft'=>'#fef9c3','accent'=>'#ca8a04'],
        ['pri'=>'#0e7490','dark'=>'#155e75','soft'=>'#cffafe','accent'=>'#06b6d4'],
        ['pri'=>'#9333ea','dark'=>'#6b21a8','soft'=>'#faf5ff','accent'=>'#c026d3'],
    ];
}
function company_fonts(): array {
    // Only DejaVu Sans ships with dompdf here; serif/mono fall back and warn,
    // so every pairing uses Sans. Distinctiveness comes from palette + layout.
    return [
        ['body'=>'DejaVu Sans','head'=>'DejaVu Sans'],
    ];
}
function company_design(int $cid): array {
    static $cache = [];
    $key = $cid . '|' . ($GLOBALS['__design_cache_bust'] ?? 0);
    if (isset($cache[$key])) return $cache[$key];
    $slug = (string)(db()->query('SELECT slug FROM companies WHERE id='.(int)$cid)->fetchColumn() ?: ('company-'.$cid));
    $seed = crc32($slug.'|'.$cid);
    $pal = company_palettes(); $fonts = company_fonts();
    $logo = (string)(db()->query('SELECT logo FROM companies WHERE id='.(int)$cid)->fetchColumn() ?: '');
    $bc = logo_brand_color($logo);
    $palette = ($bc && ($bp = brand_palette_from($bc))) ? $bp : $pal[$seed % count($pal)];
    $d = [
        'pal'  => $palette,
        'font' => $fonts[intdiv($seed, 13) % count($fonts)],
        'inv'  => intdiv($seed, 7)  % 4,   // invoice layout 0-3
        'rcp'  => intdiv($seed, 17) % 4,   // receipt layout 0-3
        'fbk'  => intdiv($seed, 29) % 3,   // feedback layout 0-2
        'rep'  => intdiv($seed, 23) % 4,   // IP report header 0-3
    ];
    // Per-company chosen design (admin picker / AI designer). Companies without one get a
    // distinct unused layout assigned on first use so every company always looks different.
    $stored = company_doc_design($cid);
    if (!$stored && $cid > 0) { try { $stored = design_auto_assign($cid, false); } catch (\Throwable $e) { error_log('[farepay design] ' . $e->getMessage()); $stored = null; } }
    if ($stored) { $d['pal'] = $stored['inv']['pal']; $d['v2'] = $stored; }
    return $cache[$key] = $d;
}

/* Back-compat shim: colour + font pulled from the per-company design. */
function doc_theme(int $cid): array {
    $d = company_design($cid);
    return ['pri'=>$d['pal']['pri'], 'soft'=>$d['pal']['soft'], 'font'=>$d['font']['body'], 'name'=>'c'.$cid];
}

/* Shared helper: company logo <img> or ''. */
function doc_logo_img(array $company, string $style): string {
    $logo = trim((string)($company['logo'] ?? ''));
    return (strpos($logo, 'data:image') === 0) ? '<img src="'.$logo.'" style="'.$style.'">' : '';
}

/* Clean logo lockup: the logo on its own line (block), properly sized, never
 * crammed against the company name. $chip wraps it on a white rounded tile so
 * it stays visible on coloured header bands. Returns '' when no logo. */
function doc_logo_block(array $company, string $maxH = '46px', bool $chip = false): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (strpos($logo, 'data:image') !== 0) return '';
    $img = '<img src="'.$logo.'" style="max-height:'.$maxH.';max-width:168px;display:block;">';
    if ($chip) return '<span style="display:inline-block;background:#ffffff;border-radius:9px;padding:6px 10px;margin-bottom:10px;">'.$img.'</span>';
    return '<div style="margin-bottom:10px;">'.$img.'</div>';
}

/* ---- Brand palette auto-extracted from the company logo ------------------ */
function rgb_to_hsl(int $r, int $g, int $b): array {
    $r /= 255; $g /= 255; $b /= 255;
    $mx = max($r, $g, $b); $mn = min($r, $g, $b); $l = ($mx + $mn) / 2; $dd = $mx - $mn;
    if ($dd == 0) { $h = 0; $s = 0; }
    else {
        $s = $dd / (1 - abs(2 * $l - 1));
        if ($mx == $r) $h = fmod(($g - $b) / $dd, 6);
        elseif ($mx == $g) $h = (($b - $r) / $dd) + 2;
        else $h = (($r - $g) / $dd) + 4;
        $h *= 60; if ($h < 0) $h += 360;
    }
    return [$h, $s, $l];
}
function hsl_to_hex(float $h, float $s, float $l): string {
    $c = (1 - abs(2 * $l - 1)) * $s; $x = $c * (1 - abs(fmod($h / 60, 2) - 1)); $mm = $l - $c / 2;
    if ($h < 60) { $r = $c; $g = $x; $b = 0; } elseif ($h < 120) { $r = $x; $g = $c; $b = 0; }
    elseif ($h < 180) { $r = 0; $g = $c; $b = $x; } elseif ($h < 240) { $r = 0; $g = $x; $b = $c; }
    elseif ($h < 300) { $r = $x; $g = 0; $b = $c; } else { $r = $c; $g = 0; $b = $x; }
    return sprintf('#%02x%02x%02x', (int)round(($r + $mm) * 255), (int)round(($g + $mm) * 255), (int)round(($b + $mm) * 255));
}
/* Dominant, saturated colour from a data-URI logo (ignores white/black/gray). */
function logo_brand_color(string $logo): ?string {
    if (strpos($logo, 'data:image') !== 0 || !function_exists('imagecreatefromstring')) return null;
    $comma = strpos($logo, ','); if ($comma === false) return null;
    $bin = base64_decode(substr($logo, $comma + 1)); if ($bin === false) return null;
    $im = @imagecreatefromstring($bin); if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im);
    $sx = max(1, intdiv($w, 40)); $sy = max(1, intdiv($h, 40)); $buckets = [];
    for ($y = 0; $y < $h; $y += $sy) {
        for ($x = 0; $x < $w; $x += $sx) {
            $rgba = imagecolorat($im, $x, $y);
            if ((($rgba >> 24) & 0x7F) > 64) continue;
            $r = ($rgba >> 16) & 0xFF; $g = ($rgba >> 8) & 0xFF; $b = $rgba & 0xFF;
            $mx = max($r, $g, $b); $mn = min($r, $g, $b);
            if ($mx < 32 || $mn > 224) continue;
            if ($mx == 0 || ($mx - $mn) / $mx < 0.20) continue;
            $key = (($r >> 4) << 8) | (($g >> 4) << 4) | ($b >> 4);
            if (!isset($buckets[$key])) $buckets[$key] = [0, 0, 0, 0];
            $buckets[$key][0] += $r; $buckets[$key][1] += $g; $buckets[$key][2] += $b; $buckets[$key][3]++;
        }
    }
    imagedestroy($im);
    if (!$buckets) return null;
    uasort($buckets, fn($a, $b) => $b[3] <=> $a[3]);
    $t = reset($buckets);
    return sprintf('#%02x%02x%02x', (int)($t[0] / $t[3]), (int)($t[1] / $t[3]), (int)($t[2] / $t[3]));
}
function brand_palette_from(string $hex): ?array {
    if (!preg_match('/^#?[0-9a-fA-F]{6}$/', $hex)) return null;
    $hex = ltrim($hex, '#');
    [$h, $s, $l] = rgb_to_hsl(hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    $s = max(0.45, min(0.9, $s)); $priL = max(0.34, min(0.5, $l));
    return [
        'pri'    => hsl_to_hex($h, $s, $priL),
        'dark'   => hsl_to_hex($h, min(0.95, $s + 0.05), max(0.20, $priL - 0.13)),
        'accent' => hsl_to_hex($h, min(0.95, $s + 0.08), min(0.62, $priL + 0.13)),
        'soft'   => hsl_to_hex($h, min(0.55, $s), 0.95),
    ];
}

/* Subtle rotated "PAID" seal with the payment date (authenticity stamp). */
function paid_seal_html(array $order, string $color = '#15803d'): string {
    $date = date('M j, Y', strtotime($order['created_at'] ?? 'now'));
    return '<div style="display:inline-block;transform:rotate(-13deg);border:3px solid '.$color.';color:'.$color.';border-radius:12px;padding:5px 16px;text-align:center;opacity:.82;">'
        . '<div style="font-size:24px;font-weight:bold;letter-spacing:5px;line-height:1.05;">PAID</div>'
        . '<div style="font-size:8.5px;letter-spacing:1px;">'.h($date).'</div></div>';
}

/* "Thank you" script + authorised signature shown on the invoice (page 1). */
function invoice_signoff_html(array $order, string $pri): string {
    $sig = trim((string)($order['feedback_signature'] ?? ($order['customer_name'] ?? '')));
    $sigHtml = $sig !== ''
        ? signature_html($sig, company_sig_spec((int)($order['company_id'] ?? 0)), 30).'<div style="border-top:1px solid #cbd5e1;margin-top:3px;padding-top:3px;font-size:9px;color:#94a3b8;letter-spacing:.5px">AUTHORISED SIGNATURE</div>'
        : '';
    return '<style>'.sig_font_css().'</style><table style="width:100%;margin-top:26px"><tr>'
        . '<td style="vertical-align:bottom"><div style="font-family:\'SignatureFont\',\'Brush Script MT\',cursive;font-style:italic;font-size:34px;color:'.$pri.';line-height:1">Thank you</div><div style="font-size:10px;color:#94a3b8;margin-top:3px">for your business</div></td>'
        . '<td style="vertical-align:bottom;text-align:right;width:42%">'.$sigHtml.'</td></tr></table>';
}

/* Three-letter uppercase code from the company name (e.g. "Maven Tech" -> "MAV"). */
function company_code_prefix(int $cid): string {
    $name = (string)(db()->query('SELECT name FROM companies WHERE id='.(int)$cid)->fetchColumn() ?: '');
    $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $name));
    $code = substr($letters, 0, 3);
    if ($code === '') $code = 'CMP';
    return str_pad($code, 3, 'X');
}
function next_doc_number(int $cid, string $type): string {
    $t = ['invoice' => 'INV', 'receipt' => 'RCP', 'feedback' => 'FBK', 'feedback_letter' => 'FBL', 'dispute' => 'DSP', 'supplier' => 'SUP', 'txninfo' => 'TXI', 'fulfillment' => 'FUL', 'completion' => 'SCR'][$type] ?? 'DOC';
    return company_code_prefix($cid) . '-' . $t . '-' . str_pad((string)doc_counter_next($cid, $type), 6, '0', STR_PAD_LEFT);
}

/* Atomic per-company / per-type sequence, taken inside ONE write transaction so two sales
 * finishing at the same moment can never share an invoice/receipt number, and a number is
 * never reused after a document row is deleted. First use continues after the highest
 * number already issued. */
function doc_counter_next(int $cid, string $type): int {
    $db = db(); $my = db_is_mysql();
    $own = !$db->inTransaction();
    if ($own) { if ($my) $db->beginTransaction(); else $db->exec('BEGIN IMMEDIATE'); }
    try {
        $sel = $db->prepare('SELECT seq FROM doc_counters WHERE company_id=? AND type=?' . ($my ? ' FOR UPDATE' : ''));
        $sel->execute([$cid, $type]);
        $cur = $sel->fetchColumn();
        if ($cur === false) {
            $q = $db->prepare('SELECT doc_number FROM documents WHERE company_id=? AND type=?');
            $q->execute([$cid, $type]);
            $next = 1;
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) { if (preg_match('/(\d+)$/', (string)$n, $m)) $next = max($next, (int)$m[1] + 1); }
            $db->prepare('INSERT INTO doc_counters (company_id,type,seq) VALUES (?,?,?)')->execute([$cid, $type, $next]);
        } else {
            $next = (int)$cur + 1;
            $db->prepare('UPDATE doc_counters SET seq=? WHERE company_id=? AND type=?')->execute([$next, $cid, $type]);
        }
        if ($own) { if ($my) $db->commit(); else $db->exec('COMMIT'); }
        return $next;
    } catch (\Throwable $e) {
        if ($own) { try { if ($my) { if ($db->inTransaction()) $db->rollBack(); } else $db->exec('ROLLBACK'); } catch (\Throwable $e2) {} }
        throw $e;
    }
}

/* Fulfilment lease: exactly ONE run (checkout request, webhook or background heal) works on
 * an order at a time; a lease older than 3 minutes is treated as crashed and taken over. */
function fulfil_lease_take(string $uid): bool {
    $st = db()->prepare('UPDATE orders SET fulfil_lock=? WHERE uid=? AND (fulfil_lock IS NULL OR fulfil_lock=\'\' OR fulfil_lock < ?)');
    $st->execute([gmdate('c'), $uid, gmdate('c', time() - 180)]);
    return $st->rowCount() === 1;
}
function fulfil_lease_release(string $uid): void {
    db()->prepare('UPDATE orders SET fulfil_lock=NULL WHERE uid=?')->execute([$uid]);
}

function render_pdf_to_file(string $html, string $path): bool {
    try {
        dompdf_boot();
        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('defaultFont', 'DejaVu Sans');
        // Embedded fonts are cached under data/cache (not inside vendor/, which ships in the project ZIP).
        $fc = DATA_DIR . '/cache/fonts';
        if (!is_dir($fc)) @mkdir($fc, 0775, true);
        if (is_dir($fc) && is_writable($fc)) { $o->set('fontDir', $fc); $o->set('fontCache', $fc); }
        $d = new Dompdf($o);
        $d->loadHtml($html);
        $d->setPaper('A4', 'portrait');
        $d->render();
        file_put_contents($path, $d->output());
        return is_file($path);
    } catch (\Throwable $e) {
        error_log('[farepay pdf] ' . $e->getMessage());
        return false;
    }
}

/* ---------------- INVOICE (4 distinct per-company layouts) ---------------- */
function invoice_html(array $company, array $order, array $link, string $invoiceNo, array $items = []): string {
    $cur = $order['currency'];
    $amount = (float)$order['amount'];
    if (!$items) $items = [['name' => $link['title'] ?? 'Payment', 'amount' => $amount]];
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $custName = h($order['customer_name'] ?: 'Customer');
    $custEmail = h($order['customer_email'] ?: '');
    $custAddr = h(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')));
    $custCity = h(trim(($b['city'] ?? '') . ', ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '')));
    $custCountry = h($b['country'] ?? '');
    $custPhone = h($order['customer_phone'] ?? '');
    $desc = h(($link['description'] ?? '') ?: '');
    $date = date('F j, Y', strtotime($order['created_at']));
    $cName = h(gateway_merchant_name($order) ?: (string)($company['name'] ?? ''));
    $cAddr = h($company['address'] ?? '');
    $cPhone = h($company['phone'] ?? '');
    $cEmail = h($company['email'] ?? '');
    $m = fn($v) => h(money($v, $cur));

    $d = company_design((int)$company['id']);
    if (!empty($d['v2']['inv'])) return invoice_html_v2($company, $order, $link, $invoiceNo, $items, $d['v2']['inv']);
    $pri = $d['pal']['pri']; $dark = $d['pal']['dark']; $soft = $d['pal']['soft']; $accent = $d['pal']['accent'];
    $bodyF = $d['font']['body']; $headF = $d['font']['head'];
    $logoLight = doc_logo_block($company, '50px', false);
    $logoChip  = doc_logo_block($company, '46px', true);
    $card = card_line_doc($order);

    // shared content fragments
    $billTo = '<span style="font-weight:bold;color:#0f172a">'.$custName.'</span><br>'
        . ($custEmail !== '' ? $custEmail . '<br>' : '')
        . ($custPhone !== '' ? 'Tel: ' . $custPhone . '<br>' : '')
        . ($custAddr !== '' ? $custAddr . '<br>' : '')
        . ($custCity !== ', ' ? $custCity . '<br>' : '')
        . $custCountry;
    $compBlock = ($cAddr !== '' ? $cAddr . '<br>' : '') . ($cPhone !== '' ? 'Tel: ' . $cPhone . '<br>' : '') . ($cEmail !== '' ? $cEmail : '');
    $payMeta = '<b>PAID</b> &middot; ' . h(strtoupper($order['gateway']))
        . ($card !== '' ? '<br>Card: ' . h($card) : '')
        . '<br>Txn ID: ' . h($order['txn_id'] ?: 'n/a')
        . '<br>Order No: ' . h($order['uid']);
    $consent = signed_consent_block($order, true);
    $v = $d['inv'];

    $sub = 0.0; foreach ($items as $it) $sub += (float)($it['amount'] ?? 0);
    if ($sub <= 0) $sub = $amount;

    // Standard 4-column (Description / Qty / Rate / Amount) item rows.
    $mkRows = function(string $bgA, string $bgB, string $border) use ($items, $desc, $m) {
        $r = ''; $i = 0;
        foreach ($items as $it) {
            $amt = (float)($it['amount'] ?? 0);
            $bg  = $i % 2 ? $bgB : $bgA;
            $r .= '<tr style="background:'.$bg.'">'
                . '<td style="padding:10px 14px;border-bottom:1px solid '.$border.'"><div style="font-weight:bold;color:#0f172a">'.h($it['name']).'</div>'.($desc!==''?'<div style="color:#94a3b8;font-size:10px;margin-top:2px">'.$desc.'</div>':'').'</td>'
                . '<td style="padding:10px 14px;border-bottom:1px solid '.$border.';text-align:center;color:#64748b">1</td>'
                . '<td style="padding:10px 14px;border-bottom:1px solid '.$border.';text-align:right;color:#64748b">'.$m($amt).'</td>'
                . '<td style="padding:10px 14px;border-bottom:1px solid '.$border.';text-align:right;font-weight:bold;color:#0f172a">'.$m($amt).'</td>'
                . '</tr>';
            $i++;
        }
        return $r;
    };
    $totalsRows = function(string $pri) use ($m, $sub, $amount) {
        return '<tr><td style="padding:7px 16px;color:#64748b">Subtotal</td><td style="padding:7px 16px;text-align:right;color:#334155">'.$m($sub).'</td></tr>'
            . '<tr><td style="padding:13px 16px;background:'.$pri.';color:#fff;font-weight:bold;font-size:15px">Total</td><td style="padding:13px 16px;background:'.$pri.';color:#fff;font-weight:bold;font-size:15px;text-align:right">'.$m($amount).'</td></tr>'
            . '<tr><td style="padding:7px 16px;color:#64748b">Balance Due</td><td style="padding:7px 16px;text-align:right;color:#16a34a;font-weight:bold">'.$m(0).'</td></tr>';
    };
    $thStyle = 'color:#fff;text-align:left;padding:11px 14px;font-size:10px;letter-spacing:.6px;text-transform:uppercase;font-weight:bold';
    $seal = paid_seal_html($order, $pri);
    $signoff = invoice_signoff_html($order, $pri);

    // ===== Layout 0: Modern accent bar =====
    if ($v === 0) {
        $rows = $mkRows('#ffffff', '#f8fafc', '#eef2f7');
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:40px 46px}
        .bn{font-family:'.$headF.';font-size:20px;font-weight:bold;color:#0f172a}
        .mut{color:#6b7280;font-size:11px;line-height:1.6}
        .ti{font-family:'.$headF.';font-size:40px;font-weight:bold;color:'.$pri.';letter-spacing:3px}
        .rule{height:4px;background:'.$pri.';border-radius:3px;margin:16px 0 20px}
        table{width:100%;border-collapse:collapse}
        .lbl{font-size:10px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;color:'.$dark.';margin-bottom:5px}
        .card{background:'.$soft.';border-radius:10px;padding:13px 15px}
        .it{margin-top:22px;border:1px solid #eef2f7;border-radius:10px;overflow:hidden}
        .it thead td{background:'.$pri.';'.$thStyle.'}
        .ft{margin-top:30px;border-top:1px solid #e5e7eb;padding-top:12px;color:#9ca3af;font-size:10px;text-align:center}
        </style></head><body>
        <table><tr><td style="width:58%;vertical-align:top">'.$logoLight.'<div class="bn">'.$cName.'</div><div class="mut">'.$compBlock.'</div></td>
        <td style="width:42%;vertical-align:top;text-align:right"><div class="ti">INVOICE</div>
          <table style="margin-top:10px"><tr><td class="mut" style="text-align:right">Invoice No.</td><td style="text-align:right;font-weight:bold;padding-left:12px">#'.h($invoiceNo).'</td></tr>
          <tr><td class="mut" style="text-align:right">Date</td><td style="text-align:right;font-weight:bold;padding-left:12px">'.h($date).'</td></tr>
          <tr><td class="mut" style="text-align:right">Order No.</td><td style="text-align:right;font-weight:bold;padding-left:12px">'.h($order['uid']).'</td></tr></table></td></tr></table>
        <div class="rule"></div>
        <table><tr><td style="width:55%;vertical-align:top;padding-right:12px"><div class="card"><div class="lbl">Bill To</div><div class="mut">'.$billTo.'</div></div></td>
        <td style="width:45%;vertical-align:top"><div class="card"><div class="lbl">Payment Information</div><div class="mut">'.$payMeta.'</div></div></td></tr></table>
        <table class="it"><thead><tr><td style="width:52%">Description</td><td style="text-align:center">Qty</td><td style="text-align:right">Unit Price</td><td style="text-align:right">Amount</td></tr></thead><tbody>'.$rows.'</tbody></table>
        <table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">'.$seal.'</td><td style="width:48%"><table style="width:100%;border:1px solid #eef2f7;border-radius:10px;overflow:hidden">'.$totalsRows($pri).'</table></td></tr></table>'.$signoff.'
        '.$consent.'<div class="ft">This invoice was issued by '.$cName.'. Thank you for your business.</div></body></html>';
    }

    // ===== Layout 1: Left ribbon, dark table header =====
    if ($v === 1) {
        $rows = $mkRows('#ffffff', '#f8fafc', '#eef2f7');
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:0}
        .rib{position:fixed;top:0;left:0;width:16px;height:100%;background:'.$pri.'}
        .wrap{padding:40px 46px 40px 54px}
        .bn{font-family:'.$headF.';font-size:21px;font-weight:bold;color:'.$dark.'}
        .mut{color:#6b7280;font-size:11px;line-height:1.6}
        .chip{display:inline-block;background:'.$pri.';color:#fff;font-weight:bold;letter-spacing:4px;padding:8px 20px;border-radius:6px;font-size:15px}
        table{width:100%;border-collapse:collapse}
        .lbl{font-size:10px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;color:'.$dark.';margin-bottom:5px}
        .bt{margin-top:20px;background:'.$soft.';border-left:4px solid '.$accent.';border-radius:0 8px 8px 0;padding:12px 15px}
        .it{margin-top:20px;border:1px solid #eef2f7;border-radius:10px;overflow:hidden}
        .it thead td{background:'.$dark.';'.$thStyle.'}
        .ft{margin-top:28px;border-top:1px solid #e5e7eb;padding-top:12px;color:#9ca3af;font-size:10px}
        </style></head><body><div class="rib"></div><div class="wrap">
        <table><tr><td style="vertical-align:top">'.$logoLight.'<div class="bn">'.$cName.'</div><div class="mut">'.$compBlock.'</div></td>
        <td style="text-align:right;vertical-align:top"><span class="chip">INVOICE</span>
          <table style="margin-top:12px"><tr><td class="mut" style="text-align:right">No.</td><td style="text-align:right;font-weight:bold;padding-left:10px">#'.h($invoiceNo).'</td></tr>
          <tr><td class="mut" style="text-align:right">Date</td><td style="text-align:right;font-weight:bold;padding-left:10px">'.h($date).'</td></tr>
          <tr><td class="mut" style="text-align:right">Order</td><td style="text-align:right;font-weight:bold;padding-left:10px">'.h($order['uid']).'</td></tr></table></td></tr></table>
        <div class="bt"><div class="lbl">Bill To</div><div class="mut">'.$billTo.'</div></div>
        <table class="it"><thead><tr><td style="width:52%">Description</td><td style="text-align:center">Qty</td><td style="text-align:right">Unit Price</td><td style="text-align:right">Amount</td></tr></thead><tbody>'.$rows.'</tbody></table>
        <table style="margin-top:16px"><tr><td style="width:50%;vertical-align:bottom">'.$seal.'<div class="lbl" style="margin-top:14px">Payment</div><div class="mut">'.$payMeta.'</div></td>
        <td style="width:50%"><table style="width:100%;border:1px solid #eef2f7;border-radius:10px;overflow:hidden">'.$totalsRows($pri).'</table></td></tr></table>'.$signoff.'
        '.$consent.'<div class="ft">'.$cName.' &middot; Thank you for your business.</div></div></body></html>';
    }

    // ===== Layout 2: Elegant minimal (whitespace + thin rules) =====
    if ($v === 2) {
        $rows = '';
        foreach ($items as $it) { $amt=(float)($it['amount']??0);
            $rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #edf0f4"><div style="font-weight:bold;color:#0f172a">'.h($it['name']).'</div>'.($desc!==''?'<div style="color:#9aa3af;font-size:10px;margin-top:2px">'.$desc.'</div>':'').'</td>'
                . '<td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:center;color:#64748b;width:12%">1</td>'
                . '<td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:right;color:#64748b;width:20%">'.$m($amt).'</td>'
                . '<td style="padding:12px 0;border-bottom:1px solid #edf0f4;text-align:right;font-weight:bold;color:#0f172a;width:20%">'.$m($amt).'</td></tr>';
        }
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$bodyF.',sans-serif;color:#334155;font-size:12px;margin:0;padding:54px 58px}
        .bn{font-size:17px;font-weight:bold;color:#0f172a;letter-spacing:.5px}
        .mut{color:#94a3b8;font-size:11px;line-height:1.7}
        .ti{font-family:'.$headF.';font-size:46px;font-weight:bold;color:#0f172a;letter-spacing:-1px;line-height:1}
        .dot{display:inline-block;width:34px;height:3px;background:'.$pri.';margin-top:8px}
        table{width:100%;border-collapse:collapse}
        .lbl{font-size:10px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:'.$pri.';margin-bottom:5px}
        .hdcell{color:#94a3b8;font-size:10px;letter-spacing:.8px;text-transform:uppercase;font-weight:bold;padding-bottom:8px;border-bottom:2px solid #0f172a}
        .ft{margin-top:40px;color:#b4bcc8;font-size:10px}
        </style></head><body>
        <table><tr><td style="vertical-align:top">'.$logoLight.'<div class="bn">'.$cName.'</div><div class="mut">'.$compBlock.'</div></td>
        <td style="text-align:right;vertical-align:top"><div class="ti">Invoice</div><div class="dot"></div><div class="mut" style="margin-top:10px">No. <b style="color:#334155">#'.h($invoiceNo).'</b><br>'.h($date).'<br>Order '.h($order['uid']).'</div></td></tr></table>
        <div style="margin-top:34px"><div class="lbl">Billed To</div><div style="color:#334155;font-size:12px;line-height:1.6">'.$billTo.'</div></div>
        <table style="margin-top:28px"><tr><td class="hdcell" style="width:48%">Description</td><td class="hdcell" style="text-align:center">Qty</td><td class="hdcell" style="text-align:right">Unit Price</td><td class="hdcell" style="text-align:right">Amount</td></tr>'.$rows.'</table>
        <table style="margin-top:18px"><tr><td style="width:55%;vertical-align:top">'.$seal.'<div class="lbl" style="margin-top:14px">Payment</div><div class="mut">'.$payMeta.'</div></td>
        <td style="width:45%;vertical-align:top"><table style="width:100%"><tr><td style="padding:6px 0;color:#64748b">Subtotal</td><td style="padding:6px 0;text-align:right">'.$m($sub).'</td></tr>
          <tr><td style="padding:12px 0 0;font-weight:bold;font-size:17px;color:'.$pri.';border-top:2px solid #0f172a">Total Due</td><td style="padding:12px 0 0;text-align:right;font-weight:bold;font-size:17px;color:'.$pri.';border-top:2px solid #0f172a">'.$m($amount).'</td></tr></table></td></tr></table>'.$signoff.'
        '.$consent.'<div class="ft">'.$cName.' &mdash; we appreciate your trust.</div></body></html>';
    }

    // ===== Layout 3: Bold hero block =====
    $rows = $mkRows('#ffffff', '#f8fafc', '#eef2f7');
    return '<!doctype html><html><head><meta charset="utf-8"><style>
    body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:0;background:#fff}
    .hero{background:'.$pri.';color:#fff;padding:34px 46px}
    .bn{font-family:'.$headF.';font-size:22px;font-weight:bold;color:#fff}
    .hero .mut{color:#fff;font-size:11px;line-height:1.6}
    .ti{font-size:42px;font-weight:bold;letter-spacing:3px}
    .body{padding:28px 46px}
    table{width:100%;border-collapse:collapse}
    .mut{color:#6b7280;font-size:11px;line-height:1.6}
    .lbl{font-size:10px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;color:'.$dark.';margin-bottom:5px}
    .box{background:'.$soft.';border-radius:10px;padding:13px 15px;vertical-align:top}
    .it{margin-top:20px;border:1px solid #eef2f7;border-radius:10px;overflow:hidden}
    .it thead td{background:'.$dark.';'.$thStyle.'}
    .ft{padding:4px 46px 30px;color:#9ca3af;font-size:10px;text-align:center}
    </style></head><body>
    <div class="hero"><table><tr><td style="vertical-align:top">'.$logoChip.'<div class="bn">'.$cName.'</div><div class="mut">'.$compBlock.'</div></td>
    <td style="text-align:right;vertical-align:top"><div class="ti">INVOICE</div><div class="mut" style="margin-top:6px">#'.h($invoiceNo).'<br>'.h($date).'<br>Order '.h($order['uid']).'</div></td></tr></table></div>
    <div class="body"><table><tr><td class="box" style="width:50%">'.'<div class="lbl">Bill To</div><div class="mut">'.$billTo.'</div></td>
    <td style="width:14px"></td><td class="box" style="width:50%"><div class="lbl">Payment</div><div class="mut">'.$payMeta.'</div></td></tr></table>
    <table class="it"><thead><tr><td style="width:52%">Description</td><td style="text-align:center">Qty</td><td style="text-align:right">Unit Price</td><td style="text-align:right">Amount</td></tr></thead><tbody>'.$rows.'</tbody></table>
    <table style="margin-top:16px"><tr><td style="width:52%;vertical-align:middle">'.$seal.'</td><td style="width:48%"><table style="width:100%;border:1px solid #eef2f7;border-radius:10px;overflow:hidden">'.$totalsRows($pri).'</table></td></tr></table>'.$signoff.'
    '.$consent.'</div><div class="ft">This invoice was issued by '.$cName.'. Thank you for your business.</div></body></html>';
}

/* ---------------- RECEIPT (4 distinct per-company layouts) ---------------- */
function receipt_html(array $company, array $order, array $link, string $receiptNo, array $items = [], bool $withConsent = false): string {
    $cur = $order['currency'];
    $amount = (float)$order['amount'];
    if (!$items) $items = [['name' => $link['title'] ?? 'Payment', 'amount' => $amount]];
    $m = fn($v) => h(money($v, $cur));
    $date = date('F j, Y g:i A', strtotime($order['created_at']));
    $cName = h(gateway_merchant_name($order) ?: (string)($company['name'] ?? ''));
    $cEmail = h($company['email'] ?? '');
    $cPhone = h($company['phone'] ?? '');
    $custName = h($order['customer_name'] ?: 'Customer');
    $custEmail = h($order['customer_email'] ?: '-');
    $card = card_line_doc($order);

    $d = company_design((int)$company['id']);
    if (!empty($d['v2']['rcp'])) return receipt_html_v2($company, $order, $link, $receiptNo, $items, $d['v2']['rcp'], $withConsent);
    $pri = $d['pal']['pri']; $dark = $d['pal']['dark']; $soft = $d['pal']['soft']; $accent = $d['pal']['accent'];
    $bodyF = $d['font']['body']; $headF = $d['font']['head'];
    $consent = $withConsent ? signed_consent_block($order, true) : '';
    $v = $d['rcp'];

    $detail = [
        'Receipt No.' => h($receiptNo), 'Order No.' => h($order['uid']), 'Date' => h($date),
        'Paid To' => $cName, 'Received From' => $custName, 'Customer Email' => $custEmail,
        'Payment Method' => h(strtoupper($order['gateway'])),
    ];
    if ($card !== '') $detail['Card'] = h($card);
    $detail['Transaction ID'] = h($order['txn_id'] ?: 'n/a');

    // ---- Layout 0: Centered ticket ----
    if ($v === 0) {
        $logo = doc_logo_block($company, '42px', true);
        $rows = '';
        foreach ($detail as $k => $val) $rows .= '<tr><td class="k">'.h($k).'</td><td class="v">'.$val.'</td></tr>';
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:0;background:#f1f5f9}
        .w{max-width:520px;margin:26px auto;background:#fff;border-radius:14px;overflow:hidden;border:2px solid '.$pri.'}
        .hd{background:'.$pri.';color:#fff;text-align:center;padding:26px 20px}.hd h1{font-family:'.$headF.';margin:6px 0 2px;font-size:20px;letter-spacing:1px}.hd p{margin:0;font-size:12px;opacity:.9}
        .ck{font-size:34px;font-weight:bold}
        .amt{text-align:center;padding:20px;border-bottom:1px dashed #e2e8f0}.amt .big{font-size:34px;font-weight:bold;color:'.$pri.'}.amt .lbl{color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:1px}
        .rows{padding:8px 26px 20px}table{width:100%;border-collapse:collapse}.rows td{padding:9px 0;border-bottom:1px solid #f1f5f9}.k{color:#64748b}.v{text-align:right;font-weight:bold;color:#0f172a}
        .ft{text-align:center;color:#94a3b8;font-size:10px;padding:14px}
        </style></head><body><div class="w">
        <div class="hd">'.$logo.'<div class="ck">&#10003;</div><h1>PAYMENT RECEIPT</h1><p>Payment received successfully</p></div>
        <div class="amt"><div class="lbl">Amount Paid</div><div class="big">'.$m($amount).'</div></div>
        <div class="rows"><table>'.$rows.'</table></div>'.$consent.'
        <div class="ft">'.$cName.($cEmail!==''?' &middot; '.$cEmail:'').($cPhone!==''?' &middot; '.$cPhone:'').'</div></div></body></html>';
    }

    // ---- Layout 1: Left band, tinted amount panel ----
    if ($v === 1) {
        $logo = doc_logo_block($company, '38px', true);
        $rows = '';
        foreach ($detail as $k => $val) $rows .= '<tr><td class="k">'.h($k).'</td><td class="v">'.$val.'</td></tr>';
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:34px 40px}
        .band{background:'.$pri.';color:#fff;border-radius:10px;padding:16px 20px}.band .t{font-family:'.$headF.';font-size:18px;font-weight:bold;letter-spacing:1px}.band .s{opacity:.9;font-size:11px}
        .panel{background:'.$soft.';border-radius:10px;padding:18px;margin:16px 0;text-align:left}.panel .lbl{color:'.$dark.';font-size:11px;text-transform:uppercase;letter-spacing:1px}.panel .big{font-size:32px;font-weight:bold;color:'.$pri.'}
        table{width:100%;border-collapse:collapse}td{padding:9px 0;border-bottom:1px solid #eef2f7}.k{color:#64748b}.v{text-align:right;font-weight:bold;color:#0f172a}
        .ft{margin-top:20px;color:#94a3b8;font-size:10px}
        </style></head><body>
        <div class="band"><table style="width:100%"><tr><td>'.$logo.'<div class="t">PAYMENT RECEIPT</div><div class="s">'.$cName.'</div></td><td style="text-align:right;vertical-align:top">&#10003; PAID</td></tr></table></div>
        <div class="panel"><div class="lbl">Amount Paid</div><div class="big">'.$m($amount).'</div></div>
        <table>'.$rows.'</table>'.$consent.'<div class="ft">'.$cName.($cEmail!==''?' &middot; '.$cEmail:'').'</div></body></html>';
    }

    // ---- Layout 2: Serif statement ----
    if ($v === 2) {
        $logo = doc_logo_img($company, 'max-height:46px;max-width:160px;margin:0 auto 6px;display:block;');
        $rows = '';
        foreach ($detail as $k => $val) $rows .= '<tr><td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#6b7280">'.h($k).'</td><td style="padding:8px 0;border-bottom:1px solid #e5e7eb;text-align:right;font-weight:bold">'.$val.'</td></tr>';
        return '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:'.$headF.',serif;color:#1f2937;font-size:12px;margin:0;padding:44px 54px;text-align:center}
        .bn{font-size:24px;font-weight:bold;color:'.$dark.'}.mut{color:#6b7280;font-size:11px}
        .ti{letter-spacing:6px;color:'.$pri.';font-size:13px;margin:18px 0}
        .amt{font-size:36px;font-weight:bold;color:'.$pri.';border-top:1px solid '.$pri.';border-bottom:1px solid '.$pri.';padding:14px 0;margin:12px auto}
        table{width:100%;border-collapse:collapse;text-align:left;margin-top:14px}
        .ft{margin-top:28px;color:#9ca3af;font-size:10px}
        </style></head><body>
        '.$logo.'<div class="bn">'.$cName.'</div><div class="mut">Official Payment Receipt</div>
        <div class="ti">R E C E I P T</div>
        <div class="mut">Amount Paid</div><div class="amt">'.$m($amount).'</div>
        <table>'.$rows.'</table>'.$consent.'<div class="ft">'.$cName.($cEmail!==''?' &middot; '.$cEmail:'').' &mdash; thank you.</div></body></html>';
    }

    // ---- Layout 3: Modern two-tone with detail grid ----
    $logo = doc_logo_block($company, '36px', true);
    $cells = '';
    foreach ($detail as $k => $val) $cells .= '<td style="width:50%;padding:10px 12px;border:1px solid #eef2f7"><div style="color:#94a3b8;font-size:10px;text-transform:uppercase;letter-spacing:.5px">'.h($k).'</div><div style="font-weight:bold;color:#0f172a">'.$val.'</div></td>';
    // chunk into rows of 2
    $cellArr = []; preg_match_all('/<td.*?<\/td>/s', $cells, $cm); $cellArr = $cm[0];
    $grid=''; for ($i=0;$i<count($cellArr);$i+=2){ $grid.='<tr>'.$cellArr[$i].($cellArr[$i+1]??'<td style="border:1px solid #eef2f7"></td>').'</tr>'; }
    return '<!doctype html><html><head><meta charset="utf-8"><style>
    body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:12px;margin:0;padding:0;background:#f8fafc}
    .w{max-width:560px;margin:24px auto;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 0 0 1px #eef2f7}
    .hd{background:'.$dark.';color:#fff;padding:22px 24px}.hd .t{font-family:'.$headF.';font-size:18px;font-weight:bold;letter-spacing:1px}
    .pill{display:inline-block;background:'.$soft.';color:'.$pri.';font-weight:bold;font-size:26px;padding:10px 22px;border-radius:30px;margin:18px 24px}
    .lbl{color:#94a3b8;font-size:11px;text-transform:uppercase;letter-spacing:1px;margin:0 24px}
    table{width:100%;border-collapse:collapse;margin:14px 0}
    .ft{color:#94a3b8;font-size:10px;padding:14px 24px}
    </style></head><body><div class="w">
    <div class="hd"><table style="width:100%"><tr><td>'.$logo.'<div class="t">PAYMENT RECEIPT</div></td><td style="text-align:right;vertical-align:top">&#10003; PAID</td></tr></table></div>
    <div class="lbl" style="margin-top:16px">Amount Paid to '.$cName.'</div><div class="pill">'.$m($amount).'</div>
    <table>'.$grid.'</table>'.$consent.'<div class="ft">'.$cName.($cEmail!==''?' &middot; '.$cEmail:'').($cPhone!==''?' &middot; '.$cPhone:'').'</div></div></body></html>';
}

/* ---------------- FEEDBACK REPORT (customer feedback + captured context) ---------------- */
function feedback_html(array $company, array $order, array $link): string {
    $cur = $order['currency'];
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $sig = trim((string)($order['feedback_signature'] ?? ''));
    $raw = trim((string)($order['feedback_text'] ?? ''));
    $rating = 0;
    if (preg_match('/^\[(\d)\/5\]/', $raw, $mm)) { $rating = (int)$mm[1]; $raw = trim(preg_replace('/^\[\d\/5\]\s*/', '', $raw)); }
    $stars = ($rating > 0) ? (str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating)) : '&mdash;';

    $paras = '';
    foreach (preg_split('/\n{1,}/', $raw) as $p) { $p = trim($p); if ($p !== '') $paras .= '<p style="margin:0 0 10px;line-height:1.6">' . h($p) . '</p>'; }
    if ($paras === '') $paras = '<p class="muted">No written feedback.</p>';

    $cName = h($company['name']);
    $d = company_design((int)$company['id']);
    $pri = $d['pal']['pri']; $dark = $d['pal']['dark']; $soft = $d['pal']['soft']; $accent = $d['pal']['accent'];
    $logoLight = doc_logo_block($company, '46px', false);
    $logoChip  = doc_logo_block($company, '42px', true);
    $logoLight2 = doc_logo_img($company, 'max-height:54px;max-width:190px;margin:0 auto 8px;display:block;');
    $date = date('F j, Y g:i A', strtotime($order['created_at']));

    $custAddr = trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? ''));
    $custCity = trim(trim(($b['city'] ?? '') . ', ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '')), ', ');
    $custCountry = (string)($b['country'] ?? '');

    $g = $meta['geo'] ?? [];
    $loc = trim(implode(', ', array_filter([(string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')])), ', ');
    $coords = (isset($g['lat'], $g['lon'])) ? ($g['lat'] . ', ' . $g['lon']) : '';
    $flags = [];
    if (!empty($g['mobile'])) $flags[] = 'Mobile network';
    if (!empty($g['proxy'])) $flags[] = 'Proxy/VPN';
    if (!empty($g['hosting'])) $flags[] = 'Datacenter/Hosting';

    $row = fn($k, $v) => (trim((string)$v) !== '' ? '<tr><td class="k">' . h($k) . '</td><td class="v">' . h($v) . '</td></tr>' : '');

    $custRows = $row('Name', $order['customer_name'] ?: 'Customer')
        . $row('Email', $order['customer_email'] ?: '')
        . $row('Phone', $order['customer_phone'] ?? '')
        . $row('Address', $custAddr)
        . $row('City / State / ZIP', $custCity)
        . $row('Country', $custCountry)
        . $row('Age', $b['age'] ?? '');

    $ctxRows = $row('Submitted at', $meta['time'] ?? '')
        . $row('IP address', $meta['ip'] ?? '')
        . $row('Device', $meta['device'] ?? '')
        . $row('Operating system', $meta['os'] ?? '')
        . $row('Browser', $meta['browser'] ?? '')
        . $row('Location', $loc)
        . $row('Postal / ZIP', $g['zip'] ?? '')
        . $row('Coordinates', $coords)
        . $row('Timezone', $g['timezone'] ?? '')
        . $row('ISP', $g['isp'] ?? '')
        . $row('Organisation', $g['org'] ?? '')
        . $row('Network (AS)', $g['as'] ?? '')
        . $row('Signals', implode(', ', $flags));
    $ua = trim((string)($meta['user_agent'] ?? ''));

    $orderRows = $row('Order No.', $order['uid'])
        . $row('Amount', money((float)$order['amount'], $cur))
        . $row('Payment Method', strtoupper((string)$order['gateway']))
        . $row('Transaction ID', $order['txn_id'] ?: 'n/a')
        . $row(niche_text(niche_of_cid((int)$company['id']), 'report_label'), order_items_summary(json_decode((string)($order['items_json'] ?? ''), true) ?: [], (string)($link['title'] ?? '')));

    $rv = $d['rep'];
    $metaRight = '<div class="stars">'.$stars.'</div><div class="muted">'.($rating?$rating.' / 5':'').' &middot; '.h($date).'</div>';
    $subTxt = 'Customer feedback &amp; device / IP evidence';
    if ($rv === 0) {               // Accent-bar (light)
        $header = '<table><tr><td style="vertical-align:top">'.$logoLight.'<div class="brand">'.$cName.'</div><div class="muted">'.$subTxt.'</div></td>'
            .'<td style="text-align:right;vertical-align:top"><div class="title">FEEDBACK &amp; IP REPORT</div>'.$metaRight.'</td></tr></table><div class="rule"></div>';
        $open = '<div class="page">'.$header;
    } elseif ($rv === 1) {         // Colour hero band
        $header = '<div class="hero"><table><tr><td style="vertical-align:top">'.$logoChip.'<div class="brand">'.$cName.'</div><div class="hmut">'.$subTxt.'</div></td>'
            .'<td style="text-align:right;vertical-align:top"><div class="title">FEEDBACK &amp; IP REPORT</div>'.$metaRight.'</td></tr></table></div>';
        $open = $header.'<div class="body">';
    } elseif ($rv === 2) {         // Left ribbon
        $header = '<div class="rib"></div><table><tr><td style="vertical-align:top">'.$logoLight.'<div class="brand">'.$cName.'</div><div class="muted">'.$subTxt.'</div></td>'
            .'<td style="text-align:right;vertical-align:top"><div class="title">FEEDBACK &amp; IP REPORT</div>'.$metaRight.'</td></tr></table><div class="rule"></div>';
        $open = '<div class="page" style="padding-left:54px">'.$header;
    } else {                       // Centered masthead
        $header = '<div style="text-align:center">'.$logoLight2.'<div class="brand" style="font-size:22px">'.$cName.'</div><div class="muted">'.$subTxt.'</div>'
            .'<div class="title" style="margin-top:12px;display:inline-block;border-bottom:3px solid '.$pri.';padding-bottom:4px">FEEDBACK &amp; IP REPORT</div><div style="margin-top:6px">'.$metaRight.'</div></div>';
        $open = '<div class="page">'.$header;
    }
    $sigStamp = sig_stamp_html($meta, '#94a3b8');

    return '<!doctype html><html><head><meta charset="utf-8"><style>
    '.sig_font_css().'
    body{font-family:DejaVu Sans,sans-serif;color:#1f2937;font-size:12px;margin:0;padding:0;}
    .page{padding:34px 42px}
    .body{padding:26px 42px}
    .hero{background:'.$pri.';color:#fff;padding:30px 42px}
    .hero .brand{color:#fff}.hero .hmut{color:#fff;font-size:11px}
    .rib{position:fixed;top:0;left:0;width:18px;height:100%;background:'.$pri.'}
    .rule{height:4px;background:'.$pri.';border-radius:3px;margin:16px 0 18px}
    .brand{font-size:19px;font-weight:bold;color:'.$dark.';}
    .title{font-size:24px;font-weight:bold;color:'.$pri.';letter-spacing:1px;}
    .muted{color:#6b7280;font-size:11px;}
    .stars{color:#f59e0b;font-size:18px;letter-spacing:2px;}
    h3{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:'.$dark.';border-bottom:2px solid '.$soft.';padding-bottom:5px;margin:18px 0 8px;}
    table{width:100%;border-collapse:collapse;}
    td.k{color:#6b7280;padding:4px 8px 4px 0;width:34%;vertical-align:top;}
    td.v{color:#111827;font-weight:bold;padding:4px 0;}
    .fb{background:'.$soft.';border-left:4px solid '.$accent.';border-radius:0 8px 8px 0;padding:12px 15px;}
    .two{width:100%;} .two td{vertical-align:top;width:50%;padding-right:14px;}
    .foot{margin-top:24px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px;text-align:center;}
    </style></head><body>
    '.$open.'
    <h3>Feedback</h3><div class="fb">' . $paras . '</div>'
    . ($sig !== '' ? '<div style="margin-top:12px;border-top:1px dashed #cbd5e1;padding-top:8px"><span class="muted">Signed,</span><br>' . signature_html($sig, company_sig_spec((int)$order['company_id']), 36, false, $dark) . ''.$sigStamp.'</div>' : '') . '
    <table class="two"><tr>
      <td><h3>Customer</h3><table>' . $custRows . '</table></td>
      <td><h3>Order</h3><table>' . $orderRows . '</table></td>
    </tr></table>
    <h3>Device, Location &amp; IP (captured at submission)</h3>
    <table>' . $ctxRows . '</table>'
    . ($ua !== '' ? '<p class="muted" style="margin-top:8px;word-break:break-all">User agent: ' . h($ua) . '</p>' : '')
    . '<p class="muted" style="margin-top:6px">Location is an approximate estimate derived from the IP address.</p>
    <div class="foot">Generated by ' . $cName . ' &middot; ' . brand_name() . '</div>
    </div></body></html>';
}

/* Ensure a feedback PDF exists for an order (generate + store if missing).
 * Returns ['no'=>docNumber,'path'=>pdfPath] or null if the order has no feedback. */
function feedback_document(array $company, array $order, array $link): ?array {
    $cid = (int)$company['id']; $uid = (string)$order['uid'];
    if (trim((string)($order['feedback_text'] ?? '')) === '' && trim((string)($order['feedback_meta'] ?? '')) === '') return null;
    $ex = db()->prepare('SELECT doc_number,pdf_path FROM documents WHERE order_uid=? AND company_id=? AND type="feedback" LIMIT 1');
    $ex->execute([$uid, $cid]);
    $row = $ex->fetch();
    // Fingerprint the file by its feedback content so a cached PDF is reused ONLY
    // when it still matches the current feedback/signature/context. This prevents
    // a stale "No written feedback" copy (generated before the customer wrote it)
    // from ever being served again.
    $fp = substr(md5((string)($order['feedback_text'] ?? '').'|'.(string)($order['feedback_signature'] ?? '').'|'.(string)($order['feedback_meta'] ?? '')), 0, 10);
    $path = docs_dir() . '/' . $uid . '-feedback-' . $fp . '.pdf';
    if ($row && (string)$row['pdf_path'] === $path && is_file($path)) return ['no' => $row['doc_number'], 'path' => $path];
    $no = $row['doc_number'] ?? next_doc_number($cid, 'feedback');
    if (!render_pdf_to_file(feedback_html($company, $order, $link), $path)) return null;
    if (!$row) {
        db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $cid, 'feedback', $no, $path, gmdate('c')]);
    } else {
        db()->prepare('UPDATE documents SET pdf_path=? WHERE order_uid=? AND company_id=? AND type="feedback"')->execute([$path, $uid, $cid]);
    }
    return ['no' => $no, 'path' => $path];
}

/* Customer feedback LETTER (screenshot-3 style: a warm 300-500 word email
 * from the customer, signed, with the customer's name/email/home address). */
function feedback_letter_html(array $company, array $order, array $link): string {
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $sig = trim((string)($order['feedback_signature'] ?? ($order['customer_name'] ?? '')));
    $raw = trim((string)($order['feedback_text'] ?? ''));
    $rating = 0;
    if (preg_match('/^\[(\d)\/5\]/', $raw, $mm)) { $rating = (int)$mm[1]; $raw = trim(preg_replace('/^\[\d\/5\]\s*/', '', $raw)); }
    $stars = ($rating > 0) ? (str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating)) : '';

    $paras = '';
    foreach (preg_split('/\n{1,}/', $raw) as $p) { $p = trim($p); if ($p !== '') $paras .= '<p style="margin:0 0 12px">' . nl2br(h($p)) . '</p>'; }
    if ($paras === '') $paras = '<p>No written feedback.</p>';

    $cName = h($company['name']);
    $d = company_design((int)$company['id']);
    $pri = $d['pal']['pri']; $dark = $d['pal']['dark']; $soft = $d['pal']['soft'];
    $bodyF = $d['font']['body']; $headF = $d['font']['head']; $fv = $d['fbk'];
    $font = $bodyF;
    $logo = trim((string)($company['logo'] ?? ''));
    $logoImg = (strpos($logo, 'data:image') === 0) ? '<img src="'.$logo.'" style="max-height:44px;max-width:150px;margin-bottom:6px;">' : '';
    $date = date('F j, Y', strtotime($order['created_at']));

    $home = trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '') . ', ' . ($b['city'] ?? '') . ' ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '') . ' ' . ($b['country'] ?? ''));
    $home = trim($home, ', ');

    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $ctxRows = feedback_context_rows($meta);
    $termsText = trim((string)($meta['terms_text'] ?? ''));
    $termsAt = trim((string)($meta['terms_accepted_at'] ?? ''));

    // Full customer + order details for the record.
    $phone = trim((string)($order['customer_phone'] ?? ($b['phone'] ?? '')));
    $items = json_decode((string)($order['items_json'] ?? ''), true) ?: [];
    $services = order_items_summary($items, trim((string)($link['title'] ?? '')) ?: '-');
    $amountTxt = money((float)$order['amount'], (string)$order['currency']);

    $cardInner = '<tr><td class="k">Customer name</td><td class="v">'.h($order['customer_name'] ?: 'Customer').'</td></tr>
      <tr><td class="k">Email address</td><td class="v">'.h($order['customer_email'] ?: '-').'</td></tr>
      <tr><td class="k">Phone number</td><td class="v">'.h($phone !== '' ? $phone : '-').'</td></tr>
      '.($home!==''?'<tr><td class="k">Home address</td><td class="v">'.h($home).'</td></tr>':'').'
      <tr><td class="k">'.h(niche_text(niche_of_cid((int)$company['id']), 'reviewed_label')).'</td><td class="v">'.h($services).'</td></tr>
      <tr><td class="k">Amount</td><td class="v">'.h($amountTxt).'</td></tr>
      '.($ctxRows!==''?'<tr><td colspan="2" class="sub">Device, location &amp; IP (captured at submission)</td></tr>'.$ctxRows:'');
    $tParts = terms_intro_and_clauses($termsText);
    $termsWhen = sig_local_time($meta); if ($termsWhen === '') $termsWhen = $termsAt;
    $termsBlock = ($termsText !== '' ? '<div class="terms"><b>Terms &amp; conditions accepted by the customer'.($termsWhen!==''?' on '.h($termsWhen):'').':</b>'
        .($tParts['intro'] !== '' ? '<div style="margin-top:6px">&ldquo;'.h($tParts['intro']).'&rdquo;</div>' : '')
        .terms_bullets_render($tParts['clauses'], '#78350f', '11px')
        .'</div>' : '');
    $sigStamp = sig_stamp_html($meta, '#9ca3af');

    $css = '
    '.sig_font_css().'
    body{font-family:'.$bodyF.',sans-serif;color:#1f2937;font-size:13px;margin:0;padding:36px 44px;line-height:1.65;}
    .muted{color:#6b7280;font-size:11px;}
    .sig{font-family:"SignatureFont","Brush Script MT",cursive;font-size:46px;color:'.$pri.';line-height:1;}
    .card{background:'.$soft.';border-radius:8px;padding:12px 14px;margin-top:18px;}
    .card td.k{color:#6b7280;width:32%;padding:3px 0;vertical-align:top;}
    .card td.v{font-weight:bold;color:#111827;padding:3px 0;}
    .sub{font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:'.$dark.';font-weight:bold;padding:10px 0 4px;border-top:1px solid #e5e7eb;}
    .terms{margin-top:14px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:10px 12px;font-size:11px;color:#78350f;line-height:1.5;}
    .foot{margin-top:22px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px;text-align:center;}';

    // ---- Variant 0: top rule ----
    if ($fv === 0) {
        return '<!doctype html><html><head><meta charset="utf-8"><style>'.$css.'
        .top{border-bottom:3px solid '.$pri.';padding-bottom:12px;margin-bottom:18px}
        .bn{font-family:'.$headF.';font-size:20px;font-weight:bold;color:'.$pri.'}
        .ti{font-family:'.$headF.';font-size:22px;font-weight:bold;color:#111827;letter-spacing:1px}
        .stars{color:#f59e0b;font-size:16px;letter-spacing:2px}
        </style></head><body>
        <div class="top"><table style="width:100%"><tr><td style="width:62%">'.$logoImg.'<div class="bn">'.$cName.'</div><div class="muted">Customer Feedback</div></td>
        <td style="text-align:right;vertical-align:top"><div class="ti">FEEDBACK</div>'.($stars!==''?'<div class="stars">'.$stars.'</div>':'').'<div class="muted">'.h($date).'</div></td></tr></table></div>
        <div>'.$paras.'</div><div style="margin-top:6px"><span class="muted">Signed,</span><br>'.signature_html($sig, company_sig_spec((int)$order['company_id']), 44, false, $pri).''.$sigStamp.'</div>
        <div class="card"><table style="width:100%">'.$cardInner.'</table></div>'.$termsBlock.'
        <div class="foot">Feedback for '.$cName.' &middot; electronically signed by the customer</div></body></html>';
    }

    // ---- Variant 1: left ribbon ----
    if ($fv === 1) {
        return '<!doctype html><html><head><meta charset="utf-8"><style>'.$css.'
        body{padding:0}.rib{position:fixed;top:0;left:0;width:14px;height:100%;background:'.$pri.'}
        .wrap{padding:36px 44px 36px 54px}
        .bn{font-family:'.$headF.';font-size:21px;font-weight:bold;color:'.$dark.'}
        .chip{display:inline-block;background:'.$pri.';color:#fff;letter-spacing:3px;font-weight:bold;padding:5px 14px;border-radius:4px;font-size:12px}
        .stars{color:#f59e0b;font-size:16px;letter-spacing:2px}
        </style></head><body><div class="rib"></div><div class="wrap">
        <table style="width:100%"><tr><td>'.$logoImg.'<div class="bn">'.$cName.'</div><div class="muted">Customer Feedback</div></td>
        <td style="text-align:right;vertical-align:top"><span class="chip">FEEDBACK</span>'.($stars!==''?'<div class="stars" style="margin-top:6px">'.$stars.'</div>':'').'<div class="muted">'.h($date).'</div></td></tr></table>
        <div style="margin-top:16px">'.$paras.'</div><div style="margin-top:6px"><span class="muted">Signed,</span><br>'.signature_html($sig, company_sig_spec((int)$order['company_id']), 44, false, $pri).''.$sigStamp.'</div>
        <div class="card"><table style="width:100%">'.$cardInner.'</table></div>'.$termsBlock.'
        <div class="foot">Feedback for '.$cName.' &middot; electronically signed by the customer</div></div></body></html>';
    }

    // ---- Variant 2: serif centered letterhead ----
    return '<!doctype html><html><head><meta charset="utf-8"><style>'.$css.'
    body{font-family:'.$headF.',serif}
    .ct{text-align:center;border-bottom:1px double '.$pri.';padding-bottom:14px;margin-bottom:16px}
    .bn{font-size:23px;font-weight:bold;color:'.$dark.'}
    .ti{letter-spacing:7px;color:'.$pri.';font-size:13px;margin-top:8px}
    .stars{color:#f59e0b;font-size:16px;letter-spacing:2px}
    </style></head><body>
    <div class="ct">'.$logoImg.'<div class="bn">'.$cName.'</div><div class="ti">C U S T O M E R &nbsp; F E E D B A C K</div>'.($stars!==''?'<div class="stars">'.$stars.'</div>':'').'<div class="muted">'.h($date).'</div></div>
    <div>'.$paras.'</div><div style="margin-top:6px"><span class="muted">Signed,</span><br>'.signature_html($sig, company_sig_spec((int)$order['company_id']), 44, false, $pri).''.$sigStamp.'</div>
    <div class="card"><table style="width:100%">'.$cardInner.'</table></div>'.$termsBlock.'
    <div class="foot">Feedback for '.$cName.' &middot; electronically signed by the customer</div></body></html>';
}

/* Ensure the feedback LETTER PDF exists (generate + store if missing). */
function feedback_letter_document(array $company, array $order, array $link): ?array {
    $cid = (int)$company['id']; $uid = (string)$order['uid'];
    if (trim((string)($order['feedback_text'] ?? '')) === '') return null;
    $ex = db()->prepare('SELECT doc_number,pdf_path FROM documents WHERE order_uid=? AND company_id=? AND type="feedback_letter" LIMIT 1');
    $ex->execute([$uid, $cid]); $row = $ex->fetch();
    $fp = substr(md5((string)($order['feedback_text'] ?? '').'|'.(string)($order['feedback_signature'] ?? '').'|'.(string)($order['feedback_meta'] ?? '')), 0, 10);
    $path = docs_dir() . '/' . $uid . '-feedback-letter-' . $fp . '.pdf';
    if ($row && (string)$row['pdf_path'] === $path && is_file($path)) return ['no' => $row['doc_number'], 'path' => $path];
    $no = $row['doc_number'] ?? next_doc_number($cid, 'feedback_letter');
    if (!render_pdf_to_file(feedback_letter_html($company, $order, $link), $path)) return null;
    if (!$row) db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)')->execute([$uid, $cid, 'feedback_letter', $no, $path, gmdate('c')]);
    else db()->prepare('UPDATE documents SET pdf_path=? WHERE order_uid=? AND company_id=? AND type="feedback_letter"')->execute([$path, $uid, $cid]);
    return ['no' => $no, 'path' => $path];
}

/* ---------------- DISPUTE SHIELD / CHARGEBACK EVIDENCE ---------------- */
function dispute_html(array $company, array $order, array $link): string {
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $sig = trim((string)($order['feedback_signature'] ?? ($order['customer_name'] ?? '')));
    $raw = trim((string)($order['feedback_text'] ?? ''));
    $rating = 0;
    if (preg_match('/^\[(\d)\/5\]/', $raw, $mm)) { $rating = (int)$mm[1]; $raw = trim(preg_replace('/^\[\d\/5\]\s*/', '', $raw)); }
    $stars = ($rating > 0) ? (str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating)) : '';

    $paras = '';
    foreach (preg_split('/\n{1,}/', $raw) as $p) { $p = trim($p); if ($p !== '') $paras .= '<p style="margin:0 0 10px;line-height:1.6">' . h($p) . '</p>'; }
    if ($paras === '') $paras = '<p class="muted">No written feedback.</p>';

    $cName = h($company['name']);
    $t = doc_theme((int)$company['id']); $pri = $t['pri'];
    $logo = trim((string)($company['logo'] ?? ''));
    $logoImg = (strpos($logo, 'data:image') === 0) ? '<img src="'.$logo.'" style="max-height:44px;max-width:150px;margin-bottom:6px;">' : '';
    $date = date('F j, Y g:i A', strtotime($order['created_at']));

    $home = trim(trim(($b['address1'] ?? '') . ' ' . ($b['address2'] ?? '')) . ', ' . trim(($b['city'] ?? '') . ' ' . ($b['state'] ?? '') . ' ' . ($b['zip'] ?? '') . ' ' . ($b['country'] ?? '')), ', ');
    $row = fn($k, $v) => (trim((string)$v) !== '' ? '<tr><td class="k">' . h($k) . '</td><td class="v">' . h($v) . '</td></tr>' : '');

    $ctxRows = feedback_context_rows($meta);
    $termsText = trim((string)($meta['terms_text'] ?? ''));
    $termsAt = trim((string)($meta['terms_accepted_at'] ?? ''));
    $termsAccepted = !empty($meta['terms_accepted']) || $termsText !== '';

    $txnRows = $row('Order reference', $order['uid'])
        . $row('Invoice No.', $order['invoice_no'] ?? '')
        . $row('Amount charged', money((float)$order['amount'], $order['currency']))
        . $row('Payment method', strtoupper((string)$order['gateway']))
        . $row('Gateway transaction ID', $order['txn_id'] ?: 'n/a')
        . $row('Card', card_line_doc($order))
        . (trim((string)($order['threeds_status'] ?? '')) !== '' ? $row('Card verification', (string)$order['threeds_status']) : '')
        . $row('Payment date', $date);

    $custRows = $row('Customer name', $order['customer_name'] ?: 'Customer')
        . $row('Email address', $order['customer_email'] ?: '')
        . $row('Phone', $order['customer_phone'] ?? '')
        . $row('Home address', $home);

    return '<!doctype html><html><head><meta charset="utf-8"><style>
    '.sig_font_css().'
    body{font-family:DejaVu Sans,sans-serif;color:#1f2937;font-size:12px;margin:0;padding:32px 40px;line-height:1.55;}
    .top{border-bottom:3px solid '.$pri.';padding-bottom:12px;margin-bottom:16px;}
    .brand{font-size:19px;font-weight:bold;color:'.$pri.';}
    .muted{color:#6b7280;font-size:11px;}
    .title{font-size:22px;font-weight:bold;color:#b91c1c;letter-spacing:.5px;}
    .stars{color:#f59e0b;font-size:15px;letter-spacing:2px;}
    h3{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:#334155;border-bottom:1px solid #e5e7eb;padding-bottom:4px;margin:18px 0 8px;}
    table{width:100%;border-collapse:collapse;}
    td.k{color:#6b7280;padding:4px 8px 4px 0;width:38%;vertical-align:top;}
    td.v{color:#111827;font-weight:bold;padding:4px 0;}
    .fb{background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:12px 14px;}
    .sig{font-family:"SignatureFont","Brush Script MT",cursive;font-size:44px;color:'.$pri.';line-height:1;}
    .terms{background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:10px 12px;font-size:11px;color:#065f46;line-height:1.5;}
    .terms.no{background:#fef2f2;border-color:#fecaca;color:#991b1b;}
    .banner{background:#fff1f2;border:1px solid #fecdd3;border-radius:8px;padding:10px 12px;color:#9f1239;font-size:11px;margin-bottom:14px;}
    .foot{margin-top:24px;border-top:1px solid #e5e7eb;padding-top:10px;color:#9ca3af;font-size:10px;text-align:center;}
    </style></head><body>
    <div class="top"><table><tr>
      <td style="width:60%">'.$logoImg.'<div class="brand">'.$cName.'</div><div class="muted">Chargeback / Dispute Evidence</div></td>
      <td style="text-align:right;vertical-align:top"><div class="title">DISPUTE SHIELD</div><div class="muted">Generated '.date('F j, Y').'</div></td>
    </tr></table></div>

    <div class="banner">This document consolidates the customer&rsquo;s electronic acceptance of the terms of service, their signed satisfaction feedback, and the device / IP evidence captured at the time of submission &mdash; assembled as evidence against a payment dispute or chargeback.</div>

    <h3>Transaction</h3><table>'.$txnRows.'</table>

    <h3>Customer</h3><table>'.$custRows.'</table>

    <h3>Terms &amp; conditions acceptance</h3>
    <div class="terms'.($termsAccepted?'':' no').'">'.($termsAccepted
        ? (function() use ($termsText, $termsAt, $meta, $order) {
            $full = $termsText !== '' ? $termsText : feedback_terms_text(niche_of_cid((int)($order['company_id'] ?? 0)));
            $tp = terms_intro_and_clauses($full);
            $when = sig_local_time($meta); if ($when === '') $when = $termsAt;
            return '<b>&#10003; Accepted by the customer'.($when!==''?' on '.h($when):'').'.</b>'
                .($tp['intro'] !== '' ? '<div style="margin-top:5px">&ldquo;'.h($tp['intro']).'&rdquo;</div>' : '')
                .terms_bullets_render($tp['clauses'], '#065f46', '11px');
          })()
        : 'No explicit terms acceptance was recorded for this order.').'</div>

    <h3>Customer feedback '.($stars!==''?'<span class="stars">'.$stars.'</span>':'').'</h3>
    <div class="fb">'.$paras.'
      '.($sig !== '' ? '<div style="margin-top:12px;border-top:1px dashed #cbd5e1;padding-top:8px"><span class="muted">Signed,</span><br>'.signature_html($sig, company_sig_spec((int)$order['company_id']), 44, false, $pri).''.sig_stamp_html($meta, '#94a3b8').'</div>' : '').'
    </div>

    <h3>Device, location &amp; IP (captured at submission)</h3>
    <table>'.($ctxRows !== '' ? $ctxRows : '<tr><td class="muted">No device / IP data captured.</td></tr>').'</table>

    <div class="foot">'.$cName.' &middot; ' . brand_name() . ' Dispute Shield &middot; evidence document</div>
    </body></html>';
}

/* Ensure the DISPUTE evidence PDF exists (always regenerated so it reflects the
 * latest captured data). */
function dispute_document(array $company, array $order, array $link): ?array {
    $cid = (int)$company['id']; $uid = (string)$order['uid'];
    if (!in_array((string)$order['status'], ['paid', 'disputed'], true)) return null;
    $ex = db()->prepare('SELECT doc_number FROM documents WHERE order_uid=? AND company_id=? AND type="dispute" LIMIT 1');
    $ex->execute([$uid, $cid]); $row = $ex->fetch();
    $no = $row['doc_number'] ?? next_doc_number($cid, 'dispute');
    $path = docs_dir() . '/' . $uid . '-dispute.pdf';
    if (!render_pdf_to_file(dispute_html($company, $order, $link), $path)) return null;
    if (!$row) db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)')->execute([$uid, $cid, 'dispute', $no, $path, gmdate('c')]);
    else db()->prepare('UPDATE documents SET pdf_path=? WHERE order_uid=? AND company_id=? AND type="dispute"')->execute([$path, $uid, $cid]);
    return ['no' => $no, 'path' => $path];
}


/* Generate + store invoice & receipt PDFs for a paid order. */
function generate_documents(array $company, array $order, array $link): array {
    $cid = (int)$company['id'];
    $uid = $order['uid'];
    $invoiceNo = next_doc_number($cid, 'invoice');
    $receiptNo = next_doc_number($cid, 'receipt');

    // Reuse previously chosen items if present, else pick random services.
    $items = [];
    if (!empty($order['items_json'])) $items = json_decode((string)$order['items_json'], true) ?: [];
    if (!$items) {
        $items = order_line_items($company, $link, (float)$order['amount']);
        db()->prepare('UPDATE orders SET items_json=? WHERE uid=?')->execute([json_encode($items), $uid]);
    }

    $invPath = docs_dir() . '/' . $uid . '-invoice.pdf';
    $rcpPath = docs_dir() . '/' . $uid . '-receipt.pdf';

    render_pdf_to_file(invoice_html($company, $order, $link, $invoiceNo, $items), $invPath);
    render_pdf_to_file(receipt_html($company, $order, $link, $receiptNo, $items, true), $rcpPath);

    $ins = db()->prepare('INSERT INTO documents (order_uid,company_id,type,doc_number,pdf_path,created_at) VALUES (?,?,?,?,?,?)');
    $ins->execute([$uid, $cid, 'invoice', $invoiceNo, $invPath, gmdate('c')]);
    $ins->execute([$uid, $cid, 'receipt', $receiptNo, $rcpPath, gmdate('c')]);

    return ['invoice_no' => $invoiceNo, 'receipt_no' => $receiptNo, 'invoice_pdf' => $invPath, 'receipt_pdf' => $rcpPath, 'items' => $items];
}

function gateway_label_doc(string $g): string {
    return ['paypal'=>'PayPal','authnet'=>'Card (Authorize.net)','nmi'=>'Card (NMI)','card'=>'Card'][$g] ?? strtoupper($g);
}

/* Display name shown as the email sender for customer-facing payment emails, so
 * the receipt looks like it came from the payment provider (PayPal / the card
 * gateway) rather than "FARE PAY". */
function gateway_sender_name(string $g): string {
    return ['paypal'=>'PayPal','nmi'=>'NMI','authnet'=>'Authorize.Net','card'=>'Card Payments'][$g] ?? 'Payments';
}

/* All available document attachments for a single order: receipt + invoice
 * (records copies) plus dispute shield, IP report and feedback letter when they
 * exist. Used for company/admin document emails. */
function order_doc_attachments(array $company, array $order, array $link, string $invNo = '', string $rcpNo = ''): array {
    $tag = substr((string)$order['uid'], 0, 6);
    $atts = [];
    if (!empty($order['receipt_pdf']) && is_file((string)$order['receipt_pdf'])) $atts[] = ['path' => $order['receipt_pdf'], 'name' => 'Receipt-' . ($rcpNo ?: $tag) . '.pdf'];
    if (!empty($order['invoice_pdf']) && is_file((string)$order['invoice_pdf'])) $atts[] = ['path' => $order['invoice_pdf'], 'name' => 'Invoice-' . ($invNo ?: $tag) . '.pdf'];
    if ($disp = dispute_document($company, $order, $link)) $atts[] = ['path' => $disp['path'], 'name' => 'DisputeShield-' . $tag . '.pdf'];
    if ($fb = feedback_document($company, $order, $link)) $atts[] = ['path' => $fb['path'], 'name' => 'IP-Report-' . $tag . '.pdf'];
    if ($fbl = feedback_letter_document($company, $order, $link)) $atts[] = ['path' => $fbl['path'], 'name' => 'Feedback-' . $tag . '.pdf'];
    $names = ['supplier' => 'SupplierInfo', 'txninfo' => 'TransactionInfo', 'fulfillment' => 'ProofOfFulfillment'];
    foreach (review_pack_types($order) as $t) if ($d = paypal_review_document($company, $order, $link, $t)) $atts[] = ['path' => $d['path'], 'name' => $names[$t] . '-' . $tag . '.pdf'];
    return $atts;
}

/* Signed payment-authorization block for PDFs (invoice + receipt). Returns ''
 * when the order has not been signed yet. Includes the signed statement, the
 * cursive signature, the accepted timestamp and the terms version stamp. */
function signed_consent_block(array $order, bool $pageBreak = false): string {
    $sig = trim((string)($order['feedback_signature'] ?? ''));
    if ($sig === '') return '';
    $meta = json_decode((string)($order['feedback_meta'] ?? ''), true) ?: [];
    $terms = trim((string)($meta['terms_text'] ?? '')) !== '' ? (string)$meta['terms_text'] : feedback_terms_text_for_order($order, $sig);
    $tAt = trim((string)($meta['terms_accepted_at'] ?? ''));
    $tAtTxt = sig_local_time($meta); if ($tAtTxt === '' && $tAt !== '') $tAtTxt = date('F j, Y g:i A', strtotime($tAt));
    $ver = trim((string)($meta['terms_version'] ?? '')) !== '' ? (string)$meta['terms_version'] : terms_version_of($terms);
    $ip = trim((string)($meta['ip'] ?? ''));

    // Separate the signed statement (intro) from the clauses, rendered as bullets.
    $tp = terms_intro_and_clauses($terms);
    $intro = $tp['intro'];
    $clauseHtml = terms_bullets_render($tp['clauses'], '#334155', '10.5px');

    $wrapStyle = 'padding:0 26px 20px;' . ($pageBreak ? 'page-break-before:always;' : '');
    $o  = '<div style="' . $wrapStyle . '">';
    $o .= '<div style="position:relative;overflow:hidden;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;background:#f8fafc;">';
    // Subtle diagonal "Authorized & Signed" watermark (premium look, dispute-proof feel).
    $o .= '<div style="position:absolute;top:150px;left:0;width:100%;text-align:center;transform:rotate(-22deg);color:#e6ecf3;font-size:52px;font-weight:bold;letter-spacing:4px;text-transform:uppercase;">Authorized &amp; Signed</div>';
    $o .= '<div style="position:absolute;top:250px;left:0;width:100%;text-align:center;transform:rotate(-22deg);color:#e6ecf3;font-size:22px;font-weight:bold;letter-spacing:8px;text-transform:uppercase;">&#10003; Verified Consent</div>';
    $o .= '<div style="position:relative;">';
    $o .= '<div style="font-size:11px;font-weight:bold;color:#0f172a;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;border-bottom:1px solid #e2e8f0;padding-bottom:6px;">Signed Payment Authorization</div>';
    if ($intro !== '') {
        $o .= '<div style="font-size:11px;line-height:1.6;color:#1e293b;font-style:italic;margin-bottom:10px;page-break-inside:avoid;">&ldquo;' . h($intro) . '&rdquo;</div>';
    }
    if ($clauseHtml !== '') {
        $o .= '<div style="font-size:9px;font-weight:bold;color:#64748b;text-transform:uppercase;letter-spacing:.5px;margin:0 0 4px;">Terms &amp; Conditions of Service</div>';
        $o .= $clauseHtml;
    }
    $o .= '<div style="margin-top:12px;padding-top:8px;border-top:1px solid #e2e8f0;">';
    $o .= '<div style="font-size:10px;color:#64748b;">Signed by</div>';
    $o .= '<div style="margin:2px 0 4px;">' . signature_for_order($order, 26) . '</div>';
    if ($tAtTxt !== '') $o .= '<div style="font-size:10px;color:#64748b;margin-top:3px;">Electronically signed on ' . h($tAtTxt) . '</div>';
    $o .= '<div style="font-size:9.5px;color:#94a3b8;margin-top:2px;">' . ($ip !== '' ? 'IP address ' . h($ip) . ' &middot; ' : '') . 'Terms version ' . h($ver) . '</div>';
    $o .= '</div>';
    $o .= '</div></div></div>';
    return $o;
}

/* Human-readable card / payment-source line for documents, e.g. "VISA **** 4242"
 * or "PayPal account". Returns '' when unknown. ASCII-only so it renders in dompdf. */
function card_line_doc(array $order): string {
    if (!empty($order['ppd'])) return ppd_instrument_label($order['ppd']); // PayPal direct payment: what PayPal says was used
    return card_full_label($order);
}

/* Company notification email body (receipt + invoice attached). */
function docs_email_html(array $company, array $order, array $link, string $invoiceNo, string $receiptNo): string {
    $cur = $order['currency'];
    $amt = h(money((float)$order['amount'], $cur));
    $rows = brand_email_rows($company, [
        'Item' => h($link['title']), 'Prefix' => order_prefix_code($order) !== '' ? h(order_prefix_code($order)) : null, 'Customer' => h($order['customer_name'] ?: '-'), 'Email' => h($order['customer_email'] ?: '-'),
        'Method' => h(strtoupper($order['gateway'])), 'Card' => card_line_doc($order) !== '' ? h(card_line_doc($order)) : null,
        'Transaction' => h($order['txn_id'] ?: '-'), 'Invoice No.' => h($invoiceNo), 'Receipt No.' => h($receiptNo),
        'Date' => h(date('F j, Y g:i A', strtotime((string)$order['created_at']))) . ' UTC',
    ]);
    return brand_email($company, $rows . '<p style="margin:14px 0 0;font-size:12.5px;color:#64748b">The <b>invoice</b>, <b>receipt</b> (with the signed authorization), <b>dispute shield</b>, <b>IP report</b> and the customer <b>feedback</b> are attached as PDF in your document design.</p>',
        ['kicker' => 'Payment confirmation', 'title' => 'New Payment Received', 'hero' => $amt, 'heroLabel' => 'Amount received',
         'intro' => 'Hello ' . h($company['name']) . ', a new payment has just been completed and recorded.', 'preheader' => 'New payment of ' . money((float)$order['amount'], $cur) . ' from ' . ($order['customer_name'] ?: 'a customer')]);
}

/**
 * Called after a payment is confirmed paid. Generates docs (once) and emails
 * the COMPANY. Returns ['ok'=>bool,'error'=>string,'generated'=>bool].
 */
function fulfil_paid_order(int $cid, string $uid): array {
    if (!fulfil_lease_take($uid)) return ['ok' => false, 'error' => 'fulfilment already in progress', 'generated' => false, 'busy' => true];
    try { return fulfil_paid_order_run($cid, $uid); }
    finally { fulfil_lease_release($uid); }
}
function fulfil_paid_order_run(int $cid, string $uid): array {
    @set_time_limit(150);
    $stmt = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=?');
    $stmt->execute([$uid, $cid]);
    $order = $stmt->fetch();
    if (!$order) return ['ok' => false, 'error' => 'order not found', 'generated' => false];
    // Financial safety net: never generate documents/receipts for a non-paid order.
    if (($order['status'] ?? '') !== 'paid') return ['ok' => false, 'error' => 'order not paid', 'generated' => false];
    $company = company_by_id($cid);
    $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?');
    $ls->execute([(int)$order['link_id']]);
    $link = $ls->fetch() ?: ['title' => 'Payment', 'description' => '', 'currency' => $order['currency']];

    $generated = false;
    if (empty($order['invoice_no'])) {
        // Brand-new paid sale: ping the merchant's phone(s) via Web Push FIRST (before the
        // slow PDF work, so a document problem can never swallow the alert). alerted_at
        // guarantees exactly one alert per sale even if fulfilment is retried.
        if (empty($order['alerted_at'])) {
            $mark = db()->prepare('UPDATE orders SET alerted_at=? WHERE uid=? AND (alerted_at IS NULL OR alerted_at=\'\')');
            $mark->execute([gmdate('c'), $uid]);
            if ($mark->rowCount() > 0) { push_notify_sale($company, $order); }
        }
        $docs = generate_documents($company, $order, $link);
        db()->prepare('UPDATE orders SET invoice_no=?, invoice_pdf=?, receipt_pdf=? WHERE uid=?')
            ->execute([$docs['invoice_no'], $docs['invoice_pdf'], $docs['receipt_pdf'], $uid]);
        $order['invoice_no'] = $docs['invoice_no'];
        $order['invoice_pdf'] = $docs['invoice_pdf'];
        $order['receipt_pdf'] = $docs['receipt_pdf'];
        $order['items_json'] = json_encode($docs['items']);
        $generated = true;
    }

    $companyEmail = trim((string)($company['email'] ?? ''));
    if ((int)$order['docs_emailed'] === 1) return ['ok' => true, 'error' => '', 'generated' => $generated];

    // Resolve doc numbers for the email body.
    $invNo = (string)$order['invoice_no'];
    $rq = db()->prepare('SELECT doc_number FROM documents WHERE order_uid=? AND type="receipt" LIMIT 1');
    $rq->execute([$uid]);
    $rcpNo = (string)($rq->fetchColumn() ?: '');

    // Automatic completion (no customer action): adopt the signature + terms, assign the
    // star rating and write the AI feedback BEFORE the document set goes out, so ONE
    // complete copy (receipt, invoice, dispute shield, IP report, feedback) is filed.
    $auto = ['signed' => false, 'feedback' => false, 'rating' => 0];
    if ((string)$order['created_at'] >= auto_feedback_since()) {
        try { $auto = auto_complete_feedback($company, $order, $link, inline_ai_budget()); }
        catch (\Throwable $e) { error_log('[farepay auto-feedback] ' . $uid . ': ' . $e->getMessage()); }
    }
    if ($auto['signed']) {
        // Consent was recorded after the PDFs were built (webhook-confirmed payment):
        // rebuild receipt + invoice so they carry the signed authorization page.
        try {
            $items = json_decode((string)($order['items_json'] ?? ''), true) ?: [];
            if (!empty($order['invoice_pdf'])) render_pdf_to_file(invoice_html($company, $order, $link, $invNo, $items), (string)$order['invoice_pdf']);
            if (!empty($order['receipt_pdf'])) render_pdf_to_file(receipt_html($company, $order, $link, $rcpNo, $items, true), (string)$order['receipt_pdf']);
        } catch (\Throwable $e) { error_log('[farepay consent-pdf] ' . $uid . ': ' . $e->getMessage()); }
    }

    // Copy 1: the company's own registered email (only if set).
    if ($companyEmail !== '' && filter_var($companyEmail, FILTER_VALIDATE_EMAIL)) {
        $html = docs_email_html($company, $order, $link, $invNo, $rcpNo);
        mailer_enqueue($companyEmail, (string)$company['name'],
            order_thread_subject($company, $order),
            $html,
            order_doc_attachments($company, $order, $link, $invNo, $rcpNo), '', 'order-' . $uid);
    }

    // Copy 2: the SMTP/admin mailbox - a full customer record + all documents.
    // Always sent (even when the company has no email) so the copy is never lost.
    send_admin_customer_copy($company, $order, $link, $invNo, $rcpNo);

    // The review itself (stars + letter + signature + IP context) to company + admin.
    if ($auto['feedback']) {
        try { send_feedback_emails($company, $order, $link); }
        catch (\Throwable $e) { error_log('[farepay feedback-mail] ' . $uid . ': ' . $e->getMessage()); }
    }

    db()->prepare('UPDATE orders SET docs_emailed=1, docs_emailed_at=? WHERE uid=?')->execute([gmdate('c'), $uid]);

    // Customers are never emailed: receipts/invoices stay internal (company + admin copies only).
    mail_queue_drain_deferred();
    return ['ok' => true, 'error' => '', 'generated' => $generated];
}

/**
 * Run the paid-order fulfilment (documents, review, emails, phone alert) AFTER the customer's
 * page has been delivered, so a successful payment never waits on PDF / AI / SMTP work.
 * PHP-FPM / LiteSpeed finish the response first; other servers hand it to a separate background
 * request. Only if neither is possible does it run here (as before). The scheduled self-heal is
 * the safety net either way.
 */
function fulfil_paid_order_soon(int $cid, string $uid): void {
    register_shutdown_function(function () use ($cid, $uid) {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        if (!request_finish_for_client() && background_kick('/cron?job=fulfil&uid=' . rawurlencode($uid) . '&token=' . rawurlencode(mail_cron_token()))) return;
        @ignore_user_abort(true);
        try { fulfil_paid_order($cid, $uid); } catch (\Throwable $e) { error_log('[farepay fulfil] ' . $uid . ': ' . $e->getMessage()); }
    });
}

/**
 * Self-healing safety net. Finds paid orders whose documents were never generated
 * or never emailed (e.g. the payment request died after marking the order paid but
 * before fulfilment finished) and completes them. Bounded per call so it never
 * blocks. Returns the number of orders healed.
 */
function fulfil_unfinished_orders(int $limit = 5): int {
    $limit = max(1, min($limit, 25));
    $rows = db()->query(
        'SELECT uid, company_id FROM orders
         WHERE status="paid" AND ((invoice_no IS NULL OR invoice_no="") OR docs_emailed=0)
         ORDER BY created_at DESC LIMIT ' . $limit
    )->fetchAll();
    $healed = 0;
    foreach ($rows as $r) {
        try {
            $res = fulfil_paid_order((int)$r['company_id'], (string)$r['uid']);
            if (!empty($res['ok'])) { $healed++; }
        } catch (\Throwable $e) {
            error_log('[farepay self-heal] ' . $r['uid'] . ': ' . $e->getMessage());
        }
    }
    return $healed;
}

/**
 * Register the self-heal to run AFTER the response is flushed (never blocks the page).
 * Cheap no-op when there is no backlog.
 */
function fulfil_self_heal_deferred(): void {
    // Only as true background work: PHP-FPM / LiteSpeed finish the response first. On
    // other SAPIs the mail-queue background job (/cron?job=mail) heals instead, so a
    // page never blocks on PDF generation or SMTP.
    if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request')) { return; }
    register_shutdown_function(function () {
        if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
        request_finish_for_client();
        @ignore_user_abort(true);
        try {
            $n = (int)db()->query('SELECT COUNT(*) FROM orders WHERE status="paid" AND ((invoice_no IS NULL OR invoice_no="") OR docs_emailed=0)')->fetchColumn();
            if ($n > 0) { fulfil_unfinished_orders(5); }
            if (auto_feedback_pending_count() > 0) { auto_feedback_heal(3); }
        } catch (\Throwable $e) {
            error_log('[farepay self-heal] ' . $e->getMessage());
        }
    });
}
