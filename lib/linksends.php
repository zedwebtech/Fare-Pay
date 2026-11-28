<?php
declare(strict_types=1);

/* Payment links sent to one customer (email or direct link). Every send gets its own private
 * checkout link (payment_links.link_kind='sent'), so email opens, link clicks, every payment
 * attempt, declines and the final payment are tracked per customer. */

function link_send_by_uid(string $uid): ?array {
    $st = db()->prepare('SELECT * FROM link_sends WHERE uid=?'); $st->execute([$uid]);
    return $st->fetch() ?: null;
}
function link_send_by_link(int $lid): ?array {
    $st = db()->prepare('SELECT * FROM link_sends WHERE link_id=? LIMIT 1'); $st->execute([$lid]);
    return $st->fetch() ?: null;
}
/* Specific links are one-time: once paid they expire (active=0, expired_at) and leave the Specific tab.
 * A customer's private copy of a Specific link expires together with the Specific link it came from.
 * General links (and private copies of General links) never expire. */
function specific_link_expire_for_order(string $orderUid): void {
    $st = db()->prepare('SELECT o.uid, o.status, l.id, l.link_kind, l.expired_at FROM orders o JOIN payment_links l ON l.id=o.link_id WHERE o.uid=?');
    $st->execute([$orderUid]);
    $r = $st->fetch();
    if (!$r || !in_array((string)$r['status'], ['paid', 'partially_refunded', 'refunded', 'disputed'], true) || trim((string)$r['expired_at']) !== '') return;
    $ids = [];
    if ((string)$r['link_kind'] === 'specific') {
        $ids[] = (int)$r['id'];
        // Paid on the link itself (shared outside the panel): the private copies emailed from the panel close too.
        $cp = db()->prepare("SELECT link_id FROM link_sends WHERE base_link_id=? AND kind='specific' AND link_id<>?"); $cp->execute([(int)$r['id'], (int)$r['id']]);
        foreach ($cp->fetchAll(PDO::FETCH_COLUMN) as $lid) $ids[] = (int)$lid;
    } elseif ((string)$r['link_kind'] === 'sent' && ($s = link_send_by_link((int)$r['id'])) && (string)$s['kind'] === 'specific') $ids = [(int)$r['id'], (int)$s['base_link_id']];
    $up = db()->prepare("UPDATE payment_links SET active=0, expired_at=?, paid_order_uid=? WHERE id=? AND COALESCE(expired_at,'')=''");
    foreach ($ids as $id) $up->execute([gmdate('c'), $orderUid, $id]);
}
/* A customer who paid a Specific link's amount straight in PayPal (PayPal invoice / PayPal.me / send money)
 * also uses up that link: first the link sent to that customer's e-mail for the same amount, else the one
 * unpaid Specific link with that amount whose title PayPal shows in the payment. Returns the expired link ids. */
function specific_link_expire_for_direct(int $cid, array $p): array {
    $amt = round((float)($p['amount'] ?? 0), 2); $cur = strtoupper((string)($p['currency'] ?? 'USD'));
    $email = strtolower(trim((string)($p['payer_email'] ?? ''))); $ref = 'ppd:' . (string)($p['txn_id'] ?? '');
    if ($amt <= 0 || $ref === 'ppd:') return [];
    $used = db()->prepare('SELECT 1 FROM payment_links WHERE company_id=? AND paid_order_uid=? LIMIT 1'); $used->execute([$cid, $ref]);
    if ($used->fetchColumn()) return []; // this PayPal payment already used up its link
    $paidAt = (string)($p['paid_at'] ?? '') ?: gmdate('c');
    $ids = [];
    if ($email !== '') {
        $s = db()->prepare("SELECT s.link_id, s.base_link_id FROM link_sends s JOIN payment_links l ON l.id=s.link_id WHERE s.company_id=? AND s.kind='specific' AND LOWER(s.customer_email)=? AND ABS(COALESCE(l.amount,0)-?)<0.01 AND UPPER(l.currency)=? AND COALESCE(l.expired_at,'')='' AND s.created_at<=? AND " . sql_send_unpaid('s') . " ORDER BY s.id DESC LIMIT 1");
        $s->execute([$cid, $email, $amt, $cur, $paidAt]);
        if ($r = $s->fetch()) $ids = [(int)$r['link_id'], (int)$r['base_link_id']];
    }
    if (!$ids) {
        $text = mb_strtolower((string)($p['subject'] ?? '') . ' ' . (string)($p['note'] ?? '') . ' ' . implode(' ', array_column(json_decode((string)($p['items_pp'] ?? ''), true) ?: [], 'name')));
        $s = db()->prepare("SELECT id, title FROM payment_links WHERE company_id=? AND link_kind='specific' AND COALESCE(expired_at,'')='' AND ABS(amount-?)<0.01 AND UPPER(currency)=? AND created_at<=?");
        $s->execute([$cid, $amt, $cur, $paidAt]);
        $hit = array_values(array_filter($s->fetchAll(), fn($l) => mb_strlen($t = mb_strtolower(trim((string)$l['title']))) >= 6 && preg_match('/(?<![\\p{L}\\p{N}])' . preg_quote($t, '/') . '(?![\\p{L}\\p{N}])/u', $text) === 1));
        if (count($hit) === 1) {
            $ids[] = (int)$hit[0]['id'];
            $cp = db()->prepare("SELECT link_id FROM link_sends WHERE base_link_id=? AND kind='specific'"); $cp->execute([(int)$hit[0]['id']]);
            foreach ($cp->fetchAll(PDO::FETCH_COLUMN) as $lid) $ids[] = (int)$lid;
        }
    }
    $ids = array_values(array_unique(array_filter($ids)));
    $up = db()->prepare("UPDATE payment_links SET active=0, expired_at=?, paid_order_uid=? WHERE id=? AND company_id=? AND COALESCE(expired_at,'')=''");
    foreach ($ids as $id) $up->execute([gmdate('c'), $ref, $id, $cid]);
    return $ids;
}
/* Safety net (background job): payments that reached "paid" by a path without the hook. */
function specific_links_expire_sweep(): int {
    $out = link_send_sync_outside();
    $since = (string)global_get('specific_expiry_since', '');
    if ($since === '') { global_set('specific_expiry_since', gmdate('c')); return $out; }
    $st = db()->prepare("SELECT o.uid FROM orders o JOIN payment_links l ON l.id=o.link_id WHERE o.status='paid' AND o.created_at>=? AND COALESCE(l.expired_at,'')='' AND l.link_kind IN ('specific','sent')");
    $st->execute([$since]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) { specific_link_expire_for_order((string)$uid); $n++; }
    // PayPal invoice payments already synced (PayPal Direct Customers, last 60 days).
    $d = db()->prepare("SELECT * FROM pp_direct WHERE pp_status='S' AND hidden=0 AND COALESCE(paid_at,'')>? AND company_id IN (SELECT company_id FROM payment_links WHERE link_kind='specific' AND COALESCE(expired_at,'')='')");
    $d->execute([gmdate('c', time() - 60 * 86400)]);
    foreach ($d->fetchAll() as $p) { try { $n += count(specific_link_expire_for_direct((int)$p['company_id'], $p)); } catch (\Throwable $e) {} }
    return $n + $out;
}

/* The send behind an order paid / tried through a customer's private link (null for normal links). */
function link_send_for_order(array $o): ?array {
    static $sentIds = null;
    if ($sentIds === null) $sentIds = array_flip(array_map('intval', db()->query("SELECT id FROM payment_links WHERE link_kind='sent'")->fetchAll(PDO::FETCH_COLUMN)));
    $lid = (int)($o['link_id'] ?? 0);
    return $lid > 0 && isset($sentIds[$lid]) ? link_send_by_link($lid) : null;
}
/* WHERE fragment: a send nobody has paid yet (paid ones move to Customers / Recent Transactions).
 * A link that expired was paid another way (link sent outside the panel / straight in PayPal); removed cards don't count. */
