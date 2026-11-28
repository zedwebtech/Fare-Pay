<?php
declare(strict_types=1);

/**
 * Gateway accounts: every card gateway a company uses is a row in `gateway_accounts`
 * (e.g. two Authorize.Net merchants "PaySafe" and "Maverick"). Each account keeps its
 * credentials under the normal setting keys prefixed with "a{id}:" (a7:authnet_login_id_live),
 * plus its own Sandbox/Live switch (a{id}:gw_mode), billing name, merchant and terms.
 *
 * Gateway code reads credentials through gws_get()/gw_mode(), which honour the account
 * selected for the current request (gw_account_use()). The account is taken from the
 * payment link at checkout, stored on the order (id + name snapshot), and restored from
 * the order for refunds / lookups / webhooks.
 *
 * Account 0 means "no card account" (PayPal, or company-level settings) and resolves to
 * the plain, unprefixed keys - that is how the pre-account data was stored and how the
 * one-time migration (gw_accounts_migrate_legacy) found it.
 */

const GW_CARD_PROVIDERS = ['authnet', 'nmi', 'stripe', 'quickbooks', 'custom'];

function gw_provider_names(): array {
    return ['authnet' => 'Authorize.Net', 'nmi' => 'NMI', 'stripe' => 'Stripe', 'quickbooks' => 'QuickBooks', 'custom' => 'Custom / Other'];
}

/* ---------- request-level account context ---------- */
function gw_account_current(): int { return (int)($GLOBALS['PL_GW_ACCT'] ?? 0); }
function gw_account_use(int $id): void { $GLOBALS['PL_GW_ACCT'] = max(0, $id); }
/* Restore the account a link / order was created with (no-op when the row has none). */
function gw_account_from_order(array $row): void {
    if (array_key_exists('gw_account_id', $row)) gw_account_use((int)$row['gw_account_id']);
}
/* Run $fn with a specific account selected, then restore the previous one. */
function gw_with_account(int $id, callable $fn) {
    $prev = gw_account_current();
    gw_account_use($id);
    try { return $fn(); } finally { gw_account_use($prev); }
}

function gws_key(int $acct, string $key): string { return $acct > 0 ? 'a' . $acct . ':' . $key : $key; }
function gws_get(int $cid, string $key, ?string $default = null): ?string {
    return setting_get($cid, gws_key(gw_account_current(), $key), $default);
}
function gws_set(int $cid, string $key, ?string $value): void {
    setting_set($cid, gws_key(gw_account_current(), $key), $value);
}
/* Sandbox/Live for the selected account. Without an account (PayPal) the company-wide switch applies. */
function gw_mode(int $cid): string {
    $a = gw_account_current();
    if ($a <= 0) return company_mode($cid);
    return gw_account_mode($cid, $a);
}
function gw_account_mode(int $cid, int $acct): string {
    if ($acct <= 0) return company_mode($cid);
    return setting_get($cid, gws_key($acct, 'gw_mode'), 'test') === 'live' ? 'live' : 'test';
}

