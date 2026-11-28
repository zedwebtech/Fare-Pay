<?php
// Self-test: PayPal account status from inbox e-mails (mock IMAP), manual override, alerts, and push isolation.
declare(strict_types=1);
$_SERVER['HTTP_HOST'] = 'farepay-test.example'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../bootstrap.php';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
$GLOBALS['PL_PUSH_DRYRUN'] = true;
$useAi = in_array('--ai', $argv, true);
if (!$useAi) $GLOBALS['PPST_NO_AI'] = true; // rules only: deterministic
final class MockImap {
    public array $mails = [];
    public function listFromSubjects(string $from, array $subjects, int $since, int $limit = 400): array {
        return array_values(array_filter($this->mails, fn($m) => stripos($m['from_email'] . ' ' . $m['from_name'], $from) !== false && $m['date'] >= $since));
    }
    public function fetchMessage(int $seq, string $mb = 'INBOX', bool $seen = true): array { foreach ($this->mails as $m) if ($m['seq'] === $seq) return ['content' => $m['body'], 'date' => $m['date']]; return []; }
    public function close(): void {}
    public function add(string $from, string $subject, string $body, int $ago): void { $n = count($this->mails) + 1; $this->mails[] = ['seq' => $n, 'uid' => 1000 + $n, 'from_email' => $from, 'from_name' => 'PayPal', 'subject' => $subject, 'body' => $body, 'date' => time() - $ago]; }
}
$slug = 'qa-ppst-selftest';
if (!company_by_slug($slug)) db()->prepare('INSERT INTO companies (uid, name, slug, email, created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(6)), 'QA PPST CO', $slug, 'qa-ppst@example.invalid', gmdate('c')]);
$co = company_by_slug($slug); $cid = (int)$co['id'];
$scan = function (MockImap $m) use ($co) { return ppst_scan($co, $m); };

$m = new MockImap();
$m->add('service@paypal.com', "You've got money", 'You received $50.00 USD from John.', 5000);
$m->add('service@intl.paypal.com', 'Your account access has been limited', 'We noticed some unusual activity and limited your account while we review it. Please provide more information.', 4000);
$m->add('alerts@notpaypal-scam.com', 'PayPal: your account is permanently limited', 'Click here.', 3500);
$r = $scan($m);
ok($r['state'] === 'review', 'Limited / under review e-mail from PayPal turns the company orange (got ' . $r['state'] . ')');
ok(ppst_tone(ppst_state($cid)) === 'bg-orange-50 border-orange-300', 'Orange tone classes');
$m->add('service@paypal.com', 'Your account limitation has been lifted', 'Good news - we have lifted the limitation and your account access has been restored. You can use your account as usual.', 2000);
$r = $scan($m);
ok($r['state'] === '' && $r['changed'], 'Restored e-mail turns it back to normal / white');
$m->add('service@paypal.com', 'Important: your PayPal account', 'After review, we have decided to permanently limit your account. Your account is permanently limited and we will no longer offer you our services.', 1000);
$r = $scan($m);
ok($r['state'] === 'limited', 'Permanently limited e-mail turns it dim red (got ' . $r['state'] . ')');
ok(ppst_tone('limited') === 'bg-red-50 border-red-200', 'Dim red tone classes');
$r = $scan($m);
ok($r['read'] === 0 && !$r['changed'], 'Already-read e-mails are not read or alerted again');
$u = db()->prepare("SELECT title, seen FROM pl_updates WHERE company_id=? AND kind='pp_status' ORDER BY id"); $u->execute([$cid]); $ups = $u->fetchAll();
ok(count($ups) === 3, 'Updates feed has 3 status entries (review, restored, limited) - got ' . count($ups));
ok(count(array_filter($GLOBALS['PL_PUSH_LOG'] ?? [], fn($t) => str_contains($t, 'QA PPST CO'))) >= 2, 'Phone alerts sent for the status changes after the first read');
ppst_set_manual($co, 'normal');
ok(ppst_state($cid) === '', 'Manual override "Normal" wins over the e-mails');
ppst_set_manual($co, 'review');
ok(ppst_state($cid) === 'review', 'Manual override "Under review"');
ppst_set_manual($co, 'auto');
ok(ppst_state($cid) === 'limited', 'Back to automatic follows the e-mails again');
ok(str_contains(ppst_badge($cid), 'permanently limited'), 'Badge text shows the status');

// Push isolation: inherited devices / keys are dropped once; only this site's phones are alerted.
global_set('push_subs', json_encode([['endpoint' => 'https://web.push.apple.com/OLD', 'p256dh' => 'x', 'auth' => 'y']]));
global_set('vapid_public_b64', 'OLDKEY'); global_set('fp_isolated_v1', null);
fp_isolate_once();
ok(push_subs_get() === [] && (string)global_get('vapid_public_b64', '') === '', 'Inherited alert devices and alert keys from the copied database are removed');
push_subscribe(['endpoint' => 'https://web.push.apple.com/HERE', 'keys' => ['p256dh' => 'a', 'auth' => 'b']]);
ok((push_subs_get()[0]['host'] ?? '') === 'farepay-test.example', 'New device remembers which site it switched alerts on at');
$subs = push_subs_get(); $subs[] = ['endpoint' => 'https://web.push.apple.com/OTHER', 'p256dh' => 'a', 'auth' => 'b', 'host' => 'payuplinks.com']; global_set('push_subs', json_encode($subs));
unset($GLOBALS['PL_PUSH_DRYRUN']);
$res = push_send_all('test', 'body', '/admin', 't', 'info');
ok((int)$res['devices'] === 1, 'Alert goes only to devices of this site, not the other site (' . $res['devices'] . ' device)');
ok(count(push_subs_get()) === 2, 'Other site device is left untouched in storage');

// cleanup
db()->prepare('DELETE FROM pl_updates WHERE company_id=?')->execute([$cid]);
try { db()->prepare('DELETE FROM settings WHERE company_id=?')->execute([$cid]); } catch (Throwable $e) {}
db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