function sql_send_unpaid(string $s = 's'): string {
    return "NOT EXISTS (SELECT 1 FROM orders po WHERE po.link_id=$s.link_id AND po.status IN ('paid','partially_refunded','refunded','disputed'))"
        . " AND NOT EXISTS (SELECT 1 FROM payment_links xl WHERE xl.id=$s.link_id AND COALESCE(xl.expired_at,'')<>'') AND COALESCE($s.outside,0)<2";
}
/* A Specific link you shared outside the panel (copied into your own email / chat / text). */
function link_send_is_outside(array $s): bool { return (int)($s['outside'] ?? 0) === 1; }

/* How the customer got the link they paid on: emailed from this portal, or a link you shared outside it (own email / chat / text). */
function order_link_source(array $o): ?array {
    static $kind = null;
    if ($kind === null) $kind = array_column(db()->query("SELECT id, COALESCE(link_kind,'general') k FROM payment_links")->fetchAll(), 'k', 'id');
    $lid = (int)($o['link_id'] ?? 0);
    if ($lid <= 0 || !isset($kind[$lid])) return null;
    return $kind[$lid] === 'sent'
        ? ['portal', '&#9993; Sent from portal', 'Paid through the payment link emailed to this customer from this portal', 'bg-emerald-100 text-emerald-700']
        : ['outside', '&#8599; Link sent outside', 'Paid on a ' . ($kind[$lid] === 'specific' ? 'Specific' : 'General') . ' link you shared outside the portal (your own email, chat or text)', 'bg-indigo-100 text-indigo-700'];
}
function order_link_source_badge(array $o, string $testid): string {
    $s = order_link_source($o);
    return $s ? '<span class="shrink-0 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold align-middle ' . $s[3] . '" data-testid="' . h($testid) . '" data-source="' . $s[0] . '" title="' . h($s[2]) . '">' . $s[1] . '</span>' : '';
}

/* The customer's first payment attempt on a Specific link shared outside the panel moves it to "Links Sent to
 * Customers", marked "Sent outside", with the name and email typed at checkout. A Specific link paid on its own
 * address also closes the private copies emailed from the panel, so nobody can pay it twice. */
function link_send_sync_outside(int $cid = 0): int {
    $w = $cid > 0 ? ' AND l.company_id=' . $cid : '';
    $n = 0;
    $paidSt = ['paid', 'partially_refunded', 'refunded', 'disputed'];
    foreach (db()->query("SELECT l.* FROM payment_links l WHERE l.link_kind='specific'$w AND EXISTS (SELECT 1 FROM orders o WHERE o.link_id=l.id) AND NOT EXISTS (SELECT 1 FROM link_sends s WHERE s.link_id=l.id)")->fetchAll() as $l) {
        $st = db()->prepare('SELECT * FROM orders WHERE link_id=? ORDER BY created_at, id'); $st->execute([(int)$l['id']]);
        $orders = $st->fetchAll();
        if (!$orders) continue;
        $paid = array_values(array_filter($orders, fn($o) => in_array((string)$o['status'], $paidSt, true)));
        $who = $paid ? $paid[0] : end($orders);
        $first = (string)$orders[0]['created_at'];
        db()->prepare('INSERT INTO link_sends (uid, company_id, base_link_id, link_id, kind, customer_name, customer_email, title, description, amount, open_amount, currency, via, mail_id, email_count, open_count, view_count, created_at, staff_id, outside) VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?,0,0,0,0,?,?,1)')
            ->execute([rand_token(8), (int)$l['company_id'], (int)$l['id'], (int)$l['id'], 'specific', trim((string)preg_replace('/\s+/u', ' ', (string)$who['customer_name'])), strtolower(trim((string)$who['customer_email'])), (string)$l['title'], trim((string)($l['description'] ?? '')), round((float)$l['amount'], 2), strtoupper((string)$l['currency']), 'outside', $first, (int)($l['staff_id'] ?? 0) ?: null]);
        $sid = (int)db()->lastInsertId();
        // Two page loads at the same moment: keep only the first card.
        $dup = db()->prepare('SELECT MIN(id) FROM link_sends WHERE link_id=?'); $dup->execute([(int)$l['id']]);
        if ((int)$dup->fetchColumn() !== $sid) { db()->prepare('DELETE FROM link_sends WHERE id=?')->execute([$sid]); continue; }
        db()->prepare('INSERT INTO link_send_events (send_id, type, at, note, ref) VALUES (?,?,?,?,?)')->execute([$sid, 'outside', $first, 'You shared this Specific link outside the panel (your own email, chat or text). It showed up here when the customer opened it and tried to pay.', '']);
        $n++;
    }
    // A removed card comes back when the customer tries again after the link was switched back on.
    db()->exec("UPDATE link_sends SET outside=1 WHERE outside=2" . ($cid > 0 ? ' AND company_id=' . $cid : '') . " AND EXISTS (SELECT 1 FROM orders o WHERE o.link_id=link_sends.link_id AND o.created_at>(SELECT MAX(e.at) FROM link_send_events e WHERE e.send_id=link_sends.id AND e.type='removed'))");
    $q = db()->query("SELECT c.id, b.expired_at, b.paid_order_uid FROM link_sends s JOIN payment_links c ON c.id=s.link_id JOIN payment_links b ON b.id=s.base_link_id JOIN orders o ON o.uid=b.paid_order_uid AND o.link_id=b.id WHERE s.kind='specific' AND c.link_kind='sent' AND COALESCE(c.expired_at,'')=''" . ($cid > 0 ? ' AND s.company_id=' . $cid : ''));
    $up = db()->prepare("UPDATE payment_links SET active=0, expired_at=?, paid_order_uid=? WHERE id=? AND COALESCE(expired_at,'')=''");
    foreach ($q->fetchAll() as $r) { $up->execute([(string)$r['expired_at'], (string)$r['paid_order_uid'], (int)$r['id']]); $n++; }
    return $n;
}
/* A send whose link was paid another way: on the Specific link sent outside the panel, or straight in PayPal. */
function link_send_closed(array $s): ?array {
    if ((string)$s['kind'] !== 'specific') return null;
    $st = db()->prepare('SELECT expired_at, paid_order_uid FROM payment_links WHERE id=?'); $st->execute([(int)$s['link_id']]);
    $l = $st->fetch();
    $ref = (string)($l['paid_order_uid'] ?? '');
    if (!$l || trim((string)$l['expired_at']) === '' || $ref === '') return null;
    $own = db()->prepare('SELECT 1 FROM orders WHERE uid=? AND link_id=?'); $own->execute([$ref, (int)$s['link_id']]);
    if ($own->fetchColumn()) return null; // paid through this link itself
    $ppd = str_starts_with($ref, 'ppd:');
    return ['at' => (string)$l['expired_at'], 'ref' => $ppd ? '' : $ref, 'label' => $ppd ? 'Paid in PayPal directly' : 'Paid on the link sent outside'];
}
/* Short link the team copies and shares (/go/{uid} -> the customer's checkout). */
function link_send_url(array $s): string { return rtrim(base_url(), '/') . '/go/' . $s['uid']; }

/* Short, easy-to-type code for the backup address in the email (no 0/O/1/I/L). */
function link_send_short_code(array $s): string {
    if (trim((string)($s['short_code'] ?? '')) !== '') return (string)$s['short_code'];
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 20; $try++) {
        $c = '';
        for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
        $q = db()->prepare('SELECT 1 FROM link_sends WHERE short_code=?'); $q->execute([$c]);
        if ($q->fetchColumn()) continue;
        try { db()->prepare("UPDATE link_sends SET short_code=? WHERE id=? AND COALESCE(short_code,'')=''")->execute([$c, (int)$s['id']]); } catch (\Throwable $e) { continue; }
        $r = db()->prepare('SELECT short_code FROM link_sends WHERE id=?'); $r->execute([(int)$s['id']]);
        return (string)$r->fetchColumn();
    }
    return '';
}
/* bitbywebtechsoftware.com/go/K7M2QX - works even when the email sits in Spam / Junk (links are switched off there). */
function link_send_short_url(array $s): string {
    $c = link_send_short_code($s);
    return $c === '' ? link_send_url($s) : rtrim(base_url(), '/') . '/go/' . $c;
}
/* The customer's checkout page itself - used in the email, so there is no redirect hop. */
function link_send_pay_url(array $s): string {
    $st = db()->prepare('SELECT l.token, c.slug FROM payment_links l JOIN companies c ON c.id=l.company_id WHERE l.id=?');
    $st->execute([(int)$s['link_id']]);
    $r = $st->fetch();
    return $r ? rtrim(base_url(), '/') . '/' . $r['slug'] . '/' . $r['token'] : link_send_url($s);
}
function link_send_event(int $sid, string $type, string $note = '', string $ref = ''): void {
    db()->prepare('INSERT INTO link_send_events (send_id, type, at, note, ref) VALUES (?,?,?,?,?)')->execute([$sid, $type, gmdate('c'), mb_substr($note, 0, 500), $ref]);
}
/* Prefix a sale through this send counts for: the staff member's own prefix; admin sends carry none. */
function link_send_prefix_for(int $staffId): ?int {
    return $staffId > 0 ? (staff_primary_prefix_id($staffId) ?: null) : null;
}