/* ---------- registry ---------- */
function gw_account_get(int $cid, int $acctId): ?array {
    if ($acctId <= 0) return null;
    $st = db()->prepare('SELECT * FROM gateway_accounts WHERE id=? AND company_id=?');
    $st->execute([$acctId, $cid]);
    return $st->fetch() ?: null;
}
function gw_account_rows(int $cid, string $provider): array {
    $st = db()->prepare('SELECT * FROM gateway_accounts WHERE company_id=? AND provider=? ORDER BY id');
    $st->execute([$cid, $provider]);
    return $st->fetchAll();
}
/* Every account of a provider: [['id'=>7,'label'=>..,'merchant'=>..,'mode'=>'live'], ...] */
function gw_accounts(int $cid, string $provider): array {
    $out = [];
    foreach (gw_account_rows($cid, $provider) as $r) {
        $id = (int)$r['id'];
        $out[] = ['id' => $id, 'provider' => $provider, 'label' => gw_account_label($cid, $provider, $id),
            'merchant' => trim((string)($r['merchant'] ?? '')), 'mode' => gw_account_mode($cid, $id)];
    }
    return $out;
}
/* All card accounts of a company in provider order. */
function gw_accounts_all(int $cid): array {
    $out = [];
    foreach (GW_CARD_PROVIDERS as $pv) foreach (gw_accounts($cid, $pv) as $a) $out[] = $a;
    return $out;
}
function gw_account_create(int $cid, string $provider, string $label, string $merchant): int {
    $hadDefault = gw_default_account($cid) !== null; // must be checked BEFORE the insert (afterwards the new row is the fallback default)
    db()->prepare('INSERT INTO gateway_accounts (company_id, provider, label, merchant, created_at) VALUES (?,?,?,?,?)')
        ->execute([$cid, $provider, trim($label), trim($merchant), gmdate('c')]);
    $id = (int)db()->lastInsertId();
    // The first card account becomes the default for "Any gateway" links and turns Card Payments on.
    if (!$hadDefault) { gw_set_default($cid, $id); setting_set($cid, 'card_enabled', '1'); }
    return $id;
}
function gw_account_update(int $cid, int $acctId, string $label, string $merchant): void {
    db()->prepare('UPDATE gateway_accounts SET label=?, merchant=? WHERE id=? AND company_id=?')->execute([trim($label), trim($merchant), $acctId, $cid]);
}
/* Links still pointing at the account (they must be moved first). */
function gw_account_link_count(int $cid, int $acctId): int {
    $st = db()->prepare('SELECT COUNT(*) FROM payment_links WHERE company_id=? AND gw_account_id=?');
    $st->execute([$cid, $acctId]);
    return (int)$st->fetchColumn();
}
function gw_account_order_count(int $cid, int $acctId): int {
    $q = db()->prepare("SELECT COUNT(*) FROM orders WHERE company_id=? AND gw_account_id=? AND status NOT IN ('failed','pending')");
    $q->execute([$cid, $acctId]);
    return (int)$q->fetchColumn();
}
/* Hard delete: the row and every credential/term stored for it. Orders keep their
 * gw_account_name snapshot so history still shows which merchant was paid. */
function gw_account_delete(int $cid, int $acctId): void {
    db()->prepare('DELETE FROM gateway_accounts WHERE id=? AND company_id=?')->execute([$acctId, $cid]);
    db()->prepare("DELETE FROM settings WHERE company_id=? AND skey LIKE ? ESCAPE '\\'")->execute([$cid, 'a' . $acctId . ':%']);
    $next = gw_default_account($cid);
    if (!$next) { // last account gone: nothing is default and Card Payments switches off
        db()->prepare('DELETE FROM settings WHERE company_id=? AND skey IN (?,?)')->execute([$cid, 'card_default_account', 'card_provider']);
        setting_set($cid, 'card_enabled', '0');
    } elseif ((int)setting_get($cid, 'card_default_account', '0') !== (int)$next['id']) {
        gw_set_default($cid, (int)$next['id']);
    }
}

/* ---------- default account ("Any gateway" links, legacy callers) ---------- */
/* The chosen default if it still exists, else the first READY account, else the first account. */
function gw_default_account(int $cid): ?array {
    $want = (int)setting_get($cid, 'card_default_account', '0');
    $all = gw_accounts_all($cid);
    if (!$all) return null;
    foreach ($all as $a) if ((int)$a['id'] === $want) return $a;
    foreach ($all as $a) if (card_gateway_ready_acct($cid, $a['provider'], (int)$a['id'])) return $a;
    return $all[0];
}
function gw_set_default(int $cid, int $acctId): void {
    $r = gw_account_get($cid, $acctId);
    if (!$r) return;
    setting_set($cid, 'card_default_account', (string)$acctId);
    setting_set($cid, 'card_provider', (string)$r['provider']);
}

/* ---------- naming ---------- */
/* Billing / company name for an account: its label, else the company name. */
function gw_account_label(int $cid, string $provider, int $acct): string {
    if ($acct > 0) {
        $r = gw_account_get($cid, $acct);
        $l = trim((string)($r['label'] ?? ''));
        if ($l !== '') return $l;
    }
    $n = trim((string)setting_get($cid, 'card_business_name', ''));
    if ($n === '') { $c = company_by_id($cid); $n = trim((string)($c['name'] ?? '')); }
    return $n;
}
/* Merchant / processor the account was obtained through (PaySafe, Maverick, ...). */
function gw_account_merchant(int $cid, string $provider, int $acct): string {
    if ($acct > 0) { $r = gw_account_get($cid, $acct); return trim((string)($r['merchant'] ?? '')); }
    return '';
}
/* "Authorize.Net — Acme Travel · PaySafe" */
function gw_account_title(int $cid, string $provider, int $acct, bool $withGateway = true): string {
    $names = gw_provider_names();
    $t = gw_account_label($cid, $provider, $acct);
    $m = gw_account_merchant($cid, $provider, $acct);
    if ($m !== '') $t .= ' · ' . $m;
    return $withGateway ? (($names[$provider] ?? ucfirst($provider)) . ' — ' . $t) : $t;
}

