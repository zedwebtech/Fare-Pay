<?php
declare(strict_types=1);
/* Company-branded transactional emails: every mail a company sends shares its document
 * design (palette, logo, head font, signature style). Inline images are data URIs - the
 * mailer turns them into CID attachments at send time (lib/mail.php). */

function brand_email_palette(array $company): array {
    $cid = (int)($company['id'] ?? 0);
    $d = $cid > 0 ? company_doc_design($cid) : null;
    $pal = $d['inv']['pal'] ?? ['pri' => '#4f46e5', 'dark' => '#3730a3', 'accent' => '#6366f1', 'soft' => '#eef2ff'];
    $head = $d['inv']['head_font'] ?? 'Sans';
    $font = $head === 'Playfair' ? "Georgia,'Times New Roman',serif" : ($head === 'Bebas' ? "'Arial Narrow',Arial,sans-serif" : "'Segoe UI',Helvetica,Arial,sans-serif");
    $variant = $d ? (crc32((string)($d['inv']['family'] ?? '') . '|' . (string)($d['rcp']['family'] ?? '')) % 3) : 0;
    return ['pri' => $pal['pri'], 'dark' => $pal['dark'], 'acc' => $pal['accent'], 'soft' => $pal['soft'], 'headFont' => $font, 'variant' => $variant,
            'tag' => trim((string)($d['inv']['tagline'] ?? '')) ?: 'Thank you for your business.', 'sig' => $d['sig'] ?? design_sig_default()];
}

function brand_email_logo(array $company, string $h = '44px', bool $chip = true): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (strpos($logo, 'data:image') !== 0) return '';
    $img = '<img src="' . $logo . '" alt="' . h((string)$company['name']) . '" height="' . (int)$h . '" style="height:' . $h . ';max-width:180px;display:block;border:0">';
    return $chip ? '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse"><tr><td style="background:#ffffff;border-radius:10px;padding:7px 10px">' . $img . '</td></tr></table>' : $img;
}

/* $opts: title (header line), kicker (small line above the title), hero (big figure, e.g. amount),
 *        heroLabel, intro (first paragraph), accent (override colour: e.g. red for failures), preheader */
