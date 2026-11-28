<?php
// Mock-network self-test of the PayPal chargeback monitor (lib/disputes.php) on a throw-away
// QA company. No real PayPal call, no push sent, test e-mails are removed. Cleans up after itself.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/admin/chargebacks';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/admin.php';
require_once __DIR__ . '/../controllers/publicpay.php';

$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$GLOBALS['PL_PUSH_DRYRUN'] = true; $GLOBALS['PL_PUSH_LOG'] = [];
global_set('mail_drain_last', (string)(time() + 600)); // keep the shutdown drain from sending test mails
$ackBefore = (string)global_get('chargeback_acked', '');
$hostBefore = (string)global_get('pp_webhook_host', '');
$subsBefore = (string)global_get('push_subs', '');
if ($subsBefore === '') global_set('push_subs', json_encode([['endpoint' => 'https://example.invalid/qa', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]]));

$slug = 'qa-disputes-' . bin2hex(random_bytes(3));
db()->prepare('INSERT INTO companies (uid, name, slug, created_at, email, enabled) VALUES (?,?,?,?,?,1)')->execute([bin2hex(random_bytes(6)), 'QA DISPUTES LLC', $slug, gmdate('c'), 'qa-company@example.com']);
$cid = (int)db()->lastInsertId();
$company = company_by_id($cid);
foreach (['mode' => 'test', 'paypal_client_id_test' => 'pp-id', 'paypal_secret_test' => 'pp-secret', 'paypal_webhook_id_test' => 'WH-OLD', 'paypal_webhook_id_live' => 'WH-REAL'] as $k => $v) setting_set($cid, $k, $v);
function mkpaid(int $cid, string $txn, float $amt): string {
    $uid = bin2hex(random_bytes(8));
    order_insert($uid, $cid, 0, 'paypal', $amt, 'USD', 'paid', $txn, 'buyer@example.com', 'Jane Buyer', null, null);
    return $uid;
}
function orow(string $uid): array { $s = db()->prepare('SELECT * FROM orders WHERE uid=?'); $s->execute([$uid]); return $s->fetch() ?: []; }
function mails(int $cid): int { return (int)db()->query("SELECT COUNT(*) FROM mail_queue WHERE subject LIKE '%QA DISPUTES LLC%'")->fetchColumn(); }
function pushes(): int { return count($GLOBALS['PL_PUSH_LOG']); }
function dispute(string $id, string $txn, string $status, string $upd, array $x = []): array {
    return $x + ['dispute_id' => $id, 'create_time' => '2026-11-20T10:00:00.000Z', 'update_time' => $upd, 'reason' => 'UNAUTHORISED', 'status' => $status,
        'dispute_amount' => ['currency_code' => 'USD', 'value' => '120.00'], 'dispute_life_cycle_stage' => $x['dispute_life_cycle_stage'] ?? 'CHARGEBACK',
        'seller_response_due_date' => '2026-12-01T10:00:00.000Z',
        'disputed_transactions' => [['seller_transaction_id' => $txn, 'buyer' => ['name' => 'Jane Buyer'], 'seller' => ['merchant_id' => 'QAMERCHANT1']]]];
}
$LIST = []; $DETAIL = []; $CALLS = []; $HOOKS = []; $PATCHED = null; $VERIFY_OK = 'WH-REAL';
$GLOBALS['PL_GW_CURL_MOCK'] = function ($m, $url, $h, $b) {
    global $LIST, $DETAIL, $CALLS, $HOOKS, $PATCHED, $VERIFY_OK;
    $CALLS[] = $m . ' ' . $url;
    if (str_contains($url, '/v1/oauth2/token')) return [200, json_encode(['access_token' => 'tok', 'scope' => 'x'])];
    if (preg_match('#/v1/customer/disputes/([^?/]+)$#', $url, $mm)) return isset($DETAIL[$mm[1]]) ? [200, json_encode($DETAIL[$mm[1]])] : [404, '{}'];
    if (str_contains($url, '/v1/customer/disputes')) return [200, json_encode(['items' => $LIST, 'links' => []])];
    if (str_contains($url, '/v1/notifications/verify-webhook-signature')) { $p = json_decode((string)$b, true); return [200, json_encode(['verification_status' => ($p['webhook_id'] ?? '') === $VERIFY_OK ? 'SUCCESS' : 'FAILURE'])]; }
    if ($m === 'PATCH' && str_contains($url, '/v1/notifications/webhooks/')) { $PATCHED = json_decode((string)$b, true); $id = basename(parse_url($url, PHP_URL_PATH)); return [200, json_encode(['id' => $id])]; }
    if ($m === 'GET' && str_contains($url, '/v1/notifications/webhooks')) return [200, json_encode(['webhooks' => $HOOKS])];
    return [404, '{}'];
};
$mk = fn(array $d) => ['dispute_id' => $d['dispute_id'], 'update_time' => $d['update_time'], 'create_time' => $d['create_time'], 'status' => $d['status']];