/* ---------- readiness / link options ---------- */
/* True when the account has complete credentials for ITS OWN mode. */
function card_gateway_ready_acct(int $cid, string $provider, int $acct): bool {
    if ($acct <= 0 || !gw_account_get($cid, $acct)) return false;
    return (bool)gw_with_account($acct, fn() => card_gateway_ready($cid, $provider));
}
/* Providers with at least one ready account => display name. */
function configured_card_providers(int $cid): array {
    $out = [];
    foreach (GW_CARD_PROVIDERS as $pv) {
        foreach (gw_accounts($cid, $pv) as $a) {
            if (card_gateway_ready_acct($cid, $pv, (int)$a['id'])) { $out[$pv] = gw_provider_names()[$pv]; break; }
        }
    }
    return $out;
}
/* Link dropdown options: 'authnet:7' => "Authorize.Net — Acme Travel · PaySafe".
 * Sandbox accounts are marked so a live link is never created on test keys by mistake. */
function configured_card_gateway_accounts(int $cid): array {
    $out = [];
    foreach (gw_accounts_all($cid) as $a) {
        if (!card_gateway_ready_acct($cid, $a['provider'], (int)$a['id'])) continue;
        $out[$a['provider'] . ':' . (int)$a['id']] = gw_account_title($cid, $a['provider'], (int)$a['id']) . ($a['mode'] === 'live' ? '' : ' (sandbox)');
    }
    return $out;
}
/* 'authnet:7' -> ['authnet', 7]; 'paypal' -> ['paypal', 0] */
function pay_method_split(string $pm): array {
    $parts = explode(':', $pm, 2);
    return [$parts[0], (int)($parts[1] ?? 0)];
}
/* Validate a posted link gateway choice; returns [pay_method, gw_account_id] or null. */
function pay_method_validate(int $cid, string $raw): ?array {
    [$pm, $acct] = pay_method_split($raw);
    if (in_array($pm, GW_CARD_PROVIDERS, true)) {
        $r = gw_account_get($cid, $acct);
        if (!$r || $r['provider'] !== $pm) return null;
        return card_gateway_ready_acct($cid, $pm, $acct) ? [$pm, $acct] : null;
    }
    if (in_array($pm, ['paypal', 'paypal_express'], true)) return paypal_configured($cid) ? [$pm, 0] : null;
    if ($pm === 'all') return ['all', 0];
    return null;
}
function link_method_key(array $l): string {
    $pm = (string)($l['pay_method'] ?? 'all'); $a = (int)($l['gw_account_id'] ?? 0);
    return $pm . ($a > 0 ? ':' . $a : '');
}
/* Human label for a link's gateway, account-aware ("Authorize.Net — Acme Travel · PaySafe"). */
function link_gateway_label(array $l): string {
    $pm = (string)($l['pay_method'] ?? 'all'); $cid = (int)($l['company_id'] ?? 0);
    if (in_array($pm, GW_CARD_PROVIDERS, true) && $cid > 0) {
        $a = (int)($l['gw_account_id'] ?? 0);
        if ($a > 0 && !gw_account_get($cid, $a)) return gw_provider_names()[$pm] . ' — removed account';
        return gw_account_title($cid, $pm, $a);
    }
    return ['paypal' => 'PayPal - Card', 'paypal_express' => 'PayPal', 'all' => 'Any gateway'][$pm] ?? strtoupper($pm);
}
/* "Acme Travel · PaySafe" for an order; the snapshot taken at payment time survives
 * account deletion. '' for PayPal / orders without an account. */
function order_gateway_account_label(array $o): string {
    $g = (string)($o['gateway'] ?? ''); $cid = (int)($o['company_id'] ?? 0); $a = (int)($o['gw_account_id'] ?? 0);
    if (!in_array($g, GW_CARD_PROVIDERS, true) || $cid <= 0) return '';
    if ($a > 0 && gw_account_get($cid, $a)) return gw_account_title($cid, $g, $a, false);
    return trim((string)($o['gw_account_name'] ?? ''));
}