function brand_email(array $company, string $body, array $opts = []): string {
    $p = brand_email_palette($company);
    $pri = $opts['accent'] ?? $p['pri']; $dark = $p['dark']; $soft = $p['soft']; $hf = $p['headFont'];
    $name = h((string)($company['name'] ?? '' . brand_name() . ''));
    $title = h((string)($opts['title'] ?? ''));
    $kicker = h((string)($opts['kicker'] ?? ''));
    $hero = (string)($opts['hero'] ?? ''); $heroLabel = h((string)($opts['heroLabel'] ?? ''));
    $intro = (string)($opts['intro'] ?? '');
    $logo = brand_email_logo($company, '42px', $p['variant'] !== 1);
    $contact = implode(' &nbsp;&middot;&nbsp; ', array_filter([h((string)($company['address'] ?? '')), h((string)($company['phone'] ?? '')), h((string)($company['email'] ?? ''))], fn($v) => $v !== ''));

    if ($p['variant'] === 1) {         // white header, colour top rule, logo left
        $header = '<tr><td style="background:#ffffff;border-top:6px solid ' . $pri . ';padding:22px 28px 10px"><table width="100%" cellpadding="0" cellspacing="0"><tr><td style="vertical-align:middle">' . $logo . '</td><td style="text-align:right;vertical-align:middle;font-family:' . $hf . ';font-size:18px;font-weight:bold;color:' . $dark . '">' . $name . '</td></tr></table>'
            . ($kicker !== '' ? '<div style="margin-top:18px;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:' . $pri . ';font-weight:bold">' . $kicker . '</div>' : '')
            . ($title !== '' ? '<div style="margin-top:4px;font-family:' . $hf . ';font-size:26px;font-weight:bold;color:#0f172a;line-height:1.2">' . $title . '</div>' : '') . '</td></tr>';
    } elseif ($p['variant'] === 2) {   // dark header
        $header = '<tr><td style="background:' . $dark . ';padding:24px 28px"><table width="100%" cellpadding="0" cellspacing="0"><tr><td style="vertical-align:middle">' . $logo . '</td><td style="text-align:right;vertical-align:middle;font-family:' . $hf . ';font-size:17px;font-weight:bold;color:#ffffff">' . $name . '</td></tr></table>'
            . ($kicker !== '' ? '<div style="margin-top:20px;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:' . $p['acc'] . ';font-weight:bold">' . $kicker . '</div>' : '')
            . ($title !== '' ? '<div style="margin-top:4px;font-family:' . $hf . ';font-size:26px;font-weight:bold;color:#ffffff;line-height:1.2">' . $title . '</div>' : '') . '</td></tr><tr><td style="height:5px;background:' . $pri . ';font-size:0;line-height:0">&nbsp;</td></tr>';
    } else {                            // full colour header
        $header = '<tr><td style="background:' . $pri . ';padding:24px 28px"><table width="100%" cellpadding="0" cellspacing="0"><tr><td style="vertical-align:middle">' . $logo . '</td><td style="text-align:right;vertical-align:middle;font-family:' . $hf . ';font-size:17px;font-weight:bold;color:#ffffff">' . $name . '</td></tr></table>'
            . ($kicker !== '' ? '<div style="margin-top:20px;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#ffffff;opacity:.85;font-weight:bold">' . $kicker . '</div>' : '')
            . ($title !== '' ? '<div style="margin-top:4px;font-family:' . $hf . ';font-size:26px;font-weight:bold;color:#ffffff;line-height:1.2">' . $title . '</div>' : '') . '</td></tr>';
    }
    $heroHtml = $hero !== '' ? '<table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px"><tr><td style="background:' . $soft . ';border-left:5px solid ' . $pri . ';border-radius:0 12px 12px 0;padding:14px 18px">'
        . ($heroLabel !== '' ? '<div style="font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:' . $dark . ';font-weight:bold">' . $heroLabel . '</div>' : '')
        . '<div style="font-family:' . $hf . ';font-size:30px;font-weight:bold;color:' . $pri . ';line-height:1.2">' . $hero . '</div></td></tr></table>' : '';
    $pre = isset($opts['preheader']) ? '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;color:#ffffff">' . h((string)$opts['preheader']) . '</div>' : '';

    return $pre . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 10px;font-family:\'Segoe UI\',Helvetica,Arial,sans-serif"><tr><td align="center">'
        . '<table width="620" cellpadding="0" cellspacing="0" style="max-width:620px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb">' . $header
        . '<tr><td style="padding:24px 28px;font-size:14px;color:#1f2937;line-height:1.6">' . ($intro !== '' ? '<p style="margin:0 0 16px">' . $intro . '</p>' : '') . $heroHtml . $body . '</td></tr>'
        . '<tr><td style="background:' . $soft . ';padding:16px 28px;font-size:11px;color:#64748b;line-height:1.7"><div style="font-family:' . $hf . ';font-size:13px;font-weight:bold;color:' . $dark . '">' . $name . '</div>' . ($contact !== '' ? '<div>' . $contact . '</div>' : '') . '<div style="color:#94a3b8;margin-top:4px;font-style:italic">' . h($p['tag']) . '</div></td></tr>'
        . '</table></td></tr></table>';
}

/* Key/value rows styled for the company. */
function brand_email_rows(array $company, array $rows): string {
    $p = brand_email_palette($company);
    $o = '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13.5px;margin:0 0 6px">';
    foreach ($rows as $k => $v) {
        if ($v === null || trim((string)$v) === '') continue;
        $o .= '<tr><td style="padding:7px 0;color:#64748b;border-bottom:1px solid ' . $p['soft'] . ';width:40%;vertical-align:top">' . h((string)$k) . '</td><td style="padding:7px 0;text-align:right;font-weight:600;color:#0f172a;border-bottom:1px solid ' . $p['soft'] . '">' . $v . '</td></tr>';
    }
    return $o . '</table>';
}

/* Section heading + optional button, all in brand colours. */
function brand_email_heading(array $company, string $text): string {
    $p = brand_email_palette($company);
    return '<div style="margin:18px 0 8px;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:' . $p['pri'] . ';font-weight:bold">' . h($text) . '</div>';
}
function brand_email_button(array $company, string $label, string $url, ?string $color = null): string {
    $p = brand_email_palette($company);
    return '<p style="margin:18px 0"><a href="' . h($url) . '" style="display:inline-block;background:' . ($color ?? $p['pri']) . ';color:#ffffff;font-weight:bold;text-decoration:none;padding:12px 24px;border-radius:30px;font-size:14px">' . h($label) . '</a></p>';
}

/* The customer's signature in the company's Adopt & Sign style, as an image. */
function brand_email_signature(array $company, string $name): string {
    if (trim($name) === '') return '';
    $p = brand_email_palette($company);
    $png = signature_png_data_uri($name, $p['sig'], 44);
    if ($png === '') return '<span style="font-family:\'Brush Script MT\',cursive;font-size:30px;color:' . h($p['sig']['ink'] ?? '#1e3a8a') . '">' . h($name) . '</span>';
    return '<img src="' . $png . '" alt="' . h($name) . '" style="display:block;max-width:100%;height:auto;border:0">';
}
