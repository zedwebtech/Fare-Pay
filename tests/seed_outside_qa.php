<?php
// QA data for the "Sent outside" feature: php tests/seed_outside_qa.php [seed|order <link_id> <status>|cleanup]
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
$slug = 'qa-outside-ui';
$cmd = $argv[1] ?? 'seed';
$co = company_by_slug($slug);
if ($cmd === 'cleanup') {
    if ($co) {
        $cid = (int)$co['id'];
        foreach (db()->query("SELECT id FROM link_sends WHERE company_id=$cid")->fetchAll(PDO::FETCH_COLUMN) as $sid) db()->prepare('DELETE FROM link_send_events WHERE send_id=?')->execute([(int)$sid]);
        foreach (['link_sends', 'orders', 'payment_links', 'settings', 'mail_queue'] as $t) { try { db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([$cid]); } catch (Throwable $e) {} }
        db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
    }
    echo "cleaned\n"; exit(0);
}
if (!$co) { db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA OUTSIDE UI', $slug, 'qa-outside-ui@example.invalid', gmdate('c')]); $co = company_by_slug($slug); }
$cid = (int)$co['id'];
$order = function (int $lid, string $status, string $email, string $name, float $amt) use ($cid): string {
    $uid = bin2hex(random_bytes(8));
    db()->prepare("INSERT INTO orders (uid, company_id, link_id, gateway, amount, currency, status, customer_email, customer_name, error_message, created_at) VALUES (?,?,?,'paypal',?,'USD',?,?,?,?,?)")->execute([$uid, $cid, $lid, $amt, $status, $email, $name, $status === 'failed' ? 'Your bank declined this payment.' : null, gmdate('c')]);
    if ($status === 'paid') specific_link_expire_for_order($uid);
    return $uid;
};
if ($cmd === 'order') { echo $order((int)$argv[2], (string)$argv[3], 'late@example.com', 'Late Customer', (float)db()->query('SELECT amount FROM payment_links WHERE id=' . (int)$argv[2])->fetchColumn()), "\n"; link_send_sync_outside($cid); exit(0); }
if ($cmd === 'bulk') {
    // N waiting sends (saved, not emailed) of one General link, for paging tests.
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,0,'USD',1,?,1,'paypal','general')")->execute([$cid, rand_token(6), 'QA Bulk general', gmdate('c')]);
    $gl = db()->query('SELECT * FROM payment_links WHERE id=' . (int)db()->lastInsertId())->fetch();
    for ($i = 1; $i <= (int)($argv[2] ?? 25); $i++) link_send_create($co, $gl, ['name' => 'Bulk Customer ' . $i, 'email' => 'bulk' . $i . '@example.com', 'staff_id' => 0], false);
    echo "bulk done\n"; exit(0);
}
$mk = function (string $title, float $amt) use ($cid): int {
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,?,'USD',1,?,0,'paypal','specific')")->execute([$cid, rand_token(6), $title, $amt, gmdate('c', time() - 3600)]);
    return (int)db()->lastInsertId();
};
$ids = [];
$ids['declined'] = $mk('QA Declined outside', 111.11); $order($ids['declined'], 'failed', 'decl@example.com', 'Dee Clined', 111.11);
$ids['paid'] = $mk('QA Paid outside', 222.22); $order($ids['paid'], 'paid', 'paid@example.com', 'Pat Paid', 222.22);
$ids['pending'] = $mk('QA Pending outside', 333.33); $order($ids['pending'], 'pending', 'pend@example.com', 'Penny Pending', 333.33);
$ids['both'] = $mk('QA Sent in panel, paid outside', 444.44);
$s = link_send_create($co, db()->query('SELECT * FROM payment_links WHERE id=' . $ids['both'])->fetch(), ['name' => 'Bea Both', 'email' => 'both@example.com', 'staff_id' => 0], false);
$order($ids['both'], 'paid', 'both@example.com', 'Bea Both', 444.44);
$ids['both_copy_send_uid'] = $s['uid'];
$ids['unused'] = $mk('QA Unused specific', 555.55);
link_send_sync_outside($cid);
$ids['company_id'] = $cid;
echo json_encode($ids, JSON_PRETTY_PRINT), "\n";
