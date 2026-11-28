<?php
// Self-test: verify VAPID JWT signs/validates and that push_encrypt() output can
// be decrypted by a simulated browser subscription (proves RFC 8291 correctness).
require_once __DIR__ . '/../bootstrap.php';

function t_ok($name, $cond) { echo ($cond ? 'PASS' : 'FAIL') . ' - ' . $name . "\n"; if (!$cond) { $GLOBALS['failed'] = true; } }

/* ---- 1. VAPID JWT ---- */
[$pem, $rawPub, $b64Pub] = push_vapid_keys();
t_ok('VAPID public key is 65 bytes (uncompressed P-256)', strlen($rawPub) === 65 && $rawPub[0] === "\x04");
$jwt = push_vapid_jwt('https://fcm.googleapis.com/fcm/send/abc123');
$parts = explode('.', $jwt);
t_ok('JWT has 3 parts', count($parts) === 3);
t_ok('JWT signature is raw 64 bytes', strlen(push_b64url_decode($parts[2])) === 64);
// Verify signature with the public key by re-encoding raw->DER.
$raw = push_b64url_decode($parts[2]);
$r = ltrim(substr($raw, 0, 32), "\x00"); if (ord($r[0]) & 0x80) { $r = "\x00" . $r; }
$s = ltrim(substr($raw, 32), "\x00"); if (ord($s[0]) & 0x80) { $s = "\x00" . $s; }
$der = "\x30" . chr(4 + strlen($r) + strlen($s)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
$pub = push_pub_from_raw($rawPub);
t_ok('JWT verifies against VAPID public key', openssl_verify($parts[0] . '.' . $parts[1], $der, $pub, OPENSSL_ALGO_SHA256) === 1);

/* ---- 2. Simulate a browser subscription (UA keypair + auth secret) ---- */
$ua = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$uad = openssl_pkey_get_details($ua);
$uaPub = "\x04" . $uad['ec']['x'] . $uad['ec']['y'];
$auth = random_bytes(16);

$msg = json_encode(['title' => '💰 New sale - $250.00', 'body' => 'DELTA AIRFARE LLC - Jane Doe', 'url' => '/admin/customers']);
$body = push_encrypt($msg, $uaPub, $auth);
t_ok('push_encrypt returned bytes', is_string($body) && strlen($body) > 90);

/* ---- 3. Decrypt as the browser would (RFC 8291 / 8188) ---- */
$salt = substr($body, 0, 16);
$idlen = ord($body[20]);
$asPub = substr($body, 21, $idlen);
$ct = substr($body, 21 + $idlen);
$ecdh = openssl_pkey_derive(push_pub_from_raw($asPub), $ua, 32);
$ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\x00" . $uaPub . $asPub, $auth);
$cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
$nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
$tag = substr($ct, -16);
$enc = substr($ct, 0, -16);
$plain = openssl_decrypt($enc, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
$plain = rtrim($plain, "\x02");
t_ok('decrypted plaintext matches original payload', $plain === $msg);
echo "DECRYPTED: " . $plain . "\n";

echo empty($GLOBALS['failed']) ? "\nALL PUSH CRYPTO TESTS PASSED\n" : "\nSOME TESTS FAILED\n";
