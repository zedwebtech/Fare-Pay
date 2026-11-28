<?php
declare(strict_types=1);

/* PayPal JS SDK URL + CDN pre-warming.
 * PayPal builds the SDK per client-id and caches it on its CDN for 3 h. A cold copy that bundles
 * several components ("buttons,card-fields") takes 7-20 s to build - that is what made the card fields
 * spin for buyers far from our warm-up (CDN caches are per region). A single-component copy builds in
 * ~0.4 s, so checkout loads card fields and buttons as two separate SDKs. The URL rotates every 2 h through equivalent
 * parameter orders (same SDK, new cache key) and the next URL is fetched before it goes live, so a
 * customer always gets an already-built copy (and a newly enabled PayPal feature shows within 2 h). */

const PP_SDK_SLOT = 7200;      // seconds a URL variant is used
const PP_SDK_PREWARM = 2700;   // warm the next variant this long before it goes live (< 3 h CDN TTL - slot)

function pp_sdk_params(string $cur, string $kind): array {
    $p = ['components' => $kind === 'cardfields' ? 'card-fields' : 'buttons', 'currency' => $cur, 'intent' => 'capture', 'commit' => 'true'];
    if ($kind === 'express') $p = ['currency' => $cur, 'intent' => 'capture', 'commit' => 'true', 'disable-funding' => 'card,credit,paylater'];
    return $p;
}

function pp_sdk_url(string $clientId, string $cur, string $kind, ?int $slot = null): string {
    $p = pp_sdk_params($cur, $kind);
    $keys = array_keys($p);
    $slot = $slot ?? intdiv(time(), PP_SDK_SLOT);
    // Rotate the parameter order (n! orders available, 12 used = one day of 2 h slots).
    $perms = pp_sdk_perms($keys);
    $order = $perms[$slot % min(12, count($perms))];
    $q = 'client-id=' . rawurlencode($clientId);
    foreach ($order as $k) $q .= '&' . $k . '=' . str_replace('%2C', ',', rawurlencode($p[$k]));
    return 'https://www.paypal.com/sdk/js?' . $q;
}

function pp_sdk_perms(array $a): array {
    if (count($a) <= 1) return [$a];
    $out = [];
    foreach ($a as $i => $x) {
        $rest = $a; unset($rest[$i]);
        foreach (pp_sdk_perms(array_values($rest)) as $p) $out[] = array_merge([$x], $p);
    }
    return $out;
}

/* Every SDK URL a live checkout can use right now: [client-id, currency, kind] per active link type. */
function pp_sdk_targets(): array {
    $t = [];
    $rows = db()->query("SELECT l.company_id, l.currency, l.pay_method FROM payment_links l JOIN companies c ON c.id=l.company_id WHERE l.active=1 AND COALESCE(c.enabled,1)=1 AND COALESCE(l.expired_at,'')='' AND COALESCE(l.pay_method,'all') IN ('all','paypal','paypal_express') GROUP BY l.company_id, l.currency, l.pay_method")->fetchAll();
    foreach ($rows as $r) {
        $cid = (int)$r['company_id'];
        if (!paypal_active($cid)) continue;
        $client = trim((string)paypal_cfg($cid)['client_id']);
        if ($client === '') continue;
        $kinds = (string)$r['pay_method'] === 'paypal_express' ? ['express'] : ['checkout', 'cardfields'];
        foreach ($kinds as $kind) $t[$client . '|' . $r['currency'] . '|' . $kind] = [$client, (string)($r['currency'] ?: 'USD'), $kind];
    }
    return array_values($t);
}

/* Fetch the live (and, near the switch, the next) SDK URLs so PayPal's CDN holds a built copy. */
function pp_sdk_warm(): array {
    $now = time();
    $slot = intdiv($now, PP_SDK_SLOT);
    $next = (PP_SDK_SLOT - $now % PP_SDK_SLOT) <= PP_SDK_PREWARM;
    $urls = [];
    foreach (pp_sdk_targets() as [$client, $cur, $kind]) {
        $urls[] = pp_sdk_url($client, $cur, $kind, $slot);
        if ($next) $urls[] = pp_sdk_url($client, $cur, $kind, $slot + 1);
    }
    if (!$urls || !function_exists('curl_multi_init')) return ['urls' => count($urls)];
    $mh = curl_multi_init(); $hs = [];
    foreach ($urls as $u) {
        $h = curl_init($u);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => '', CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (FARE PAY SDK warm-up)', CURLOPT_HTTPHEADER => ['Accept: */*']]);
        curl_multi_add_handle($mh, $h); $hs[] = $h;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1.0); } while ($run && $st === CURLM_OK);
    $ok = 0;
    foreach ($hs as $h) { if ((int)curl_getinfo($h, CURLINFO_HTTP_CODE) === 200) $ok++; curl_multi_remove_handle($mh, $h); curl_close($h); }
    curl_multi_close($mh);
    return ['urls' => count($urls), 'ok' => $ok, 'next' => $next];
}

/* Throttled entry point (cron, background mail job, checkout warm beacon): at most every 10 min. */
function pp_sdk_warm_due(): ?array {
    $last = (int)global_get('pp_sdk_warm_at', '0');
    if (time() - $last < 600) return null;
    global_set('pp_sdk_warm_at', (string)time());
    try { return pp_sdk_warm(); } catch (\Throwable $e) { error_log('[farepay pp-sdk-warm] ' . $e->getMessage()); return null; }
}
