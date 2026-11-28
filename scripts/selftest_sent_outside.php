<?php
// Self-test: Specific links shared outside the panel show under "Links Sent to Customers" as "Sent outside" with their status,
// leave the Specific tab, and a payment on them closes the private copies emailed from the panel.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../controllers/admin_linksends.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$slug = 'qa-outside-selftest';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA OUTSIDE', $slug, 'qa-out@example.invalid', gmdate('c')]);
$cid = (int)company_by_slug($slug)['id'];
$mk = function (string $title, float $amt, string $kind = 'specific') use ($cid): int {
    db()->prepare("INSERT INTO payment_links (company_id, token, title, amount, currency, active, created_at, open_amount, pay_method, link_kind) VALUES (?,?,?,?,'USD',1,?,0,'all',?)")->execute([$cid, bin2hex(random_bytes(8)), $title, $amt, gmdate('c', time() - 7200), $kind]);
    return (int)db()->lastInsertId();
};
$order = function (int $lid, string $status, string $email = 'ann@example.com') use ($cid): string {
    $uid = bin2hex(random_bytes(8));
    db()->prepare("INSERT INTO orders (uid, company_id, link_id, gateway, amount, currency, status, customer_email, customer_name, created_at) VALUES (?,?,?,'paypal',120,'USD',?,?,?,?)")->execute([$uid, $cid, $lid, $status, $email, 'Ann   Smith', gmdate('c')]);
    return $uid;
};
$outRow = function (int $lid): ?array { $s = db()->prepare('SELECT * FROM link_sends WHERE link_id=?'); $s->execute([$lid]); return $s->fetch() ?: null; };
$specTab = function () use ($cid): array { return array_map('intval', db()->query("SELECT id FROM payment_links WHERE company_id=$cid AND link_kind='specific' AND COALESCE(expired_at,'')='' AND NOT EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1)")->fetchAll(PDO::FETCH_COLUMN)); };
$rows = function () use ($cid): array { $o = []; foreach (ls_rows($cid, '') as $r) $o[(int)$r['s']['link_id']] = $r; return $o; };

