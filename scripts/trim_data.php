<?php
declare(strict_types=1);

/* One-off maintenance: shrink stored logos, regenerate existing PDFs with the
 * small logo, clear delivered-email HTML bodies, then rebuild the MySQL dump.
 * Safe to re-run. No business data is removed - only oversized copies shrink.
 * Usage: php scripts/trim_data.php */

require __DIR__ . '/../bootstrap.php';

function human(int $b): string { return $b >= 1048576 ? round($b/1048576,1).'MB' : round($b/1024).'KB'; }

$docsDir = DATA_DIR . '/docs';
echo "== FARE PAY data trim ==\n";

/* 1) Shrink each company logo already stored in the DB. */
echo "\n[1] Shrinking company logos in DB...\n";
$companies = db()->query('SELECT id, name, logo FROM companies')->fetchAll(PDO::FETCH_ASSOC);
foreach ($companies as $c) {
    $logo = (string)($c['logo'] ?? '');
    if ($logo === '' || strpos($logo, 'data:image') !== 0) { echo "  - {$c['name']}: no logo\n"; continue; }
    $before = strlen($logo);
    $small = sanitize_logo_data_uri($logo); // re-runs downscale on the stored value
    if ($small !== '' && strlen($small) < $before) {
        db()->prepare('UPDATE companies SET logo=? WHERE id=?')->execute([$small, (int)$c['id']]);
        echo "  - {$c['name']}: " . human($before) . " -> " . human(strlen($small)) . "\n";
    } else {
        echo "  - {$c['name']}: already small (" . human($before) . ")\n";
    }
}

/* Reload companies with their now-small logos for regeneration. */
$companyCache = [];
foreach (db()->query('SELECT * FROM companies')->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $companyCache[(int)$c['id']] = $c;
}

/* 2) Regenerate every PDF on disk with the small logo, reusing stored numbers. */
echo "\n[2] Regenerating PDFs in {$docsDir}...\n";
$files = glob($docsDir . '/*.pdf') ?: [];
$totalBefore = 0; $totalAfter = 0; $ok = 0; $skip = 0;

$docNumber = function (string $uid, string $type): string {
    $st = db()->prepare('SELECT doc_number FROM documents WHERE order_uid=? AND type=? LIMIT 1');
    $st->execute([$uid, $type]);
    return (string)($st->fetchColumn() ?: '');
};
$orderCache = [];
$loadOrder = function (string $uid) use (&$orderCache) {
    if (isset($orderCache[$uid])) return $orderCache[$uid];
    $st = db()->prepare('SELECT * FROM orders WHERE uid=? LIMIT 1');
    $st->execute([$uid]);
    return $orderCache[$uid] = ($st->fetch(PDO::FETCH_ASSOC) ?: null);
};
$linkCache = [];
$loadLink = function (?int $id, array $order) use (&$linkCache) {
    if ($id && isset($linkCache[$id])) return $linkCache[$id];
    if ($id) {
        $st = db()->prepare('SELECT * FROM payment_links WHERE id=? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $linkCache[$id] = $row;
    }
    return ['title' => 'Payment', 'description' => '', 'currency' => $order['currency'] ?? 'USD'];
};

foreach ($files as $path) {
    $base = basename($path, '.pdf');
    if (!preg_match('/^([a-f0-9]+)-(.+)$/i', $base, $m)) { $skip++; continue; }
    $uid = $m[1]; $suffix = $m[2];
    $order = $loadOrder($uid);
    if (!$order) { $skip++; continue; }
    $cid = (int)$order['company_id'];
    $company = $companyCache[$cid] ?? null;
    if (!$company) { $skip++; continue; }
    $link = $loadLink((int)($order['link_id'] ?? 0), $order);
    $items = [];
    if (!empty($order['items_json'])) $items = json_decode((string)$order['items_json'], true) ?: [];
    if (!$items) $items = [['name' => $link['title'] ?? 'Payment', 'amount' => (float)$order['amount']]];

    $before = filesize($path) ?: 0;
    $html = null;
    switch ($suffix) {
        case 'invoice':
            $no = $docNumber($uid, 'invoice');
            $html = invoice_html($company, $order, $link, $no, $items); break;
        case 'receipt':
        case 'receipt-customer':
            $no = $docNumber($uid, 'receipt');
            $html = receipt_html($company, $order, $link, $no, $items, true); break;
        case 'dispute':
            $html = dispute_html($company, $order, $link); break;
        case 'feedback':
            $html = feedback_html($company, $order, $link); break;
        case 'feedback-letter':
            $html = feedback_letter_html($company, $order, $link); break;
        default:
            $skip++; continue 2;
    }
    if ($html === null) { $skip++; continue; }
    if (render_pdf_to_file($html, $path)) {
        $after = filesize($path) ?: 0;
        $totalBefore += $before; $totalAfter += $after; $ok++;
    } else {
        echo "  ! failed: {$base}\n"; $skip++;
    }
}
echo "  regenerated {$ok} files, skipped {$skip}\n";
echo "  docs total: " . human($totalBefore) . " -> " . human($totalAfter) . "\n";

/* 3) Clear stored HTML bodies of already-delivered emails (keep the record). */
echo "\n[3] Trimming delivered-email bodies...\n";
$before = (int)db()->query("SELECT COALESCE(SUM(LENGTH(body_html)),0) FROM mail_queue WHERE status='sent'")->fetchColumn();
$n = db()->exec("UPDATE mail_queue SET body_html='' WHERE status='sent' AND body_html IS NOT NULL AND body_html <> ''");
echo "  cleared bodies on {$n} sent emails (freed ~" . human($before) . ")\n";

/* 4) Reclaim SQLite free pages. */
echo "\n[4] VACUUM sqlite...\n";
try { db()->exec('VACUUM'); echo "  done\n"; } catch (\Throwable $e) { echo "  skipped: " . $e->getMessage() . "\n"; }

/* 5) Rebuild the bundled MySQL dump from the trimmed data. */
echo "\n[5] Rebuilding MySQL dump...\n";
$dumpDir = APP_ROOT . '/database';
foreach (array_merge(glob($dumpDir . '/farepay-database-*.sql') ?: [], glob($dumpDir . '/fare-pay-database-*.sql') ?: []) as $old) { @unlink($old); }
$stamp = gmdate('Ymd-His');
$dumpPath = $dumpDir . "/fare-pay-database-{$stamp}.sql";
file_put_contents($dumpPath, export_sql_dump());
echo "  wrote " . basename($dumpPath) . " (" . human((int)filesize($dumpPath)) . ")\n";

echo "\n== Done ==\n";
