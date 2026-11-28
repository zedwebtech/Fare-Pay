<?php
declare(strict_types=1);
/* Platform wordmark: bubbly cartoon letters of brand_name() with the plane mascot.
 * Web pages use the HTML version (styled in assets/tw-input.css); e-mails use a PNG drawn with GD. */

function brand_wordmark_html(string $cls = 'pl-wm-md', bool $plane = true, string $tid = 'brand-wordmark', string $planeTid = ''): string {
    $t = '';
    foreach (preg_split('/\s+/', trim(brand_name())) ?: [brand_name()] as $i => $w) $t .= '<span class="pl-wm-word pl-wm-c' . ($i % 4) . '">' . h($w) . '</span>';
    return '<span class="pl-wordmark ' . $cls . '" data-testid="' . $tid . '">' . ($plane ? pl_mascot('plane', 'pl-wm-plane pl-logo', $planeTid) : '')
        . '<span class="pl-wm-text">' . $t . '</span></span>';
}

/* PNG of the wordmark (plane + letters), cached per brand name. */
function brand_wordmark_png(): string {
    $brand = brand_name();
    $file = DATA_DIR . '/cache/brand-wordmark-' . md5($brand . '|v1') . '.png';
    if (is_file($file)) return $file;
    @mkdir(dirname($file), 0775, true);
    foreach (glob(DATA_DIR . '/cache/brand-wordmark-*.png') ?: [] as $old) @unlink($old);
    $font = APP_ROOT . '/assets/fonts/Fredoka-Bold.ttf';
    $size = 58; $stroke = 6; $drop = 7; $pad = 14; $gap = 18; $ph = 118;
    $plane = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp(APP_ROOT . '/assets/mascots/plane.webp') : false;
    $pw = $plane ? (int)round(imagesx($plane) * $ph / imagesy($plane)) : 0;
    $words = preg_split('/\s+/', trim($brand)) ?: [$brand];
    $boxes = []; $tw = 0; $top = 0; $bot = 0; $space = (int)($size * 0.4);
    foreach ($words as $w) { $b = imagettfbbox($size, 0, $font, $w); $boxes[] = $b; $tw += $b[2] - $b[0]; $top = min($top, $b[7]); $bot = max($bot, $b[1]); }
    $tw += $space * (count($words) - 1);
    $th = $bot - $top;
    $W = $pad * 2 + $pw + ($pw ? $gap : 0) + $tw + $stroke * 2 + $drop;
    $H = max($ph, $th + $stroke * 2 + $drop) + $pad * 2;
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, false); imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagealphablending($im, true);
    if ($plane) imagecopyresampled($im, $plane, $pad, (int)(($H - $ph) / 2), 0, 0, $pw, $ph, imagesx($plane), imagesy($plane));
    $ink = imagecolorallocate($im, 15, 23, 42);
    $cols = [[14, 165, 233], [251, 191, 36], [251, 113, 133], [52, 211, 153]];
    $x = $pad + $pw + ($pw ? $gap : 0) + $stroke;
    $base = (int)(($H - $th - $drop) / 2) - $top;
    foreach ($words as $i => $w) {
        $xx = $x - $boxes[$i][0];
        foreach ([$drop, 0] as $off) {
            foreach ([$stroke, $stroke / 2] as $r) {
                for ($a = 0; $a < 360; $a += 20) imagettftext($im, $size, 0, (int)round($xx + $off + $r * cos(deg2rad($a))), (int)round($base + $off + $r * sin(deg2rad($a))), $ink, $font, $w);
            }
            imagettftext($im, $size, 0, $xx + $off, $base + $off, $ink, $font, $w);
        }
        [$r, $g, $b] = $cols[$i % 4];
        imagettftext($im, $size, 0, $xx, $base, imagecolorallocate($im, $r, $g, $b), $font, $w);
        $x += ($boxes[$i][2] - $boxes[$i][0]) + $space;
    }
    imagepng($im, $file);
    return $file;
}

/* Wordmark for e-mails (data URI - the mailer turns it into an inline CID image). */
function brand_wordmark_email(int $h = 46): string {
    try { $png = (string)file_get_contents(brand_wordmark_png()); } catch (\Throwable $e) { $png = ''; }
    if ($png === '') return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:24px;font-weight:bold;color:#0284c7">' . h(brand_name()) . '</div>';
    return '<img src="data:image/png;base64,' . base64_encode($png) . '" alt="' . h(brand_name()) . '" height="' . $h . '" style="height:' . $h . 'px;width:auto;display:block;border:0">';
}

function brand_email_head(): string {
    return '<div style="margin:0 0 20px;padding-bottom:16px;border-bottom:2px solid #0f172a">' . brand_wordmark_email() . '</div>';
}