try {
    global_set('pp_webhook_host', 'farepay-example.com');
    $u0 = mkpaid($cid, 'QATXN0', 80.00);
    $u1 = mkpaid($cid, 'QATXN1', 120.00);

    // 1) First pass = quiet historical import
    $d0 = dispute('PP-QA-0', 'QATXN0', 'UNDER_REVIEW', '2026-11-21T10:00:00.000Z');
    $LIST = [$mk($d0)]; $DETAIL = ['PP-QA-0' => $d0];
    $r = pp_dispute_sync_company($company);
    $o0 = orow($u0);
    ok($o0['status'] === 'disputed' && $o0['dispute_id'] === 'PP-QA-0', 'baseline: historical dispute flags the sale');
    ok(pushes() === 0 && mails($cid) === 0, 'baseline: no phone alert, no email');
    ok(in_array($u0, chargeback_acked(), true), 'baseline: kept out of the "new chargeback" banner');
    ok(trim((string)$o0['dispute_responded_at']) !== '', 'baseline: under-review dispute not counted as overdue');
    ok((string)setting_get($cid, 'ppd_baseline_done', '') === '1' && !empty($r['complete']), 'baseline completes and is remembered');

    // 2) New dispute after the baseline -> flagged + phone + email (company + admin)
    $d1 = dispute('PP-QA-1', 'QATXN1', 'WAITING_FOR_SELLER_RESPONSE', '2026-11-23T10:00:00.000Z', ['dispute_life_cycle_stage' => 'INQUIRY']);
    $LIST = [$mk($d0), $mk($d1)]; $DETAIL['PP-QA-1'] = $d1;
    $CALLS = [];
    $r = pp_dispute_sync_company($company);
    $o1 = orow($u1);
    ok($o1['status'] === 'disputed' && $o1['dispute_status'] === 'WAITING_FOR_SELLER_RESPONSE', 'new dispute flags the sale');
    ok(pushes() === 1 && str_contains($GLOBALS['PL_PUSH_LOG'][0], 'CHARGEBACK'), 'new dispute: one phone alert');
    $expMails = smtp_configured() ? (admin_copy_email() !== '' ? 2 : 1) : 0;
    ok(mails($cid) === $expMails, 'new dispute: email to company + admin (' . mails($cid) . ')');
    ok(!array_filter($CALLS, fn($c) => str_contains($c, 'disputes/PP-QA-0')), 'unchanged dispute is not re-fetched');

    // 3) Same update again (webhook replay) -> silent
    pp_dispute_apply($company, $d1, false, 'webhook');
    ok(pushes() === 1 && mails($cid) === $expMails, 'repeat of the same dispute: no second alert');

    // 4) Escalation inquiry -> chargeback re-alerts
    $d1b = dispute('PP-QA-1', 'QATXN1', 'WAITING_FOR_SELLER_RESPONSE', '2026-11-24T10:00:00.000Z', ['dispute_life_cycle_stage' => 'CHARGEBACK']);
    pp_dispute_apply($company, $d1b, false, 'webhook');
    ok(pushes() === 2 && str_contains($GLOBALS['PL_PUSH_LOG'][1], 'ESCALATED'), 'escalation: phone alert');
    ok(mails($cid) === $expMails * 2, 'escalation: email');

    // 5) Older update arriving late is ignored
    $res = pp_dispute_apply($company, dispute('PP-QA-1', 'QATXN1', 'OPEN', '2026-11-22T10:00:00.000Z', ['dispute_life_cycle_stage' => 'INQUIRY']), false, 'webhook');
    ok($res['kind'] === 'skipped' && orow($u1)['dispute_stage'] === 'CHARGEBACK', 'out-of-order older update ignored');

    // 6) Resolved (buyer favour) -> lost + alert
    $d1c = dispute('PP-QA-1', 'QATXN1', 'RESOLVED', '2026-11-25T10:00:00.000Z', ['dispute_outcome' => ['outcome_code' => 'RESOLVED_BUYER_FAVOUR']]);
    pp_dispute_apply($company, $d1c, false, 'webhook');
    ok(orow($u1)['dispute_outcome'] === 'lost', 'resolved buyer favour = Lost');
    ok(pushes() === 3 && str_contains($GLOBALS['PL_PUSH_LOG'][2], 'LOST'), 'resolution: phone alert');
    ok(mails($cid) === $expMails * 3, 'resolution: email');

    // 7) Dispute on a PayPal payment not made through FARE PAY
    $d2 = dispute('PP-QA-2', 'NOT-IN-FAREPAY', 'WAITING_FOR_SELLER_RESPONSE', '2026-11-23T11:00:00.000Z');
    $res = pp_dispute_apply($company, $d2, false, 'webhook');
    $row = pp_dispute_row($cid, 'PP-QA-2');
    ok($res['kind'] === 'unmatched' && $row && (string)$row['order_uid'] === '' && (float)$row['amount'] === 120.0, 'unmatched dispute recorded');
    ok(pushes() === 4 && mails($cid) === $expMails * 4, 'unmatched dispute: phone + email');
    pp_dispute_apply($company, dispute('PP-QA-2', 'NOT-IN-FAREPAY', 'UNDER_REVIEW', '2026-11-24T11:00:00.000Z'), false, 'sync');
    ok(pushes() === 4, 'unmatched dispute: alerted only once');
    pp_dispute_apply($company, dispute('PP-QA-2', 'NOT-IN-FAREPAY', 'RESOLVED', '2026-11-26T11:00:00.000Z', ['dispute_outcome' => ['outcome_code' => 'RESOLVED_SELLER_FAVOUR']]), false, 'sync');
    ok(pushes() === 5 && str_contains($GLOBALS['PL_PUSH_LOG'][4], 'WON'), 'unmatched dispute: decision alerted');
    $html = pp_unmatched_list_html($cid);
    ok(str_contains($html, 'pp-unmatched-row-PP-QA-2'), 'unmatched dispute listed on the Chargebacks tab');
    $net = (float)db()->query('SELECT ' . sql_net() . ' FROM orders WHERE company_id=' . $cid)->fetchColumn();
    ok(abs($net) < 0.01, 'revenue: both FARE PAY chargebacks deducted, the non-FARE PAY one not (net ' . $net . ')');

    // 8) Shared-URL webhook: company found by PayPal merchant id
    ok((string)setting_get($cid, 'paypal_merchant_id', '') === 'QAMERCHANT1', 'merchant id learned');
    $fc = pp_webhook_resolve_company(dispute('PP-QA-9', 'X', 'OPEN', '2026-11-23T11:00:00.000Z'), '{}', []);
    ok($fc && (int)$fc['id'] === $cid, 'shared webhook URL resolves the company by merchant id');

    // 9) Webhook ID saved in the other slot still verifies
    ok(paypal_verify_webhook($cid, json_encode(['id' => 'WH-EVT']), ['paypal-transmission-id' => 't']), 'webhook verifies with the ID from the other slot');

    // 10) Webhook health + fix
    $HOOKS = [['id' => 'WH-REAL', 'url' => 'https://fivecodelabsoftware.com/webhook/paypal/' . $slug, 'event_types' => [['name' => '*']]]];
    $chk = pp_webhook_check($company);
    ok($chk['state'] === 'url', 'wrong webhook address detected (' . $chk['state'] . ')');
    $fix = pp_webhook_fix($company);
    ok(($PATCHED[0]['value'] ?? '') === 'https://farepay-example.com/webhook/paypal/' . $slug && ($PATCHED[1]['value'][0]['name'] ?? '') === '*', 'fix points the webhook at the live site with all events');
    ok((string)setting_get($cid, 'paypal_webhook_id_test', '') === 'WH-REAL', 'fix saves the Webhook ID');
    $HOOKS[0]['url'] = 'https://farepay-example.com/webhook/paypal/' . $slug;
    ok(pp_webhook_check($company)['state'] === 'ok', 'healthy webhook reported OK');
    $HOOKS[0]['event_types'] = [['name' => '*']]; $PATCHED = null;
    $again = pp_webhook_fix($company);
    ok($again['ok'] && $PATCHED === null, 're-applying an already correct webhook succeeds without a PATCH');

    // 11) Automatic sync only on the live domain (no duplicate alerts from copies)
    ok(pp_host_norm('www.FarePay-Example.com:443') === 'farepay-example.com', 'host normalisation');
} catch (\Throwable $e) {
    ok(false, 'exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    unset($GLOBALS['PL_GW_CURL_MOCK']);
    db()->exec("DELETE FROM mail_queue WHERE subject LIKE '%QA DISPUTES LLC%'");
    foreach (['orders', 'settings', 'paypal_disputes', 'webhook_log'] as $t) db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([$cid]);
    db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
    global_set('chargeback_acked', $ackBefore);
    global_set('pp_webhook_host', $hostBefore);
    global_set('push_subs', $subsBefore);
    global_set('mail_drain_last', '0');
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
