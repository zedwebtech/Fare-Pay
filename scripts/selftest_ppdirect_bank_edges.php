<?php
// Edge-case self-test for ppd_is_bank / ppd_ingest bank skipping + read-only dry run against stored rows. QA company only; cleans up.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/ppdirect.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
// --- pure classifier cases ---
$cases = [
    ['WebBank', '', true], ['Web Bank', '', true], ['WEBBANK', '', true], ['Chase Bank N.A.', '', true], ['Wells Fargo Bank, N.A.', '', true],
    ['Navy Federal Credit Union', '', true], ['PayPal Working Capital', '', true], ['PayPal Business Loan', '', true], ['Banco Popular', '', true],
    ['WebBank', 'ops@webbank.com', true],
    ['Bank Street Consulting', 'owner@bankstreet.com', false /* real business with an e-mail is still a customer */],
    ['First Bank Pizza', 'pizza@gmail.com', false], ['Randall Harris', 'unclerara99@gmail.com', false], ['Rakesh jain', '', false],
    ['Tina', '', false], ['Banks Family', '', false], ['Bankole Adeyemi', '', false], ['Jisoo Na', '', null /* informational */],
    ['Fairbanks Travel', '', false], ['', '', false],
];
foreach ($cases as [$n, $e, $exp]) {
    $got = ppd_is_bank($n, $e);
    if ($exp === null) { echo "INFO ppd_is_bank('$n','$e') = " . ($got ? 'true' : 'false') . "\n"; continue; }
    ok($got === $exp, "ppd_is_bank('$n','$e') === " . ($exp ? 'true' : 'false') . ' (got ' . ($got ? 'true' : 'false') . ')');
}
// --- ingest: bank row already stored is NOT re-inserted twice; customer with Bank in name + gmail is added ---
$slug = 'qa-ppd-bank-edges';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'TEST_QA PPD EDGES', $slug, 'qa-edges@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($slug)['id'];
try {
    $row = fn(string $txn, string $name, string $email, string $code = 'T0000', float $amt = 50.0) => ['transaction_info' => ['transaction_id' => $txn, 'transaction_event_code' => $code, 'transaction_initiation_date' => '2026-11-27T08:13:00Z', 'transaction_amount' => ['currency_code' => 'USD', 'value' => (string)$amt], 'transaction_status' => 'S'],
        'payer_info' => array_filter(['email_address' => $email, 'payer_name' => ['alternate_full_name' => $name], 'country_code' => 'US'])];
    $stats = ['new' => 0, 'updated' => 0, 'adjusted' => 0, 'portal' => 0];
    setting_set($cid, 'ppd_synced_at', gmdate('c'));
    $rows = [$row('QAE1', 'First Bank Pizza', 'pizza@gmail.com'), $row('QAE2', 'WebBank', '', 'T0000', 2000), $row('QAE3', 'Given', '', 'T0000', 5)];
    // name via given/surname, e.g. "Web" + "Bank"
    $rows[2]['payer_info']['payer_name'] = ['given_name' => 'Web', 'surname' => 'Bank'];
    ppd_ingest($cid, $rows, $stats);
    ppd_ingest($cid, $rows, $stats); // second sync of same window
    $cnt = function (string $txn) use ($cid): int { $s = db()->prepare('SELECT COUNT(*) FROM pp_direct WHERE company_id=? AND txn_id=?'); $s->execute([$cid, $txn]); return (int)$s->fetchColumn(); };
    ok($cnt('QAE1') === 1, 'Business with e-mail whose name contains Bank is added once');
    ok($cnt('QAE2') === 0, 'WebBank $2,000 not added even after second sync');
    ok($cnt('QAE3') === 0, 'given_name Web + surname Bank (no email) not added');
    ok(($stats['bank'] ?? 0) === 4, 'bank counter = 4 over two syncs (got ' . ($stats['bank'] ?? 0) . ')');
    // hide_banks runs only once: a later manual "show again" is respected
    $rec = ppd_record_from($cid, $row('QAE4', 'WebBank', '', 'T0000', 2000)) + ['status' => 'completed', 'is_new' => 1, 'created_at' => gmdate('c'), 'updated_at' => gmdate('c')];
    db()->prepare('INSERT INTO pp_direct (' . implode(',', array_keys($rec)) . ') VALUES (' . implode(',', array_fill(0, count($rec), '?')) . ')')->execute(array_values($rec));
    setting_set($cid, 'ppd_bank_clean', '');
    ppd_hide_banks($cid);
    $h = db()->prepare('SELECT hidden, is_new FROM pp_direct WHERE company_id=? AND txn_id=?'); $h->execute([$cid, 'QAE4']); $r = $h->fetch();
    ok((int)$r['hidden'] === 1 && (int)$r['is_new'] === 0, 'Stored WebBank row hidden and not new');
    db()->prepare('UPDATE pp_direct SET hidden=0 WHERE company_id=? AND txn_id=?')->execute([$cid, 'QAE4']);
    ppd_hide_banks($cid);
    $h->execute([$cid, 'QAE4']); ok((int)$h->fetch()['hidden'] === 0, 'Manual show-again respected (cleanup runs once)');
    // existing stored bank row re-seen by ingest: stays (update path), no duplicate
    ppd_ingest($cid, [$row('QAE4', 'WebBank', '', 'T0000', 2000)], $stats);
    ok($cnt('QAE4') === 1, 'Existing stored bank row not duplicated by ingest');
} finally {
    db()->prepare('DELETE FROM pp_direct WHERE company_id=?')->execute([$cid]);
    try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
    db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
}
// --- read-only dry run on real stored rows ---
echo "\nDRY RUN (read-only) rows that ppd_is_bank flags in real data:\n";
foreach (db()->query('SELECT p.company_id, c.name cname, p.txn_id, p.payer_name, p.payer_email, p.amount, p.hidden, p.event_code FROM pp_direct p LEFT JOIN companies c ON c.id=p.company_id')->fetchAll() as $r)
    if (ppd_is_bank((string)$r['payer_name'], (string)$r['payer_email'])) echo "  [{$r['cname']}] {$r['payer_name']} <{$r['payer_email']}> {$r['amount']} {$r['event_code']} hidden={$r['hidden']}\n";
echo "Rows with 'bank' in name NOT flagged:\n";
foreach (db()->query("SELECT c.name cname, p.payer_name, p.payer_email, p.amount FROM pp_direct p LEFT JOIN companies c ON c.id=p.company_id WHERE p.payer_name LIKE '%bank%' OR p.payer_email LIKE '%bank%'")->fetchAll() as $r)
    if (!ppd_is_bank((string)$r['payer_name'], (string)$r['payer_email'])) echo "  [{$r['cname']}] {$r['payer_name']} <{$r['payer_email']}> {$r['amount']}\n";
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