/* ---------- setting keys owned by one account ---------- */
/* Credential fields per provider: ['plain' => [...], 'secret' => [...]] (both modes). */
function card_cred_keys(string $pv): array {
    $plain = []; $secret = [];
    foreach (['test', 'live'] as $m) {
        switch ($pv) {
            case 'authnet':    $plain[] = 'authnet_login_id_' . $m; $secret[] = 'authnet_transaction_key_' . $m; $secret[] = 'authnet_signature_key_' . $m; break;
            case 'nmi':        $plain[] = 'nmi_username_' . $m; $secret[] = 'nmi_password_' . $m; $secret[] = 'nmi_security_key_' . $m; $secret[] = 'nmi_webhook_key_' . $m; break;
            case 'stripe':     $plain[] = 'stripe_pk_' . $m; $secret[] = 'stripe_sk_' . $m; $secret[] = 'stripe_whsec_' . $m; break;
            case 'quickbooks': $plain[] = 'qb_client_id_' . $m; $secret[] = 'qb_client_secret_' . $m; break;
            case 'custom':     $plain[] = 'custom_endpoint_' . $m; $plain[] = 'custom_success_key_' . $m; $plain[] = 'custom_success_value_' . $m; $secret[] = 'custom_secret_' . $m; break;
        }
    }
    return ['plain' => $plain, 'secret' => $secret];
}
/* Everything an account stores (credentials, OAuth tokens, terms, mode). */
function gw_provider_setting_keys(string $pv): array {
    $k = card_cred_keys($pv);
    $keys = array_merge($k['plain'], $k['secret'], ['terms_conditions_card_' . $pv, 'gw_mode']);
    if ($pv === 'quickbooks') foreach (['test', 'live'] as $m) foreach (['qb_realm_id_', 'qb_access_token_', 'qb_refresh_token_', 'qb_token_expires_'] as $p) $keys[] = $p . $m;
    return $keys;
}

/* ---------- PayPal (single account, company-level keys) ---------- */
function paypal_account_remove(int $cid): void {
    $keys = ['paypal_business_name', 'terms_conditions_paypal', 'paypal_enabled'];
    foreach (['test', 'live'] as $m) foreach (['paypal_client_id_', 'paypal_secret_', 'paypal_webhook_id_'] as $p) $keys[] = $p . $m;
    $in = implode(',', array_fill(0, count($keys), '?'));
    db()->prepare("DELETE FROM settings WHERE company_id=? AND skey IN ($in)")->execute(array_merge([$cid], $keys));
}

/* ---------- one-time migration of the pre-account ("primary") credentials ---------- */
/* Every provider that had credentials stored on plain company keys becomes a real account row,
 * its keys move under a{id}:, links/orders of that provider are pointed at it and it inherits the
 * company-wide Sandbox/Live switch. Idempotent: once moved, nothing is left on the plain keys. */
