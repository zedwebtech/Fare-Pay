<?php
declare(strict_types=1);
/* Per-company document design: invoice / receipt layout families, AI-chosen palette +
 * watermark, and the "Adopt & Sign" signature style. Stored per company in settings
 * (key doc_design) and consumed by lib/doclayouts.php + the signature helpers below. */

const DESIGN_SETTING_KEY = 'doc_design';

function design_invoice_families(): array {
    return [
        'aurora'    => ['name' => 'Aurora Band',     'desc' => 'full-width colour band header with logo chip, large INVOICE title, rounded info cards'],
        'sidebar'   => ['name' => 'Studio Sidebar',  'desc' => 'dark left column holding the company block and totals, airy content on the right'],
        'ledger'    => ['name' => 'Classic Ledger',  'desc' => 'serif display title, double rules, traditional ledger table'],
        'ribbon'    => ['name' => 'Corner Ribbon',   'desc' => 'diagonal PAID ribbon in the corner, slim accent lines, oversized invoice number'],
        'minimal'   => ['name' => 'Gallery Minimal', 'desc' => 'generous whitespace, hairline rules, one huge total'],
        'blocks'    => ['name' => 'Colour Blocks',   'desc' => 'tinted information blocks in a grid, bold filled table header'],
        'monogram'  => ['name' => 'Monogram',        'desc' => 'giant company initial as watermark, bottom accent band footer'],
        'split'     => ['name' => 'Split Card',      'desc' => 'coloured upper half with a white card overlapping it'],
        'outline'   => ['name' => 'Framed Outline',  'desc' => 'double page frame in the brand colour, centred header, round seal'],
        'editorial' => ['name' => 'Editorial',       'desc' => 'magazine style: condensed display type, numbered items, two-column meta'],
        'corner'    => ['name' => 'Corner Fold',     'desc' => 'two-tone folded colour corner at top right, rule-topped info columns, right-bar total'],
        'vertical'  => ['name' => 'Vertical Spine',  'desc' => 'tinted spine down the left edge with INVOICE set vertically, invoice number chip'],
        'pastel'    => ['name' => 'Pastel Column',   'desc' => 'soft tinted left column holding company, dates and payment; airy content column'],
        'boxed'     => ['name' => 'Boxed Card',      'desc' => 'the whole invoice inside one rounded card with a coloured header strip and pill total'],
        'timeline'  => ['name' => 'Timeline',        'desc' => 'items as a numbered vertical timeline beside a dark total card'],
        'duotone'   => ['name' => 'Duotone',         'desc' => 'tinted upper block with a huge amount at right, white item area, dark footer bar'],
        'stub'      => ['name' => 'Tear-off Stub',   'desc' => 'classic header and table with a scissors cut line and a tinted payment stub'],
        'swiss'     => ['name' => 'Swiss Grid',      'desc' => 'international typographic style: black rules, uppercase labels, one colour square'],
        'diagonal'  => ['name' => 'Diagonal Slash',  'desc' => 'wide tilted colour band behind a white header, accent line, rounded table'],
        'badge'     => ['name' => 'Centre Badge',    'desc' => 'round logo badge and contact chips centred, pill title, pill total'],
    ];
}
function design_receipt_families(): array {
    return [
        'ticket'    => ['name' => 'Ticket',         'desc' => 'centred ticket with check badge, dashed tear line and amount panel'],
        'band'      => ['name' => 'Header Band',    'desc' => 'coloured header band, tinted amount panel, clean detail rows'],
        'statement' => ['name' => 'Statement',      'desc' => 'centred serif statement with ruled amount'],
        'grid'      => ['name' => 'Detail Grid',    'desc' => 'dark header, amount pill, two-column detail grid'],
        'card'      => ['name' => 'Payment Card',   'desc' => 'credit-card style coloured tile with the amount, details below'],
        'stripe'    => ['name' => 'Side Stripe',    'desc' => 'vertical brand stripe, oversized amount, left-aligned rows'],
        'stamp'     => ['name' => 'Stamped',        'desc' => 'minimal sheet with a large round PAID stamp'],
        'dark'      => ['name' => 'Night Mode',     'desc' => 'dark panel receipt with light text and accent amount'],
        'split'     => ['name' => 'Split Tone',     'desc' => 'coloured top half, white rows card overlapping'],
        'compact'   => ['name' => 'Compact Slip',   'desc' => 'narrow POS-style slip with monospace reference block'],
        'boarding'  => ['name' => 'Boarding Pass',  'desc' => 'wide pass with a dashed tear stub carrying the seal and a barcode'],
        'folder'    => ['name' => 'Folder Tab',     'desc' => 'file-folder tab on a white sheet, amount inside a ring badge'],
        'ruled'     => ['name' => 'Receipt Book',   'desc' => 'paper receipt-book lines: received from, the sum of, for, paid by'],
        'checkbadge'=> ['name' => 'Check Badge',    'desc' => 'big ring check mark, payment successful headline, tinted detail tiles'],
        'sideband'  => ['name' => 'Side Band',      'desc' => 'coloured left band with amount and PAID, personal thank-you headline'],
        'steps'     => ['name' => 'Progress Steps', 'desc' => 'three completed steps in a tinted strip, centred amount'],
        'tag'       => ['name' => 'Price Tag',      'desc' => 'tilted price-tag shape holding the amount, two-column details'],
        'letter'    => ['name' => 'Letter',         'desc' => 'formal confirmation letter with letterhead, prose and a tinted summary box'],
        'frame'     => ['name' => 'Ornate Frame',   'desc' => 'double fine frame with corner blocks, centred serif receipt'],
        'modern'    => ['name' => 'Modern Pills',   'desc' => 'oversized amount top-left, pill-shaped labels, right-aligned footer'],
    ];
}
function design_sig_fonts(): array {
    return [
        'greatvibes'  => ['file' => 'GreatVibes-Regular.ttf',         'label' => 'Great Vibes',           'scale' => 1.00],
        'allura'      => ['file' => 'Allura-Regular.ttf',             'label' => 'Allura',                'scale' => 1.05],
        'alexbrush'   => ['file' => 'AlexBrush-Regular.ttf',          'label' => 'Alex Brush',            'scale' => 1.05],
        'sacramento'  => ['file' => 'Sacramento-Regular.ttf',         'label' => 'Sacramento',            'scale' => 1.12],
        'parisienne'  => ['file' => 'Parisienne-Regular.ttf',         'label' => 'Parisienne',            'scale' => 1.00],
        'mrdafoe'     => ['file' => 'MrDafoe-Regular.ttf',            'label' => 'Mr Dafoe',              'scale' => 0.95],
        'muellerhoff' => ['file' => 'HerrVonMuellerhoff-Regular.ttf', 'label' => 'Herr Von Muellerhoff',  'scale' => 1.45],
        'doulaise'    => ['file' => 'MonsieurLaDoulaise-Regular.ttf', 'label' => 'Monsieur La Doulaise',  'scale' => 1.30],
        'homemade'    => ['file' => 'HomemadeApple-Regular.ttf',      'label' => 'Homemade Apple',        'scale' => 0.72],
        'yellowtail'  => ['file' => 'Yellowtail-Regular.ttf',         'label' => 'Yellowtail',            'scale' => 0.95],
        'qwigley'     => ['file' => 'Qwigley-Regular.ttf',            'label' => 'Qwigley',               'scale' => 1.40],
        'arizonia'    => ['file' => 'Arizonia-Regular.ttf',           'label' => 'Arizonia',              'scale' => 1.05],
        'satisfy'     => ['file' => 'Satisfy-Regular.ttf',            'label' => 'Satisfy',               'scale' => 0.95],
        'cookie'      => ['file' => 'Cookie-Regular.ttf',             'label' => 'Cookie',                'scale' => 1.00],
        'marck'       => ['file' => 'MarckScript-Regular.ttf',        'label' => 'Marck Script',          'scale' => 0.95],
        'kaushan'     => ['file' => 'KaushanScript-Regular.ttf',      'label' => 'Kaushan Script',        'scale' => 0.85],
        'pacifico'    => ['file' => 'Pacifico-Regular.ttf',           'label' => 'Pacifico',              'scale' => 0.80],
    ];
}
function design_sig_flourishes(): array {
    return ['none' => 'Clean', 'swash' => 'Swash underline', 'dot' => 'Rule & dot', 'double' => 'Double rule', 'stamp' => 'E-signed stamp'];
}
/* Display fonts embedded in PDFs (base64) and served to the admin UI. */
function design_display_fonts(): array {
    return [
        'Playfair' => 'PlayfairDisplay.ttf',
        'PoppinsB' => 'Poppins-SemiBold.ttf',
        'Bebas'    => 'BebasNeue-Regular.ttf',
    ];
}

