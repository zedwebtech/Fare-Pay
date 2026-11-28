<?php
// Import a FARE PAY "Database export" (.sql, MySQL format - also inside its .zip) into the local SQLite DB.
// Every table in the dump replaces the local one (columns unknown to the local schema are skipped);
// finance_cache is never imported (regenerable). A safety copy of the current DB is written first.
// Usage: php scripts/import_mysql_dump.php /path/to/dump.sql|dump.zip
require_once __DIR__ . '/../bootstrap.php';

$dumpPath = $argv[1] ?? '';
if ($dumpPath === '' || !is_file($dumpPath)) { fwrite(STDERR, "dump not found: $dumpPath\n"); exit(1); }
if (str_ends_with(strtolower($dumpPath), '.zip')) {
    $tmpDir = sys_get_temp_dir() . '/farepay-import-' . getmypid(); @mkdir($tmpDir, 0777, true);
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive(); if ($z->open($dumpPath) !== true) { fwrite(STDERR, "cannot open zip\n"); exit(1); }
        $z->extractTo($tmpDir); $z->close();
    } else { exec('unzip -o -q ' . escapeshellarg($dumpPath) . ' -d ' . escapeshellarg($tmpDir), $o, $rc); if ($rc !== 0) { fwrite(STDERR, "cannot unzip (php-zip and unzip both unavailable)\n"); exit(1); } }
    $found = glob($tmpDir . '/*.sql') ?: glob($tmpDir . '/**/*.sql');
    if (!$found) { fwrite(STDERR, "no .sql inside the zip\n"); exit(1); }
    $dumpPath = $found[0];
}
$safety = DATA_DIR . '/paylink.sqlite.pre-import-' . gmdate('Ymd-His');
if (is_file(DATA_DIR . '/paylink.sqlite')) { db()->exec('VACUUM INTO ' . db()->quote($safety)); echo "safety copy: $safety\n"; }

$sql = file_get_contents($dumpPath);

// Parse a single MySQL VALUES tuple string into an array of PHP values.
function parse_mysql_tuple(string $s): array {
    $vals = []; $i = 0; $n = strlen($s); $cur = ''; $inStr = false; $isNull = true; $started = false;
    $flush = function() use (&$vals, &$cur, &$inStr, &$isNull, &$started) {
        $t = trim($cur);
        if (!$inStr && $isNull && strcasecmp($t, 'NULL') === 0) { $vals[] = null; }
        elseif (!$inStr && $started === 'str') { $vals[] = $cur; }
        else { $vals[] = ($t === '') ? null : $t; } // number / bareword
        $cur = ''; $isNull = true; $started = false;
    };
    while ($i < $n) {
        $ch = $s[$i];
        if ($inStr) {
            if ($ch === '\\') { // MySQL backslash escape
                $next = $i + 1 < $n ? $s[$i+1] : '';
                $map = ['n'=>"\n", 'r'=>"\r", 't'=>"\t", '0'=>"\0", 'b'=>"\x08", 'Z'=>"\x1a", '\\'=>'\\', "'"=>"'", '"'=>'"', '%'=>'%', '_'=>'_'];
                $cur .= $map[$next] ?? $next;
                $i += 2; continue;
            }
            if ($ch === "'") {
                if ($i + 1 < $n && $s[$i+1] === "'") { $cur .= "'"; $i += 2; continue; } // '' escape
                $inStr = false; $i++; continue;
            }
            $cur .= $ch; $i++; continue;
        }
        if ($ch === "'") { $inStr = true; $isNull = false; $started = 'str'; $i++; continue; }
        if ($ch === ',') { $flush(); $i++; continue; }
        if ($started !== 'str') { $cur .= $ch; if (trim($ch) !== '') $started = $started ?: 'num'; }
        $i++;
    }
    $flush();
    return $vals;
}

// Extract column names from a column list like (`a`,`b`,`c`)
function parse_cols(string $s): array {
    preg_match_all('/`([^`]+)`/', $s, $m);
    return $m[1];
}

// Parents first, then whatever else the dump contains (gateway_accounts, doc_counters, ...). finance_cache is skipped.
$order = ['admins','companies','gateway_accounts','settings','payment_links','orders','webhook_events','webhook_log','documents','doc_counters','mail_queue','prefixes','customer_prefixes','staff_users','staff_companies','staff_prefixes','password_resets'];

// Collect INSERT statements grouped by table.
$rowsByTable = [];
$total = 0;
if (!preg_match_all('/INSERT INTO `([a-z_]+)`\s*\(([^)]*)\)\s*VALUES\s*\((.*)\);\s*$/mi', $sql, $matches, PREG_SET_ORDER)) {
    fwrite(STDERR, "no INSERT statements matched\n"); exit(1);
}
foreach ($matches as $mt) {
    $table = $mt[1]; $cols = parse_cols($mt[2]); $tuple = $mt[3];
    $vals = parse_mysql_tuple($tuple);
    if (count($vals) !== count($cols)) {
        fwrite(STDERR, "col/val mismatch in $table: cols=".count($cols)." vals=".count($vals)."\n");
        continue;
    }
    $rowsByTable[$table][] = array_combine($cols, $vals);
    $total++;
}

$pdo = db();
db_create_schema_sqlite(); // ensure tables exist (no seeding)
unset($rowsByTable['finance_cache']);
foreach (array_keys($rowsByTable) as $t) if (!in_array($t, $order, true)) $order[] = $t;
$local = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
$order = array_values(array_filter($order, fn($t) => in_array($t, $local, true)));
$pdo->exec('PRAGMA foreign_keys = OFF;');
$pdo->beginTransaction();
try {
    // Clear tables that we will repopulate.
    foreach ($order as $t) { if (isset($rowsByTable[$t])) $pdo->exec('DELETE FROM '.$t); }
    foreach ($order as $t) {
        if (empty($rowsByTable[$t])) continue;
        $known = array_flip($pdo->query('PRAGMA table_info(' . $t . ')')->fetchAll(PDO::FETCH_COLUMN, 1));
        $skipped = [];
        foreach ($rowsByTable[$t] as $row) {
            foreach (array_keys($row) as $c) if (!isset($known[$c])) { $skipped[$c] = true; unset($row[$c]); }
            $cols = array_keys($row);
            $ph = implode(',', array_fill(0, count($cols), '?'));
            $colSql = implode(',', array_map(fn($c) => '"'.$c.'"', $cols));
            $st = $pdo->prepare('INSERT INTO '.$t.' ('.$colSql.') VALUES ('.$ph.')');
            $st->execute(array_values($row));
        }
        echo "imported ".count($rowsByTable[$t])." into $t" . ($skipped ? ' (skipped unknown columns: ' . implode(', ', array_keys($skipped)) . ')' : '') . "\n";
    }
    $pdo->commit();
    $pdo->exec('PRAGMA foreign_keys = ON;');
    db_schema_markers_clear(); // re-run migrations on next load in case the dump predates the current schema
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "IMPORT FAILED: ".$e->getMessage()."\n");
    exit(1);
}
echo "TOTAL rows parsed: $total\n";