/* Create the customer's private link (copy of the chosen General / Specific link - same title,
 * description, amount and currency) and optionally email it. A double click within 90 seconds
 * returns the send already made instead of emailing the customer again. */
function link_send_create(array $company, array $base, array $in, bool $email): array {
    $cid = (int)$company['id'];
    $staffId = (int)($in['staff_id'] ?? 0);
    // Check + insert in one write transaction, so two tabs / users clicking at once cannot both create a send.
    $own = !db()->inTransaction();
    if ($own) db()->exec('BEGIN IMMEDIATE');
    try {
        $dup = db()->prepare('SELECT uid FROM link_sends WHERE company_id=? AND base_link_id=? AND LOWER(customer_email)=? AND COALESCE(staff_id,0)=CAST(? AS INTEGER) AND created_at>? ORDER BY id DESC LIMIT 1');
        $dup->execute([$cid, (int)$base['id'], strtolower(trim((string)$in['email'])), $staffId, gmdate('c', time() - 90)]);
        $ex = ($du = $dup->fetchColumn()) ? link_send_by_uid((string)$du) : null;
        $s = $ex ?: link_send_insert($cid, $base, $in, $staffId, $email);
        // Claim the email while still locked: a second simultaneous "Send" then sees it as already sent.
        $doEmail = false;
        if ($email) {
            $cl = db()->prepare("UPDATE link_sends SET emailed_at=? WHERE id=? AND COALESCE(email_count,0)=0 AND COALESCE(emailed_at,'')=''");
            $cl->execute([gmdate('c'), (int)$s['id']]);
            $doEmail = $cl->rowCount() === 1;
        }
        if ($own) db()->exec('COMMIT');
    } catch (\Throwable $e) {
        if ($own) db()->exec('ROLLBACK');
        throw $e;
    }
    if ($doEmail) return link_send_email($company, $s);
    return $ex ? $ex + ['_duplicate' => 1] : $s;
}
function link_send_insert(int $cid, array $base, array $in, int $staffId, bool $email): array {
    $kind = (string)($base['link_kind'] ?? 'general') === 'specific' ? 'specific' : 'general';
    $open = $kind === 'general';
    $amount = $open ? 0.0 : round((float)$base['amount'], 2);
    $title = (string)$base['title'];
    $desc = trim((string)($base['description'] ?? ''));
    $cur = strtoupper(trim((string)$base['currency'])); // exactly the pasted link's currency
    $now = gmdate('c');
    db()->prepare('INSERT INTO payment_links (company_id, token, title, description, amount, currency, active, open_amount, pay_method, gw_account_id, passcode_on, passcode, prefix_id, staff_id, created_at, link_kind) VALUES (?,?,?,?,?,?,1,?,?,?,0,NULL,?,NULL,?,?)')
        ->execute([$cid, rand_token(8), $title, $desc, $amount, $cur, $open ? 1 : 0, (string)($base['pay_method'] ?? 'all'), (int)($base['gw_account_id'] ?? 0), link_send_prefix_for($staffId), $now, 'sent']);
    $lid = (int)db()->lastInsertId();
    $uid = rand_token(8);
    db()->prepare('INSERT INTO link_sends (uid, company_id, base_link_id, link_id, kind, customer_name, customer_email, title, description, amount, open_amount, currency, via, mail_id, email_count, open_count, view_count, created_at, staff_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,0,?,?)')
        ->execute([$uid, $cid, (int)$base['id'], $lid, $kind, trim((string)$in['name']), trim((string)$in['email']), $title, $desc, $amount, $open ? 1 : 0, $cur, $email ? 'email' : 'link', $now, $staffId ?: null]);
    $s = link_send_by_uid($uid);
    link_send_event((int)$s['id'], 'created', $email ? 'Payment link created for the customer' : 'Payment link created (shared directly, no email)');
    return $s;
}

function link_send_amount_label(array $s): string {
    return (int)$s['open_amount'] === 1 ? '' : money((float)$s['amount'], (string)$s['currency']);
}

/* True when this send was emailed less than a minute ago (blocks double-click resends). */
function link_send_just_emailed(array $s): bool {
    return trim((string)($s['emailed_at'] ?? '')) !== '' && time() - (int)strtotime((string)$s['emailed_at']) < 60;
}

/* Payment-request email: the link's title / description, a pay button straight to the customer's
 * checkout and a per-email open pixel (?e=N) so each email shows its own opens. */
function link_send_email(array $company, array $s): array {
    $n = (int)($s['email_count'] ?? 0) + 1;
    $url = link_send_pay_url($s) . '?src=email';
    $amt = link_send_amount_label($s);
    $name = trim((string)$s['customer_name']) ?: 'there';
    $desc = trim((string)$s['description']);
    // Spam / Junk folders switch off buttons and images: a short address the customer can type or copy still works there.
    $short = link_send_short_url($s);
    $body = ($desc !== '' ? '<p style="margin:0 0 16px;color:#334155">' . nl2br(h($desc)) . '</p>' : '')
        . brand_email_rows($company, ['For' => h((string)$s['title']), 'Amount' => $amt !== '' ? '<b>' . h($amt) . '</b>' : 'You enter the amount on the payment page', 'Reference' => h(strtoupper(substr((string)$s['uid'], 0, 8)))])
        . brand_email_button($company, $amt !== '' ? 'Pay ' . $amt : 'Open payment page', $url)
        . '<div style="margin:0 0 4px;padding:12px 14px;border:1px dashed #cbd5e1;border-radius:10px;background:#f8fafc;color:#475569;font-size:13px;line-height:1.55">'
        . '<b style="color:#0f172a">Button not working?</b> If this email is in your <b>Spam</b> or <b>Junk</b> folder, the button is switched off there. Type or copy this address into your browser:<br>'
        . '<a href="' . h($short) . '" style="display:inline-block;margin:6px 0 4px;color:#0f172a;font-size:17px;font-weight:700;letter-spacing:.5px;text-decoration:none;word-break:break-all">' . h((string)preg_replace('#^https?://#', '', $short)) . '</a><br>'
        . '<span style="color:#64748b;font-size:12px">Or tap &quot;Not spam&quot; and the button will work.</span></div>'
        . '<img src="' . h(link_send_url($s)) . '/p.gif?e=' . $n . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px">';
    $html = brand_email($company, $body, [
        'kicker' => 'Payment request', 'title' => (string)$s['title'], 'hero' => $amt !== '' ? h($amt) : '', 'heroLabel' => 'Amount due',
        'intro' => 'Hi ' . h($name) . ', <b>' . h((string)$company['name']) . '</b> has sent you a payment request.',
        'preheader' => (string)$s['title'] . ($amt !== '' ? ' - ' . $amt : '') . ' from ' . (string)$company['name'],
    ]);
    $subject = (string)$s['title'] . ($amt !== '' ? ' - ' . $amt : '') . ' - ' . (string)$company['name'];
    $mid = mailer_enqueue((string)$s['customer_email'], (string)$s['customer_name'], $subject, $html, [], (string)$company['name'], 'ls-' . $s['uid']);
    db()->prepare("UPDATE link_sends SET via='email', mail_id=?, emailed_at=?, email_count=COALESCE(email_count,0)+1, bounced_at=NULL, bounce_reason=NULL WHERE id=?")->execute([$mid, gmdate('c'), (int)$s['id']]);
    link_send_event((int)$s['id'], 'emailed', 'Email #' . $n . ' to ' . (string)$s['customer_email'] . ' · ' . $subject, (string)$mid);
    mail_queue_drain_deferred();
    return link_send_by_uid((string)$s['uid']) ?? $s;
}