/* ---------------- storage ---------------- */
function company_doc_design(int $cid): ?array {
    static $cache = [];
    $k = $cid . ':' . ($GLOBALS['__design_cache_bust'] ?? 0);
    if (array_key_exists($k, $cache)) return $cache[$k];
    $raw = (string)setting_get($cid, DESIGN_SETTING_KEY, '');
    $d = $raw !== '' ? json_decode($raw, true) : null;
    return $cache[$k] = (is_array($d) && isset($d['inv'], $d['rcp'], $d['sig'])) ? $d : null;
}
function company_doc_design_save(int $cid, array $design, string $by = 'admin'): array {
    $inv = design_validate_spec('inv', (array)($design['inv'] ?? []));
    $rcp = design_validate_spec('rcp', (array)($design['rcp'] ?? []));
    $sig = design_validate_spec('sig', (array)($design['sig'] ?? []));
    if (!$inv || !$rcp || !$sig) throw new InvalidArgumentException('Incomplete document design.');
    $d = ['inv' => $inv, 'rcp' => $rcp, 'sig' => $sig, 'by' => $by, 'at' => gmdate('c')];
    setting_set($cid, DESIGN_SETTING_KEY, json_encode($d, JSON_UNESCAPED_SLASHES));
    design_reset_caches();
    return $d;
}
function design_reset_caches(): void {
    // company_design() and company_doc_design() cache per request; a save must be visible at once.
    $GLOBALS['__design_cache_bust'] = ($GLOBALS['__design_cache_bust'] ?? 0) + 1;
}
function design_hex(?string $v, string $fallback): string {
    $v = trim((string)$v);
    if (preg_match('/^#?([0-9a-fA-F]{6})$/', $v, $m)) return '#' . strtolower($m[1]);
    return $fallback;
}
function design_validate_spec(string $kind, array $s): ?array {
    if ($kind === 'sig') {
        $fonts = design_sig_fonts(); $fl = design_sig_flourishes();
        $font = (string)($s['font'] ?? ''); if (!isset($fonts[$font])) return null;
        $flo = (string)($s['flourish'] ?? 'none'); if (!isset($fl[$flo])) $flo = 'none';
        return ['font' => $font, 'flourish' => $flo, 'ink' => design_hex($s['ink'] ?? null, '#1e3a8a'),
                'slant' => max(-6, min(6, (int)($s['slant'] ?? 0))), 'name' => mb_substr(trim((string)($s['name'] ?? $fonts[$font]['label'])), 0, 40)];
    }
    $fams = $kind === 'inv' ? design_invoice_families() : design_receipt_families();
    $fam = (string)($s['family'] ?? ''); if (!isset($fams[$fam])) return null;
    $p = (array)($s['pal'] ?? []);
    $pri = design_hex($p['pri'] ?? null, '#1d4ed8');
    $pal = ['pri' => $pri, 'dark' => design_hex($p['dark'] ?? null, design_shade($pri, -0.14)),
            'accent' => design_hex($p['accent'] ?? null, design_shade($pri, 0.14)), 'soft' => design_hex($p['soft'] ?? null, design_tint($pri))];
    $wm = (string)($s['wm'] ?? 'logo'); if (!in_array($wm, ['logo', 'text', 'monogram', 'none'], true)) $wm = 'logo';
    return ['family' => $fam, 'name' => mb_substr(trim((string)($s['name'] ?? $fams[$fam]['name'])), 0, 48), 'pal' => $pal, 'wm' => $wm,
            'wm_text' => mb_substr(trim((string)($s['wm_text'] ?? '')), 0, 40), 'tagline' => mb_substr(trim((string)($s['tagline'] ?? '')), 0, 90),
            'head_font' => in_array((string)($s['head_font'] ?? ''), ['Playfair', 'Poppins', 'Bebas', 'Sans'], true) ? (string)$s['head_font'] : 'Sans'];
}
function design_shade(string $hex, float $dl): string {
    [$h, $s, $l] = rgb_to_hsl(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
    return hsl_to_hex($h, min(0.95, $s + ($dl < 0 ? 0.05 : 0.08)), max(0.12, min(0.7, $l + $dl)));
}
function design_tint(string $hex): string {
    [$h, $s] = rgb_to_hsl(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
    return hsl_to_hex($h, min(0.55, max(0.2, $s)), 0.955);
}

/* Which layouts / signature styles other companies already use -> hidden from new pickers. */
function design_taken(int $exceptCid = 0): array {
    $taken = ['inv' => [], 'rcp' => [], 'sig' => [], 'sigfont' => []];
    $st = db()->prepare('SELECT s.company_id, s.svalue, c.name FROM settings s JOIN companies c ON c.id=s.company_id WHERE s.skey=? AND s.company_id<>?');
    $st->execute([DESIGN_SETTING_KEY, $exceptCid]);
    foreach ($st->fetchAll() as $r) {
        $d = json_decode((string)$r['svalue'], true); if (!is_array($d)) continue;
        $n = (string)$r['name'];
        if (!empty($d['inv']['family'])) $taken['inv'][$d['inv']['family']] = $n;
        if (!empty($d['rcp']['family'])) $taken['rcp'][$d['rcp']['family']] = $n;
        if (!empty($d['sig']['font'])) { $taken['sig'][$d['sig']['font'] . ':' . ($d['sig']['flourish'] ?? 'none')] = $n; $taken['sigfont'][$d['sig']['font']] = $n; }
    }
    return $taken;
}

/* ---------------- palette generation (no AI needed) ---------------- */
function design_palette_variants(?string $brandHex, int $seed, int $n = 5): array {
    if ($brandHex && preg_match('/^#[0-9a-f]{6}$/i', $brandHex)) {
        [$h, $s, $l] = rgb_to_hsl(hexdec(substr($brandHex, 1, 2)), hexdec(substr($brandHex, 3, 2)), hexdec(substr($brandHex, 5, 2)));
    } else { $h = ($seed * 47) % 360; $s = 0.62; $l = 0.42; }
    $s = max(0.45, min(0.85, $s)); $l = max(0.32, min(0.48, $l));
    $shifts = [0, 32, -28, 180, 150, -150, 75, -75];
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $hh = fmod($h + $shifts[$i % count($shifts)] + 360, 360);
        $ss = $i === 3 ? max(0.4, $s - 0.1) : $s;
        $pri = hsl_to_hex($hh, $ss, $l);
        $out[] = ['pri' => $pri, 'dark' => hsl_to_hex($hh, min(0.95, $ss + 0.05), max(0.16, $l - 0.14)),
                  'accent' => hsl_to_hex(fmod($hh + 18, 360), min(0.95, $ss + 0.1), min(0.62, $l + 0.14)), 'soft' => hsl_to_hex($hh, min(0.5, $ss), 0.955)];
    }
    return $out;
}

/* Free layouts first; once every family is used, the least-used ones come back as colour variants. */
function design_pick_families(array $all, array $taken, int $n, int $seed): array {
    $free = array_values(array_diff(array_keys($all), array_keys($taken)));
    srand($seed); shuffle($free); srand();
    $pick = array_slice($free, 0, $n);
    if (count($pick) < $n) {
        $rest = array_values(array_diff(array_keys($all), $pick));
        srand($seed + 1); shuffle($rest); srand();
        $pick = array_merge($pick, array_slice($rest, 0, $n - count($pick)));
    }
    return $pick;
}

/* The 5 + 5 + 10 proposals for a company (AI designer with a deterministic safety net). */
function design_options(array $ctx, int $exceptCid = 0, bool $useAi = true): array {
    $name = trim((string)($ctx['name'] ?? 'Company')) ?: 'Company';
    $logo = (string)($ctx['logo'] ?? '');
    $brand = logo_brand_color($logo);
    $seed = crc32($name . '|' . substr($logo, 0, 64) . '|' . date('YmdHi'));
    $taken = design_taken($exceptCid);
    $invF = design_pick_families(design_invoice_families(), $taken['inv'], 5, $seed);
    $rcpF = design_pick_families(design_receipt_families(), $taken['rcp'], 5, $seed + 7);
    $sigFonts = design_pick_families(design_sig_fonts(), $taken['sigfont'], 10, $seed + 13);
    $pals = design_palette_variants($brand, $seed, 5);
    $flourishes = array_keys(design_sig_flourishes());
    $initial = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'C', 0, 1));
    $heads = ['Playfair', 'Poppins', 'Sans', 'Bebas', 'Playfair'];

    $ai = ($useAi && ai_available()) ? design_ai_specs($ctx, $invF, $rcpF, $sigFonts, $brand) : null;

    $inv = []; $rcp = []; $sig = [];
    foreach ($invF as $i => $fam) {
        $a = $ai['invoices'][$i] ?? [];
        $spec = design_validate_spec('inv', ['family' => $fam, 'name' => $a['name'] ?? design_invoice_families()[$fam]['name'],
            'pal' => is_array($a['pal'] ?? null) ? $a['pal'] : $pals[$i], 'wm' => $a['wm'] ?? ($logo !== '' ? 'logo' : ($i % 2 ? 'monogram' : 'text')),
            'wm_text' => $a['wm_text'] ?? strtoupper($name), 'tagline' => $a['tagline'] ?? '', 'head_font' => $a['head_font'] ?? $heads[$i % 5]]);
        $spec['taken_by'] = $taken['inv'][$fam] ?? ''; $inv[] = $spec;
    }
    foreach ($rcpF as $i => $fam) {
        $a = $ai['receipts'][$i] ?? [];
        $spec = design_validate_spec('rcp', ['family' => $fam, 'name' => $a['name'] ?? design_receipt_families()[$fam]['name'],
            'pal' => is_array($a['pal'] ?? null) ? $a['pal'] : $pals[($i + 2) % 5], 'wm' => $a['wm'] ?? ($logo !== '' ? 'logo' : 'monogram'),
            'wm_text' => $a['wm_text'] ?? strtoupper($name), 'tagline' => $a['tagline'] ?? '', 'head_font' => $a['head_font'] ?? $heads[($i + 1) % 5]]);
        $spec['taken_by'] = $taken['rcp'][$fam] ?? ''; $rcp[] = $spec;
    }
    $inks = ['#1e3a8a', '#0f172a', '#312e81', '#1e293b', '#7c2d12', '#064e3b', '#4a044e', '#1e40af', '#334155', '#581c87'];
    foreach ($sigFonts as $i => $font) {
        $a = $ai['signatures'][$i] ?? [];
        $flo = $a['flourish'] ?? $flourishes[$i % count($flourishes)];
        // never re-offer an exact font+flourish pair another company signs with
        if (isset($taken['sig'][$font . ':' . $flo])) { foreach ($flourishes as $f2) { if (!isset($taken['sig'][$font . ':' . $f2])) { $flo = $f2; break; } } }
        $spec = design_validate_spec('sig', ['font' => $font, 'flourish' => $flo, 'ink' => $a['ink'] ?? $inks[$i % 10], 'slant' => $a['slant'] ?? (($i % 3) - 1) * 2,
            'name' => $a['name'] ?? design_sig_fonts()[$font]['label']]);
        $spec['taken_by'] = $taken['sigfont'][$font] ?? ''; $sig[] = $spec;
    }
    // Designer's pick (slot 0): prefer the flourish used by the fewest other companies so signatures differ in shape, not just font.
    if ($sig) {
        $use = array_fill_keys($flourishes, 0);
        foreach (array_keys($taken['sig']) as $k) { $f = substr($k, strpos($k, ':') + 1); if (isset($use[$f])) $use[$f]++; }
        $best = $sig[0]['flourish'];
        foreach ($use as $f => $n) if ($n < $use[$best] && !isset($taken['sig'][$sig[0]['font'] . ':' . $f])) $best = $f;
        if (!isset($taken['sig'][$sig[0]['font'] . ':' . $best])) $sig[0]['flourish'] = $best;
    }
    return ['invoices' => $inv, 'receipts' => $rcp, 'signatures' => $sig, 'ai' => $ai !== null, 'brand' => $brand, 'initial' => $initial];
}