function gw_accounts_migrate_legacy(): void {
    $companies = db()->query('SELECT id, name FROM companies')->fetchAll();
    foreach ($companies as $c) {
        $cid = (int)$c['id'];
        $defaultProv = (string)setting_get($cid, 'card_provider', 'authnet');
        foreach (GW_CARD_PROVIDERS as $pv) {
            $ck = card_cred_keys($pv);
            $has = false;
            foreach (array_merge($ck['plain'], $ck['secret']) as $k) { if (trim((string)setting_get($cid, $k, '')) !== '') { $has = true; break; } }
            if (!$has) { // nothing but blanks: drop the stray empty keys
                $in = implode(',', array_fill(0, count($ck['plain']) + count($ck['secret']), '?'));
                db()->prepare("DELETE FROM settings WHERE company_id=? AND skey IN ($in)")->execute(array_merge([$cid], $ck['plain'], $ck['secret']));
                continue;
            }
            $label = trim((string)setting_get($cid, 'card_business_name_' . $pv, ''));
            if ($label === '') $label = trim((string)setting_get($cid, 'card_business_name', ''));
            if ($label === '') $label = (string)$c['name'];
            $merchant = trim((string)setting_get($cid, 'card_merchant_' . $pv, ''));
            db()->prepare('INSERT INTO gateway_accounts (company_id, provider, label, merchant, created_at) VALUES (?,?,?,?,?)')
                ->execute([$cid, $pv, $label, $merchant, gmdate('c')]);
            $aid = (int)db()->lastInsertId();
            foreach (gw_provider_setting_keys($pv) as $k) {
                if ($k === 'gw_mode') continue;
                // Move the raw (already-encrypted) value: no decrypt/encrypt round-trip.
                db()->prepare('DELETE FROM settings WHERE company_id=? AND skey=?')->execute([$cid, gws_key($aid, $k)]);
                db()->prepare('UPDATE settings SET skey=? WHERE company_id=? AND skey=?')->execute([gws_key($aid, $k), $cid, $k]);
            }
            setting_set($cid, gws_key($aid, 'gw_mode'), company_mode($cid));
            $snap = $label . ($merchant !== '' ? ' · ' . $merchant : '');
            db()->prepare('UPDATE payment_links SET gw_account_id=? WHERE company_id=? AND pay_method=? AND COALESCE(gw_account_id,0)=0')->execute([$aid, $cid, $pv]);
            db()->prepare('UPDATE orders SET gw_account_id=?, gw_account_name=? WHERE company_id=? AND gateway=? AND COALESCE(gw_account_id,0)=0')->execute([$aid, $snap, $cid, $pv]);
            db()->prepare('DELETE FROM settings WHERE company_id=? AND skey IN (?,?)')->execute([$cid, 'card_business_name_' . $pv, 'card_merchant_' . $pv]);
            if ($pv === $defaultProv && (int)setting_get($cid, 'card_default_account', '0') <= 0) setting_set($cid, 'card_default_account', (string)$aid);
        }
        // Orders of accounts created before snapshots existed.
        $rows = db()->prepare('SELECT id, provider, label, merchant FROM gateway_accounts WHERE company_id=?'); $rows->execute([$cid]);
        foreach ($rows->fetchAll() as $r) {
            $snap = trim((string)$r['label']) . (trim((string)$r['merchant']) !== '' ? ' · ' . trim((string)$r['merchant']) : '');
            db()->prepare("UPDATE orders SET gw_account_name=? WHERE company_id=? AND gw_account_id=? AND COALESCE(gw_account_name,'')=''")->execute([$snap, $cid, (int)$r['id']]);
        }
    }
}

/* ---------- "Source" filter: one entry per gateway ACCOUNT ----------
 * Options (value => label), e.g. 'paypal' => 'PayPal', 'authnet' => 'Authorize.Net (all accounts)',
 * 'authnet:22' => 'Authorize.Net · PaySafe', 'nmi:23' => 'NMI · Cliq'. Accounts that were removed
 * but still have payments appear as 'authnet:n:<snapshot>' => '… (removed)'. */
function gateway_filter_options(int $cid): array {
    $names = gw_provider_names();
    $out = ['paypal' => 'PayPal'];
    $snaps = db()->prepare("SELECT gateway, gw_account_id, COALESCE(gw_account_name,'') nm FROM orders WHERE company_id=? AND gateway<>'paypal' GROUP BY gateway, gw_account_id, nm");
    $snaps->execute([$cid]);
    $used = $snaps->fetchAll();
    foreach (GW_CARD_PROVIDERS as $pv) {
        $accts = gw_accounts($cid, $pv);
        $ids = array_map(fn($a) => (int)$a['id'], $accts);
        $removed = [];
        foreach ($used as $u) {
            if ($u['gateway'] !== $pv || in_array((int)$u['gw_account_id'], $ids, true)) continue;
            $removed[$u['nm'] !== '' ? $u['nm'] : '?'] = true;
        }
        if (!$accts && !$removed) continue;
        if (count($accts) + count($removed) > 1) $out[$pv] = $names[$pv] . ' (all accounts)';
        foreach ($accts as $a) $out[$pv . ':' . $a['id']] = $names[$pv] . ' · ' . ($a['merchant'] !== '' ? $a['merchant'] : $a['label']);
        foreach (array_keys($removed) as $nm) $out[$pv . ':n:' . $nm] = $names[$pv] . ' · ' . ($nm === '?' ? 'unnamed account' : $nm) . ' (removed)';
    }
    return $out;
}
/* SQL for a Source filter value: [clause, params] or null for "all". */
function gateway_filter_clause(string $v, string $o = 'o'): ?array {
    if ($v === '' || $v === 'all') return null;
    $parts = explode(':', $v, 3);
    $pv = $parts[0];
    if (!isset($parts[1])) return ["$o.gateway = ?", [$pv]];
    if ($parts[1] === 'n') {
        $nm = (string)($parts[2] ?? '');
        if ($nm === '?') return ["$o.gateway = ? AND COALESCE($o.gw_account_name,'')='' AND COALESCE($o.gw_account_id,0) NOT IN (SELECT id FROM gateway_accounts WHERE provider=?)", [$pv, $pv]];
        return ["$o.gateway = ? AND $o.gw_account_name = ? AND COALESCE($o.gw_account_id,0) NOT IN (SELECT id FROM gateway_accounts WHERE provider=?)", [$pv, $nm, $pv]];
    }
    return ["$o.gateway = ? AND $o.gw_account_id = ?", [$pv, (int)$parts[1]]];
}

