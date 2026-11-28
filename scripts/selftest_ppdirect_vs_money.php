<?php
// Self-test: bank withdrawals and money sent out stay in Finance (Withdrawn to bank / Money sent out),
// and are never PayPal Direct Customers. Same PayPal books feed both. Throw-away QA company.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/ppdirect.php';
require_once __DIR__ . '/../lib/ppmoney.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$slug = 'qa-ppd-money-selftest';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA PPD MONEY', $slug, 'qa-ppm@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($slug)['id'];
$d = gmdate('Y-m-d', time() - 2 * 86400) . 'T15:00:00Z';
// PayPal Transaction Search rows (raw) for the direct-customer sync.
$raw = fn(string $id, string $code, float $amt, string $name, string $email = '') => ['transaction_info' => ['transaction_id' => $id, 'transaction_event_code' => $code, 'transaction_initiation_date' => $d, 'transaction_amount' => ['currency_code' => 'USD', 'value' => (string)$amt], 'transaction_status' => 'S'],
    'payer_info' => array_filter(['email_address' => $email, 'payer_name' => ['alternate_full_name' => $name]])];
$books = [
    $raw('QAWD1', 'T0400', -1500.0, ''),                         // automatic transfer to bank
    $raw('QAWD2', 'T0403', -800.0, 'WebBank'),                   // you requested a withdrawal
    $raw('QASENT1', 'T0000', -2000.0, 'WebBank'),                // money sent out to WebBank
    $raw('QASENT2', 'T0000', -250.0, 'John Supplier', 'john@supplier.com'), // money sent to a person
    $raw('QAIN1', 'T0000', 2000.0, 'WebBank'),                   // bank money coming in - not a customer
    $raw('QACUST', 'T0006', 479.99, 'Randall Harris', 'unclerara99@gmail.com'), // real customer
];
$stats = ['new' => 0, 'updated' => 0, 'adjusted' => 0, 'portal' => 0];
setting_set($cid, 'ppd_synced_at', gmdate('c'));
ppd_ingest($cid, $books, $stats);
$ids = db()->prepare('SELECT txn_id FROM pp_direct WHERE company_id=?'); $ids->execute([$cid]); $ppd = $ids->fetchAll(PDO::FETCH_COLUMN);
ok($ppd === ['QACUST'], 'PayPal Direct Customers holds only the real customer payment (got: ' . implode(',', $ppd) . ')');
// Finance views read the same books (normalised like paypal_report_transactions does).
$tx = array_map(fn($t) => ['id' => $t['transaction_info']['transaction_id'], 'code' => $t['transaction_info']['transaction_event_code'], 'status' => 'S', 'amount' => (float)$t['transaction_info']['transaction_amount']['value'], 'currency' => 'USD', 'date' => $d,
    'counterparty' => (string)($t['payer_info']['payer_name']['alternate_full_name'] ?? ''), 'email' => (string)($t['payer_info']['email_address'] ?? ''), 'subject' => '', 'note' => '', 'bank_ref' => ''], $books);
$r = ['ok' => true, 'transactions' => $tx, 'last_refreshed' => gmdate('c')];
$rg = ['from' => gmdate('Y-m-d', time() - 10 * 86400), 'to' => gmdate('Y-m-d')];
$wd = array_column(ppm_rows_from($cid, $r, $rg, 'withdrawals')['rows'], 'id'); sort($wd);
$sent = array_column(ppm_rows_from($cid, $r, $rg, 'sent')['rows'], 'id'); sort($sent);
ok($wd === ['QAWD1', 'QAWD2'], 'Withdrawn to bank shows both bank withdrawals, incl. WebBank (got: ' . implode(',', $wd) . ')');
ok($sent === ['QASENT1', 'QASENT2'], 'Money sent out shows money sent to WebBank and to a person (got: ' . implode(',', $sent) . ')');
ok(paypal_report_bucket('T0400', -1500) === 'withdrawal' && paypal_report_bucket('T0000', -2000) === 'sent', 'Finance buckets still count withdrawals and money sent out');
db()->prepare('DELETE FROM pp_direct WHERE company_id=?')->execute([$cid]);
try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
