<?php
declare(strict_types=1);

/**
 * Self-hosted Web Push (VAPID + aes128gcm, RFC 8291 / RFC 8188).
 * No third-party push service and no extra Composer dependency - everything is
 * done with PHP's built-in openssl (P-256 ECDH + ES256) and hash_hkdf.
 *
 * The VAPID keypair and the device subscriptions live in the global settings
 * table (company_id = 0), so they travel with the database and work identically
 * on the SQLite preview and on a MySQL production host.
 */

function push_b64url_encode(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}
function push_b64url_decode(string $s): string {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) { $s .= str_repeat('=', 4 - $pad); }
    return (string)base64_decode($s, true);
}

/* [privatePem, publicRaw65, publicB64url] - generated + persisted once. */
function push_vapid_keys(): array {
    $priv = (string)global_get('vapid_private_pem', '');
    $pubB = (string)global_get('vapid_public_b64', '');
    if ($priv !== '' && $pubB !== '') {
        return [$priv, push_b64url_decode($pubB), $pubB];
    }
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($k, $pem);
    $d = openssl_pkey_get_details($k);
    $raw = "\x04" . $d['ec']['x'] . $d['ec']['y'];
    $b = push_b64url_encode($raw);
    global_set('vapid_private_pem', $pem);
    global_set('vapid_public_b64', $b);
    return [$pem, $raw, $b];
}
function push_public_key(): string { return push_vapid_keys()[2]; }

function push_subs_get(): array {
    $j = (string)global_get('push_subs', '');
    $a = $j !== '' ? json_decode($j, true) : [];
    return is_array($a) ? array_values($a) : [];
}
function push_subs_save(array $subs): void {
    $byEp = [];
    foreach ($subs as $s) { if (!empty($s['endpoint'])) { $byEp[$s['endpoint']] = $s; } }
    $subs = array_slice(array_values($byEp), -50); // cap devices
    global_set('push_subs', json_encode($subs));
}
/* Register (or refresh) a device. $meta: ua, standalone, platform - shown on the
 * Settings > Alert devices panel so you can see WHICH phones/computers are registered. */
function push_subscribe(array $sub, array $meta = []): void {
    if (empty($sub['endpoint'])) { return; }
    $subs = push_subs_get();
    $prev = null;
    foreach ($subs as $i => $s) { if (($s['endpoint'] ?? '') === (string)$sub['endpoint']) { $prev = $s; unset($subs[$i]); } }
    $subs[] = [
        'endpoint'   => (string)$sub['endpoint'],
        'p256dh'     => (string)($sub['keys']['p256dh'] ?? ''),
        'auth'       => (string)($sub['keys']['auth'] ?? ''),
        'added_at'   => (string)($prev['added_at'] ?? gmdate('c')),
        'seen_at'    => gmdate('c'),
        'ua'         => substr(trim((string)($meta['ua'] ?? ($prev['ua'] ?? ''))), 0, 220),
        'standalone' => !empty($meta['standalone']) ? 1 : (int)($prev['standalone'] ?? 0),
        'last_code'  => $prev['last_code'] ?? null,
        'last_at'    => $prev['last_at'] ?? null,
        'host'       => pp_request_host(),
        'dead'       => null, // a re-registration clears any earlier "needs re-enable" state
    ];
    push_subs_save(array_values($subs));
}
function push_unsubscribe(string $endpoint): void {
    $subs = array_filter(push_subs_get(), fn($s) => ($s['endpoint'] ?? '') !== $endpoint);
    push_subs_save(array_values($subs));
}
/* Human label for a device from its user agent + push service host. */
function push_device_label(array $s): string {
    $ua = (string)($s['ua'] ?? '');
    $host = strtolower((string)(parse_url((string)($s['endpoint'] ?? ''), PHP_URL_HOST) ?? ''));
    $os = 'Device';
    if (preg_match('/iPhone|iPad|iPod/i', $ua)) $os = 'iPhone / iPad';
    elseif (preg_match('/Android/i', $ua)) $os = 'Android phone';
    elseif (preg_match('/Windows/i', $ua)) $os = 'Windows PC';
    elseif (preg_match('/Macintosh|Mac OS/i', $ua)) $os = 'Mac';
    elseif (preg_match('/Linux/i', $ua)) $os = 'Linux PC';
    $br = 'Browser';
    if (preg_match('/Edg\//i', $ua)) $br = 'Edge';
    elseif (preg_match('/OPR\/|Opera/i', $ua)) $br = 'Opera';
    elseif (preg_match('/SamsungBrowser/i', $ua)) $br = 'Samsung Internet';
    elseif (preg_match('/Firefox\//i', $ua)) $br = 'Firefox';
    elseif (preg_match('/Chrome\//i', $ua)) $br = 'Chrome';
    elseif (preg_match('/Safari\//i', $ua)) $br = 'Safari';
    elseif (str_contains($host, 'apple')) $br = 'Safari';
    elseif (str_contains($host, 'mozilla')) $br = 'Firefox';
    elseif (str_contains($host, 'google')) $br = 'Chrome';
    elseif (str_contains($host, 'windows') || str_contains($host, 'notify.')) $br = 'Edge';
    return $os . " \u{00B7} " . $br . (!empty($s['standalone']) ? ' (home-screen app)' : '');
}
/* Plain-English meaning of a push service response code. */
function push_code_meaning(int $code): string {
    if ($code >= 200 && $code < 300) return 'delivered to the push service';
    if ($code === 0) return 'could not reach the push service (network / curl)';
    if ($code === 404 || $code === 410) return 'subscription expired on the device - re-enable alerts there';
    if ($code === 401 || $code === 403) return 'key mismatch - open the site on that device once to refresh its alerts';
    if ($code === 413) return 'payload too large';
    if ($code === 429) return 'rate limited by the push service';
    return 'push service error ' . $code;
}

