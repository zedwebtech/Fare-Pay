<?php
// Builds the built-in card BIN -> issuing bank lookup (lib/data/bins*.dat) from the open
// bin-list-data CSV (https://github.com/venelinkochev/bin-list-data, CC BY 4.0).
// Usage: php scripts/build_bins.php /path/to/bin-list-data.csv
$src = $argv[1] ?? '';
if (!is_file($src)) { fwrite(STDERR, "usage: php scripts/build_bins.php bin-list-data.csv\n"); exit(1); }
$dir = __DIR__ . '/../lib/data';
@mkdir($dir, 0775, true);
$f = fopen($src, 'r');
$head = fgetcsv($f);
$col = array_flip($head);
$rows = []; $brands = []; $issuers = [];
while (($r = fgetcsv($f)) !== false) {
    $bin = preg_replace('/\D/', '', (string)($r[$col['BIN']] ?? ''));
    if (strlen($bin) !== 6) continue;
    $brand = trim((string)$r[$col['Brand']]);
    $issuer = trim(preg_replace('/\s+/', ' ', (string)$r[$col['Issuer']]));
    $type = strtoupper(substr(trim((string)$r[$col['Type']]), 0, 1)); // C credit / D debit / C(harge)
    $cc = strtoupper(substr(trim((string)$r[$col['isoCode2']]), 0, 2));
    if (!isset($brands[$brand])) $brands[$brand] = count($brands);
    if (!isset($issuers[$issuer])) $issuers[$issuer] = count($issuers);
    $rows[$bin] = $bin . str_pad(base_convert((string)$brands[$brand], 10, 36), 2, '0', STR_PAD_LEFT) . ($type ?: ' ') . str_pad($cc, 2) . str_pad((string)$issuers[$issuer], 5, '0', STR_PAD_LEFT);
}
ksort($rows, SORT_STRING);
bins_write_packs($dir, array_values($rows), array_map(fn($n) => rtrim(mb_strcut($n, 0, 99)), array_keys($issuers)));
file_put_contents($dir . '/bins_brands.json', json_encode(array_keys($brands)));
echo count($rows) . " BINs, " . count($issuers) . " issuers, " . count($brands) . " brands\n";

/* Column-wise gzip packs (BIN deltas as varints, brand, type, country, issuer index); lib/bins.php
 * expands them once into the fixed-width lookup files. $rows are the 16-char records, sorted. */
function bins_write_packs(string $dir, array $rows, array $issuerNames): void {
    $bin = $brand = $type = $cc = $isx = ''; $prev = 0;
    foreach ($rows as $r) {
        $v = (int)substr($r, 0, 6) - $prev; $prev = (int)substr($r, 0, 6);
        while ($v >= 0x80) { $bin .= chr(($v & 0x7f) | 0x80); $v >>= 7; }
        $bin .= chr($v);
        $brand .= chr((int)base_convert(substr($r, 6, 2), 36, 10));
        $type .= substr($r, 8, 1); $cc .= substr($r, 9, 2);
        $isx .= pack('n', (int)substr($r, 11, 5));
    }
    file_put_contents($dir . '/bins.pack', gzencode(pack('NN', count($rows), strlen($bin)) . $bin . $brand . $type . $cc . $isx, 9));
    file_put_contents($dir . '/bins_issuers.pack', gzencode(implode("\n", $issuerNames), 9));
    @unlink($dir . '/bins.dat'); @unlink($dir . '/bins_issuers.dat');
}