/* Edit a send (wrong name / email, or a different General / Specific link). Title, description,
 * amount and currency always come from the link. */
function link_send_update(array $s, array $in, ?array $base, ?array $gw = null): array {
    $sid = (int)$s['id'];
    $chg = [];
    if ($in['email'] !== (string)$s['customer_email']) {
        $chg[] = 'Email: ' . $s['customer_email'] . ' → ' . $in['email'];
        // A not-yet-sent email to the wrong address is cancelled.
        db()->prepare("UPDATE mail_queue SET status='failed', last_error=? WHERE id=? AND status IN ('queued','retrying')")->execute(['Cancelled - customer email corrected', (int)$s['mail_id']]);
    }
    if ($in['name'] !== (string)$s['customer_name']) $chg[] = 'Name: ' . $s['customer_name'] . ' → ' . $in['name'];
    db()->prepare('UPDATE link_sends SET customer_name=?, customer_email=? WHERE id=?')->execute([$in['name'], $in['email'], $sid]);
    if ($base && (int)$base['id'] !== (int)$s['base_link_id']) {
        $kind = (string)$base['link_kind'] === 'specific' ? 'specific' : 'general';
        $open = $kind === 'general';
        $amount = $open ? 0.0 : round((float)$base['amount'], 2);
        $cur = strtoupper(trim((string)$base['currency']));
        $desc = trim((string)($base['description'] ?? ''));
        db()->prepare('UPDATE link_sends SET base_link_id=?, kind=?, title=?, description=?, amount=?, open_amount=?, currency=? WHERE id=?')->execute([(int)$base['id'], $kind, (string)$base['title'], $desc, $amount, $open ? 1 : 0, $cur, $sid]);
        db()->prepare('UPDATE payment_links SET title=?, description=?, amount=?, open_amount=?, currency=?, pay_method=?, gw_account_id=?, prefix_id=? WHERE id=?')
            ->execute([(string)$base['title'], $desc, $amount, $open ? 1 : 0, $cur, (string)($base['pay_method'] ?? 'all'), (int)($base['gw_account_id'] ?? 0), link_send_prefix_for((int)($s['staff_id'] ?? 0)), (int)$s['link_id']]);
        $chg[] = 'Payment link: ' . $base['title'] . ' (' . ($open ? 'customer enters amount' : money($amount, $cur)) . ')';
    }
    // Gateway picked in Edit & resend (e.g. PayPal declining -> Authorize.Net).
    if ($gw !== null) {
        $pl = db()->prepare('SELECT * FROM payment_links WHERE id=?'); $pl->execute([(int)$s['link_id']]);
        $cur = $pl->fetch() ?: [];
        if ($cur && link_method_key($cur) !== link_method_key(['pay_method' => $gw[0], 'gw_account_id' => $gw[1]])) {
            db()->prepare('UPDATE payment_links SET pay_method=?, gw_account_id=? WHERE id=?')->execute([$gw[0], $gw[1], (int)$s['link_id']]);
            $chg[] = 'Gateway: ' . link_gateway_label($cur) . ' → ' . link_gateway_label(['pay_method' => $gw[0], 'gw_account_id' => $gw[1], 'company_id' => (int)$s['company_id']]);
        }
    }
    if ($chg) link_send_event($sid, 'edited', implode(' · ', $chg));
    return link_send_by_uid((string)$s['uid']) ?? $s;
}

/* ---------- Real opens only ----------
 * The open pixel also loads when the sender looks at the email in Gmail's Sent folder, when a mail
 * security system scans it, or when Apple Mail pre-loads it. Those are logged as "automatic - not
 * counted"; only a real person counts. A click on the link always counts as opened. */
const LS_BOT_RE = '/\bbot\b|bot\/|robot|crawl|spider|slurp|scan|python|curl|wget|java\/|go-http|okhttp|libwww|httpclient|axios|node-fetch|undici|headless|phantom|barracuda|mimecast|proofpoint|symantec|trend ?micro|forcepoint|fortinet|sophos|ironport|messagelabs|zscaler|palo ?alto|mcafee|virustotal|safelinks|appengine/i';

/* Is the customer's mailbox hosted by Google (Gmail / Google Workspace)? Cached per domain. */
function email_domain_is_google(string $email): bool {
    $d = strtolower(substr((string)strrchr($email, '@'), 1));
    if ($d === '' || in_array($d, ['gmail.com', 'googlemail.com'], true)) return true;
    $c = (string)global_get('mxg_' . $d, '');
    if ($c !== '') return $c === '1';
    $mx = [];
    if (!function_exists('getmxrr') || !@getmxrr($d, $mx) || !$mx) return true; // unknown: never rule out a Gmail reader
    $g = (bool)array_filter($mx, fn($h) => preg_match('/(google|googlemail)\.com\.?$/i', (string)$h) === 1);
    global_set('mxg_' . $d, $g ? '1' : '0');
    return $g;
}
function smtp_is_gmail(): bool { return preg_match('/gmail|google/i', (string)smtp_settings()['host']) === 1; }

/* When email #n (0 = latest) of this send left the mail server (unix time, 0 = unknown). */
function link_send_sent_time(array $s, int $n): int {
    $mid = (int)$s['mail_id'];
    if ($n > 0) {
        $st = db()->prepare("SELECT ref FROM link_send_events WHERE send_id=? AND type='emailed' ORDER BY at, id LIMIT 1 OFFSET " . ($n - 1));
        $st->execute([(int)$s['id']]);
        $mid = (int)($st->fetchColumn() ?: $mid);
    }
    $m = link_send_mail_row($mid);
    $t = (string)(($m['sent_at'] ?? '') ?: ($s['emailed_at'] ?? ''));
    return $t !== '' ? (int)strtotime($t) : 0;
}

/* Who loaded the pixel ($what 'open') / is on the payment page ($what 'view'): ['real'|'auto'|'team', why]. */
function link_send_hit_kind(array $s, int $n = 0, string $what = 'open', string $src = ''): array {
    // Signed in to the panel = the team previewing it. A click on the button / address inside the email always counts.
    if ((is_admin() || is_staff()) && !($what === 'view' && in_array($src, ['email', 'text'], true))) return ['team', 'Viewed by your team (signed in)'];
    $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $ip = client_ip();
    $purpose = strtolower(($_SERVER['HTTP_SEC_PURPOSE'] ?? '') . ' ' . ($_SERVER['HTTP_PURPOSE'] ?? '') . ' ' . ($_SERVER['HTTP_X_PURPOSE'] ?? '') . ' ' . ($_SERVER['HTTP_X_MOZ'] ?? ''));
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD' || $ua === '' || preg_match(LS_BOT_RE, $ua)) return ['auto', 'Mail security scan'];
    if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'preview')) return ['auto', 'Mail app pre-loaded the email'];
    if ($ua === 'Mozilla/5.0') return ['auto', 'Apple Mail privacy pre-load'];
    if (in_array($ip, ['127.0.0.1', '::1', (string)($_SERVER['SERVER_ADDR'] ?? '-')], true)) return ['auto', 'This server'];
    $sent = link_send_sent_time($s, $n);
    $age = $sent > 0 ? time() - $sent : 99999;
    $gproxy = stripos($ua, 'GoogleImageProxy') !== false;
    // Gmail's image proxy for a customer who is not on Gmail can only be your own Gmail Sent folder.
    if ($gproxy && !email_domain_is_google((string)$s['customer_email'])) return ['team', 'Your own Gmail (Sent folder)'];
    // Gmail fetches the images by itself the moment the email arrives; a person opening it comes later.
    if ($gproxy && $age < 20) return ['auto', 'Gmail pre-load at delivery'];
    if ($age < 10) return ['auto', 'Automatic check right after delivery'];
    return ['real', ''];
}