/* DER ECDSA signature -> raw 64-byte r||s for a JWS ES256 token. */
function push_der_to_raw(string $der): string {
    $off = 0;
    if ($der === '' || ord($der[$off++]) !== 0x30) { return ''; }
    $seqLen = ord($der[$off++]);
    if ($seqLen & 0x80) { $off += ($seqLen & 0x7f); }
    $readInt = function () use ($der, &$off) {
        if (ord($der[$off++]) !== 0x02) { return ''; }
        $len = ord($der[$off++]);
        $v = substr($der, $off, $len); $off += $len;
        $v = ltrim($v, "\x00");
        return str_pad($v, 32, "\x00", STR_PAD_LEFT);
    };
    $r = $readInt(); $s = $readInt();
    return $r . $s;
}

function push_vapid_jwt(string $endpoint): string {
    [$pem, ,] = push_vapid_keys();
    $p = parse_url($endpoint);
    $aud = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    $header  = push_b64url_encode((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $contact = (string)global_get('push_contact', 'mailto:admin@' . (parse_url(base_url(), PHP_URL_HOST) ?: 'farepay.local'));
    $payload = push_b64url_encode((string)json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => $contact]));
    $input = $header . '.' . $payload;
    $key = openssl_pkey_get_private($pem);
    openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256);
    return $input . '.' . push_b64url_encode(push_der_to_raw($der));
}

/* Build a P-256 public key resource from a raw 65-byte uncompressed point. */
function push_pub_from_raw(string $raw65) {
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw65;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    return openssl_pkey_get_public($pem);
}

/* Encrypt the payload per RFC 8291 (aes128gcm). Returns the HTTP body bytes. */
function push_encrypt(string $payload, string $uaPubRaw, string $authSecret): ?string {
    $server = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$server) { return null; }
    $sd = openssl_pkey_get_details($server);
    $asPublic = "\x04" . $sd['ec']['x'] . $sd['ec']['y'];
    $uaKey = push_pub_from_raw($uaPubRaw);
    if (!$uaKey) { return null; }
    $ecdh = openssl_pkey_derive($uaKey, $server, 32);
    if ($ecdh === false || $ecdh === '') { return null; }
    $salt = random_bytes(16);
    $keyInfo = "WebPush: info\x00" . $uaPubRaw . $asPublic;
    $ikm   = hash_hkdf('sha256', $ecdh, 32, $keyInfo, $authSecret);
    $cek   = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
    $plain = $payload . "\x02"; // single record; 0x02 marks the last record
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) { return null; }
    $header = $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic;
    return $header . $cipher . $tag;
}

/* Build the curl handle for one push (null when the subscription is malformed). */
function push_curl_handle(array $sub, string $payloadJson) {
    $endpoint = (string)($sub['endpoint'] ?? '');
    if ($endpoint === '') { return null; }
    $uaPub = push_b64url_decode((string)($sub['p256dh'] ?? ''));
    $auth  = push_b64url_decode((string)($sub['auth'] ?? ''));
    if (strlen($uaPub) !== 65 || strlen($auth) < 16) { return null; }
    $body = push_encrypt($payloadJson, $uaPub, $auth);
    if ($body === null) { return null; }
    $headers = [
        'Authorization: vapid t=' . push_vapid_jwt($endpoint) . ', k=' . push_public_key(),
        'Content-Encoding: aes128gcm',
        'Content-Type: application/octet-stream',
        'TTL: 86400',
        'Urgency: high',
    ];
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
    ]);
    return $ch;
}

