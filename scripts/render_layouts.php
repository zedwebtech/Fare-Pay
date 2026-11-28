<?php
/* Render every invoice + receipt family to PDF for a visual check.  php scripts/render_layouts.php <outdir> [company_id] */
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
$out = rtrim($argv[1] ?? '/tmp/layouts', '/'); @mkdir($out, 0777, true);
$cid = (int)($argv[2] ?? 0);
$company = $cid > 0 ? company_by_id($cid) : null;
if (!$company) { $row = db()->query("SELECT * FROM companies WHERE logo<>'' ORDER BY id LIMIT 1")->fetch(); $company = $row ?: ['id' => 0, 'name' => 'Sample Co', 'logo' => '', 'services' => '', 'address' => '1 Main St, Austin TX', 'phone' => '+1 555 0100', 'email' => 'hello@sample.co']; }
[$order, $link, $items] = design_sample_order($company);
$pals = design_palette_variants(logo_brand_color((string)($company['logo'] ?? '')), 7, 5);
$heads = ['Playfair', 'Poppins', 'Sans', 'Bebas', 'Playfair'];
$only = $argv[3] ?? '';
$i = 0;
foreach (design_invoice_families() as $fam => $f) {
    if ($only !== '' && !in_array($fam, explode(',', $only), true)) continue;
    $spec = design_validate_spec('inv', ['family' => $fam, 'pal' => $pals[$i % 5], 'wm' => ['logo', 'text', 'monogram'][$i % 3], 'wm_text' => 'PAID IN FULL', 'head_font' => $heads[$i % 5], 'tagline' => 'Crafted with care - ' . $company['name']]);
    $ok = render_pdf_to_file(invoice_html_v2($company, $order, $link, 'INV-000124', $items, $spec), "$out/inv-" . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . "-$fam.pdf");
    echo "inv $fam: " . ($ok ? 'ok' : 'FAIL') . "\n"; $i++;
}
$i = 0;
foreach (design_receipt_families() as $fam => $f) {
    if ($only !== '' && !in_array($fam, explode(',', $only), true)) continue;
    $spec = design_validate_spec('rcp', ['family' => $fam, 'pal' => $pals[($i + 2) % 5], 'wm' => ['logo', 'monogram', 'text'][$i % 3], 'wm_text' => strtoupper((string)$company['name']), 'head_font' => $heads[($i + 1) % 5]]);
    $ok = render_pdf_to_file(receipt_html_v2($company, $order, $link, 'RCP-000124', $items, $spec, false), "$out/rcp-" . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . "-$fam.pdf");
    echo "rcp $fam: " . ($ok ? 'ok' : 'FAIL') . "\n"; $i++;
}