/* Has this send got an event of $type at/after $since for email $n? (dedupe window) */
function link_send_recent(int $sid, string $type, string $refPrefix, int $window = 600): bool {
    $q = db()->prepare('SELECT COUNT(*) FROM link_send_events WHERE send_id=? AND type=? AND ref LIKE ? AND at>?');
    $q->execute([$sid, $type, $refPrefix . '%', gmdate('c', time() - $window)]);
    return (int)$q->fetchColumn() > 0;
}

/* Mark the send opened (real). $how goes into the event note. */
function link_send_mark_open(array $s, int $n, string $how): void {
    $sid = (int)$s['id']; $now = gmdate('c');
    db()->prepare('UPDATE link_sends SET open_count=COALESCE(open_count,0)+1, first_open_at=COALESCE(NULLIF(first_open_at,""),?), last_open_at=? WHERE id=?')->execute([$now, $now, $sid]);
    if (!link_send_recent($sid, 'opened', 'e' . $n . '|')) link_send_event($sid, 'opened', $how, 'e' . $n . '|' . substr(client_ip(), 0, 60));
}

/* Phone alert (same devices as the sale alerts) the first time the customer opens the email ('open')
 * or the payment page ('view'). Sent after the reply, never from a preview copy. */
function link_send_alert(array $s, string $what): void {
    if (function_exists('pp_on_primary_host') && !pp_on_primary_host()) return;
    $co = company_by_id((int)$s['company_id']) ?: [];
    $who = trim((string)$s['customer_name']) ?: (string)$s['customer_email'];
    $amt = link_send_amount_label($s);
    $title = ($what === 'open' ? "\u{1F4EC} EMAIL OPENED" : "\u{1F449} PAYMENT LINK OPENED") . " \u{00B7} " . $who;
    $body = ($what === 'open' ? 'Opened your payment email' : 'Is on the payment page now') . "\n" . (string)$s['title'] . ($amt !== '' ? " \u{00B7} " . $amt : '') . " \u{00B7} " . (string)($co['name'] ?? '');
    $url = '/admin/company/' . (int)$s['company_id'] . '/links/sent?open=' . rawurlencode((string)$s['uid']);
    $tag = 'ls-' . $what . '-' . $s['uid'];
    if (!empty($GLOBALS['PL_PUSH_DRYRUN'])) { push_send_all($title, $body, $url, $tag, 'info'); return; }
    register_shutdown_function(function () use ($title, $body, $url, $tag) {
        request_finish_for_client();
        try { push_send_all($title, $body, $url, $tag, 'info'); } catch (\Throwable $e) { error_log('[farepay ls-alert] ' . $e->getMessage()); }
    });
}

/* Email pixel ('open', email #n) or the checkout's "a person is here" beacon ('view'). */
function link_send_track(array $s, string $what, int $n = 0, string $src = ''): void {
    $sid = (int)$s['id']; $now = gmdate('c');
    [$kind, $why] = link_send_hit_kind($s, $n, $what, $src);
    $neverOpened = (int)$s['open_count'] === 0 && trim((string)($s['first_open_at'] ?? '')) === '';
    if ($what === 'open') {
        if ($kind === 'real') {
            link_send_mark_open($s, $n, 'Customer opened the email');
            if ($neverOpened) link_send_alert($s, 'open');
            return;
        }
        $ref = 'e' . $n . '|' . $why;
        if (!link_send_recent($sid, 'open_auto', $ref)) link_send_event($sid, 'open_auto', $why, $ref);
        return;
    }
    if ($kind === 'team') return; // the admin / staff looking at the customer's page
    if ($kind === 'auto' && $why !== 'Automatic check right after delivery') return;
    db()->prepare('UPDATE link_sends SET view_count=COALESCE(view_count,0)+1, first_view_at=COALESCE(NULLIF(first_view_at,""),?), last_view_at=? WHERE id=?')->execute([$now, $now, $sid]);
    $from = ['email' => 'from the email', 'text' => 'using the short address in the email (the email was probably in Spam / Junk)', 'go' => 'from the shared link'][$src] ?? 'directly';
    if (!link_send_recent($sid, 'viewed', 'v|')) link_send_event($sid, 'viewed', 'Customer clicked the link and opened the payment page ' . $from, 'v|' . $src . '|' . substr(client_ip(), 0, 60));
    // A click always counts as opened (the mail app may hide the pixel) - without adding to the open count.
    if ($neverOpened) {
        db()->prepare('UPDATE link_sends SET first_open_at=?, last_open_at=? WHERE id=?')->execute([$now, $now, $sid]);
        link_send_event($sid, 'opened', 'Opened (confirmed by the click on the link)', 'c|' . substr(client_ip(), 0, 60));
    }
    if ((int)$s['view_count'] === 0) link_send_alert($s, 'view');
}

/* Checkout script for a customer's private link: tells us a real person is on the page
 * (first touch / scroll / key / mouse move) - link scanners never do any of that. */
function link_send_beacon_js(array $s): string {
    $src = preg_replace('/[^a-z]/', '', strtolower((string)($_GET['src'] ?? ''))) ?: '';
    $u = json_encode('/go/' . $s['uid'] . '/seen');
    return '<script>(function(){var d=0,ev=["pointerdown","keydown","touchstart","scroll","mousemove","focusin"];function f(){if(d)return;d=1;ev.forEach(function(e){removeEventListener(e,f,true);});var b=JSON.stringify({src:' . json_encode($src) . '});try{if(navigator.sendBeacon){navigator.sendBeacon(' . $u . ',new Blob([b],{type:"application/json"}));}else{fetch(' . $u . ',{method:"POST",body:b,keepalive:true,headers:{"Content-Type":"application/json"}});}}catch(e){}}ev.forEach(function(e){addEventListener(e,f,{capture:true,passive:true});});})();</script>';
}

/* /go/{uid}            -> the customer's payment page
 * /go/{CODE}           -> the same page via the short address in the email (works from Spam / Junk)
 * /go/{uid}/p.gif?e=N  -> email-open pixel of email #N
 * /go/{uid}/seen       -> POST beacon from the payment page (a real person is there) */
function link_send_route(array $seg): void {
    $key = (string)($seg[1] ?? '');
    $s = link_send_by_uid($key);
    $viaCode = false;
    if (!$s && preg_match('/^[A-Za-z0-9]{6}$/', $key)) {
        $q = db()->prepare('SELECT * FROM link_sends WHERE short_code=?');
        $q->execute([strtoupper($key)]);
        $s = $q->fetch() ?: null;
        $viaCode = $s !== null;
    }
    $sub = (string)($seg[2] ?? '');
    if ($sub === 'p.gif') {
        if ($s) { try { link_send_track($s, 'open', max(0, (int)($_GET['e'] ?? 0))); } catch (\Throwable $e) { error_log('[farepay ls-open] ' . $e->getMessage()); } }
        header('Content-Type: image/gif');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        return;
    }
    if ($sub === 'seen') {
        if ($s && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $b = json_decode((string)file_get_contents('php://input'), true);
            $src = preg_replace('/[^a-z]/', '', strtolower((string)($b['src'] ?? ''))) ?: '';
            try { link_send_track($s, 'view', 0, $src); } catch (\Throwable $e) { error_log('[farepay ls-seen] ' . $e->getMessage()); }
        }
        http_response_code(204);
        return;
    }
    $r = null;
    if ($s) {
        $st = db()->prepare('SELECT l.token, c.slug FROM payment_links l JOIN companies c ON c.id=l.company_id WHERE l.id=?');
        $st->execute([(int)$s['link_id']]);
        $r = $st->fetch();
    }
    if (!$r) { public_not_found(); return; }
    redirect('/' . $r['slug'] . '/' . $r['token'] . '?src=' . ($viaCode ? 'text' : 'go'));
}

/* One-time clean-up: opens recorded before real-open detection that came within 3 minutes of the
 * email being sent were the sender's own Gmail / a scanner, not the customer. */