/* Ask the LLM for palettes, watermark wording, typographic choice and signature inks. Returns null on any failure. */
function design_ai_specs(array $ctx, array $invF, array $rcpF, array $sigFonts, ?string $brand): ?array {
    $name = trim((string)($ctx['name'] ?? 'Company'));
    $services = array_slice(array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($ctx['services'] ?? ''))))), 0, 12);
    $invDesc = []; foreach ($invF as $f) $invDesc[] = $f . ' = ' . design_invoice_families()[$f]['desc'];
    $rcpDesc = []; foreach ($rcpF as $f) $rcpDesc[] = $f . ' = ' . design_receipt_families()[$f]['desc'];
    $sigDesc = []; foreach ($sigFonts as $f) $sigDesc[] = $f . ' (' . design_sig_fonts()[$f]['label'] . ')';
    $system = 'You are a senior brand and print designer. You answer with STRICT JSON only - no prose, no markdown fences.';
    $prompt = "Design the billing documents for the company \"{$name}\"" . ($services ? ' which offers: ' . implode('; ', $services) : '') . '.'
        . ($brand ? " The logo's dominant colour is {$brand}; base at least two palettes on it and make the others deliberately different (complementary, deep neutral with the brand as accent, warm, cool)." : ' There is no logo colour: invent five distinct professional palettes.')
        . "\nReturn JSON with exactly this shape:\n"
        . '{"invoices":[5 items in THIS order of layouts: ' . implode(' | ', $invDesc) . '],"receipts":[5 items in THIS order: ' . implode(' | ', $rcpDesc) . '],"signatures":[10 items in THIS order of handwriting fonts: ' . implode(', ', $sigDesc) . ']}'
        . "\nEach invoice/receipt item: {\"family\":\"<the layout id in that slot>\",\"name\":\"<2-3 word style name>\",\"pal\":{\"pri\":\"#hex\",\"dark\":\"#hex (darker shade of pri)\",\"accent\":\"#hex\",\"soft\":\"#hex (very light tint for backgrounds, L>93%)\"},\"wm\":\"logo|text|monogram\",\"wm_text\":\"<2-3 word watermark phrase e.g. ORIGINAL, PAID IN FULL, or the company name>\",\"tagline\":\"<short footer line, max 12 words>\",\"head_font\":\"Playfair|Poppins|Bebas|Sans\"}."
        . "\nEach signature item: {\"font\":\"<the font id in that slot>\",\"name\":\"<2 word style name>\",\"flourish\":\"none|swash|dot|double|stamp\",\"ink\":\"#hex dark ink colour (navy, ink-blue, charcoal, oxblood, forest...)\",\"slant\":<integer -4..4>}."
        . "\nMake all 5 palettes clearly different from each other; pri must have enough contrast for white text. Vary flourishes across the 10 signatures.";
    $raw = ai_generate($prompt, $system, 0.8, 70);
    if ($raw === '') return null;
    $raw = trim(preg_replace('/^```(?:json)?|```$/m', '', $raw));
    $j = json_decode($raw, true);
    if (!is_array($j)) { $p = strpos($raw, '{'); $q = strrpos($raw, '}'); if ($p !== false && $q !== false) $j = json_decode(substr($raw, $p, $q - $p + 1), true); }
    if (!is_array($j) || !isset($j['invoices'], $j['receipts'], $j['signatures'])) return null;
    return ['invoices' => array_values((array)$j['invoices']), 'receipts' => array_values((array)$j['receipts']), 'signatures' => array_values((array)$j['signatures'])];
}