/* Cross-company "Source" filter (All Customers): one entry per provider + merchant name,
 * e.g. 'authnet:m:Maverick' => 'Authorize.Net · Maverick'. */
function gateway_filter_options_global(): array {
    $names = gw_provider_names();
    $out = ['paypal' => 'PayPal'];
    $accts = db()->query("SELECT provider, merchant, label FROM gateway_accounts ORDER BY provider, merchant")->fetchAll();
    $snaps = db()->query("SELECT gateway, gw_account_id, COALESCE(gw_account_name,'') nm FROM orders WHERE gateway<>'paypal' AND gw_account_id NOT IN (SELECT id FROM gateway_accounts) GROUP BY gateway, gw_account_id, nm")->fetchAll();
    foreach (GW_CARD_PROVIDERS as $pv) {
        $m = [];
        foreach ($accts as $a) if ($a['provider'] === $pv) { $k = trim((string)$a['merchant']) !== '' ? trim((string)$a['merchant']) : trim((string)$a['label']); $m[$k] = true; }
        $rm = [];
        foreach ($snaps as $sn) if ($sn['gateway'] === $pv) { $parts = explode(' · ', (string)$sn['nm']); $k = trim(end($parts)); $rm[$k !== '' ? $k : '?'] = true; }
        $rm = array_diff_key($rm, $m);
        if (!$m && !$rm) continue;
        if (count($m) + count($rm) > 1) $out[$pv] = $names[$pv] . ' (all accounts)';
        foreach (array_keys($m) as $k) $out[$pv . ':m:' . $k] = $names[$pv] . ' · ' . $k;
        foreach (array_keys($rm) as $k) $out[$pv . ':m:' . $k] = $names[$pv] . ' · ' . ($k === '?' ? 'unnamed account' : $k) . ' (removed)';
    }
    return $out;
}
/* Clause for a global Source value: [sql, params] or null. 'pv:m:Name' matches every company's
 * account (current or removed) whose merchant - or billing name when no merchant - is Name. */
function gateway_filter_clause_global(string $v, string $o = 'o'): ?array {
    if ($v === '' || $v === 'all') return null;
    $parts = explode(':', $v, 3);
    $pv = $parts[0];
    if (!isset($parts[1])) return ["$o.gateway = ?", [$pv]];
    if ($parts[1] !== 'm') return gateway_filter_clause($v, $o);
    $name = (string)($parts[2] ?? '');
    $sql = "$o.gateway = ? AND ($o.gw_account_id IN (SELECT id FROM gateway_accounts WHERE provider=? AND (CASE WHEN TRIM(COALESCE(merchant,''))<>'' THEN TRIM(merchant) ELSE TRIM(label) END)=?)"
         . " OR ($o.gw_account_id NOT IN (SELECT id FROM gateway_accounts) AND (COALESCE($o.gw_account_name,'') = ? OR COALESCE($o.gw_account_name,'') LIKE ?)))";
    return [$sql, [$pv, $pv, $name, $name, '% · ' . $name]];
}

/* Merchant (PaySafe, Maverick, Cliq) of the account that took the order; falls back to the
 * account's billing name only when it has no merchant. '' for PayPal / legacy orders. */
function order_gateway_merchant_short(array $o): string {
    $full = order_gateway_account_label($o);
    if ($full === '') return '';
    $parts = explode(' · ', $full);
    return trim(end($parts));
}
/* Display name of a gateway key ('paypal' => 'PayPal', 'authnet' => 'Authorize.Net'). */
function gateway_display_name(string $g): string {
    return ['paypal' => 'PayPal', 'paypal_express' => 'PayPal'][$g] ?? (gw_provider_names()[$g] ?? ucfirst($g));
}
/* "Authorize.Net · Maverick" / "PayPal" for an order. */
function order_gateway_full_label(array $o): string {
    $m = order_gateway_merchant_short($o);
    return gateway_display_name((string)($o['gateway'] ?? '')) . ($m !== '' ? ' · ' . $m : '');
}