function link_send_fix_old_opens(): void {
    if ((string)global_get('ls_open_fix_v1', '') !== '') return;
    global_set('ls_open_fix_v1', gmdate('c'));
    foreach (db()->query("SELECT DISTINCT send_id FROM link_send_events WHERE type='opened'")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $ev = db()->prepare('SELECT * FROM link_send_events WHERE send_id=? ORDER BY at, id'); $ev->execute([(int)$sid]);
        $sent = 0; $keep = [];
        foreach ($ev->fetchAll() as $e) {
            if ($e['type'] === 'emailed') { $sent = (int)strtotime((string)$e['at']); continue; }
            if ($e['type'] !== 'opened') continue;
            if (str_starts_with((string)$e['ref'], 'c|')) continue; // click-confirmed, not a pixel open
            // Only events from before real-open detection (their ref is a bare IP, not "e{n}|...").
            if (preg_match('/^e\d+\|/', (string)$e['ref'])) { $keep[] = (string)$e['at']; continue; }
            if ($sent > 0 && (int)strtotime((string)$e['at']) - $sent < 180) {
                db()->prepare("UPDATE link_send_events SET type='open_auto', note=?, ref=? WHERE id=?")->execute(['Your own Gmail Sent folder or a mail scan (right after sending)', 'e0|old', (int)$e['id']]);
            } else $keep[] = (string)$e['at'];
        }
        $views = db()->prepare("SELECT COUNT(*) FROM link_send_events WHERE send_id=? AND type='viewed'"); $views->execute([(int)$sid]);
        if (!$keep && (int)$views->fetchColumn() === 0) db()->prepare("UPDATE link_sends SET open_count=0, first_open_at=NULL, last_open_at=NULL WHERE id=?")->execute([(int)$sid]);
        elseif ($keep) db()->prepare('UPDATE link_sends SET open_count=?, first_open_at=?, last_open_at=? WHERE id=?')->execute([count($keep), $keep[0], end($keep), (int)$sid]);
    }
}

/* One-time re-check (v2): hits the earlier, stricter rules set aside - a Gmail open 20+ seconds after
 * sending, a browser open from Gmail, an open from the team's network - are the customer's real opens. */
function link_send_fix_opens_v2(): void {
    if ((string)global_get('ls_open_fix_v2', '') !== '') return;
    global_set('ls_open_fix_v2', gmdate('c'));
    $st = db()->prepare("SELECT * FROM link_send_events WHERE type='open_auto' AND note IN (?,?,?) ORDER BY at, id");
    $st->execute(['Your own Gmail Sent folder (right after sending)', 'Gmail pre-load', "Opened from your team's own network"]);
    $touched = [];
    foreach ($st->fetchAll() as $e) {
        $q = db()->prepare('SELECT * FROM link_sends WHERE id=?'); $q->execute([(int)$e['send_id']]);
        if (!($s = $q->fetch())) continue;
        $n = (int)substr((string)$e['ref'], 1);
        if ($n === 0) { // "latest email" at the time of the hit, not the latest one now
            $q2 = db()->prepare("SELECT COUNT(*) FROM link_send_events WHERE send_id=? AND type='emailed' AND at<=?");
            $q2->execute([(int)$s['id'], (string)$e['at']]);
            $n = (int)$q2->fetchColumn();
        }
        $sent = link_send_sent_time($s, $n);
        if ($sent <= 0 || (int)strtotime((string)$e['at']) - $sent < 20) continue;
        db()->prepare("UPDATE link_send_events SET type='opened', note='Customer opened the email', ref=? WHERE id=?")->execute(['e' . $n . '|recheck', (int)$e['id']]);
        $touched[(int)$s['id']][] = (string)$e['at'];
    }
    foreach ($touched as $sid => $ats) {
        $first = $ats[0]; $last = end($ats);
        db()->prepare("UPDATE link_sends SET open_count=COALESCE(open_count,0)+?, first_open_at=CASE WHEN COALESCE(first_open_at,'')='' OR first_open_at>? THEN ? ELSE first_open_at END, last_open_at=CASE WHEN COALESCE(last_open_at,'')<? THEN ? ELSE last_open_at END WHERE id=?")->execute([count($ats), $first, $first, $last, $last, $sid]);
    }
}

/* Checkout pre-fill for a customer's private link (name + email). */
function link_send_prefill(array $link): array {
    if ((string)($link['link_kind'] ?? '') !== 'sent') return [];
    $s = link_send_by_link((int)$link['id']);
    if (!$s) return [];
    $parts = preg_split('/\s+/', trim((string)$s['customer_name']), 2) ?: [];
    return ['email' => (string)$s['customer_email'], 'first_name' => (string)($parts[0] ?? ''), 'last_name' => (string)($parts[1] ?? '')];
}

/* Payment attempts made through the customer's link (oldest first). */
function link_send_orders(array $s): array {
    $st = db()->prepare('SELECT * FROM orders WHERE link_id=? ORDER BY created_at, id');
    $st->execute([(int)$s['link_id']]);
    return $st->fetchAll();
}
function link_send_mail_row(int $mid): ?array {
    if ($mid <= 0) return null;
    $st = db()->prepare('SELECT id, status, attempts, last_error, sent_at, created_at, sent_via FROM mail_queue WHERE id=?'); $st->execute([$mid]);
    return $st->fetch() ?: ['id' => $mid, 'status' => 'sent', 'last_error' => '', 'sent_at' => '', 'attempts' => 1];
}

/* Overall status of a send: [key, label, css] ("Sent outside · ..." for a Specific link shared outside the panel). */
function link_send_state(array $s, array $orders, ?array $mail): array {
    $st = link_send_state_raw($s, $orders, $mail);
    if (link_send_is_outside($s)) $st[1] = 'Sent outside · ' . $st[1];
    return $st;
}
function link_send_state_raw(array $s, array $orders, ?array $mail): array {
    $paid = array_values(array_filter($orders, fn($o) => in_array((string)$o['status'], ['paid', 'partially_refunded', 'refunded', 'disputed'], true)));
    if ($paid) {
        $o = end($paid); $st = (string)$o['status'];
        if ($st === 'paid') return ['paid', 'Paid', 'bg-emerald-600 text-white ring-emerald-600'];
        return ['paid', $st === 'disputed' ? 'Paid · chargeback' : 'Paid · refunded', 'bg-emerald-50 text-emerald-700 ring-emerald-200'];
    }
    // 4th item: when it was closed (the card leaves the list 24 hours later).
    if ($c = link_send_closed($s)) return ['closed', $c['label'], 'bg-emerald-50 text-emerald-700 ring-emerald-200', $c['at']];
    $last = $orders ? end($orders) : null;
    if ($last && (string)$last['status'] === 'failed') return ['declined', 'Declined' . (count($orders) > 1 ? ' · ' . count($orders) . ' tries' : ''), 'bg-rose-100 text-rose-700 ring-rose-200'];
    if ($last) return ['pending', 'Payment pending', 'bg-amber-100 text-amber-800 ring-amber-200'];
    if (trim((string)($s['bounced_at'] ?? '')) !== '') return ['bounced', 'Email bounced', 'bg-rose-100 text-rose-700 ring-rose-200'];
    if ($mail && (string)$mail['status'] === 'failed') return ['failed', 'Email not sent', 'bg-rose-100 text-rose-700 ring-rose-200'];
    if ((int)($s['view_count'] ?? 0) > 0) return ['viewed', 'Link clicked · not paid yet', 'bg-emerald-100 text-emerald-700 ring-emerald-200'];
    if ((int)($s['open_count'] ?? 0) > 0) return ['opened', 'Email opened', 'bg-emerald-100 text-emerald-700 ring-emerald-200'];
    if ($mail && in_array((string)$mail['status'], ['queued', 'retrying', 'sending'], true)) return ['sending', 'Sending…', 'bg-slate-100 text-slate-600 ring-slate-200'];
    if ($mail) return ['sent', 'Delivered · not opened', 'bg-slate-100 text-slate-500 ring-slate-200'];
    return ['link', 'Saved · not emailed', 'bg-slate-100 text-slate-500 ring-slate-200'];
}

/* Live timeline of one send, milestone by milestone (like an order tracker).
 * Each row: ['at','icon','title','detail','tone','order uid','subs'=>[[title, line, tone]...]]
 * tone: done | open | paid | bad | wait | muted | todo (not reached yet). */