/* Give a company a distinct design right away (used for existing companies + as a safety net). */
function design_auto_assign(int $cid, bool $useAi = true): ?array {
    $c = company_by_id($cid); if (!$c) return null;
    $o = design_options(['name' => $c['name'], 'services' => $c['services'] ?? '', 'logo' => $c['logo'] ?? ''], $cid, $useAi);
    if (!$o['invoices'] || !$o['receipts'] || !$o['signatures']) return null;
    return company_doc_design_save($cid, ['inv' => $o['invoices'][0], 'rcp' => $o['receipts'][0], 'sig' => $o['signatures'][0]], $o['ai'] ? 'ai' : 'auto');
}

/* ---------------- fonts ---------------- */
function design_font_face_css(string $family, string $file): string {
    static $cache = [];
    $web = !empty($GLOBALS['PL_DOC_WEB_FONTS']); // browser previews load fonts by URL instead of base64
    $k = $family . ($web ? '|w' : '');
    if (isset($cache[$k])) return $cache[$k];
    $path = APP_ROOT . '/assets/fonts/' . $file;
    if (!is_file($path)) return $cache[$k] = '';
    $src = $web ? "url('/assets/fonts/{$file}')" : 'url(data:font/truetype;charset=utf-8;base64,' . base64_encode((string)file_get_contents($path)) . ')';
    return $cache[$k] = "@font-face{font-family:'{$family}';font-style:normal;font-weight:normal;src:{$src} format('truetype');}";
}
function design_head_font_css(string $headFont): array {
    // returns [css, font-family declaration]
    $map = design_display_fonts();
    if ($headFont === 'Playfair') return [design_font_face_css('PlayfairDisplay', $map['Playfair']), "'PlayfairDisplay',Times,serif"];
    if ($headFont === 'Poppins')  return [design_font_face_css('PoppinsB', $map['PoppinsB']), "'PoppinsB','DejaVu Sans',sans-serif"];
    if ($headFont === 'Bebas')    return [design_font_face_css('BebasNeue', $map['Bebas']), "'BebasNeue','DejaVu Sans',sans-serif"];
    return ['', "'DejaVu Sans',sans-serif"];
}
/* @font-face rules for the admin UI (served from /assets/fonts). */
function design_fonts_web_css(): string {
    $css = '';
    foreach (design_sig_fonts() as $id => $f) $css .= "@font-face{font-family:'SigF-{$id}';src:url('/assets/fonts/{$f['file']}') format('truetype');font-display:swap;}";
    foreach (design_display_fonts() as $id => $file) $css .= "@font-face{font-family:'Doc-{$id}';src:url('/assets/fonts/{$file}') format('truetype');font-display:swap;}";
    return $css;
}