// 1) not used yet: stays in Specific, no card
$a = $mk('Flight JFK to LAX', 120.0);
link_send_sync_outside($cid);
ok($outRow($a) === null && in_array($a, $specTab(), true), 'Specific link nobody used: stays in Specific, no card');
// 2) declined on the link shared outside -> card "Sent outside · Declined", leaves Specific tab, link still payable
$order($a, 'failed');
$r = $rows()[$a] ?? null;
ok($r && link_send_is_outside($r['s']) && $r['state'][0] === 'declined' && str_starts_with($r['state'][1], 'Sent outside · Declined'), 'Declined on the link sent outside: card shows "Sent outside · Declined"');
ok($r && $r['s']['customer_email'] === 'ann@example.com' && $r['s']['customer_name'] === 'Ann Smith', 'Customer name + email come from the checkout');
ok(!in_array($a, $specTab(), true), 'It left the Specific tab');
$l = db()->query("SELECT active, COALESCE(expired_at,'') x FROM payment_links WHERE id=$a")->fetch();
ok((int)$l['active'] === 1 && $l['x'] === '', 'Declined: the link still works so the customer can try again');
link_send_sync_outside($cid); link_send_sync_outside($cid);
ok((int)db()->query("SELECT COUNT(*) FROM link_sends WHERE link_id=$a")->fetchColumn() === 1, 'Only one card per link');
// 3) then paid -> "Sent outside · Paid", link expires
specific_link_expire_for_order($order($a, 'paid'));
$r = $rows()[$a] ?? null;
ok($r && $r['state'][0] === 'paid' && $r['state'][1] === 'Sent outside · Paid', 'Paid on the link sent outside: card shows "Sent outside · Paid"');
ok((string)db()->query("SELECT COALESCE(expired_at,'') FROM payment_links WHERE id=$a")->fetchColumn() !== '', 'Paid: the Specific link expires');
// 4) pending
$p = $mk('Hotel Rome', 480.0);
$order($p, 'pending', 'bob@example.com');
$r = $rows()[$p] ?? null;
ok($r && $r['state'][1] === 'Sent outside · Payment pending', 'Pending on the link sent outside: "Sent outside · Payment pending"');
// 5) Specific link also emailed from the panel to a customer; customer pays the copy you emailed yourself -> the panel copy closes
$b = $mk('SUV rental 5 days', 300.0);
$s = link_send_create(['id' => $cid, 'name' => 'QA OUTSIDE', 'slug' => $slug], db()->query("SELECT * FROM payment_links WHERE id=$b")->fetch(), ['name' => 'Cara Lee', 'email' => 'cara@example.com', 'staff_id' => 0], false);
$copy = (int)$s['link_id'];
$paidUid = $order($b, 'paid', 'cara@example.com');
specific_link_expire_for_order($paidUid);
$cl = db()->query("SELECT active, COALESCE(expired_at,'') x, paid_order_uid FROM payment_links WHERE id=$copy")->fetch();
ok((int)$cl['active'] === 0 && $cl['x'] !== '' && $cl['paid_order_uid'] === $paidUid, 'Paid on the link sent outside: the private copy emailed from the panel is switched off (no double payment)');
$all = $rows();
$cr = null; foreach ($all as $x) if ((int)$x['s']['id'] === (int)$s['id']) $cr = $x;
ok($cr && $cr['state'][0] === 'closed' && $cr['state'][1] === 'Paid on the link sent outside', 'Panel card shows "Paid on the link sent outside"');
ok(($all[$b]['state'][1] ?? '') === 'Sent outside · Paid', 'And the outside card shows "Sent outside · Paid"');
$unpaid = (int)db()->query("SELECT COUNT(*) FROM link_sends s WHERE s.company_id=$cid AND " . sql_send_unpaid('s'))->fetchColumn();
ok($unpaid === 1, 'Waiting count: only the pending one (paid + closed ones do not count)');
// 6) history back-fill: copy of a link paid outside BEFORE this release is closed by the sync
$c2 = $mk('Visa fee', 90.0);
$s2 = link_send_create(['id' => $cid, 'name' => 'QA OUTSIDE', 'slug' => $slug], db()->query("SELECT * FROM payment_links WHERE id=$c2")->fetch(), ['name' => 'Dan', 'email' => 'dan@example.com', 'staff_id' => 0], false);
$u2 = $order($c2, 'paid', 'dan@example.com');
db()->prepare("UPDATE payment_links SET active=0, expired_at=?, paid_order_uid=? WHERE id=?")->execute([gmdate('c'), $u2, $c2]);
link_send_sync_outside($cid);
ok((string)db()->query("SELECT COALESCE(expired_at,'') FROM payment_links WHERE id=" . (int)$s2['link_id'])->fetchColumn() !== '', 'Older payment on the link sent outside: the panel copy is closed by the sync');
// 7) paid through the panel copy: no outside card, base expires as before
$d = $mk('Tour Paris', 900.0);
$s3 = link_send_create(['id' => $cid, 'name' => 'QA OUTSIDE', 'slug' => $slug], db()->query("SELECT * FROM payment_links WHERE id=$d")->fetch(), ['name' => 'Eve', 'email' => 'eve@example.com', 'staff_id' => 0], false);
specific_link_expire_for_order($order((int)$s3['link_id'], 'paid', 'eve@example.com'));
link_send_sync_outside($cid);
ok($outRow($d) === null, 'Paid through the panel copy: no "Sent outside" card');
$r3 = null; foreach ($rows() as $x) if ((int)$x['s']['id'] === (int)$s3['id']) $r3 = $x;
ok($r3 && $r3['state'][1] === 'Paid', 'Panel copy paid itself: "Paid" as before');
// 8) remove a declined outside card: hidden for good, link off, back in Specific tab
$e = $mk('Car hire', 60.0);
$order($e, 'failed');
link_send_sync_outside($cid);
$er = $outRow($e);
db()->prepare('UPDATE link_sends SET outside=2 WHERE id=?')->execute([(int)$er['id']]);
db()->prepare('UPDATE payment_links SET active=0 WHERE id=?')->execute([$e]);
link_send_sync_outside($cid);
ok(!isset($rows()[$e]) && in_array($e, $specTab(), true) && (int)db()->query("SELECT COUNT(*) FROM link_sends WHERE link_id=$e")->fetchColumn() === 1, 'Removed card stays removed; link is back in Specific (off)');
// 8b) removed through the trash (event logged), link switched back on, customer tries again -> card comes back
link_send_event((int)$er['id'], 'removed', 'Removed');
db()->prepare('UPDATE link_send_events SET at=? WHERE send_id=? AND type=?')->execute([gmdate('c', time() - 60), (int)$er['id'], 'removed']);
db()->prepare('UPDATE orders SET created_at=? WHERE link_id=?')->execute([gmdate('c', time() - 120), $e]);
link_send_sync_outside($cid);
ok(!isset($rows()[$e]), 'Removed card does not come back on its own');
$order($e, 'failed');
ok(isset($rows()[$e]) && !in_array($e, $specTab(), true), 'Removed card comes back when the customer tries again later');
// 9) General links are never moved
$g = $mk('Open amount', 0.0, 'general');
$order($g, 'paid');
link_send_sync_outside($cid);
ok($outRow($g) === null, 'General links are not moved');

foreach (db()->query("SELECT id FROM link_sends WHERE company_id=$cid")->fetchAll(PDO::FETCH_COLUMN) as $sid) db()->prepare('DELETE FROM link_send_events WHERE send_id=?')->execute([(int)$sid]);
db()->prepare('DELETE FROM link_sends WHERE company_id=?')->execute([$cid]);
db()->prepare('DELETE FROM orders WHERE company_id=?')->execute([$cid]);
db()->prepare('DELETE FROM payment_links WHERE company_id=?')->execute([$cid]);
try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