function link_send_timeline(array $s, array $orders): array {
    $t = [];
    $ev = db()->prepare('SELECT * FROM link_send_events WHERE send_id=? ORDER BY at, id'); $ev->execute([(int)$s['id']]);
    $events = $ev->fetchAll();
    $emails = []; $opens = []; $autos = []; $views = []; $other = [];
    foreach ($events as $e) {
        $type = (string)$e['type'];
        if ($type === 'emailed') $emails[] = $e;
        elseif ($type === 'opened') $opens[] = $e;
        elseif ($type === 'open_auto') $autos[] = $e;
        elseif ($type === 'viewed') $views[] = $e;
        else $other[] = $e;
    }
    foreach ($other as $e) {
        $type = (string)$e['type'];
        if ($type === 'outside') $t[] = [$e['at'], '&#8599;', 'Link sent outside the panel', (string)$e['note'] . ((int)($s['staff_id'] ?? 0) > 0 ? ' · link of ' . ls_staff_username((int)$s['staff_id']) : ''), 'done'];
        elseif ($type === 'created') $t[] = [$e['at'], '&#128279;', 'Payment link created', ($emails && str_contains((string)$e['note'], 'no email') ? 'Payment link created (saved first, emailed later)' : (string)$e['note']) . ((int)($s['staff_id'] ?? 0) > 0 ? ' · by ' . ls_staff_username((int)$s['staff_id']) : ' · by admin'), 'done'];
        elseif ($type === 'bounced') $t[] = [$e['at'], '&#8617;', 'Email bounced back', (string)$e['note'], 'bad'];
        elseif ($type === 'edited') $t[] = [$e['at'], '&#9998;', 'Details edited', (string)$e['note'], 'done'];
        elseif ($type === 'removed') $t[] = [$e['at'], '&#128465;', 'Removed from this list', (string)$e['note'] . ' - back here because the customer tried again', 'muted'];
    }
    // Emails: sent -> delivered, one pair per email.
    $emailOf = function (string $at) use ($emails): int { $n = 0; foreach ($emails as $i => $e) if ((string)$e['at'] <= $at) $n = $i + 1; return $n; };
    $subs = [];
    // An open confirmed only by the click (the mail app hid the pixel) vs. a real pixel open.
    $isClick = fn($o) => str_starts_with((string)$o['note'], 'Opened (confirmed by the click');
    $isTeam = fn($a) => preg_match('/team|your own/i', (string)$a['note']) === 1;
    $pix = array_values(array_filter($opens, fn($o) => !$isClick($o)));
    $forEmail = fn(array $list, int $n) => array_values(array_filter($list, fn($o) => ((int)substr((string)$o['ref'], 1) ?: $emailOf((string)$o['at'])) === $n));
    $notes = fn(array $list) => implode(', ', array_unique(array_map(fn($a) => (string)$a['note'], $list)));
    foreach ($emails as $i => $e) {
        $n = $i + 1;
        $m = link_send_mail_row((int)$e['ref']);
        $ms = (string)($m['status'] ?? 'sent');
        $subject = trim((string)preg_replace('/^Email #\d+ to [^·]+· ?/', '', (string)$e['note']));
        $t[] = [$e['at'], '&#9993;&#65039;', $n === 1 ? 'Email sent' : 'Email sent again (#' . $n . ')', 'To ' . (string)$s['customer_email'] . ($subject !== '' ? ' · "' . $subject . '"' : ''), 'done'];
        if ($ms === 'sent') $t[] = [max((string)($m['sent_at'] ?? ''), (string)$e['at']), '&#10003;', $n === 1 ? 'Email delivered' : 'Email #' . $n . ' delivered', 'Accepted by the customer\'s mail server' . (trim((string)($m['sent_via'] ?? '')) !== '' ? ' · sent via ' . (string)$m['sent_via'] : ''), 'done'];
        elseif ($ms === 'failed' && str_starts_with((string)($m['last_error'] ?? ''), 'Cancelled')) $t[] = [(string)$e['at'], '&#10007;', 'Email cancelled', (string)$m['last_error'], 'muted'];
        elseif ($ms === 'failed') $t[] = [(string)$e['at'], '&#10007;', 'Email could not be sent', (string)($m['last_error'] ?? ''), 'bad'];
        else $t[] = [(string)$e['at'], '&#8987;', 'Sending email…', (int)($m['attempts'] ?? 0) > 0 ? 'Retrying: ' . (string)($m['last_error'] ?? '') : 'In the send queue', 'wait'];
        $mine = $forEmail($pix, $n);
        $byClick = array_filter($forEmail($opens, $n), $isClick);
        $auto = $forEmail($autos, $n);
        $line = 'sent ' . date('M j, H:i', strtotime((string)$e['at'])) . ' · ' . ($mine ? 'opened ' . count($mine) . '× · last ' . date('M j, H:i', strtotime((string)end($mine)['at'])) : ($byClick ? 'opened (confirmed by the click on the link)' : 'not opened yet'));
        $robots = array_values(array_filter($auto, fn($a) => !$isTeam($a)));
        $team = array_values(array_filter($auto, $isTeam));
        $nc = [];
        if ($robots) $nc[] = count($robots) . ' automatic ' . (count($robots) === 1 ? 'check' : 'checks') . ' (' . $notes($robots) . ')';
        if ($team) $nc[] = count($team) . ' team ' . (count($team) === 1 ? 'view' : 'views') . ' (' . $notes($team) . ')';
        if ($nc) $line .= ' · not counted: ' . implode(', ', $nc);
        $subs[] = [$subject !== '' ? $subject : 'Email #' . $n, $line, $mine || $byClick ? 'open' : 'todo'];
    }
    // Customer opened the email (green once a real person opened it, or clicked the link).
    if ($emails) {
        if ($pix) $t[] = [$pix[0]['at'], '&#128236;', 'Customer opened the email', 'Opened ' . count($pix) . '× · last ' . date('M j, H:i', strtotime((string)end($pix)['at'])), 'open', '', 'subs' => $subs];
        elseif ($opens || $views) $t[] = [(string)($opens[0]['at'] ?? $views[0]['at']), '&#128236;', 'Customer opened the email', $views && str_starts_with((string)$views[0]['ref'], 'v|text|') ? 'Confirmed: they used the short address in the email (it was probably in Spam / Junk, where images that show an open are blocked)' : 'Confirmed by the click on the link (their mail app hides opens)', 'open', '', 'subs' => $subs];
        elseif ($orders) $t[] = [(string)$orders[0]['created_at'], '&#128236;', 'Customer opened the email', 'Confirmed by the payment attempt (their mail app hides opens)', 'open', '', 'subs' => $subs];
        else {
            $wait = time() - (int)strtotime((string)$emails[0]['at']);
            $t[] = ['', '&#128236;', 'Customer opened the email', 'Not opened yet - waiting for the customer' . ($wait > 7200 ? '. Ask them to check Spam / Promotions and tap "Not spam" - links in a Spam email do not work.' : ''), 'todo', '', 'subs' => $subs];
        }
    }
    if ($views) $t[] = [$views[0]['at'], '&#128064;', 'Customer clicked the link', (string)$views[0]['note'] . (count($views) > 1 ? ' · ' . count($views) . ' visits · last ' . date('M j, H:i', strtotime((string)end($views)['at'])) : ''), 'open'];
    elseif ($orders) $t[] = [(string)$orders[0]['created_at'], '&#128064;', 'Customer clicked the link', 'Confirmed by the payment attempt on the payment page', 'open'];
    else $t[] = ['', '&#128064;', 'Customer clicked the link', 'Not clicked yet', 'todo'];
    // Payment attempts.
    $n = 0; $paidRow = null;
    foreach ($orders as $o) {
        $n++; $st = (string)$o['status']; $amt = money((float)$o['amount'], (string)$o['currency']);
        $card = trim((string)($o['card_brand'] ?? '') . (($o['card_last4'] ?? '') !== '' ? ' •••• ' . $o['card_last4'] : ''));
        if ($st === 'failed') {
            $d = decline_info($o);
            $why = decline_short($o) ?: ($d['reason'] ?: 'Declined');
            $lines = array_values(array_filter([
                ['Reason', $why],
                ['Issuing bank', (string)($d['issuer'] ?? '')],
                ['Card', $card],
                ['What to do', (string)($d['advice'] ?? '')],
                ['Customer was told', (string)($d['customer_why'] ?? '') !== '' ? '"' . $d['customer_why'] . '"' : ''],
            ], fn($l) => trim((string)$l[1]) !== ''));
            $t[] = [$o['created_at'], '&#10060;', 'Payment attempt ' . $n . ' declined · ' . $amt, 'Reason: ' . $why . ($card !== '' ? ' · ' . $card : '') . ' · customer was told: "' . $d['customer_why'] . '"', 'bad', (string)$o['uid'], 'lines' => $lines];
        } elseif ($st === 'pending') {
            $t[] = [$o['created_at'], '&#8987;', 'Payment attempt ' . $n . ' pending · ' . $amt, trim((string)($o['error_message'] ?? '')) ?: 'Waiting for the gateway to confirm', 'wait', (string)$o['uid']];
        } else {
            $gw = function_exists('order_gateway_full_label') ? order_gateway_full_label($o) : (string)$o['gateway'];
            $t[] = [$o['created_at'], '&#9989;', 'Payment approved · ' . $amt, 'Approved by ' . $gw . ((string)($o['txn_id'] ?? '') !== '' ? ' · ref ' . $o['txn_id'] : '') . ($card !== '' ? ' · ' . $card : ''), 'paid', (string)$o['uid']];
            $paidRow = $o;
        }
    }
    if ($paidRow) {
        $pc = order_prefix_code($paidRow);
        $st = (string)$paidRow['status'];
        $t[] = [(string)(($paidRow['paid_at'] ?? '') ?: $paidRow['created_at']), '&#127881;', 'Payment completed', money((float)$paidRow['amount'], (string)$paidRow['currency']) . ' paid · added to All Customers' . ($pc !== '' ? ' under prefix ' . $pc : '') . ($st !== 'paid' ? ' · now ' . status_label($st) : ''), 'paid', (string)$paidRow['uid']];
    } elseif ($c = link_send_closed($s)) {
        $closed = true;
        $t[] = [$c['at'], '&#127881;', $c['label'], 'This Specific link was paid ' . ($c['ref'] !== '' ? 'on the link you sent the customer outside the panel' : 'straight in PayPal (invoice / send money)') . ', so this link was switched off - nobody can pay it twice.', 'paid', $c['ref']];
    } else {
        $t[] = ['', '&#127881;', 'Payment completed', $orders ? 'Not paid yet' : 'Waiting for the customer to pay', 'todo'];
    }
    $done = array_values(array_filter($t, fn($r) => (string)$r[0] !== ''));
    $todo = !empty($closed) ? [] : array_values(array_filter($t, fn($r) => (string)$r[0] === '')); // closed: nothing left to wait for
    usort($done, fn($a, $b) => strcmp((string)$a[0], (string)$b[0]));
    return array_merge($done, $todo);
}
function ls_staff_username(int $sid): string {
    $st = db()->prepare('SELECT username FROM staff_users WHERE id=?'); $st->execute([$sid]);
    return (string)($st->fetchColumn() ?: 'staff');
}

