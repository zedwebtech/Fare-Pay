<?php
declare(strict_types=1);

/* Staff IP restriction: a staff user with ip_restrict=1 and at least one enabled IP can only sign in
 * (and stay signed in) from those addresses. No enabled IPs = can sign in from anywhere. */

const CLOUDFLARE_RANGES = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];

function ip_unmap(string $ip): string {
    $ip = trim($ip);
    if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return substr($ip, 7);
    return $ip;
}

function ip_is_public(string $ip): bool {
    return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

/* Does $ip match $rule (a single address or a CIDR range like 203.0.113.0/29)? */
function ip_in_rule(string $ip, string $rule): bool {
    [$net, $bits] = array_pad(explode('/', trim($rule), 2), 2, null);
    $a = @inet_pton(ip_unmap($ip));
    $b = @inet_pton(ip_unmap((string)$net));
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = $bits === null ? strlen($a) * 8 : (int)$bits;
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($bytes > 0 && strncmp($a, $b, $bytes) !== 0) return false;
    if ($rem === 0) return true;
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

function ip_in_any(string $ip, array $rules): bool {
    foreach ($rules as $r) if (ip_in_rule($ip, (string)$r)) return true;
    return false;
}

/* Visitor IP for access control. Forwarding headers are only believed when they were added by a
 * proxy we trust (a private-network hop such as the host's own reverse proxy, or Cloudflare),
 * so a visitor cannot type an office IP into a header and get in. */
function access_client_ip(): string {
    $remote = ip_unmap((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!filter_var($remote, FILTER_VALIDATE_IP)) return '';
    $cfHdr = ip_unmap((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    $isCf = fn(string $a): bool => ip_in_any($a, CLOUDFLARE_RANGES);
    if (ip_is_public($remote)) return ($isCf($remote) && filter_var($cfHdr, FILTER_VALIDATE_IP)) ? $cfHdr : $remote;
    // Behind our own proxy (private address): read the forwarding chain from the right.
    $chain = array_values(array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))), fn($v) => $v !== ''));
    if (!$chain && trim((string)($_SERVER['HTTP_X_REAL_IP'] ?? '')) !== '') $chain = [trim((string)$_SERVER['HTTP_X_REAL_IP'])];
    $n = count($chain);
    // A cloud load balancer sitting behind Cloudflare appends its own address last: skip that one hop.
    if ($n >= 2 && ip_is_public(ip_unmap($chain[$n - 1])) && !$isCf(ip_unmap($chain[$n - 1])) && $isCf(ip_unmap($chain[$n - 2]))) array_pop($chain);
    while ($chain) {
        $ip = ip_unmap((string)array_pop($chain));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return '';
        if (!ip_is_public($ip)) continue;
        if ($isCf($ip)) { if (filter_var($cfHdr, FILTER_VALIDATE_IP)) return $cfHdr; continue; }
        return $ip;
    }
    return $remote;
}

/* "203.0.113.25" or "203.0.113.0/29" in canonical form, or null when it is not a valid IP / range. */
function staff_ip_normalize(string $in): ?string {
    $in = preg_replace('/\s+/', '', $in);
    [$addr, $bits] = array_pad(explode('/', (string)$in, 2), 2, null);
    $addr = ip_unmap((string)$addr);
    $bin = filter_var($addr, FILTER_VALIDATE_IP) ? @inet_pton($addr) : false;
    if ($bin === false) return null;
    if ($bits === null) return inet_ntop($bin);
    $max = strlen($bin) * 8;
    if (!ctype_digit($bits) || (int)$bits < 1 || (int)$bits > $max) return null;
    $bits = (int)$bits;
    if ($bits === $max) return inet_ntop($bin);
    // Store a range as its network address (203.0.113.5/29 -> 203.0.113.0/29).
    $net = '';
    for ($i = 0; $i < strlen($bin); $i++) {
        $keep = max(0, min(8, $bits - $i * 8));
        $net .= chr(ord($bin[$i]) & ((0xFF << (8 - $keep)) & 0xFF));
    }
    return inet_ntop($net) . '/' . $bits;
}

function staff_ip_rules(int $sid): array {
    $st = db()->prepare('SELECT * FROM staff_ips WHERE staff_id=? ORDER BY id');
    $st->execute([$sid]);
    return $st->fetchAll();
}

function staff_ip_active_count(int $sid): int {
    return count(array_filter(staff_ip_rules($sid), fn($r) => (int)$r['enabled'] === 1));
}

/* True when this staff user may use the panel from the current (or given) IP. */
function staff_ip_allowed(array $staff, ?string $ip = null): bool {
    if ((int)($staff['ip_restrict'] ?? 0) !== 1) return true;
    $rules = [];
    foreach (staff_ip_rules((int)$staff['id']) as $r) if ((int)$r['enabled'] === 1) $rules[] = (string)$r['ip'];
    if (!$rules) return true;
    return ip_in_any($ip ?? access_client_ip(), $rules);
}

/* Adds one IP to a staff user. Returns an error message, or '' when it was added. */
function staff_ip_add(int $sid, string $ip, string $label): string {
    $norm = staff_ip_normalize($ip);
    if ($norm === null) return '"' . trim($ip) . '" is not a valid IP address.';
    $ex = db()->prepare('SELECT 1 FROM staff_ips WHERE staff_id=? AND ip=?');
    $ex->execute([$sid, $norm]);
    if ($ex->fetchColumn()) return $norm . ' is already in this user\'s list.';
    db()->prepare('INSERT INTO staff_ips (staff_id, ip, label, enabled, created_at) VALUES (?,?,?,1,?)')
        ->execute([$sid, $norm, mb_substr(trim($label), 0, 60), gmdate('c')]);
    return '';
}

/* Create-user form: saves the IP list when "IP restriction" was switched on. Returns error messages. */
function staff_ip_save_from_post(int $sid): array {
    if (empty($_POST['ip_restrict'])) return [];
    $errs = [];
    $labels = (array)($_POST['ip_labels'] ?? []);
    foreach ((array)($_POST['ips'] ?? []) as $i => $ip) {
        if (trim((string)$ip) === '') continue;
        $e = staff_ip_add($sid, (string)$ip, (string)($labels[$i] ?? ''));
        if ($e !== '') $errs[] = $e;
    }
    db()->prepare('UPDATE staff_users SET ip_restrict=1 WHERE id=?')->execute([$sid]);
    return $errs;
}

/* ---------- Blocked sign-ins: count them, alert the admin on the 3rd ---------- */
const STAFF_BLOCK_ALERT_AT = 3;
const STAFF_BLOCK_WINDOW = 86400;

/* Records a blocked sign-in (right password, unapproved IP). On the 3rd one from the same IP within
 * 24 h the admin is e-mailed (SMTP mailbox) and alerted on their devices. */
function staff_ip_block_record(array $staff, string $ip): array {
    $sid = (int)$staff['id'];
    $now = gmdate('c');
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $st = db()->prepare('SELECT * FROM login_blocks WHERE staff_id=? AND ip=? ORDER BY id DESC LIMIT 1');
    $st->execute([$sid, $ip]);
    $row = $st->fetch();
    if ($row && time() - (strtotime((string)$row['last_at']) ?: 0) < STAFF_BLOCK_WINDOW) {
        db()->prepare('UPDATE login_blocks SET attempts=attempts+1, last_at=?, user_agent=? WHERE id=?')->execute([$now, $ua, (int)$row['id']]);
        $row['attempts'] = (int)$row['attempts'] + 1;
        $row['last_at'] = $now;
    } else {
        db()->prepare('INSERT INTO login_blocks (staff_id, username, ip, attempts, first_at, last_at, user_agent) VALUES (?,?,?,1,?,?,?)')
            ->execute([$sid, (string)$staff['username'], $ip, $now, $now, $ua]);
        $row = ['id' => (int)db()->lastInsertId(), 'attempts' => 1, 'first_at' => $now, 'last_at' => $now, 'notified_at' => null];
    }
    $n = (int)$row['attempts'];
    $notified = !empty($row['notified_at']);
    if ($n >= STAFF_BLOCK_ALERT_AT && !$notified) {
        $notified = staff_ip_block_alert($staff, $ip, $n, (string)$row['first_at'], $ua);
        if ($notified) db()->prepare('UPDATE login_blocks SET notified_at=? WHERE id=?')->execute([$now, (int)$row['id']]);
    }
    return ['attempts' => $n, 'notified' => $notified];
}

/* E-mail (to the SMTP mailbox) + phone alert about repeated blocked sign-ins. True when either went out. */
function staff_ip_block_alert(array $staff, string $ip, int $n, string $firstAt, string $ua): bool {
    $sid = (int)$staff['id'];
    $geo = ip_geolocate($ip);
    $loc = implode(', ', array_filter([(string)($geo['city'] ?? ''), (string)($geo['regionName'] ?? ''), (string)($geo['country'] ?? '')]));
    $isp = trim((string)($geo['isp'] ?? ($geo['org'] ?? '')));
    $dev = parse_user_agent($ua);
    $allowed = [];
    foreach (staff_ip_rules($sid) as $r) if ((int)$r['enabled'] === 1) $allowed[] = $r['ip'] . (trim((string)$r['label']) !== '' ? ' (' . $r['label'] . ')' : '');
    $when = fn(string $t) => gmdate('M j, Y H:i:s', strtotime($t) ?: time()) . ' UTC';
    $link = base_url() . '/admin/users#user-ip-' . $sid;
    $who = (string)$staff['username'] . (trim((string)($staff['name'] ?? '')) !== '' ? ' (' . $staff['name'] . ')' : '');
    $rows = [
        'Staff user' => $who,
        'Username typed' => (string)$staff['username'],
        'Password' => 'Correct - the account\'s real password was entered',
        'IP address' => $ip,
        'Location' => ($loc !== '' ? $loc : 'Unknown') . ($isp !== '' ? ' - ' . $isp : '') . (!empty($geo['proxy']) || !empty($geo['hosting']) ? ' (VPN / proxy / hosting network)' : ''),
        'Device' => $dev['device'] . ' - ' . $dev['os'] . ' - ' . $dev['browser'],
        'Attempts' => $n . ' blocked sign-ins from this IP since ' . $when($firstAt),
        'Last attempt' => $when(gmdate('c')),
        'Approved IPs' => $allowed ? implode(', ', $allowed) : '-',
    ];
    $tr = '';
    foreach ($rows as $k => $v) $tr .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#64748b;font-size:13px;white-space:nowrap;vertical-align:top">' . h($k) . '</td><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#0f172a;font-size:14px;font-weight:600">' . h($v) . '</td></tr>';
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:600px;margin:0 auto;padding:28px 30px;color:#0f172a;line-height:1.55">' . brand_email_head()
        . '<div style="display:inline-block;background:#fee2e2;color:#b91c1c;font-weight:800;font-size:12px;letter-spacing:.08em;padding:4px 10px;border-radius:999px">ACCOUNT RESTRICTED</div>'
        . '<h2 style="font-size:22px;font-weight:800;margin:12px 0 8px">Blocked sign-in attempts by ' . h((string)$staff['username']) . '</h2>'
        . '<p style="margin:0 0 16px;color:#334155">Someone signed in with this staff account\'s correct username and password from an IP address that is <b>not</b> on its approved list. ' . brand_name() . ' blocked all ' . $n . ' attempts.</p>'
        . '<table style="width:100%;border-collapse:collapse;border:1px solid #e2e8f0;border-radius:10px">' . $tr . '</table>'
        . '<p style="margin:18px 0 6px;color:#334155"><b>Is it a new office IP?</b> Add it to the user\'s approved list. <b>Don\'t recognise it?</b> Change the user\'s password right away.</p>'
        . '<p style="margin:16px 0 0"><a href="' . h($link) . '" style="display:inline-block;background:#0f172a;color:#ffffff;text-decoration:none;font-weight:700;padding:10px 18px;border-radius:10px">Open ' . h((string)$staff['username']) . ' in the admin panel</a></p>'
        . '</div>';
    $sent = false;
    $to = admin_copy_email();
    if ($to !== '') {
        try { mailer_enqueue($to, 'Admin', 'Blocked sign-in: ' . $staff['username'] . ' from ' . $ip . ' (' . $n . ' attempts)', $html); $sent = true; mail_queue_drain_deferred(); }
        catch (\Throwable $e) { error_log('[farepay ip-alert mail] ' . $e->getMessage()); }
    }
    try {
        $p = push_send_all("\u{1F512} Blocked sign-in: " . $staff['username'], $n . ' attempts from ' . $ip . ($loc !== '' ? ' (' . $loc . ')' : '') . ' - correct password, IP not approved', '/admin/users#user-ip-' . $sid, 'ipblock-' . $sid, 'info');
        if ((int)($p['sent'] ?? 0) > 0) $sent = true;
    } catch (\Throwable $e) { error_log('[farepay ip-alert push] ' . $e->getMessage()); }
    return $sent;
}
