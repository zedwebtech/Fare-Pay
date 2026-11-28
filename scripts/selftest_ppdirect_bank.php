<?php
// Self-test: bank movements (e.g. WebBank) must never become PayPal Direct Customers. Uses a throw-away QA company.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/ppdirect.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$slug = 'qa-ppd-bank-selftest';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA PPD BANK', $slug, 'qa-ppd@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($slug)['id'];
$row = fn(string $txn, string $name, string $email, string $code = 'T0000', float $amt = 2000.0) => ['transaction_info' => ['transaction_id' => $txn, 'transaction_event_code' => $code, 'transaction_initiation_date' => '2026-11-27T08:13:00Z', 'transaction_amount' => ['currency_code' => 'USD', 'value' => (string)$amt], 'transaction_status' => 'S'],
    'payer_info' => array_filter(['email_address' => $email, 'payer_name' => ['alternate_full_name' => $name], 'country_code' => 'US'])];
$rows = [$row('QAWEBBANK1', 'WebBank', ''), $row('QABANK2', 'Chase Bank N.A.', ''), $row('QACU3', 'Navy Federal Credit Union', ''), $row('QACUST4', 'Randall Harris', 'unclerara99@gmail.com', 'T0006', 479.99), $row('QACUST5', 'Rakesh jain', '', 'T0005', 12.0)];
$stats = ['new' => 0, 'updated' => 0, 'adjusted' => 0, 'portal' => 0];
setting_set($cid, 'ppd_synced_at', gmdate('c'));
ppd_ingest($cid, $rows, $stats);
$has = function (string $txn) use ($cid): bool { $s = db()->prepare('SELECT COUNT(*) FROM pp_direct WHERE company_id=? AND txn_id=?'); $s->execute([$cid, $txn]); return (int)$s->fetchColumn() > 0; };
ok(!$has('QAWEBBANK1'), 'WebBank transfer is not added as a direct customer');
ok(!$has('QABANK2'), 'Bank N.A. transfer is not added');
ok(!$has('QACU3'), 'Credit union transfer is not added');
ok($has('QACUST4'), 'Real customer (Randall Harris) is still added');
ok($has('QACUST5'), 'Real card customer without e-mail is still added');
ok(($stats['bank'] ?? 0) === 3, 'Sync counted 3 bank movements as skipped');
// Existing WebBank row stored before the fix gets hidden by the one-time cleanup.
$rec = ppd_record_from($cid, $row('QAOLDWEB', 'WebBank', ''));
$rec += ['status' => 'completed', 'is_new' => 1, 'created_at' => gmdate('c'), 'updated_at' => gmdate('c')];
db()->prepare('INSERT INTO pp_direct (' . implode(',', array_keys($rec)) . ') VALUES (' . implode(',', array_fill(0, count($rec), '?')) . ')')->execute(array_values($rec));
setting_set($cid, 'ppd_bank_clean', '');
ppd_hide_banks($cid);
$h = db()->prepare('SELECT hidden FROM pp_direct WHERE company_id=? AND txn_id=?'); $h->execute([$cid, 'QAOLDWEB']);
ok((int)$h->fetchColumn() === 1, 'Previously stored WebBank row is now hidden (not a customer)');
$h->execute([$cid, 'QACUST4']); ok((int)$h->fetchColumn() === 0, 'Real customer stays visible after cleanup');
db()->prepare('DELETE FROM pp_direct WHERE company_id=?')->execute([$cid]);
try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