/* Bounce watcher: reads the sending mailbox (SMTP account) for "delivery failed" notices that
 * mention one of the recently sent payment links. Throttled to every 10 minutes. */
function link_send_bounce_scan(bool $force = false): array {
    if (!$force && time() - (int)global_get('ls_bounce_last', '0') < 600) return ['skipped' => 'throttled'];
    global_set('ls_bounce_last', (string)time());
    $pending = db()->prepare("SELECT * FROM link_sends WHERE COALESCE(mail_id,0)>0 AND COALESCE(bounced_at,'')='' AND COALESCE(emailed_at,'')>?");
    $pending->execute([gmdate('c', time() - 7 * 86400)]);
    $pending = $pending->fetchAll();
    if (!$pending || !smtp_configured()) return ['skipped' => 'nothing to check'];
    // The sending mailbox and the backup Gmail (bounces of mail it sent land there).
    $boxes = [];
    $s = smtp_settings();
    if ($hs = smtp_imap_hosts($s)) $boxes[] = [$hs, $s['user'], $s['pass']];
    if ($fb = smtp_fallback_settings()) $boxes[] = [['imap.gmail.com'], $fb['user'], $fb['pass']];
    if (!$boxes) return ['skipped' => 'this mail service has no inbox to read'];
    $found = 0; $errs = [];
    foreach ($boxes as [$hosts, $user, $pass]) {
        try { $found += link_send_bounce_scan_box($hosts, (string)$user, (string)$pass, $pending); }
        catch (\Throwable $e) { $errs[] = $user . ': ' . $e->getMessage(); }
    }
    global_set('ls_bounce_error', $errs ? gmdate('c') . ' ' . implode(' | ', $errs) : '');
    return $errs && !$found ? ['error' => implode(' | ', $errs)] : ['found' => $found];
}

function link_send_bounce_scan_box(array $hosts, string $user, string $pass, array $pending): int {
    $client = null; $err = '';
    foreach ($hosts as $host) {
        $r = imap_try_host($host, $user, $pass, 8.0);
        if ($r['client']) { $client = $r['client']; break; }
        $err = (string)$r['error'];
        if ($r['auth_failed']) break;
    }
    if (!$client) throw new RuntimeException($err !== '' ? $err : 'could not open the sending mailbox');
    $hwKey = 'ls_bounce_uid:' . substr(md5(strtolower($user) . '|' . strtolower((string)$hosts[0])), 0, 12);
    $hw = (int)global_get($hwKey, '0');
    $max = $hw; $found = 0;
    foreach ($client->listMessages(60) as $it) {
        $u = (int)$it['uid']; if ($u > $max) $max = $u;
        if ($u <= $hw) continue;
        $from = strtolower((string)$it['from_email'] . ' ' . (string)$it['from_name']);
        $subj = (string)$it['subject'];
        if (!preg_match('/mailer-daemon|postmaster|mail delivery/i', $from) && !preg_match('/undeliver|delivery status notification|delivery (has )?failed|returned mail|failure notice|could not be delivered|not delivered|address not found/i', $subj)) continue;
        $msg = $client->fetchMessage((int)$it['seq'], 'INBOX', false);
        $text = $subj . "\n" . html_entity_decode(strip_tags((string)($msg['content'] ?? '')), ENT_QUOTES, 'UTF-8');
        $when = !empty($it['date']) ? gmdate('c', (int)$it['date']) : gmdate('c');
        foreach ($pending as $p) {
            $byId = stripos($text, 'ls-' . $p['uid']) !== false || stripos($text, '/go/' . $p['uid']) !== false;
            $byAddr = $p['customer_email'] !== '' && stripos($text, (string)$p['customer_email']) !== false && $when >= (string)$p['emailed_at'];
            if (!$byId && !$byAddr) continue;
            $chk = db()->prepare("SELECT COALESCE(bounced_at,'') FROM link_sends WHERE id=?"); $chk->execute([(int)$p['id']]);
            if ((string)$chk->fetchColumn() !== '') continue;
            $why = link_send_bounce_reason($text);
            db()->prepare('UPDATE link_sends SET bounced_at=?, bounce_reason=? WHERE id=?')->execute([$when, $why, (int)$p['id']]);
            link_send_event((int)$p['id'], 'bounced', $why);
            $found++;
        }
    }
    $client->close();
    if ($max > $hw) global_set($hwKey, (string)$max);
    return $found;
}
function link_send_bounce_reason(string $text): string {
    $map = [
        '/does not exist|user unknown|no such user|address not found|unknown user|recipient not found|invalid recipient|5\.1\.1/i' => 'The email address does not exist',
        '/mailbox (is )?full|over quota|quota exceeded|insufficient storage|5\.2\.2/i' => 'The customer\'s mailbox is full',
        '/domain (not found|does not exist)|dns|no mx|host unknown|5\.1\.2/i' => 'The email domain does not exist',
        '/spam|blocked|blacklist|policy|rejected|5\.7\.\d/i' => 'Rejected by the customer\'s mail server (blocked as spam / policy)',
        '/disabled|inactive|suspended|5\.2\.1/i' => 'The mailbox is disabled',
    ];
    foreach ($map as $re => $why) if (preg_match($re, $text)) return $why;
    return 'The customer\'s mail server returned the email';
}