/* ---------------- signature rendering ---------------- */
function design_sig_default(): array { return ['font' => 'greatvibes', 'flourish' => 'none', 'ink' => '#1e3a8a', 'slant' => 0, 'name' => 'Great Vibes']; }
function company_sig_spec(int $cid): array {
    if (!empty($GLOBALS['PL_SIG_OVERRIDE']) && is_array($GLOBALS['PL_SIG_OVERRIDE'])) return $GLOBALS['PL_SIG_OVERRIDE']; // design previews
    $d = $cid > 0 ? company_doc_design($cid) : null;
    return $d['sig'] ?? design_sig_default();
}
/* HTML for a signed name in the company's style. $web=true uses the admin web fonts instead of embedding. */
function signature_html(string $name, array $sig, int $px = 34, bool $web = false, ?string $ink = null): string {
    $fonts = design_sig_fonts();
    $font = isset($fonts[$sig['font'] ?? '']) ? $sig['font'] : 'greatvibes';
    $f = $fonts[$font];
    $ink = $ink ?: design_hex($sig['ink'] ?? null, '#1e3a8a');
    $size = (int)round($px * $f['scale']);
    $slant = (int)($sig['slant'] ?? 0);
    $fam = "'SigF-{$font}'";
    $css = $web ? '' : '<style>' . design_font_face_css('SigF-' . $font, $f['file']) . '</style>';
    $rot = $slant !== 0 ? 'transform:rotate(' . $slant . 'deg);' : '';
    $text = '<div style="font-family:' . $fam . ',\'Brush Script MT\',cursive;font-size:' . $size . 'px;color:' . $ink . ';line-height:1.15;white-space:nowrap;' . $rot . '">' . h($name) . '</div>';
    $w = max(90, (int)round(mb_strlen($name) * $size * 0.42));
    switch ($sig['flourish'] ?? 'none') {
        case 'swash':  $fl = '<div style="width:' . $w . 'px;height:' . max(6, (int)($px / 4)) . 'px;border-bottom:2px solid ' . $ink . ';border-radius:0 0 100px 100px / 0 0 ' . max(6, (int)($px / 4)) . 'px ' . max(6, (int)($px / 4)) . 'px;margin-top:-' . (int)($px / 6) . 'px;"></div>'; break;
        case 'dot':    $fl = '<div style="width:' . (int)($w * 0.8) . 'px;border-top:1.5px solid ' . $ink . ';margin-top:2px;position:relative;"><span style="position:absolute;right:-9px;top:-5px;color:' . $ink . ';font-size:10px;">&#9679;</span></div>'; break;
        case 'double': $fl = '<div style="width:' . $w . 'px;border-top:2px solid ' . $ink . ';margin-top:2px;"></div><div style="width:' . (int)($w * 0.7) . 'px;border-top:1px solid ' . $ink . ';margin-top:2px;"></div>'; break;
        case 'stamp':  $fl = '<div style="display:inline-block;margin-top:3px;border:1px dotted ' . $ink . ';border-radius:4px;padding:1px 7px;font-family:\'DejaVu Sans\',sans-serif;font-size:' . max(7, (int)($px / 4.5)) . 'px;letter-spacing:1.5px;color:' . $ink . ';text-transform:uppercase;">e-signed</div>'; break;
        default:       $fl = '';
    }
    return $css . '<div style="display:inline-block;text-align:left;">' . $text . $fl . '</div>';
}
function signature_for_order(array $order, int $px = 34, bool $web = false, ?string $ink = null): string {
    $name = trim((string)($order['feedback_signature'] ?? ''));
    if ($name === '') return '';
    return signature_html($name, company_sig_spec((int)($order['company_id'] ?? 0)), $px, $web, $ink);
}
/* Signature as a transparent PNG data URI (GD) - for emails, where web fonts are unreliable. */
function signature_png_data_uri(string $name, array $sig, int $px = 40): string {
    if (!function_exists('imagecreatetruecolor') || trim($name) === '') return '';
    $fonts = design_sig_fonts();
    $font = isset($fonts[$sig['font'] ?? '']) ? $sig['font'] : 'greatvibes';
    $file = APP_ROOT . '/assets/fonts/' . $fonts[$font]['file'];
    if (!is_file($file)) return '';
    $size = (int)round($px * $fonts[$font]['scale'] * 0.75); // GD takes points
    $bb = imagettfbbox($size, 0, $file, $name);
    $tw = abs($bb[2] - $bb[0]); $th = abs($bb[7] - $bb[1]);
    $W = $tw + 40; $H = $th + 34;
    $im = imagecreatetruecolor($W, $H); imagesavealpha($im, true); imagealphablending($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    $ink = design_hex($sig['ink'] ?? null, '#1e3a8a');
    $col = imagecolorallocate($im, hexdec(substr($ink, 1, 2)), hexdec(substr($ink, 3, 2)), hexdec(substr($ink, 5, 2)));
    $x = 12 - $bb[0]; $y = 6 + abs($bb[7]);
    imagettftext($im, $size, 0, $x, $y, $col, $file, $name);
    imagesetthickness($im, 2);
    $ly = $y + 8; $x1 = 10; $x2 = $tw + 22;
    switch ($sig['flourish'] ?? 'none') {
        case 'swash':  imagearc($im, (int)(($x1 + $x2) / 2), $ly - 60, $x2 - $x1, 140, 50, 130, $col); break;
        case 'dot':    imageline($im, $x1, $ly, (int)($x1 + ($x2 - $x1) * 0.8), $ly, $col); imagefilledellipse($im, (int)($x1 + ($x2 - $x1) * 0.8) + 8, $ly, 5, 5, $col); break;
        case 'double': imageline($im, $x1, $ly, $x2, $ly, $col); imagesetthickness($im, 1); imageline($im, $x1, $ly + 4, (int)($x1 + ($x2 - $x1) * 0.7), $ly + 4, $col); break;
        case 'stamp':  $sf = APP_ROOT . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf'; if (is_file($sf)) { imagesetthickness($im, 1); imagerectangle($im, $x1, $ly - 2, $x1 + 64, $ly + 12, $col); imagettftext($im, 6, 0, $x1 + 7, $ly + 8, $col, $sf, 'E-SIGNED'); } break;
    }
    ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
    return 'data:image/png;base64,' . base64_encode($png);
}

/* ---------------- watermark ----------------
 * Dompdf paints positioned elements OVER normal text, so the watermark is drawn as a
 * transparent PNG (GD) and applied as the page background instead. */
function design_wm_font_file(string $headFont): string {
    $map = ['Playfair' => APP_ROOT . '/assets/fonts/PlayfairDisplay.ttf', 'Poppins' => APP_ROOT . '/assets/fonts/Poppins-SemiBold.ttf', 'Bebas' => APP_ROOT . '/assets/fonts/BebasNeue-Regular.ttf'];
    $f = $map[$headFont] ?? (APP_ROOT . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
    return is_file($f) ? $f : '';
}
function design_watermark_png(array $spec, array $company): string {
    static $cache = [];
    $wm = $spec['wm'] ?? 'logo';
    if ($wm === 'none' || !function_exists('imagecreatetruecolor')) return '';
    $logo = trim((string)($company['logo'] ?? ''));
    $txt = trim((string)($spec['wm_text'] ?? '')) ?: strtoupper((string)$company['name']);
    $ini = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$company['name']) ?: 'C', 0, 1));
    $pri = $spec['pal']['pri'] ?? '#1d4ed8';
    $key = md5($wm . '|' . $txt . '|' . $ini . '|' . $pri . '|' . ($spec['head_font'] ?? '') . '|' . substr($logo, 0, 200) . strlen($logo));
    if (isset($cache[$key])) return $cache[$key];
    $W = 794; $H = 900;
    $im = imagecreatetruecolor($W, $H); imagesavealpha($im, true); imagealphablending($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    [$r, $g, $b] = [hexdec(substr($pri, 1, 2)), hexdec(substr($pri, 3, 2)), hexdec(substr($pri, 5, 2))];
    $ok = false;
    if ($wm === 'logo' && strpos($logo, 'data:image') === 0 && ($comma = strpos($logo, ',')) !== false) {
        $bin = base64_decode(substr($logo, $comma + 1));
        $src = $bin !== false ? @imagecreatefromstring($bin) : false;
        if ($src) {
            imagesavealpha($src, true);
            $sw = imagesx($src); $sh = imagesy($src); $tw = 440; $th = (int)round($sh * $tw / max(1, $sw)); if ($th > 440) { $th = 440; $tw = (int)round($sw * $th / max(1, $sh)); }
            $tmp = imagecreatetruecolor($tw, $th); imagesavealpha($tmp, true); imagealphablending($tmp, false); imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
            imagecopyresampled($tmp, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
            imagefilter($tmp, IMG_FILTER_COLORIZE, 0, 0, 0, 112); // ~12% opacity
            imagecopy($im, $tmp, (int)(($W - $tw) / 2), (int)(($H - $th) / 2) + 40, 0, 0, $tw, $th);
            imagedestroy($tmp); imagedestroy($src); $ok = true;
        } else $wm = 'text';
    } elseif ($wm === 'logo') $wm = 'text';
    $font = design_wm_font_file((string)($spec['head_font'] ?? 'Sans'));
    if (!$ok && $font !== '') {
        $col = imagecolorallocatealpha($im, $r, $g, $b, $wm === 'monogram' ? 117 : 112);
        if ($wm === 'monogram') {
            $size = 520; $bb = imagettfbbox($size, 0, $font, $ini); $tw = abs($bb[2] - $bb[0]); $th = abs($bb[7] - $bb[1]);
            imagettftext($im, $size, 0, (int)(($W - $tw) / 2 - $bb[0]), (int)(($H + $th) / 2 - 20), $col, $font, $ini);
        } else {
            $size = 72; do { $bb = imagettfbbox($size, 0, $font, $txt); $tw = abs($bb[2] - $bb[0]); if ($tw <= 760) break; $size -= 4; } while ($size > 22);
            $ang = 32; $rad = deg2rad($ang); $len = $tw;
            $x = (int)(($W - $len * cos($rad)) / 2); $y = (int)(($H + $len * sin($rad)) / 2 + 20);
            imagettftext($im, $size, $ang, $x, $y, $col, $font, $txt);
        }
        $ok = true;
    }
    if (!$ok) { imagedestroy($im); return $cache[$key] = ''; }
    ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
    return $cache[$key] = 'data:image/png;base64,' . base64_encode($png);
}
/* CSS fragment for the page body: the watermark as a non-repeating background image. */
function design_watermark_css(array $spec, array $company, int $offsetY = 60): string {
    $png = design_watermark_png($spec, $company);
    return $png !== '' ? 'background-image:url(' . $png . ');background-repeat:no-repeat;background-position:center ' . $offsetY . 'px;' : '';
}

/* ---------------- preview data ---------------- */
function design_sample_order(array $company): array {
    $items = [];
    foreach (array_slice(array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($company['services'] ?? ''))))), 0, 3) as $i => $svc) $items[] = ['name' => $svc, 'amount' => [420.0, 180.0, 95.0][$i]];
    if (!$items) $items = [['name' => 'Professional Services', 'amount' => 420.0], ['name' => 'Premium Support Plan', 'amount' => 180.0]];
    $total = 0.0; foreach ($items as $it) $total += $it['amount'];
    $order = ['uid' => 'a1b2c3d4e5f60718', 'company_id' => (int)($company['id'] ?? 0), 'customer_name' => 'Maria Thompson', 'customer_email' => 'maria.thompson@example.com',
        'customer_phone' => '+1 (555) 014-2290', 'amount' => $total, 'currency' => 'USD', 'gateway' => 'authnet', 'txn_id' => '60241893710', 'status' => 'paid',
        'created_at' => date('c'), 'card_brand' => 'VISA', 'card_last4' => '4242', 'feedback_signature' => 'Maria Thompson',
        'billing_json' => json_encode(['first_name' => 'Maria', 'last_name' => 'Thompson', 'address1' => '2840 Lakeview Drive', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701', 'country' => 'United States']),
        'feedback_meta' => json_encode(['ip' => '98.97.14.22', 'terms_version' => 'v1', 'terms_accepted_at' => date('c')])];
    $link = ['title' => $items[0]['name'], 'description' => 'Thank you for choosing ' . ($company['name'] ?? 'us') . '.'];
    return [$order, $link, $items];
}
