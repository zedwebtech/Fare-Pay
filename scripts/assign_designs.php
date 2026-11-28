<?php
/* One-shot: give every company without a document design a distinct AI design.  php scripts/assign_designs.php [--force] */
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
$force = in_array('--force', $argv, true);
foreach (db()->query('SELECT id, name FROM companies ORDER BY id') as $c) {
    $cid = (int)$c['id'];
    if (!$force && company_doc_design($cid)) { echo "#{$cid} {$c['name']}: already has a design\n"; continue; }
    $t = microtime(true);
    $d = design_auto_assign($cid, true);
    if (!$d) { echo "#{$cid} {$c['name']}: FAILED\n"; continue; }
    printf("#%d %s: invoice=%s/%s receipt=%s/%s signature=%s(%s) by=%s (%.1fs)\n", $cid, $c['name'], $d['inv']['family'], $d['inv']['name'], $d['rcp']['family'], $d['rcp']['name'], $d['sig']['font'], $d['sig']['flourish'], $d['by'], microtime(true) - $t);
}
