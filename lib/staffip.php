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