/* Deliver one push. Returns the HTTP status code (0 on local failure). */
function push_send_one(array $sub, string $payloadJson): int {
    $ch = push_curl_handle($sub, $payloadJson);
    if ($ch === null) { return 0; }
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

/* Fan out to every registered device IN PARALLEL (curl_multi) so 10 phones cost the
 * same as one; record the result per device (Settings > Alert devices), prune dead
 * subscriptions (404/410) and flag key-mismatch ones (401/403) for re-enabling.
 * $kind (sale | chargeback | reminder | test) travels in the payload so the
 * service worker can pick a matching icon/colour and the phone always says
 * WHAT the alert is about, even on lock screens that truncate the body. */
function push_send_all(string $title, string $bodyText, string $url = '/admin', string $tag = '', string $kind = 'info'): array {
    if (!empty($GLOBALS['PL_PUSH_DRYRUN'])) { $GLOBALS['PL_PUSH_LOG'][] = $title; return ['sent' => 0, 'dryrun' => true, 'devices' => 0]; } // self-tests only
    $all = push_subs_get();
    // Only devices that switched alerts on at THIS site (a copied database must never alert another site's phones).
    $here = (!empty($_SERVER['HTTP_HOST']) || !empty($_SERVER['HTTP_X_FORWARDED_HOST'])) ? pp_request_host() : '';
    $subs = []; $other = [];
    $mine = array_filter([$here, pp_primary_host()]);
    foreach ($all as $s) { if ($here !== '' && (string)($s['host'] ?? '') !== '' && !in_array((string)$s['host'], $mine, true)) $other[] = $s; else $subs[] = $s; }
    if (!$subs) { return ['sent' => 0, 'pruned' => 0, 'failed' => 0, 'devices' => 0, 'results' => []]; }
    if ($tag === '') { $tag = 'farepay-' . substr(md5($title . $bodyText . microtime(true)), 0, 8); }
    $payload = (string)json_encode(['title' => $title, 'body' => $bodyText, 'url' => $url, 'tag' => $tag, 'kind' => $kind]);
    $mh = curl_multi_init();
    $handles = []; $codes = []; $notes = [];
    foreach ($subs as $i => $s) {
        $ch = push_curl_handle($s, $payload);
        if ($ch === null) { $codes[$i] = 0; $notes[$i] = 'malformed subscription'; continue; }
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    if ($handles) {
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) { curl_multi_select($mh, 1.0); }
        } while ($running && $st === CURLM_OK);
        foreach ($handles as $i => $ch) {
            $codes[$i] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            $notes[$i] = $codes[$i] === 0 ? ($err !== '' ? $err : 'no response') : trim(substr(strip_tags((string)curl_multi_getcontent($ch)), 0, 160));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
    }
    curl_multi_close($mh);
    $sent = 0; $pruned = 0; $failed = 0; $keep = []; $results = []; $now = gmdate('c');
    foreach ($subs as $i => $s) {
        $code = $codes[$i] ?? 0;
        $results[] = ['device' => push_device_label($s), 'code' => $code, 'meaning' => push_code_meaning($code), 'note' => (string)($notes[$i] ?? '')];
        if ($code === 404 || $code === 410) { $pruned++; continue; }
        $s['last_code'] = $code; $s['last_at'] = $now;
        if ($code >= 200 && $code < 300) { $sent++; $s['dead'] = null; }
        else { $failed++; $s['dead'] = ($code === 401 || $code === 403) ? 'key' : null; }
        $keep[] = $s;
    }
    push_subs_save(array_merge($other, $keep));
    global_set('push_last_report', json_encode(['at' => $now, 'title' => $title, 'kind' => $kind, 'sent' => $sent, 'failed' => $failed, 'pruned' => $pruned, 'results' => $results]));
    if ($failed || $pruned) { error_log('[farepay push] ' . $kind . ' sent=' . $sent . ' failed=' . $failed . ' pruned=' . $pruned . ' ' . json_encode($results)); }
    return ['sent' => $sent, 'pruned' => $pruned, 'failed' => $failed, 'devices' => count($subs), 'results' => $results];
}

/* Short gateway label (self-contained so push works in the webhook context too). */
function push_gateway_label(string $g): string {
    return ['paypal'=>'PayPal','authnet'=>'Authorize.net','nmi'=>'NMI','card'=>'Card'][strtolower($g)] ?? strtoupper($g);
}

/* Fire-and-forget phone alert for a brand-new paid sale. Full detail lives in BOTH
 * the title and the body, so even phones that only surface the title still show
 * the amount, company and customer. Tapping opens that exact transaction. */
function push_notify_sale(array $company, array $order): void {
    try {
        if (!push_subs_get()) { return; }
        $amt = money((float)$order['amount'], (string)$order['currency']);
        $who = trim((string)($order['customer_name'] ?? '')) ?: (string)($order['customer_email'] ?? 'Customer');
        $email = trim((string)($order['customer_email'] ?? ''));
        $gw = push_gateway_label((string)($order['gateway'] ?? ''));
        $cid = (int)($company['id'] ?? 0);
        $uid = (string)($order['uid'] ?? '');
        $bodyParts = array_filter([
            (string)$company['name'] . " \u{00B7} " . $who,
            ($email !== '' && strcasecmp($email, $who) !== 0 ? $email : ''),
            'Paid via ' . $gw . " \u{00B7} Tap to open the transaction",
        ]);
        $pcode = order_prefix_code($order);
        push_send_all(
            "\u{2705} PAID TRANSACTION \u{00B7} " . $amt . ($pcode !== '' ? " \u{00B7} " . $pcode : ''),
            implode("\n", $bodyParts),
            $uid !== '' ? '/admin/company/' . $cid . '/txn/' . $uid : '/admin/customers',
            'sale-' . $uid,
            'sale'
        );
    } catch (\Throwable $e) {
        error_log('[farepay push] ' . $e->getMessage());
    }
}

/* Fire-and-forget phone alert for a PayPal chargeback / dispute. Detailed title +
 * body (amount, company, customer, reason). Tapping opens that exact transaction. */
function push_notify_chargeback(array $company, array $order, string $reason = '', string $amountStr = ''): void {
    try {
        if (!push_subs_get()) { return; }
        $amt = $amountStr !== '' ? $amountStr : money((float)($order['amount'] ?? 0), (string)($order['currency'] ?? 'USD'));
        $who = trim((string)($order['customer_name'] ?? '')) ?: (string)($order['customer_email'] ?? 'Customer');
        $cid = (int)($company['id'] ?? 0);
        $uid = (string)($order['uid'] ?? '');
        $gwName = ['paypal'=>'PayPal','stripe'=>'Stripe','nmi'=>'NMI','authnet'=>'Authorize.Net','card'=>'Card'][strtolower((string)($order['gateway'] ?? ''))]
            ?? ((string)($order['gateway'] ?? '') !== '' ? strtoupper((string)$order['gateway']) : 'Gateway');
        $bodyParts = array_filter([
            (string)$company['name'] . " \u{00B7} " . $who,
            $gwName . ' chargeback opened' . ($reason !== '' ? " \u{00B7} " . $reason : ''),
            'Respond within 10 days \u{00B7} Tap to review',
        ]);
        push_send_all(
            "\u{26A0}\u{FE0F} CHARGEBACK \u{00B7} " . $amt,
            implode("\n", $bodyParts),
            $uid !== '' ? '/admin/chargeback/open/' . $uid : '/admin',
            'cb-' . $uid,
            'chargeback'
        );
    } catch (\Throwable $e) {
        error_log('[farepay chargeback push] ' . $e->getMessage());
    }
}

/* FARE PAY is its own site: once, drop the alert keys + phones inherited from the database it was copied from
 * (they belong to the other site, so FARE PAY alerts were reaching its app) and rename any old brand text. */
function fp_isolate_once(): void {
    if ((string)global_get('fp_isolated_v1', '') === '1') return;
    global_set('vapid_private_pem', null); global_set('vapid_public_b64', null); global_set('push_subs', '[]'); global_set('push_last_report', null);
    $re = '/\\bpay[\\s-]*up[\\s-]*links?\\b(?![.\\/])/i';
    $s = db()->query("SELECT id, svalue FROM settings WHERE svalue LIKE '%pay%up%link%'");
    $u = db()->prepare('UPDATE settings SET svalue=? WHERE id=?');
    foreach ($s->fetchAll() as $r) { $v = (string)$r['svalue']; if (str_starts_with($v, 'enc:')) continue; $n = (string)preg_replace($re, 'FARE PAY', $v); if ($n !== $v) $u->execute([$n, (int)$r['id']]); }
    global_set('fp_isolated_v1', '1');
}
