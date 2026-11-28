<?php
// Self-test: Specific links expire when paid in the portal or straight in PayPal (invoice), never when declined; AVS partial match on an approved payment is amber.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$slug = 'qa-specific-selftest';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA SPECIFIC', $slug, 'qa-sp@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($slug)['id'];
$mk = function (string $title, float $amt, string $kind = 'specific') use ($cid): int {
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,?,'USD',1,?,0,'all',?)")->execute([$cid, bin2hex(random_bytes(8)), $title, $amt, gmdate('c', time() - 7200), $kind]);
    return (int)db()->lastInsertId();
};
$exp = function (int $id): bool { $s = db()->prepare('SELECT COALESCE(expired_at,\'\') FROM payment_links WHERE id=?'); $s->execute([$id]); return (string)$s->fetchColumn() !== ''; };
$order = function (int $lid, string $status) use ($cid): string {
    $uid = bin2hex(random_bytes(8));
    db()->prepare("INSERT INTO orders (uid, company_id, link_id, gateway, amount, currency, status, customer_email, customer_name, created_at, billing_json) VALUES (?,?,?,'paypal',65,'USD',?,?,?,?,?)")->execute([$uid, $cid, $lid, $status, 'giannis@example.com', 'Giannis', gmdate('c'), json_encode(['zip' => '46104'])]);
    return $uid;
};
// 1) declined portal payment keeps the link; paid one expires it
$l1 = $mk('Flight ATH to JFK', 65.0);
specific_link_expire_for_order($order($l1, 'failed'));
ok(!$exp($l1), 'Declined payment: Specific link stays');
specific_link_expire_for_order($order($l1, 'paid'));
ok($exp($l1), 'Paid in the portal: Specific link expires (leaves the Specific tab)');
// 2) sent to a customer, then paid by PayPal invoice
$base = $mk('Hotel Rome 3 nights', 480.0); $copy = $mk('Hotel Rome 3 nights', 480.0, 'sent');
db()->prepare("INSERT INTO link_sends (uid, company_id, base_link_id, link_id, kind, customer_name, customer_email, title, amount, currency, via, created_at) VALUES (?,?,?,?,'specific','Ann','ann@example.com','Hotel Rome 3 nights',480,'USD','email',?)")->execute([bin2hex(random_bytes(6)), $cid, $base, $copy, gmdate('c', time() - 3600)]);
$r = specific_link_expire_for_direct($cid, ['txn_id' => 'QAINV1', 'amount' => 480.0, 'currency' => 'USD', 'payer_email' => 'other@example.com', 'paid_at' => gmdate('c'), 'subject' => 'Invoice 1001']);
ok($r === [] && !$exp($base), 'PayPal payment from a different customer with no matching title: link stays');
$r = specific_link_expire_for_direct($cid, ['txn_id' => 'QAINV2', 'amount' => 480.0, 'currency' => 'USD', 'payer_email' => 'Ann@Example.com', 'paid_at' => gmdate('c'), 'subject' => 'Invoice 1002']);
ok($exp($base) && $exp($copy), 'Paid by PayPal invoice by the customer it was sent to: Specific link + their copy expire');
// 3) not sent - matched by title + amount on the PayPal invoice
$l3 = $mk('SUV rental 5 days', 300.0);
specific_link_expire_for_direct($cid, ['txn_id' => 'QAINV3', 'amount' => 299.0, 'currency' => 'USD', 'payer_email' => 'x@example.com', 'items_pp' => json_encode([['name' => 'SUV rental 5 days']])]);
ok(!$exp($l3), 'Different amount: link stays');
specific_link_expire_for_direct($cid, ['txn_id' => 'QAINV4', 'amount' => 300.0, 'currency' => 'USD', 'payer_email' => 'x@example.com', 'items_pp' => json_encode([['name' => 'SUV Rental 5 days']])]);
ok($exp($l3), 'PayPal invoice with the link title + same amount: link expires');
// 4) via the PayPal direct sync (ppd_ingest)
$l4 = $mk('Visa service fee', 120.0);
$stats = ['new' => 0, 'updated' => 0, 'adjusted' => 0, 'portal' => 0];
setting_set($cid, 'ppd_synced_at', gmdate('c'));
ppd_ingest($cid, [['transaction_info' => ['transaction_id' => 'QAPPD5', 'transaction_event_code' => 'T0000', 'transaction_status' => 'S', 'transaction_initiation_date' => gmdate('c'), 'transaction_amount' => ['currency_code' => 'USD', 'value' => '120.00'], 'transaction_subject' => 'Visa service fee'], 'payer_info' => ['email_address' => 'buyer@example.com', 'payer_name' => ['alternate_full_name' => 'Buyer One']]]], $stats);
ok($exp($l4), 'PayPal Direct sync of a completed invoice payment expires the matching Specific link');
// 4b) short / generic title never matches; already-synced invoice payment is back-filled by the sweep
$l5 = $mk('Fee', 50.0);
specific_link_expire_for_direct($cid, ['txn_id' => 'QAINV6', 'amount' => 50.0, 'currency' => 'USD', 'payer_email' => 'y@example.com', 'subject' => 'Service fee']);
ok(!$exp($l5), 'Short title "Fee" is never matched by title');
$l6 = $mk('Tour package Paris', 900.0);
db()->prepare("INSERT INTO pp_direct (uid, company_id, txn_id, event_code, pp_status, status, amount, currency, paid_at, payer_email, subject, hidden, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?,?)")->execute([ppd_uid($cid, 'QAOLD7'), $cid, 'QAOLD7', 'T0000', 'S', 'completed', 900.0, 'USD', gmdate('c', time() - 3600), 'z@example.com', 'Tour package Paris', gmdate('c'), gmdate('c')]);
global_set('specific_expiry_since', gmdate('c', time() - 86400));
specific_links_expire_sweep();
ok($exp($l6), 'Invoice payment synced before this release is back-filled by the background sweep');
$l7 = $mk('Tour package Paris', 900.0); db()->prepare('UPDATE payment_links SET created_at=? WHERE id=?')->execute([gmdate('c'), $l7]);
specific_links_expire_sweep();
ok(!$exp($l7), 'A NEW link made after an old PayPal payment is not expired by it');
// 5) AVS chip
$o = ['uid' => 'qa-avs', 'company_id' => $cid, 'status' => 'paid', 'gateway' => 'paypal', 'amount' => 65, 'currency' => 'USD', 'created_at' => gmdate('c'), 'customer_name' => 'G', 'customer_email' => 'g@example.com', 'billing_json' => json_encode(['zip' => '46104']),
    'raw' => json_encode(['purchase_units' => [['payments' => ['captures' => [['id' => 'CAP1', 'status' => 'COMPLETED', 'processor_response' => ['avs_code' => 'A', 'cvv_code' => 'M', 'response_code' => '0000']]]]]]])];
$d = decline_info($o);
ok(($d['avs']['code'] ?? '') === 'A', 'AVS code A is read from the PayPal capture');
foreach (db()->query("SELECT id FROM link_sends WHERE company_id=$cid")->fetchAll(PDO::FETCH_COLUMN) as $sid) db()->prepare('DELETE FROM link_send_events WHERE send_id=?')->execute([(int)$sid]);
db()->prepare('DELETE FROM link_sends WHERE company_id=?')->execute([$cid]);
db()->prepare('DELETE FROM orders WHERE company_id=?')->execute([$cid]);
db()->prepare('DELETE FROM pp_direct WHERE company_id=?')->execute([$cid]);
db()->prepare('DELETE FROM payment_links WHERE company_id=?')->execute([$cid]);
try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
