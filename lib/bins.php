<?php
declare(strict_types=1);

/* Built-in card BIN lookup: first 6 digits -> issuing bank, brand, credit/debit, country.
 * Data: lib/data/bins*.pack built by scripts/build_bins.php from bin-list-data (CC BY 4.0).
 * The packs are small column-wise gzip files; on first use they are expanded once into fixed
 * 17-byte sorted records under data/bins/ and looked up by binary search on disk - nothing is sent anywhere. */
const BIN_REC = 17;

/* [records file, issuers file] ready to read, or null. */
function bin_files(): ?array {
    static $files = false;
    if ($files !== false) return $files;
    $lib = __DIR__ . '/data';
    if (is_file("$lib/bins.dat") && is_file("$lib/bins_issuers.dat")) return $files = ["$lib/bins.dat", "$lib/bins_issuers.dat"]; // older unpacked copy
    if (!is_file("$lib/bins.pack") || !is_file("$lib/bins_issuers.pack")) return $files = null;
    $stamp = filesize("$lib/bins.pack") . '-' . filemtime("$lib/bins.pack") . '-' . filesize("$lib/bins_issuers.pack");
    foreach ([DATA_DIR . '/bins', rtrim(sys_get_temp_dir(), '/') . '/farepay-bins'] as $dir) {
        if (is_file("$dir/stamp") && trim((string)file_get_contents("$dir/stamp")) === $stamp && is_file("$dir/bins.dat") && is_file("$dir/bins_issuers.dat")) return $files = ["$dir/bins.dat", "$dir/bins_issuers.dat"];
        if ((is_dir($dir) || @mkdir($dir, 0775, true)) && is_writable($dir) && bin_unpack($lib, $dir)) { @file_put_contents("$dir/stamp", $stamp); return $files = ["$dir/bins.dat", "$dir/bins_issuers.dat"]; }
    }
    return $files = null;
}

/* Rebuild the fixed-width files from the packs (written to temp names, then renamed). */
function bin_unpack(string $lib, string $dir): bool {
    $p = @gzdecode((string)@file_get_contents("$lib/bins.pack"));
    $names = @gzdecode((string)@file_get_contents("$lib/bins_issuers.pack"));
    if (!is_string($p) || !is_string($names) || strlen($p) < 8) return false;
    ['n' => $n, 'vb' => $vb] = unpack('Nn/Nvb', $p);
    $o = 8; $bins = substr($p, $o, $vb); $o += $vb;
    $brand = substr($p, $o, $n); $o += $n;
    $type = substr($p, $o, $n); $o += $n;
    $cc = substr($p, $o, 2 * $n); $o += 2 * $n;
    $isx = substr($p, $o, 2 * $n);
    if (strlen($isx) !== 2 * $n) return false;
    $out = ''; $bin = 0; $k = 0; $len = strlen($bins);
    for ($i = 0; $i < $n; $i++) {
        $v = 0; $shift = 0;
        do { $c = ord($bins[$k++]); $v |= ($c & 0x7f) << $shift; $shift += 7; } while ($c & 0x80 && $k < $len);
        $bin += $v;
        $out .= str_pad((string)$bin, 6, '0', STR_PAD_LEFT) . str_pad(base_convert((string)ord($brand[$i]), 10, 36), 2, '0', STR_PAD_LEFT)
            . $type[$i] . substr($cc, 2 * $i, 2) . str_pad((string)(ord($isx[2 * $i]) << 8 | ord($isx[2 * $i + 1])), 5, '0', STR_PAD_LEFT) . "\n";
    }
    $iss = '';
    foreach (explode("\n", $names) as $name) $iss .= str_pad($name, 99) . "\n";
    $t1 = "$dir/bins.dat." . getmypid(); $t2 = "$dir/bins_issuers.dat." . getmypid();
    if (@file_put_contents($t1, $out) !== strlen($out) || @file_put_contents($t2, $iss) !== strlen($iss)) { @unlink($t1); @unlink($t2); return false; }
    return @rename($t1, "$dir/bins.dat") && @rename($t2, "$dir/bins_issuers.dat");
}

function bin_lookup(string $digits): ?array {
    static $memo = [];
    $bin = substr(preg_replace('/\D/', '', $digits), 0, 6);
    if (strlen($bin) !== 6) return null;
    if (array_key_exists($bin, $memo)) return $memo[$bin];
    $files = bin_files();
    $f = $files ? @fopen($files[0], 'rb') : false;
    if (!$f) return $memo[$bin] = null;
    $lo = 0; $hi = intdiv((int)filesize($files[0]), BIN_REC) - 1; $rec = null;
    while ($lo <= $hi) {
        $mid = intdiv($lo + $hi, 2);
        fseek($f, $mid * BIN_REC);
        $line = (string)fread($f, BIN_REC - 1);
        $cmp = strcmp(substr($line, 0, 6), $bin);
        if ($cmp === 0) { $rec = $line; break; }
        if ($cmp < 0) $lo = $mid + 1; else $hi = $mid - 1;
    }
    fclose($f);
    if ($rec === null) return $memo[$bin] = null;
    $brands = json_decode((string)@file_get_contents(__DIR__ . '/data/bins_brands.json'), true) ?: [];
    $issuer = '';
    if (($fi = @fopen($files[1], 'rb'))) {
        fseek($fi, (int)substr($rec, 11, 5) * 100);
        $issuer = trim((string)fread($fi, 99));
        fclose($fi);
    }
    $type = ['C' => 'credit', 'D' => 'debit'][substr($rec, 8, 1)] ?? '';
    return $memo[$bin] = [
        'brand' => (string)($brands[(int)base_convert(substr($rec, 6, 2), 36, 10)] ?? ''),
        'type' => $type, 'country' => trim(substr($rec, 9, 2)), 'issuer' => $issuer,
    ];
}
