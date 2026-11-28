<?php
// Self-test for the Authorize.Net / NMI hardening (read-mostly; restores any setting it touches).
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/publicpay.php';
require_once __DIR__ . '/../controllers/admin.php';
require_once __DIR__ . '/../controllers/staff.php';
require_once __DIR__ . '/../controllers/home.php';

// Throw-away QA company (removed at the end) so no real company's data or settings are touched.
$qaSlug = 'qa-hardening-selftest';
if (!company_by_slug($qaSlug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA HARDENING SELFTEST', $qaSlug, 'qa-selftest@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($qaSlug)['id']; $fail = 0;
if (!db()->query('SELECT COUNT(*) FROM payment_links WHERE company_id=' . $cid)->fetchColumn())
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,?,?,1,?,0,'all','specific')")->execute([$cid, bin2hex(random_bytes(6)), 'QA Services', 25.0, 'USD', gmdate('c')]);
register_shutdown_function(function () use ($cid) {
    foreach (['orders', 'payment_links', 'settings', 'gateway_accounts', 'webhook_log', 'documents'] as $t) { try { db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([$cid]); } catch (Throwable $e) {} }
    db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
});
// Hold outgoing mail while the test runs and remove the test's own alert e-mails at the very end
// (after any deferred work), so the real company never receives a "Self Test" notice.
$t0 = gmdate('c'); $smtpHold = (string)global_get('smtp_down_until', '0');
global_set('smtp_down_until', (string)(time() + 900));
register_shutdown_function(function () use ($t0, $smtpHold) {
    db()->prepare("DELETE FROM mail_queue WHERE created_at >= ? AND subject LIKE '%Self Test%'")->execute([$t0]);
    if ((int)global_get('smtp_down_until', '0') <= time() + 900) global_set('smtp_down_until', $smtpHold);
});
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

// 1) NMI webhook signature verify
$prev = (string)setting_get($cid, 'nmi_webhook_key_live', '');
setting_set($cid, 'nmi_webhook_key_live', 'selftest-key');
$body = json_encode(['event_id' => 'evt_1', 'event_type' => 'transaction.sale.success', 'event_body' => ['transaction_id' => '999']]);
$nonce = 'abc123'; $sig = hash_hmac('sha256', $nonce . '.' . $body, 'selftest-key');
ok(nmi_verify_webhook($cid, $body, "t=$nonce,s=$sig"), 'nmi_verify_webhook accepts a correctly signed body');
ok(!nmi_verify_webhook($cid, $body, "t=$nonce,s=" . str_repeat('0', 64)), 'nmi_verify_webhook rejects a bad signature');
ok(!nmi_verify_webhook($cid, $body . ' ', "t=$nonce,s=$sig"), 'nmi_verify_webhook rejects a tampered body');
setting_set($cid, 'nmi_webhook_key_live', $prev);

// 2) Authorize.Net event mapping (unknown ids -> informative notes, no DB writes)
$c = db()->query('SELECT * FROM companies WHERE id=' . $cid)->fetch();
$n = webhook_apply_authnet_event($c, 'net.authorize.payment.fraud.held', ['payload' => ['id' => '1']]);
ok(str_contains($n, 'held for fraud review'), 'fraud.held is informational: ' . $n);
$n = webhook_apply_authnet_event($c, 'net.authorize.payment.fraud.declined', ['payload' => ['id' => '000000000']]);
ok(str_contains($n, 'unknown transaction'), 'fraud.declined for unknown txn is harmless: ' . $n);
$n = webhook_apply_authnet_event($c, 'net.authorize.payment.authcapture.created', ['payload' => ['id' => '000000000']]);
ok(str_contains($n, 'nothing to change'), 'authcapture.created does not alter orders: ' . $n);
$n = webhook_apply_authnet_event($c, 'net.authorize.payment.refund.created', ['payload' => ['id' => '']]);
ok(str_contains($n, 'without a transaction id'), 'refund without id handled: ' . $n);

// 3) NMI event mapping on unknown order
$n = webhook_apply_nmi_event($c, 'transaction.sale.success', ['event_body' => ['order_id' => 'nope', 'transaction_id' => '1']]);
ok(str_contains($n, 'unknown order'), 'nmi sale.success unknown order: ' . $n);
$n = webhook_apply_nmi_event($c, 'transaction.refund.success', ['event_body' => ['transaction_id' => '1']]);
ok(str_contains($n, 'unknown NMI transaction'), 'nmi refund unknown txn: ' . $n);

// 4) Chargeback e-mail matcher against a temporary card sale (deleted afterwards)
$tuid = 'selftest' . bin2hex(random_bytes(4));
$lid = (int)db()->query('SELECT id FROM payment_links WHERE company_id=' . $cid . ' ORDER BY id LIMIT 1')->fetchColumn();
db()->prepare('INSERT INTO orders (uid,company_id,link_id,gateway,amount,currency,status,txn_id,customer_email,customer_name,card_last4,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$tuid, $cid, $lid, 'authnet', 1234.56, 'USD', 'paid', '80123456789', 'selftest@example.com', 'Self Test', '4242', gmdate('c')]);
try {
    $m = chargeback_mail_match_order($cid, "Chargeback notice. Transaction ID: 80123456789 Amount: $1,234.56 Reason: Fraud");
    ok($m && $m['uid'] === $tuid, 'matcher finds the sale by transaction id');
    $m2 = chargeback_mail_match_order($cid, "A chargeback was received for USD 1,234.56 on card ending in 4242");
    ok($m2 && $m2['uid'] === $tuid, 'matcher finds the sale by amount + card last 4');
    $m3 = chargeback_mail_match_order($cid, "A chargeback was received for \$1,234.56");
    ok($m3 && $m3['uid'] === $tuid, 'matcher finds a unique-amount sale by amount alone');
    // Flag it exactly as the watcher would (notify=false keeps the self-test silent)
    flag_order_disputed($c, $m, ['reason' => 'Chargeback notice email (Authorize.Net): test', 'stage' => 'chargeback', 'status' => 'open',
        'opened' => gmdate('c'), 'due' => gmdate('c', time() + 10 * 86400), 'dispute_id' => 'CB-1', 'amount_str' => '$1,234.56', 'notify' => false]);
    $row = db()->query("SELECT status, dispute_stage, dispute_id, dispute_due FROM orders WHERE uid='$tuid'")->fetch();
    ok($row['status'] === 'disputed' && $row['dispute_stage'] === 'chargeback' && $row['dispute_id'] === 'CB-1' && $row['dispute_due'] !== '', 'flag_order_disputed stores chargeback + 10-day deadline');
    $m4 = chargeback_mail_match_order($cid, "Transaction ID: 80123456789");
    ok($m4 && $m4['uid'] === $tuid, 'matcher still finds an already-disputed sale (dedupe path)');
} finally {
    db()->prepare('DELETE FROM orders WHERE uid=?')->execute([$tuid]);
}
ok(chargeback_mail_match_order($cid, 'Your weekly newsletter') === null, 'matcher returns null for unrelated text');
ok(preg_match(chargeback_mail_subject_pattern(), 'Chargeback Notification - Case 12345') === 1, 'subject pattern matches a chargeback notice');
ok(preg_match(chargeback_mail_subject_pattern(), 'Your invoice is ready') === 0, 'subject pattern ignores normal mail');
ok(chargeback_mail_extract_case('Case Number: CB-998877 Amount') === 'CB-998877', 'case id extraction');

// 5) authnet_charge status map covers held (4)
$src = file_get_contents(__DIR__ . '/../lib/gateways.php');
ok(str_contains($src, "'4' => 'held'"), 'authnet response code 4 maps to held');

// 6) Refund de-duplication across several partial refunds (NMI handler; same helper used by Authorize.Net + admin refund)
$ruid = 'selftest' . bin2hex(random_bytes(4));
db()->prepare('INSERT INTO orders (uid,company_id,link_id,gateway,amount,currency,status,txn_id,customer_email,customer_name,created_at,refunded_amount,refund_txn,refund_txns) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$ruid, $cid, $lid, 'nmi', 100.00, 'USD', 'partially_refunded', '70001', 'selftest@example.com', 'Self Test', gmdate('c'), '30.00', 'R1', 'R1']);
try {
    $ev = fn(string $rid, string $amt) => ['event_body' => ['transaction_id' => $rid, 'original_transaction_id' => '70001', 'action' => ['action_type' => 'refund', 'amount' => $amt]]];
    $n = webhook_apply_nmi_event($c, 'transaction.refund.success', $ev('R1', '30.00'));
    ok(str_contains($n, 'already recorded'), 'refund echoed back by webhook is not double counted: ' . $n);
    $n = webhook_apply_nmi_event($c, 'transaction.refund.success', $ev('R2', '40.00'));
    $row = db()->query("SELECT status, refunded_amount, refund_txns FROM orders WHERE uid='$ruid'")->fetch();
    ok($row['status'] === 'partially_refunded' && (float)$row['refunded_amount'] === 70.0 && $row['refund_txns'] === 'R1,R2', 'second partial refund accumulates to 70 and tracks both ids: ' . json_encode($row));
    $n = webhook_apply_nmi_event($c, 'transaction.refund.success', $ev('R2', '40.00'));
    ok(str_contains($n, 'already recorded'), 'replay of 2nd refund ignored: ' . $n);
    $n = webhook_apply_nmi_event($c, 'transaction.refund.success', $ev('R3', '30.00'));
    $row = db()->query("SELECT status, refunded_amount FROM orders WHERE uid='$ruid'")->fetch();
    ok($row['status'] === 'refunded' && (float)$row['refunded_amount'] === 100.0, 'third partial completes the full refund: ' . json_encode($row));
    // sale.success with a mismatching amount must NOT mark a pending order paid
    $puid = 'selftest' . bin2hex(random_bytes(4));
    db()->prepare('INSERT INTO orders (uid,company_id,link_id,gateway,amount,currency,status,customer_email,customer_name,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$puid, $cid, $lid, 'nmi', 50.00, 'USD', 'pending', 'selftest@example.com', 'Self Test', gmdate('c')]);
    $n = webhook_apply_nmi_event($c, 'transaction.sale.success', ['event_body' => ['transaction_id' => '70002', 'order_id' => substr($puid, 0, 20), 'action' => ['amount' => '10.00']]]);
    $st = db()->query("SELECT status FROM orders WHERE uid='$puid'")->fetchColumn();
    ok($st === 'pending' && str_contains($n, 'does not match'), 'sale.success with wrong amount leaves order pending: ' . $n);
    // Authorize.Net fraud.declined on a pending held order -> failed (not refunded)
    db()->prepare("UPDATE orders SET gateway='authnet', txn_id='70003' WHERE uid=?")->execute([$puid]);
    $n = webhook_apply_authnet_event($c, 'net.authorize.payment.fraud.declined', ['payload' => ['id' => '70003']]);
    $st = db()->query("SELECT status FROM orders WHERE uid='$puid'")->fetchColumn();
    ok($st === 'failed', 'fraud.declined marks the held order failed: ' . $n);
    db()->prepare('DELETE FROM orders WHERE uid=?')->execute([$puid]);
} finally {
    db()->prepare('DELETE FROM orders WHERE uid=?')->execute([$ruid]);
}
ok(function_exists('webhook_release'), 'webhook_release exists (claim is released when a handler throws)');

// 7) Dispute alert policy: alert once, silent updates, re-alert only on escalation / more-info, resolved once
$GLOBALS['PL_PUSH_DRYRUN'] = true; $GLOBALS['PL_PUSH_LOG'] = [];
$subsBefore = (string)global_get('push_subs', ''); // alerts need a device on file; dry-run never contacts it
if ($subsBefore === '') global_set('push_subs', json_encode([['endpoint' => 'https://example.invalid/qa', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]]));
$duid = 'selftest' . bin2hex(random_bytes(4));
db()->prepare('INSERT INTO orders (uid,company_id,link_id,gateway,amount,currency,status,txn_id,customer_email,customer_name,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$duid, $cid, $lid, 'paypal', 399.99, 'USD', 'paid', 'PPCAP1', 'selftest@example.com', 'Self Test', gmdate('c')]);
try {
    $load = fn() => db()->query("SELECT * FROM orders WHERE uid='$duid'")->fetch();
    $d = ['reason' => 'CREDIT_NOT_PROCESSED', 'stage' => 'INQUIRY', 'status' => 'WAITING_FOR_SELLER_RESPONSE', 'opened' => gmdate('c'), 'due' => gmdate('c', time() + 10 * 86400), 'dispute_id' => 'PP-D-1', 'amount_str' => '399.99 USD', 'notify' => true];
    flag_order_disputed($c, $load(), $d);
    ok(count($GLOBALS['PL_PUSH_LOG']) === 1 && str_contains($GLOBALS['PL_PUSH_LOG'][0], 'CHARGEBACK'), 'first dispute event alerts once: ' . json_encode($GLOBALS['PL_PUSH_LOG']));
    flag_order_disputed($c, $load(), $d);  // PayPal UPDATED with identical data
    flag_order_disputed($c, $load(), $d + ['status' => 'UNDER_REVIEW']);
    ok(count($GLOBALS['PL_PUSH_LOG']) === 1, 'repeated UPDATED events are silent (still 1 alert)');
    // merchant marks responded
    db()->prepare("UPDATE orders SET dispute_responded_at=? WHERE uid=?")->execute([gmdate('c'), $duid]);
    flag_order_disputed($c, $load(), array_merge($d, ['status' => 'WAITING_FOR_SELLER_RESPONSE']));  // same deadline -> silent
    ok(count($GLOBALS['PL_PUSH_LOG']) === 1 && $load()['dispute_responded_at'] !== '', 'after Responded: same-deadline update stays silent and keeps Responded');
    // PayPal asks for more info with a NEW deadline -> one alert, countdown reopened
    flag_order_disputed($c, $load(), array_merge($d, ['status' => 'WAITING_FOR_SELLER_RESPONSE', 'due' => gmdate('c', time() + 15 * 86400)]));
    ok(count($GLOBALS['PL_PUSH_LOG']) === 2 && str_contains(end($GLOBALS['PL_PUSH_LOG']), 'MORE INFO') && (string)$load()['dispute_responded_at'] === '', 'more-info with new deadline re-alerts once and reopens the countdown');
    db()->prepare("UPDATE orders SET dispute_responded_at=? WHERE uid=?")->execute([gmdate('c'), $duid]);
    // escalation INQUIRY -> CHARGEBACK -> one alert, reopened
    flag_order_disputed($c, $load(), array_merge($d, ['stage' => 'CHARGEBACK', 'due' => gmdate('c', time() + 15 * 86400)]));
    ok(count($GLOBALS['PL_PUSH_LOG']) === 3 && str_contains(end($GLOBALS['PL_PUSH_LOG']), 'ESCALATED') && (string)$load()['dispute_responded_at'] === '', 'escalation re-alerts once and reopens the countdown');
    flag_order_disputed($c, $load(), array_merge($d, ['stage' => 'CHARGEBACK']));
    ok(count($GLOBALS['PL_PUSH_LOG']) === 3, 'same-stage update after escalation is silent');
    // resolved in seller favour -> outcome won, responded set, one alert; a replay is silent
    $n = resolve_order_dispute($c, $load(), 'won', 'RESOLVED', 'resolved test');
    $row = $load();
    ok($row['dispute_outcome'] === 'won' && $row['dispute_responded_at'] !== '' && count($GLOBALS['PL_PUSH_LOG']) === 4 && str_contains(end($GLOBALS['PL_PUSH_LOG']), 'WON'), 'RESOLVED sets Won + alerts once: ' . $n);
    resolve_order_dispute($c, $load(), 'won', 'RESOLVED', 'resolved test again');
    flag_order_disputed($c, $load(), array_merge($d, ['stage' => 'ARBITRATION']));
    ok(count($GLOBALS['PL_PUSH_LOG']) === 4, 'no alerts after the dispute is decided');
    ok($row['status'] === 'disputed', 'decided dispute keeps status disputed (revenue deduction stays)');
} finally {
    db()->prepare('DELETE FROM orders WHERE uid=?')->execute([$duid]);
    $GLOBALS['PL_PUSH_DRYRUN'] = false;
    global_set('push_subs', $subsBefore);
}

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
