<?php
declare(strict_types=1);

require_once APP_ROOT . '/views/layout.php';

function public_route(array $seg, string $method): void {
    $slug = $seg[0] ?? '';
    $company = company_by_slug($slug);
    if (!$company) { public_not_found(); return; }
    if ((int)($company['enabled'] ?? 1) === 0) { public_not_found(); return; }
    $cid = (int)$company['id'];

    // /{slug} -> list active links (or jump to the only one)
    if (count($seg) === 1) {
        $links = db()->prepare("SELECT * FROM payment_links WHERE company_id=? AND active=1 AND COALESCE(link_kind,'general')<>'sent' ORDER BY created_at DESC");
        $links->execute([$cid]);
        $rows = $links->fetchAll();
        if (count($rows) === 1) { redirect('/'.$slug.'/'.$rows[0]['token']); }
        public_link_list($company, $rows);
        return;
    }

    $token = $seg[1] ?? '';
    $stmt = db()->prepare('SELECT * FROM payment_links WHERE company_id=? AND token=?');
    $stmt->execute([$cid, $token]);
    $link = $stmt->fetch();
    if (!$link) { public_not_found(); return; }

    $action = $seg[2] ?? '';
    if ($action === 'warm') { public_checkout_warm($company, $link); return; }
    if ($action === 'geo') { public_checkout_geo(); return; }
    $starts = $action === '' || $action === 'charge' || ($action === 'paypal' && ($seg[3] ?? '') === 'create') || ($action === 'stripe' && ($seg[3] ?? '') === 'intent');
    // A paid Specific link has expired: it can never be paid twice.
    if ($starts && trim((string)($link['expired_at'] ?? '')) !== '') { public_link_paid($company); return; }
    // A disabled link can no longer start a payment (in-flight captures / receipts still finish).
    if ((int)$link['active'] !== 1 && ($action === '' || $action === 'charge' || ($action === 'paypal' && ($seg[3] ?? '') === 'create') || ($action === 'stripe' && ($seg[3] ?? '') === 'intent'))) { public_not_found(); return; }

    // Per-link access-code gate. The code is required EVERY time the link is
    // freshly opened or refreshed (GET of the checkout page) - even for the same
    // visitor/IP. A correct code renders the checkout in-place (no redirect) and
    // grants a short window so the in-progress payment sub-steps (charge, stripe,
    // paypal, success) are not interrupted; direct POSTs without a recent unlock
    // are blocked so an exposed link can't be exploited.
    // The result page (unguessable order id) never asks for the code again, and a checkout
    // page that was unlocked carries a signed token, so an expired session can't block a payment.
    $needPc = (int)($link['passcode_on'] ?? 0) === 1 && trim((string)($link['passcode'] ?? '')) !== '' && $action !== 'success';
    if ($needPc) {
        $lid = (int)$link['id'];
        $unlockedAt = (int)($_SESSION['pc_ok'][$lid] ?? 0);
        $unlocked = ($unlockedAt > 0 && (time() - $unlockedAt) < 12 * 3600) || ($action !== '' && checkout_sig_valid($link));
        if ($action === 'unlock' && $method === 'POST') { public_link_unlock($company, $link); return; }
        // "Retry Payment" after a decline carries that attempt's order id: the customer already
        // entered the code, so they go straight back to the checkout.
        $retryOk = $action === '' && checkout_retry_ok($link, (string)($_GET['retry'] ?? ''));
        if (!$retryOk && ($action === '' || !$unlocked)) { public_passcode_gate($company, $link); return; }
    }

    switch ($action) {
        case '':
            // Customer's private link: the page reports "a real person is here" on their first touch / scroll / key.
            if (in_array((string)($link['link_kind'] ?? ''), ['sent', 'specific'], true) && $method === 'GET' && ($ls = link_send_by_link((int)$link['id'])) && ((string)$link['link_kind'] === 'sent' || link_send_is_outside($ls))) $GLOBALS['pl_foot_extra'] = link_send_beacon_js($ls);
            public_checkout($company, $link, checkout_retry_prefill($link, (string)($_GET['retry'] ?? '')) + link_send_prefill($link)); return;
        case 'charge':  if ($method==='POST') { public_charge($company, $link); return; } break;
        case 'stripe':
            if (($seg[3] ?? '')==='intent' && $method==='POST') { public_stripe_intent($company, $link); return; }
            if (($seg[3] ?? '')==='status' && $method==='POST') { public_stripe_status($company, $link); return; }
            break;
        case 'paypal':
            if (($seg[3] ?? '')==='create' && $method==='POST') { public_paypal_create($company, $link); return; }
            if (($seg[3] ?? '')==='capture' && $method==='POST') { public_paypal_capture($company, $link); return; }
            break;
        case 'success': public_success($company, $link); return;
    }
    public_not_found();
}

/* A declined attempt on this link from the last 12 h (proves the access code was entered). */
function checkout_retry_ok(array $link, string $uid): bool {
    if (!preg_match('/^[a-f0-9]{16}$/', $uid)) return false;
    $st = db()->prepare("SELECT created_at FROM orders WHERE uid=? AND link_id=? AND status='failed'");
    $st->execute([$uid, (int)$link['id']]);
    $c = (string)($st->fetchColumn() ?: '');
    return $c !== '' && strtotime($c) > time() - 12 * 3600;
}

/* "Retry Payment" after a decline: refill the buyer's details (never the card) from that attempt. */
function checkout_retry_prefill(array $link, string $uid): array {
    if (!checkout_retry_ok($link, $uid)) return [];
    $st = db()->prepare('SELECT customer_email, amount, billing_json FROM orders WHERE uid=?');
    $st->execute([$uid]);
    $o = $st->fetch();
    if (!$o) return [];
    $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
    $keep = array_intersect_key($b, array_flip(['first_name', 'last_name', 'phone', 'address1', 'address2', 'city', 'state', 'zip', 'country']));
    $out = array_map('strval', array_filter($keep, 'is_scalar')) + ['email' => (string)$o['customer_email']];
    if ((int)($link['open_amount'] ?? 0) === 1) $out['amount'] = number_format((float)$o['amount'], 2, '.', '');
    return $out;
}

function public_link_paid(array $company): void {
    http_response_code(410);
    layout_head($company['name'] . ' - Already paid', 'public');
    echo '<div class="min-h-full grid place-items-center py-24 text-center px-4" data-testid="link-already-paid"><div class="max-w-sm">'
        . '<span class="mx-auto h-14 w-14 rounded-full bg-emerald-500 text-white grid place-items-center text-2xl font-bold shadow-lg shadow-emerald-500/30">&#10003;</span>'
        . '<h1 class="mt-4 text-xl font-extrabold text-slate-800">This payment is complete</h1>'
        . '<p class="mt-2 text-sm text-slate-500">This payment link has already been paid, so it has expired. Nothing more is needed. To make another payment, please contact ' . h((string)$company['name']) . '.</p></div></div>';
    layout_foot();
}

function public_not_found(): void {
    http_response_code(404);
    layout_head('Not found', 'public');
    echo '<div class="min-h-full grid place-items-center py-24 text-center px-4">
        <div><p class="text-6xl mb-3">&#128533;</p><h1 class="text-xl font-bold text-slate-700">Payment page not found</h1>
        <p class="text-slate-400 text-sm mt-1">This link may be inactive or the address is incorrect.</p></div></div>';
    layout_foot();
}

function public_link_list(array $company, array $rows): void {
    layout_head($company['name'].' - Pay', 'public');
    echo '<div class="max-w-lg mx-auto px-4 py-12">';
    echo '<div class="text-center mb-8">'.co_avatar($company, 'h-20 w-20', 'font-extrabold text-2xl');
    echo '<h1 class="mt-3 text-2xl font-extrabold text-slate-800">'.h($company['name']).'</h1><p class="text-slate-400 text-sm">Choose what to pay for</p></div>';
    if (!$rows) echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400">No active payment links available.</div>';
    echo '<div class="space-y-3">';
    foreach ($rows as $l) {
        echo '<a href="/'.h($company['slug']).'/'.h($l['token']).'" class="flex items-center justify-between bg-white rounded-2xl border border-slate-100 shadow-sm p-4 hover:border-brand-300 card-hover">';
        echo '<span class="font-semibold text-slate-700">'.h($l['title']).'</span>';
        echo '<span class="font-extrabold text-brand-600">'.money((float)$l['amount'], $l['currency']).'</span></a>';
    }
    echo '</div></div>';
    layout_foot();
}

/* Access-code gate shown before a protected link's checkout. */
function public_passcode_gate(array $company, array $link, string $error = ''): void {
    $slug = $company['slug']; $token = $link['token'];
    layout_head($company['name'].' - Enter access code', 'public');
    echo '<div class="min-h-full grid place-items-center px-4 py-16">';
    echo '<div class="w-full max-w-md bg-white rounded-2xl border border-slate-100 shadow-sm p-8 text-center" data-testid="passcode-gate">';
    echo '<div class="mb-5 flex justify-center">'.co_logo_banner($company).'</div>';
    echo '<div class="mx-auto mb-4 grid place-items-center h-14 w-14 rounded-2xl bg-amber-50 text-amber-500 text-2xl">&#128274;</div>';
    echo '<h1 class="text-xl font-extrabold text-slate-800">This payment link is protected</h1>';
    echo '<p class="text-sm text-slate-400 mt-1 mb-6">Enter the access code you were given to continue to the secure checkout.</p>';
    if ($error) echo '<div class="mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-2.5 font-medium" data-testid="passcode-error">&#9888; '.h($error).'</div>';
    echo '<form method="post" action="/'.h($slug).'/'.h($token).'/unlock" class="space-y-4">'.csrf_field();
    echo '<input name="code" autofocus required inputmode="numeric" autocomplete="off" data-testid="passcode-input" placeholder="Enter access code" class="w-full text-center text-lg font-mono tracking-[0.3em] rounded-xl border-2 border-slate-200 px-4 py-3 focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none">';
    echo '<button type="submit" data-testid="passcode-submit" class="w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-bold py-3 shadow-lg shadow-indigo-200 hover:opacity-95">Unlock payment page</button>';
    echo '</form>';
    echo '<p class="text-[11px] text-slate-400 mt-5 inline-flex items-center gap-1.5">'.pl_mascot('shield', 'h-5 w-auto').' 256-bit SSL &middot; Secure Checkout</p>';
    echo '</div></div>';
    layout_foot();
}

/* Verify the access code. On success, grant a short payment window and render the
 * checkout in-place (no redirect) so the visitor proceeds without being re-prompted,
 * while a fresh reopen of the link still asks for the code again. */
function public_link_unlock(array $company, array $link): void {
    // No CSRF check here: the access code itself is the proof, and a timed-out session must
    // never turn into an "invalid token" page for the customer.
    $given = trim((string)($_POST['code'] ?? ''));
    $expected = trim((string)($link['passcode'] ?? ''));
    if ($expected !== '' && hash_equals($expected, $given)) {
        $_SESSION['pc_ok'][(int)$link['id']] = time();
        public_checkout($company, $link);
        return;
    }
    public_passcode_gate($company, $link, 'Incorrect code. Please check the access code and try again.');
}
function public_checkout(array $company, array $link, array $old = [], string $error = ''): void {
    $cid = (int)$company['id'];
    // Route strictly by the gateway chosen when this link was created.
    $rz = link_resolve($company, $link);
    $cardOn = $rz['card_on'];
    $ppOn   = $rz['paypal_on'];
    $provider = $rz['provider'];
    $payMethod = (string)($link['pay_method'] ?? 'all');
    if ($rz['express'] && $ppOn) { public_checkout_express($company, $link, $old, $error); return; }
    // "PayPal - Pay with Card" links take cards only: no PayPal / Pay Later buttons (PayPal has its own link type).
    $ppCardOnly = $payMethod === 'paypal' && $ppOn && !$cardOn;
    $mode = gw_mode($cid);
    $isOpen = (int)($link['open_amount'] ?? 0) === 1;
    $amount = $isOpen ? (float)($old['amount'] ?? 0) : (float)$link['amount'];
    $cur = $link['currency'];
    $slug = $company['slug'];
    $token = $link['token'];
    $v = fn($k) => h($old[$k] ?? '');

    layout_head($company['name'].' - Secure Checkout', 'public');
    echo '<div class="min-h-full">';
    // top secure bar
    echo '<div class="bg-white border-b border-slate-200"><div class="max-w-6xl mx-auto px-4 h-11 flex items-center justify-between text-xs">';
    echo '<span class="flex items-center gap-1.5 font-semibold text-slate-600"><span class="h-2 w-2 rounded-full bg-emerald-500"></span>Secure Verified Checkout</span>';
    echo '<span class="flex items-center gap-2 text-slate-500 font-medium">'.pl_mascot('shield', 'h-6 w-auto', 'checkout-shield-mascot').' 256-bit SSL &middot; Secure Checkout</span>';
    echo '</div></div>';

    // Elegant company brand header
    echo '<div class="bg-white border-b border-slate-100"><div class="max-w-6xl mx-auto px-4 py-5 flex items-center gap-4">';
    echo co_logo_banner($company);
    echo '<div class="min-w-0"><p class="text-lg sm:text-xl font-extrabold tracking-tight text-slate-800 break-words">'.h($company['name']).'</p>';
    echo '<p class="text-xs text-slate-400">Secure payment portal</p></div>';
    echo '</div></div>';

    echo '<div class="max-w-6xl mx-auto px-4 py-8 grid grid-cols-1 lg:grid-cols-3 gap-6">';

    /* LEFT: form */
    echo '<div class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 shadow-sm p-6">';
    if ($error) echo '<div class="mb-5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3 font-medium">&#9888; '.h($error).'</div>';

    if (!$cardOn && !$ppOn) {
        echo '<div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-sm px-4 py-6 text-center font-medium">No payment method is enabled for this company yet. Enable a gateway in the admin panel.</div>';
        echo '</div>'; // close left
        public_summary($company, $link, $isOpen, $amount); echo '</div></div>'; layout_foot(); return;
    }

    echo '<form method="post" action="/'.h($slug).'/'.h($token).'/charge" id="payForm">'.csrf_field();
    echo checkout_sig_fields($link);
    // "Make another payment" carries the order it repeats: it lifts the duplicate guard for that one
    // order only, so Back after the extra payment is protected again.
    $again = (string)($_GET['again'] ?? ($old['repeat_ok'] ?? ''));
    if (!preg_match('/^[a-f0-9]{16}$/', $again)) $again = '';
    echo checkout_back_after_paid_js($token, $again);
    if ($again !== '') echo '<input type="hidden" name="repeat_ok" value="'.h($again).'"><div class="mb-5 rounded-xl bg-sky-50 border border-sky-200 text-sky-800 text-sm px-4 py-3 font-medium" data-testid="repeat-payment-note">You are making an additional payment to '.h($company['name']).'.</div>';

    // Open (customer-decides) amount
    if ($isOpen) {
        echo '<h2 class="text-base font-bold text-slate-800 flex items-center gap-2 mb-1">&#128181; Enter Amount</h2>';
        echo '<p class="text-xs text-slate-400 mb-3">Enter the amount you would like to pay (min '.money(0.5,$cur).')</p>';
        echo '<div class="relative mb-6"><span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-500 font-bold text-lg" data-testid="checkout-amount-currency">'.(currency_is_usd($cur) ? '$' : h($cur)).'</span>';
        echo '<input id="openAmountInput" name="amount" data-testid="checkout-amount-input" type="number" step="'.(currency_decimals($cur) === 0 ? '1' : '0.01').'" min="'.(currency_decimals($cur) === 0 ? '1' : '0.5').'" required oninput="plSyncAmount()" value="'.($amount>0?h(currency_amount_str($amount,$cur)):'').'" placeholder="'.(currency_decimals($cur) === 0 ? '0' : '0.00').'" '.(currency_is_usd($cur) ? '' : 'style="padding-left:4rem" ').'class="w-full rounded-xl border-2 border-brand-200 pl-8 pr-3 py-3 text-lg font-bold text-slate-800 focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div>';
    }

    // Contact
    echo '<h2 class="text-base font-bold text-slate-800 flex items-center gap-2 mb-1">&#9993; Contact Information</h2>';
    echo '<p class="text-xs text-slate-400 mb-3">For your payment record</p>';
    echo field('email','EMAIL ADDRESS','email','your@email.com',$v('email'),true);

    // Billing
    echo '<h2 class="text-base font-bold text-slate-800 flex items-center gap-2 mt-6 mb-3">&#128205; Billing Address</h2>';
    echo '<div class="grid grid-cols-2 gap-3">';
    echo field('first_name','FIRST NAME','text','John',$v('first_name'),true);
    echo field('last_name','LAST NAME','text','Doe',$v('last_name'),true);
    echo '</div>';
    echo field('phone','PHONE NUMBER','text','555 123 4567',$v('phone'),true);
    echo field('address1','ADDRESS','text','123 Main St',$v('address1'),true);
    echo field('address2','ADDRESS LINE 2','text','Apt, suite (optional)',$v('address2'),false);
    echo '<div class="grid grid-cols-1 md:grid-cols-3 gap-3">';
    // Country / State / City — dependent dropdowns (populated by /assets/geo.js)
    echo '<div class="mb-3"><label class="block text-xs font-semibold text-slate-500 mb-1">COUNTRY *</label>
        <select name="country" id="pl-country" data-testid="checkout-country-select" required data-old="'.$v('country').'" data-geo-url="/'.h($company['slug']).'/'.h($link['token']).'/geo" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"><option value="'.$v('country').'" selected>'.($v('country') ?: 'Select country').'</option></select></div>';
    echo '<div class="mb-3" id="pl-state-wrap" data-old="'.$v('state').'"><label class="block text-xs font-semibold text-slate-500 mb-1">STATE / PROVINCE *</label>
        <div id="pl-state-mount"><input type="text" name="state" data-testid="checkout-state-input" value="'.$v('state').'" placeholder="State / Province" required class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div></div>';
    echo '<div class="mb-3" id="pl-city-wrap" data-old="'.$v('city').'"><label class="block text-xs font-semibold text-slate-500 mb-1">CITY *</label>
        <div id="pl-city-mount"><input type="text" name="city" value="'.$v('city').'" placeholder="City" required class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div></div>';
    echo '</div>';
    echo field('zip','ZIP / POSTAL CODE','text','90210',$v('zip'),true);
    echo '<p id="pl-zip-note" class="hidden -mt-2 mb-3 text-xs font-semibold" data-testid="checkout-zip-note"></p>';
    echo '<script src="/assets/geo.js?v=7"></script>';

    // Payment method ("Pay with Card" links: a small opt-in to pay with PayPal / Pay Later instead)
    if ($ppCardOnly) echo '<label class="mt-6 inline-flex items-center gap-2 text-xs font-semibold text-slate-600 cursor-pointer select-none" data-testid="pay-with-paypal-toggle"><input type="checkbox" id="plUsePayPal" onchange="window.plWallet&&window.plWallet()" class="h-4 w-4 rounded border-slate-300 accent-blue-600" data-testid="pay-with-paypal-checkbox">Pay with <span style="color:#003087;font-weight:800;font-style:italic">Pay</span><span style="color:#0070e0;font-weight:800;font-style:italic;margin-left:-6px">Pal</span><span class="font-normal text-slate-400">'.(currency_is_usd((string)$cur) ? 'or Pay Later instead' : 'instead').'</span></label>';
    echo '<h2 class="text-base font-bold text-slate-800 flex items-center gap-2 '.($ppCardOnly ? 'mt-3' : 'mt-6').' mb-1">'.pl_mascot('card', 'h-8 w-auto', 'checkout-card-mascot').' Secure Payment</h2>';
    echo '<p class="text-xs text-slate-400 mb-3">Choose your preferred payment method</p>';

    echo '<div class="grid grid-cols-2 gap-3 mb-4">';
    if ($cardOn) {
        echo '<label class="cursor-pointer" data-testid="method-card"><input type="radio" name="method" value="card" class="peer sr-only" checked>
            <div class="rounded-xl border-2 border-slate-200 peer-checked:border-brand-500 peer-checked:bg-brand-50 p-3">
            <p class="font-semibold text-sm text-slate-700">&#128179; Pay with Credit/Debit Card</p>
            <div class="flex gap-1 mt-1 text-[10px] text-slate-400">VISA &middot; MC &middot; AMEX &middot; DISC</div></div></label>';
    }
    if ($ppCardOnly) {
        echo '<label class="cursor-pointer" data-testid="method-card"><input type="radio" name="method" value="paypal" class="peer sr-only" checked>
            <div class="rounded-xl border-2 border-slate-200 peer-checked:border-brand-500 peer-checked:bg-brand-50 p-3">
            <div data-pl-card-tile><p class="font-semibold text-sm text-slate-700">&#128179; Pay with Credit/Debit Card</p>
            <div class="flex gap-1 mt-1 text-[10px] text-slate-400">VISA &middot; MC &middot; AMEX &middot; DISC</div></div>
            <div data-pl-pp-tile style="display:none" data-testid="method-paypal-wallet"><p class="font-semibold text-sm text-slate-700">&#127359;&#65039; Pay with PayPal</p>
            <div class="flex gap-1 mt-1 text-[10px] text-slate-400">'.(currency_is_usd((string)$cur) ? 'PayPal &middot; Pay Later &middot; more' : 'PayPal balance &middot; bank &middot; card').'</div></div></div></label>';
    } elseif ($ppOn) {
        echo '<label class="cursor-pointer" data-testid="method-paypal"><input type="radio" name="method" value="paypal" class="peer sr-only" '.(!$cardOn?'checked':'').'>
            <div class="rounded-xl border-2 border-slate-200 peer-checked:border-sky-500 peer-checked:bg-sky-50 p-3">
            <p class="font-semibold text-sm text-slate-700"><span class="text-sky-600 font-extrabold">PayPal</span></p>
            <p class="text-[11px] text-slate-400 mt-1">Checkout with your PayPal account</p></div></label>';
    }
    echo '</div>';

    // Inline payment error banner (replaces intrusive browser alert popups)
    echo '<div id="pl-pay-error" class="hidden mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3 font-medium"></div>';

    // Card fields
    $isStripe = $cardOn && $provider === 'stripe';
    if ($cardOn && !$isStripe) {
        $provLabel = ['nmi'=>'NMI','quickbooks'=>'QuickBooks','custom'=>'our secure gateway'][$provider] ?? 'Authorize.Net';
        $ic = 'w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none';
        $ec = 'hidden mt-1 text-xs font-medium text-rose-600';
        echo '<div id="cardFields" class="space-y-3">';
        echo '<div class="flex gap-1.5 mb-1">'.card_brand_icons().'</div>';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">CARD NUMBER *</label>
            <input type="text" name="card_number" value="'.$v('card_number').'" placeholder="1234 5678 9012 3456" required inputmode="numeric" autocomplete="cc-number" data-testid="card-number-input" class="'.$ic.'">
            <p id="err-card" class="'.$ec.'" data-testid="card-number-error"></p></div>';
        echo '<div class="grid grid-cols-2 gap-3">';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">EXPIRY DATE *</label>
            <input type="text" name="card_exp" value="'.$v('card_exp').'" placeholder="MM / YY" required inputmode="numeric" autocomplete="cc-exp" maxlength="7" data-testid="card-exp-input" class="'.$ic.'">
            <p id="err-exp" class="'.$ec.'" data-testid="card-exp-error"></p></div>';
        echo '<div><label id="card-cvv-label" class="block text-xs font-semibold text-slate-500 mb-1">CVV *</label>
            <input type="text" name="card_cvv" value="'.$v('card_cvv').'" placeholder="123" required inputmode="numeric" autocomplete="cc-csc" maxlength="4" data-testid="card-cvv-input" class="'.$ic.'">
            <p id="err-cvv" class="'.$ec.'" data-testid="card-cvv-error"></p></div>';
        echo '</div>';
        echo '<div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs px-3 py-2 flex items-center gap-2">
            &#128274; <span><b>PCI DSS Compliant</b> - your card is charged securely through '.$provLabel.' over an encrypted connection. We never store your full card details.</span></div>';
        echo '</div>';
        // Full client-side card validation: live brand detection + highlight, Luhn number
        // check, auto-slash MM / YY expiry (rejects invalid/expired dates), and Amex-aware
        // 3/4-digit CVV. Blocks submit on any invalid field so the processor never sees bad data.
        echo '<script>(function(){
          var num=document.querySelector("[name=card_number]"), exp=document.querySelector("[name=card_exp]"), cvv=document.querySelector("[name=card_cvv]");
          if(!num||!exp||!cvv) return;
          var cvvLbl=document.getElementById("card-cvv-label"),
              eCard=document.getElementById("err-card"), eExp=document.getElementById("err-exp"), eCvv=document.getElementById("err-cvv"),
              badges=document.querySelectorAll("[data-cardbrand]");
          function digits(s){ return (s||"").replace(/\D/g,""); }
          function brand(d){ if(/^4/.test(d)) return "visa"; if(/^(5[1-5]|2[2-7])/.test(d)) return "mastercard"; if(/^3[47]/.test(d)) return "amex"; if(/^6/.test(d)) return "discover"; return ""; }
          function luhn(d){ var s=0,a=false; for(var i=d.length-1;i>=0;i--){ var n=+d.charAt(i); if(a){ n*=2; if(n>9)n-=9; } s+=n; a=!a; } return d.length>0 && s%10===0; }
          function setErr(el,msg){ if(!el)return; if(msg){ el.textContent=msg; el.classList.remove("hidden"); } else { el.textContent=""; el.classList.add("hidden"); } }
          function mark(inp,bad){ if(!inp)return; ["border-rose-400","ring-1","ring-rose-300"].forEach(function(c){ inp.classList.toggle(c,!!bad); }); }
          function highlight(b){ badges.forEach(function(x){ var mine=x.getAttribute("data-cardbrand"); var match=(b && mine===b);
            x.style.opacity = (!b||match)?"1":"0.3"; x.style.filter=(!b||match)?"none":"grayscale(1)"; x.style.transform=match?"scale(1.12)":"scale(1)"; x.style.boxShadow=match?"0 0 0 2px rgba(59,130,246,.5)":"none"; }); }
          function fmtNum(){ var d=digits(num.value), b=brand(d), amex=(b==="amex"); d=d.slice(0, amex?15:19);
            num.value = amex ? d.replace(/^(\d{0,4})(\d{0,6})(\d{0,5}).*/,function(_,a,b2,c){return [a,b2,c].filter(Boolean).join(" ");}) : d.replace(/(\d{4})(?=\d)/g,"$1 ").trim();
            var lim=amex?4:3; cvv.setAttribute("maxlength",String(lim)); cvv.setAttribute("placeholder",amex?"1234":"123"); if(cvvLbl) cvvLbl.textContent=amex?"CID *":"CVV *";
            var cd=digits(cvv.value).slice(0,lim); if(cvv.value!==cd) cvv.value=cd; highlight(b); }
          function fmtExp(){ var d=digits(exp.value).slice(0,4); if(d.length===1 && +d>1) d="0"+d;
            if(d.length>=2){ var mm=d.slice(0,2); if(+mm===0) mm="01"; else if(+mm>12) mm="12"; d=mm+d.slice(2); }
            exp.value = d.length>2 ? d.slice(0,2)+" / "+d.slice(2) : d; }
          function vCard(show){ var d=digits(num.value), b=brand(d); var ok=d.length>=(b==="amex"?15:13) && d.length<=19 && luhn(d);
            if(show){ setErr(eCard, ok?"":"Please enter a valid card number."); mark(num, !ok && d.length>0); } return ok; }
          function vExp(show){ var d=digits(exp.value); var ok=false, msg="Please enter a valid expiry date (MM / YY).";
            if(d.length===4){ var mm=+d.slice(0,2), yy=+d.slice(2); if(mm>=1&&mm<=12){ var now=new Date(), cy=now.getFullYear()%100, cm=now.getMonth()+1; if(yy>cy || (yy===cy && mm>=cm)) ok=true; else msg="This card has expired."; } }
            if(show){ setErr(eExp, ok?"":msg); mark(exp, !ok && d.length>0); } return ok; }
          function vCvv(show){ var amex=(brand(digits(num.value))==="amex"), need=amex?4:3, d=digits(cvv.value); var ok=(d.length===need);
            if(show){ setErr(eCvv, ok?"":("Please enter the "+need+"-digit "+(amex?"CID":"CVV")+".")); mark(cvv, !ok && d.length>0); } return ok; }
          num.addEventListener("input",function(){ fmtNum(); setErr(eCard,""); mark(num,false); });
          exp.addEventListener("input",function(){ fmtExp(); setErr(eExp,""); mark(exp,false); });
          cvv.addEventListener("input",function(){ var lim=(brand(digits(num.value))==="amex")?4:3; var cd=digits(cvv.value).slice(0,lim); if(cvv.value!==cd) cvv.value=cd; setErr(eCvv,""); mark(cvv,false); });
          num.addEventListener("blur",function(){ vCard(true); });
          exp.addEventListener("blur",function(){ vExp(true); });
          cvv.addEventListener("blur",function(){ vCvv(true); });
          window.plCardValid = function(){ var m=document.querySelector("input[name=method]:checked"); m=m?m.value:"card"; if(m!=="card") return true;
            var a=vCard(true), b=vExp(true), c=vCvv(true); var first=!a?num:(!b?exp:(!c?cvv:null));
            if(first){ try{ first.scrollIntoView({behavior:"smooth",block:"center"}); first.focus(); }catch(e){} } return a&&b&&c; };
          var pf=document.getElementById("payForm");
          if(pf) pf.addEventListener("submit",function(e){ if(window.plCardValid && !window.plCardValid()){ e.preventDefault(); e.stopImmediatePropagation(); if(window.plShowError) window.plShowError("Please correct the highlighted card details before paying."); } });
          fmtNum();
        })();</script>';
    }
    // Stripe Elements mount (card entered in Stripe-hosted secure fields)
    if ($isStripe) {
        echo '<div id="stripeCardWrap" class="space-y-3">';
        echo '<div class="flex gap-1.5 mb-1">'.card_brand_icons().'</div>';
        echo '<div id="stripe-payment-element" data-testid="stripe-payment-element" class="rounded-xl border border-slate-200 p-3 min-h-[44px]"></div>';
        echo '<div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs px-3 py-2 flex items-center gap-2">
            &#128274; <span><b>PCI DSS Compliant</b> - your card is entered in Stripe\'s secure hosted fields and charged over an encrypted connection. We never see or store your card details.</span></div>';
        echo '</div>';
    }

    // Submit (card) - Stripe uses its own confirm button injected below.
    if (!$isStripe) {
        echo '<button type="submit" id="cardPayBtn" data-testid="card-pay-btn" class="mt-5 w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-bold py-3.5 shadow-lg shadow-indigo-200 hover:opacity-95">&#128274; Pay Securely - <span id="payBtnAmt">'.money($amount,$cur).'</span></button>';
    } else {
        echo '<button type="button" id="stripePayBtn" data-testid="stripe-pay-btn" class="mt-5 w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-bold py-3.5 shadow-lg shadow-indigo-200 hover:opacity-95 disabled:opacity-60">&#128274; Pay Securely - <span id="payBtnAmt">'.money($amount,$cur).'</span></button>';
    }
    echo '</form>';
    if ($isStripe) { echo public_stripe_js($slug, $token); }

    // PayPal buttons container
    if ($ppOn) {
        $ppCfg = paypal_cfg($cid);
        echo '<div id="paypalWrap" class="mt-5" style="display:none"><div id="paypal-button-container"></div>';
        if ($ppCardOnly) echo '<div id="pp-wallet" style="display:none" data-testid="paypal-wallet-buttons"><div class="flex items-center gap-2 text-xs font-medium text-slate-500" data-pl-wallet-wait><span style="width:14px;height:14px;border:2px solid #cbd5e1;border-top-color:#2563eb;border-radius:50%;display:inline-block;animation:plbusy .7s linear infinite"></span>Loading PayPal&hellip;</div></div>';
        // Advanced Card Payments (hosted Card Fields): billing address is applied
        // automatically from the form above, so the buyer only enters their card.
        // Shown only when the merchant account is eligible; otherwise the PayPal
        // buttons above still offer the guest debit/credit card option.
        echo '<div id="pp-cf"'.($ppCardOnly ? '' : ' style="display:none"').' class="mt-4" data-testid="pp-card-fields">';
        if (!$ppCardOnly) echo '<div class="flex items-center gap-3 my-5"><div class="flex-1 h-px bg-slate-200"></div><span class="text-[11px] font-bold tracking-[0.2em] text-slate-400 uppercase">or pay by card</span><div class="flex-1 h-px bg-slate-200"></div></div>';
        echo '<div class="space-y-3">';
        if ($ppCardOnly) echo '<div id="pp-cf-loading" class="flex items-center gap-2 text-xs font-medium text-slate-500" data-testid="pp-cf-loading"><span class="pp-spin-dark"></span>Loading secure card fields&hellip;</div>';
        echo '<span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-medium px-3 py-1"><span class="grid place-items-center h-4 w-4 rounded-full bg-emerald-500 text-white text-[10px]">&#10003;</span>Name &amp; billing applied automatically</span>';
        echo '<div><div class="flex items-center justify-between mb-1"><label class="text-xs font-semibold text-slate-500">CARD NUMBER</label><div class="flex gap-1" data-testid="pp-card-brands">'.card_brand_icons(false).'</div></div><div id="pp-cf-number" class="pp-cf-field"></div></div>';
        echo '<div class="grid grid-cols-2 gap-3"><div><label class="block text-xs font-semibold text-slate-500 mb-1">EXPIRY DATE</label><div id="pp-cf-exp" class="pp-cf-field"></div></div><div><label id="pp-cf-cvv-label" class="block text-xs font-semibold text-slate-500 mb-1">CVV / CVC</label><div id="pp-cf-cvv" class="pp-cf-field"></div></div></div>';
        echo '<button type="button" id="pp-cf-submit" data-testid="pp-cardfields-pay" class="mt-2 w-full rounded-full bg-blue-600 hover:bg-blue-700 disabled:opacity-80 text-white font-bold py-3 transition-colors flex items-center justify-center gap-2"><span>&#128274; Pay Securely &middot; <span class="pl-amt">'.money($amount,$cur).'</span></span></button>';
        echo '<p class="text-[11px] text-slate-400 text-center leading-relaxed" data-testid="pp-pci-note">&#128737; <b class="text-slate-500">PCI DSS Compliant</b> &mdash; your card details are entered in secure hosted fields and go straight to the payment processor over an encrypted connection. We never store your full card details. Billing address is taken from the form above.</p>';
        echo '<p class="text-xs text-slate-500 text-center font-medium" data-testid="pp-ssl-note">&#128737; 256-bit SSL &middot; Secure Checkout</p>';
        echo '<p class="text-[11px] text-slate-400 text-center" data-testid="pp-3ds-note">If your bank requires it, a secure verification window will open &mdash; complete it to finish your payment.</p>';
        echo '</div></div>';
        echo '<style>#pp-cf .pp-cf-field{height:44px;border:1px solid #e2e8f0;border-radius:10px;padding:0 12px;background:#fff;display:flex;align-items:center;overflow:hidden;transition:border-color .15s ease,box-shadow .15s ease;}#pp-cf .pp-cf-field.pp-focus{border-color:#3b82f6;box-shadow:0 0 0 2px rgba(59,130,246,0.25);}#pp-cf .pp-cf-field iframe{width:100%!important;height:42px!important;}#pp-cf .pp-cf-field iframe[name^="__zoid_prerender_frame__"],#pp-cf .pp-cf-field iframe[title^="prerender__"]{display:none!important;}#pp-cf .pp-spin{width:16px;height:16px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;display:inline-block;animation:ppspin .7s linear infinite;}#pp-cf .pp-spin-dark{width:14px;height:14px;border:2px solid #cbd5e1;border-top-color:#2563eb;border-radius:50%;display:inline-block;animation:ppspin .7s linear infinite;}#pp-cf .pp-cf-field:empty{background:linear-gradient(90deg,#f8fafc 25%,#eef2f7 50%,#f8fafc 75%);background-size:200% 100%;animation:ppshim 1.2s ease-in-out infinite;}@keyframes ppshim{to{background-position:-200% 0;}}@keyframes ppspin{to{transform:rotate(360deg);}}</style>';
        echo '</div>';
        $sdk = pp_sdk_url($ppCfg['client_id'], $cur, 'checkout');
        $cfSdk = pp_sdk_url($ppCfg['client_id'], $cur, 'cardfields');
        // "All" links keep PayPal's own PayPal + guest card buttons; card-only links show just the card fields
        // (PayPal's guest "Debit or Credit Card" button only if the account can't use card fields).
        echo public_paypal_js($slug, $token, false, true, $sdk, $ppCardOnly, $cfSdk, (string)$cur);
    }
    // method switcher JS
    echo '<script>
    (function(){
      function sync(){
        var m=document.querySelector("input[name=method]:checked"); m=m?m.value:"card";
        var cf=document.getElementById("cardFields"), btn=document.getElementById("cardPayBtn"), pw=document.getElementById("paypalWrap");
        var isCard = (m==="card");
        if(cf) cf.style.display = isCard?"":"none";
        if(btn) btn.style.display = isCard?"":"none";
        if(pw) pw.style.display = (m==="paypal")?"":"none";
        // Only require card fields when the card method is active, so PayPal
        // validation is not blocked by hidden card inputs.
        if(cf) cf.querySelectorAll("input").forEach(function(i){ if(isCard){ i.setAttribute("required","required"); } else { i.removeAttribute("required"); } });
      }
      document.querySelectorAll("input[name=method]").forEach(function(r){r.addEventListener("change",sync);});
      sync();
      window.plCheckoutValid = function(){
        var f=document.getElementById("payForm");
        if(f && !f.reportValidity()){ return false; }
        return true;
      };
      window.plShowError = function(msg){
        var b=document.getElementById("pl-pay-error");
        if(!b){ return; }
        b.textContent = "\u26A0 " + msg;
        b.classList.remove("hidden");
        try{ b.scrollIntoView({behavior:"smooth", block:"center"}); }catch(e){}
      };
      window.plClearError = function(){ var b=document.getElementById("pl-pay-error"); if(b) b.classList.add("hidden"); };
      // One click = one charge: lock the card form after the first valid submit.
      var pf=document.getElementById("payForm"), submitted=false;
      if(pf) pf.addEventListener("submit",function(e){
        if(submitted){ e.preventDefault(); return; }
        if(!pf.checkValidity()) return;
        var oa=document.getElementById("openAmountInput"); if(oa && !(parseFloat(oa.value)>=0.5)) return;
        submitted=true;
        if(btnCard()){ btnCard().disabled=true; btnCard().innerHTML="Processing your payment\u2026 please wait"; }
        if(window.plBusy) window.plBusy(true, "Charging your card securely. Please <b>do not close, refresh or go back</b>.");
        if(window.plProcMark) window.plProcMark();
        setTimeout(function(){ submitted=false; if(btnCard()) btnCard().disabled=false; }, 60000);
      });
      function btnCard(){ return document.getElementById("cardPayBtn"); }
    })();
    </script>';
    // Open-amount sync + submit guard
    if ($isOpen) {
        echo '<script>
        function plSyncAmount(){var inp=document.getElementById("openAmountInput");if(!inp)return;var v=parseFloat(inp.value);if(isNaN(v)||v<0)v=0;var s='.json_encode(currency_is_usd($cur) ? '$' : '').'+v.toLocaleString("en-US",{minimumFractionDigits:'.currency_decimals($cur).',maximumFractionDigits:'.currency_decimals($cur).'})+'.json_encode(currency_is_usd($cur) ? '' : ' '.$cur).';
          document.querySelectorAll(".pl-amt").forEach(function(e){e.textContent=s;});
          var t=document.getElementById("pl-total");if(t)t.textContent=s;
          var b=document.getElementById("payBtnAmt");if(b)b.textContent=s;}
        plSyncAmount(); window.addEventListener("load", plSyncAmount); window.addEventListener("pageshow", plSyncAmount);
        var pf=document.getElementById("payForm");
        if(pf)pf.addEventListener("submit",function(e){var inp=document.getElementById("openAmountInput");var v=parseFloat(inp?inp.value:0);if(isNaN(v)||v<0.5){e.preventDefault();if(window.plShowError){window.plShowError("Please enter an amount of at least $0.50.");}else{alert("Please enter an amount of at least $0.50.");}if(inp)inp.focus();}});
        </script>';
    }
    echo '</div>'; // left col

    /* RIGHT: summary */
    public_summary($company, $link, $isOpen, $amount);
    echo checkout_warm_js($slug, $token);
    echo pay_anim_overlay(company_niche($company), $token) . '<script>if(window.plProcTake) window.plProcTake();</script>';

    echo '</div></div>';
    layout_foot();
}

/* PayPal Express checkout: no contact/billing form. The buyer just pays with
 * their PayPal account and we pull name, email and billing address back from
 * PayPal on capture. Card / guest-card funding is disabled. */
function public_checkout_express(array $company, array $link, array $old = [], string $error = ''): void {
    $cid = (int)$company['id'];
    $ppCfg = paypal_cfg($cid);
    $isOpen = (int)($link['open_amount'] ?? 0) === 1;
    $amount = $isOpen ? (float)($old['amount'] ?? 0) : (float)$link['amount'];
    $cur = $link['currency'];
    $slug = $company['slug'];
    $token = $link['token'];

    layout_head($company['name'].' - Secure Checkout', 'public');
    echo '<div class="min-h-full">';
    echo '<div class="bg-white border-b border-slate-200"><div class="max-w-6xl mx-auto px-4 h-11 flex items-center justify-between text-xs">';
    echo '<span class="flex items-center gap-1.5 font-semibold text-slate-600"><span class="h-2 w-2 rounded-full bg-emerald-500"></span>Secure Verified Checkout</span>';
    echo '<span class="flex items-center gap-2 text-slate-500 font-medium">'.pl_mascot('shield', 'h-6 w-auto', 'checkout-shield-mascot').' 256-bit SSL &middot; Secure Checkout</span>';
    echo '</div></div>';
    echo '<div class="bg-white border-b border-slate-100"><div class="max-w-6xl mx-auto px-4 py-5 flex items-center gap-4">';
    echo co_logo_banner($company);
    echo '<div class="min-w-0"><p class="text-lg sm:text-xl font-extrabold tracking-tight text-slate-800 break-words">'.h($company['name']).'</p>';
    echo '<p class="text-xs text-slate-400">Secure payment portal</p></div>';
    echo '</div></div>';

    echo '<div class="max-w-6xl mx-auto px-4 py-8 grid grid-cols-1 lg:grid-cols-3 gap-6">';
    echo '<div class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 shadow-sm p-6">';
    if ($error) echo '<div class="mb-5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3 font-medium">&#9888; '.h($error).'</div>';

    echo '<h2 class="text-base font-bold text-slate-800 flex items-center gap-2 mb-1"><span class="text-sky-600 font-extrabold">PayPal</span> Express Checkout</h2>';
    echo '<p class="text-sm text-slate-500 mb-5">No forms to fill in - just log in to PayPal and confirm. Your name, email and billing address are provided securely by PayPal.</p>';

    if ($isOpen) {
        echo '<h3 class="text-sm font-bold text-slate-700 mb-1">&#128181; Enter Amount</h3>';
        echo '<p class="text-xs text-slate-400 mb-3">Enter the amount you would like to pay (min '.money(0.5,$cur).')</p>';
        echo '<div class="relative mb-6"><span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-500 font-bold text-lg" data-testid="checkout-amount-currency">'.(currency_is_usd($cur) ? '$' : h($cur)).'</span>';
        echo '<input id="openAmountInput" name="amount" data-testid="checkout-amount-input" type="number" step="'.(currency_decimals($cur) === 0 ? '1' : '0.01').'" min="'.(currency_decimals($cur) === 0 ? '1' : '0.5').'" required oninput="plSyncAmount()" value="'.($amount>0?h(currency_amount_str($amount,$cur)):'').'" placeholder="'.(currency_decimals($cur) === 0 ? '0' : '0.00').'" '.(currency_is_usd($cur) ? '' : 'style="padding-left:4rem" ').'class="w-full rounded-xl border-2 border-brand-200 pl-8 pr-3 py-3 text-lg font-bold text-slate-800 focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div>';
    }

    echo '<div id="pl-pay-error" class="hidden mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3 font-medium"></div>';
    echo checkout_sig_fields($link);
    echo '<div id="paypalWrap" class="mt-2"><div id="paypal-button-container"></div></div>';
    echo '<div class="mt-4 rounded-xl bg-sky-50 border border-sky-200 text-sky-700 text-xs px-3 py-2 flex items-center gap-2">&#128274; <span>You will be redirected to PayPal to complete your payment securely.</span></div>';

    $sdk = pp_sdk_url($ppCfg['client_id'], $cur, 'express');
    echo public_paypal_js($slug, $token, true, false, $sdk);

    echo '<script>window.plClearError=function(){var b=document.getElementById("pl-pay-error");if(b)b.classList.add("hidden");};';
    echo 'window.plShowError=function(msg){var b=document.getElementById("pl-pay-error");if(!b)return;b.textContent="\u26A0 "+msg;b.classList.remove("hidden");try{b.scrollIntoView({behavior:"smooth",block:"center"});}catch(e){}};</script>';
    if ($isOpen) {
        echo '<script>function plSyncAmount(){var inp=document.getElementById("openAmountInput");if(!inp)return;var v=parseFloat(inp.value);if(isNaN(v)||v<0)v=0;var s='.json_encode(currency_is_usd($cur) ? '$' : '').'+v.toLocaleString("en-US",{minimumFractionDigits:'.currency_decimals($cur).',maximumFractionDigits:'.currency_decimals($cur).'})+'.json_encode(currency_is_usd($cur) ? '' : ' '.$cur).';document.querySelectorAll(".pl-amt").forEach(function(e){e.textContent=s;});var t=document.getElementById("pl-total");if(t)t.textContent=s;}plSyncAmount();</script>';
    }
    echo '</div>'; // left col
    public_summary($company, $link, $isOpen, $amount);
    echo checkout_warm_js($slug, $token);
    echo pay_anim_overlay(company_niche($company), $token) . '<script>if(window.plProcTake) window.plProcTake();</script>';
    echo '</div></div>';
    layout_foot();
}


/* Signed one-time checkout token: [nonce, issued-at, HMAC]. Rendered into every checkout page
 * and sent back with the payment, so the payment never depends on the PHP session still being
 * alive (an idle tab, a cleared cookie or an expired access-code window can't block it). */
function checkout_sig(int $lid, string $nonce, int $ts): string {
    return hash_hmac('sha256', 'pl-checkout|' . $lid . '|' . $nonce . '|' . $ts, app_key());
}
function checkout_sig_fields(array $link): string {
    $n = bin2hex(random_bytes(16)); $t = time();
    $s = checkout_sig((int)$link['id'], $n, $t);
    return '<input type="hidden" name="pay_nonce" value="' . $n . '"><input type="hidden" name="pay_ts" value="' . $t . '"><input type="hidden" name="pay_sig" value="' . $s . '">'
        . '<script>window.PL_PAY_SIG="' . $n . '.' . $t . '.' . $s . '";</script>';
}
function checkout_sig_valid(array $link): bool {
    $n = (string)($_POST['pay_nonce'] ?? ''); $t = (string)($_POST['pay_ts'] ?? ''); $s = (string)($_POST['pay_sig'] ?? '');
    if ($s === '' && preg_match('/^([a-f0-9]{32})\.(\d{9,11})\.([a-f0-9]{64})$/', (string)($_SERVER['HTTP_X_PAY_SIG'] ?? ''), $m)) [, $n, $t, $s] = $m;
    if ($n === '' || $s === '' || !ctype_digit($t) || time() - (int)$t > 12 * 3600) return false;
    return hash_equals(checkout_sig((int)$link['id'], $n, (int)$t), $s);
}

/* The checkout page pings /warm once it has loaded: the buyer's location lookup and the
 * PayPal sign-in token are fetched while they fill in the form, so pressing Pay never waits on them. */
function checkout_warm_js(string $slug, string $token): string {
    $u = '/' . $slug . '/' . $token . '/warm';
    return '<script>(function(){var u=' . json_encode($u) . ';function go(){try{if(navigator.sendBeacon){navigator.sendBeacon(u);}else{fetch(u,{method:"POST",keepalive:true});}}catch(e){}}if(document.readyState==="complete")go();else window.addEventListener("load",go);})();</script>';
}
/* The buyer's country from their internet connection, used to pre-select the checkout country. */
function public_checkout_geo(): void {
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    $g = [];
    try { $g = ip_geolocate(client_ip()); } catch (Throwable $e) {}
    header('Cache-Control: private, max-age=600');
    json_out(['country' => (string)($g['country'] ?? ''), 'cc' => (string)($g['countryCode'] ?? '')]);
}
function public_checkout_warm(array $company, array $link): void {
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    http_response_code(204);
    header('Content-Length: 0');
    @flush();
    request_finish_for_client();
    @ignore_user_abort(true);
    try { ip_geolocate(client_ip()); } catch (Throwable $e) { error_log('[farepay warm-geo] ' . $e->getMessage()); }
    try { if (link_resolve($company, $link)['paypal_on']) paypal_token(paypal_cfg((int)$company['id'])); } catch (Throwable $e) { error_log('[farepay warm-pp] ' . $e->getMessage()); }
    pp_sdk_warm_due();
}

/* Countries whose checkout offers a state list and always uses postal codes: state + ZIP are
 * required there only (other countries may have neither - never block those buyers). */
const CHECKOUT_POSTAL_COUNTRIES = ['united states', 'canada', 'united kingdom', 'australia', 'india', 'us', 'usa', 'ca', 'gb', 'uk', 'au', 'in'];

function checkout_missing_field(array $d): string {
    $req = ['first_name'=>'first name','last_name'=>'last name','phone'=>'phone number','address1'=>'address','country'=>'country','city'=>'city'];
    if (in_array(strtolower(trim((string)($d['country'] ?? ''))), CHECKOUT_POSTAL_COUNTRIES, true)) $req += ['state'=>'state / province','zip'=>'ZIP / postal code'];
    foreach ($req as $k=>$label) { if (trim((string)($d[$k] ?? '')) === '') return $label; }
    if (!filter_var(trim((string)($d['email'] ?? '')), FILTER_VALIDATE_EMAIL)) return 'valid email address';
    return checkout_postal_mismatch($d);
}

/* Country / state / postal code must describe one real address (e.g. a Canadian postal code is never
 * saved under United States). Only the 5 countries the checkout has state lists for are checked. */
function checkout_postal_kind(string $zip): string {
    $z = strtoupper(trim((string)preg_replace('/\s+/', ' ', $zip)));
    if (preg_match('/^[ABCEGHJ-NPRSTVXY][0-9O][ABCEGHJ-NPRSTV-Z] ?[0-9O][ABCEGHJ-NPRSTV-Z][0-9O]$/', $z)) return 'CA';
    if (preg_match('/^[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}$/', $z)) return 'GB';
    if (preg_match('/^\d{5}([- ]?\d{4})?$/', $z)) return 'US';
    if (preg_match('/^\d{4}$/', $z)) return 'AU';
    if (preg_match('/^\d{3} ?\d{3}$/', $z)) return 'IN';
    return '';
}
function checkout_postal_mismatch(array $d): string {
    $cc = decline_country_code((string)($d['country'] ?? ''));
    $zip = trim((string)($d['zip'] ?? ''));
    if ($zip === '' || !in_array($cc, ['US', 'CA', 'GB', 'AU', 'IN'], true)) return '';
    $kind = checkout_postal_kind($zip);
    $names = ['US' => 'United States', 'CA' => 'Canada', 'GB' => 'United Kingdom', 'AU' => 'Australia', 'IN' => 'India'];
    $what = ['US' => 'ZIP code (5 digits, like 90210)', 'CA' => 'Canadian postal code (like V2N 1L5)', 'GB' => 'UK postcode (like SW1A 1AA)', 'AU' => 'Australian postcode (4 digits, like 2000)', 'IN' => 'Indian PIN code (6 digits, like 110001)'];
    if (in_array($kind, ['CA', 'GB'], true) && $kind !== $cc) return 'country ('.$zip.' is a '.($kind === 'CA' ? 'Canadian postal code' : 'UK postcode').' - choose '.$names[$kind].')';
    if ($kind !== $cc) return 'correct '.$what[$cc];
    // ZIP-vs-state is NOT checked here: ZIP prefix tables are approximate (border ZIPs, APO/FPO military ZIPs like
    // 09xxx for Armed Forces Europe), and the card bank's address check does not use the state - never block a buyer on it.
    return '';
}

function field(string $name, string $label, string $type, string $ph, string $val, bool $req, string $extra=''): string {
    $r = $req ? 'required' : '';
    return '<div class="mb-3"><label class="block text-xs font-semibold text-slate-500 mb-1">'.h($label).($req?' *':'').'</label>
        <input type="'.$type.'" name="'.h($name).'" value="'.h($val).'" placeholder="'.h($ph).'" '.$r.' '.$extra.' data-testid="checkout-'.h($name).'-input"
        class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div>';
}

function card_brand_icons(bool $withText = true): string {
    $b = ['VISA'=>['bg-blue-600','visa'],'MC'=>['bg-rose-500','mastercard'],'AMEX'=>['bg-sky-600','amex'],'DISC'=>['bg-orange-500','discover']];
    $o = $withText ? '<span class="text-[10px] text-slate-400 mr-1 self-center">We accept</span>' : '';
    foreach ($b as $k=>$c) $o .= '<span data-cardbrand="'.$c[1].'" class="'.$c[0].' text-white text-[9px] font-bold px-1.5 py-0.5 rounded transition-all">'.$k.'</span>';
    return $o;
}

function co_avatar(array $company, string $sizeCls, string $textCls = 'font-extrabold text-lg'): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (strpos($logo, 'data:image') === 0) {
        $logo = co_logo_src($company);
        $h = 'h-12';
        if (preg_match('/h-(\d+)/', $sizeCls, $m)) { $h = 'h-' . $m[1]; }
        return '<span class="inline-flex items-center justify-center '.$h.' px-1 mx-auto"><img src="'.h($logo).'" alt="'.h($company['name']).'" class="'.$h.' w-auto max-w-[220px] object-contain"></span>';
    }
    return '<span class="'.$sizeCls.' rounded-xl bg-brand-50 text-brand-600 grid place-items-center '.$textCls.' mx-auto">'.h(strtoupper(substr($company['name'],0,1))).'</span>';
}

/* Company logo with its empty white / transparent margins cropped off (cached), so it fills the checkout frame. */
function co_logo_src(array $company): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (!preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $logo) || !function_exists('imagecreatefromstring')) return $logo;
    $file = DATA_DIR . '/cache/logo-' . md5($logo) . '.txt';
    if (is_file($file)) return (string)file_get_contents($file) ?: $logo;
    $out = $logo;
    $im = @imagecreatefromstring((string)base64_decode(substr($logo, strpos($logo, ',') + 1)));
    if ($im) {
        $w = imagesx($im); $h = imagesy($im);
        if (max($w, $h) > 600) { $s = 600 / max($w, $h); $im = imagescale($im, max(1, (int)($w * $s)), max(1, (int)($h * $s))) ?: $im; $w = imagesx($im); $h = imagesy($im); }
        $x0 = $w; $y0 = $h; $x1 = -1; $y1 = -1;
        for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
            $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
            if ($c['alpha'] > 110 || ($c['red'] > 242 && $c['green'] > 242 && $c['blue'] > 242)) continue;
            if ($x < $x0) $x0 = $x; if ($x > $x1) $x1 = $x; if ($y < $y0) $y0 = $y; if ($y > $y1) $y1 = $y;
        }
        $cw = $x1 - $x0 + 1; $ch = $y1 - $y0 + 1;
        if ($x1 >= 0 && ($cw < $w * 0.92 || $ch < $h * 0.92)) {
            $pad = (int)round(max($cw, $ch) * 0.04);
            $x0 = max(0, $x0 - $pad); $y0 = max(0, $y0 - $pad); $cw = min($w - $x0, $cw + 2 * $pad); $ch = min($h - $y0, $ch + 2 * $pad);
            $crop = imagecreatetruecolor($cw, $ch);
            imagealphablending($crop, false); imagesavealpha($crop, true);
            imagecopy($crop, $im, 0, 0, $x0, $y0, $cw, $ch);
            ob_start(); imagepng($crop); $out = 'data:image/png;base64,' . base64_encode((string)ob_get_clean());
        }
    }
    @mkdir(dirname($file), 0775, true);
    @file_put_contents($file, $out);
    return $out;
}

/* Elegant brand header logo for the checkout - larger, aspect-preserving, nicely framed. */
function co_logo_banner(array $company): string {
    $logo = trim((string)($company['logo'] ?? ''));
    if (strpos($logo, 'data:image') === 0) {
        $logo = co_logo_src($company);
        return '<span class="inline-flex items-center justify-center h-20 sm:h-28 rounded-2xl bg-white border border-slate-100 px-4 sm:px-6 shadow-sm shrink-0" data-testid="checkout-company-logo">'
             . '<img src="'.h($logo).'" alt="'.h($company['name']).'" class="h-16 sm:h-24 w-auto max-w-[200px] sm:max-w-[380px] object-contain"></span>';
    }
    return '<span class="h-20 w-20 sm:h-28 sm:w-28 rounded-2xl bg-brand-50 text-brand-600 grid place-items-center font-extrabold text-3xl sm:text-4xl shadow-sm shrink-0" data-testid="checkout-company-logo">'.h(strtoupper(substr($company['name'],0,1))).'</span>';
}

function public_summary(array $company, array $link, bool $isOpen = false, float $amount = 0): void {
    $cur = $link['currency'];
    if (!$isOpen) $amount = (float)$link['amount'];
    $disp = money($amount, $cur);
    echo '<div class="lg:col-span-1 space-y-4">';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5">';
    echo '<div class="flex justify-center mb-2"><span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-700"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Secure Checkout</span></div>';
    echo '<div class="text-center">';
    echo co_avatar($company, 'h-20 w-20');
    echo '<p class="mt-2 font-bold text-slate-800">'.h(strtoupper($company['name'])).'</p>';
    echo '<p class="text-xs text-slate-400">Pay '.h($company['name']).'</p>';
    echo '<p class="mt-2 text-3xl font-extrabold text-slate-800"><span id="pl-total">'.$disp.'</span></p>';
    if ($isOpen) echo '<p class="text-[11px] text-indigo-700 font-medium mt-0.5">You choose the amount</p>';
    echo '</div>';
    echo '<div class="mt-4 border-t border-slate-100 pt-4 space-y-2 text-sm">';
    echo '<div class="flex justify-between gap-3"><span class="text-slate-600">'.h($link['title']).(trim((string)($link['description'] ?? '')) !== '' ? '<span class="block text-[11px] text-slate-400 mt-0.5" data-testid="checkout-link-description">'.nl2br(h((string)$link['description'])).'</span>' : '').'</span><span class="font-semibold pl-amt">'.$disp.'</span></div>';
    echo '<div class="flex justify-between text-slate-500"><span>Subtotal</span><span class="pl-amt">'.$disp.'</span></div>';
    echo '</div>';
    echo '<div class="mt-3 rounded-xl bg-brand-50 px-4 py-3 flex justify-between items-center"><span class="font-bold text-slate-700">Total</span><span class="text-xl font-extrabold text-brand-600 pl-amt">'.$disp.'</span></div>';
    echo '</div>';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 text-sm text-slate-500"><p class="font-semibold text-slate-700 mb-1">&#128222; Need Assistance?</p><p class="text-xs">We&#39;re here to help - contact support if you have any questions about your payment.</p></div>';
    echo '</div>';
}

/* ---------------- Card charge (Authorize.Net / NMI) ---------------- */
function public_charge(array $company, array $link): void {
    // The signed checkout token proves the form came from our checkout page; the session CSRF
    // token is only a fallback, so an expired session can never block the payment.
    if (!checkout_sig_valid($link)) csrf_check();
    $cid = (int)$company['id'];
    $old = array_map('strval', $_POST);

    $rz = link_resolve($company, $link);
    if (!$rz['card_on']) {
        if ($rz['paypal_on']) { public_checkout($company, $link, $old, 'This payment link is set up for PayPal. Please use the PayPal button.'); return; }
        public_checkout($company, $link, $old, 'Card payments are not available for this link. Please contact the merchant.'); return;
    }
    $gateway = $rz['provider'];
    if ($gateway === 'stripe') { public_checkout($company, $link, $old, 'Please complete the payment using the secure card fields.'); return; }

    $email = trim((string)($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { public_checkout($company,$link,$old,'Please enter a valid email address.'); return; }

    $miss = checkout_missing_field($_POST);
    if ($miss !== '') { public_checkout($company,$link,$old,'Please fill in your '.$miss.' to continue.'); return; }

    $card = [
        'number' => (string)($_POST['card_number'] ?? ''),
        'expiry' => (string)($_POST['card_exp'] ?? ''),
        'cvv'    => (string)($_POST['card_cvv'] ?? ''),
    ];
    $digits = preg_replace('/\D+/', '', $card['number']);
    if (strlen($digits) < 12 || strlen(preg_replace('/\D+/','',$card['cvv'])) < 3 || trim($card['expiry'])==='') {
        public_checkout($company,$link,$old,'Please check your card number, expiry and CVV.'); return;
    }
    $expParts = card_expiry_parts($card['expiry']);
    if ($expParts === null) { public_checkout($company,$link,$old,'Please enter a valid card expiry date (MM / YY).'); return; }
    if ((int)$expParts[1] * 100 + (int)$expParts[0] < (int)gmdate('Y', time() - 14 * 3600) * 100 + (int)gmdate('n', time() - 14 * 3600)) { public_checkout($company,$link,$old,'This card has expired - please use a different card.'); return; }

    $billing = [
        'first_name'=>(string)($_POST['first_name']??''), 'last_name'=>(string)($_POST['last_name']??''),
        'address1'=>(string)($_POST['address1']??''), 'address2'=>(string)($_POST['address2']??''),
        'city'=>(string)($_POST['city']??''),
        'state'=>(string)($_POST['state']??''), 'zip'=>(string)($_POST['zip']??''),
        'country'=>(string)($_POST['country']??'US'), 'email'=>$email, 'phone'=>(string)($_POST['phone']??''),
        'age'=>(string)($_POST['age']??''), 'ip'=>client_ip(),
    ];

    $uid = bin2hex(random_bytes(8));
    $isOpen = (int)($link['open_amount'] ?? 0) === 1;
    $amount = $isOpen ? round((float)($_POST['amount'] ?? 0), 2) : (float)$link['amount'];
    $cur = $link['currency'];
    if ($isOpen && $amount < 0.5) { public_checkout($company,$link,$old,'Please enter an amount of at least '.money(0.5,$cur).'.'); return; }

    // Server-side double-charge guard: the checkout page carries a one-time nonce.
    // The first VALID submit atomically claims it; any duplicate (double-click, refresh,
    // second tab, network retry) is caught here and NEVER charges the card again.
    // Claimed only after validation, so a corrected re-submit is never mistaken for a duplicate.
    // If the earlier attempt with this same form was DECLINED (customer pressed Back, fixed the
    // card details and paid again), it is a genuine new attempt and goes through.
    $nonce = trim((string)($_POST['pay_nonce'] ?? ''));
    if ($nonce !== '' && !webhook_claim($cid, 'charge', $nonce)) {
        $ex = db()->prepare('SELECT uid, status FROM orders WHERE company_id=? AND pay_nonce=? ORDER BY id DESC');
        $ex->execute([$cid, $nonce]);
        $exRows = $ex->fetchAll();
        $exRow = $exRows[0] ?? [];
        if ($exRow && (string)$exRow['status'] !== 'failed') { redirect('/'.$company['slug'].'/'.$link['token'].'/success?order='.$exRow['uid']); return; }
        // One retry per decline: the claim key counts the attempts, so a double-click on the
        // retried form can still only charge once.
        if (!$exRow || !webhook_claim($cid, 'charge', $nonce.'#'.count($exRows))) { public_checkout($company,$link,$old,'Your payment is already being processed - please wait a moment and do not submit again.'); return; }
    }
    // Back after paying reloads the checkout with a NEW nonce and the browser refills the card:
    // a sale this buyer just made on this link is never charged again unless they ask for it.
    // The buyer lock makes check + charge one step for concurrent submits (two tabs).
    if (buyer_lock($cid, $link, $email, $amount) === null) { public_checkout($company,$link,$old,'Your payment is already being processed - please wait a moment and do not submit again.'); return; }
    if (($dup = recent_duplicate_sale($company, $link, $email, $amount)) && $dup['uid'] !== (string)($_POST['repeat_ok'] ?? '')) { redirect(dup_success_url($company, $link, $dup)); return; }
    order_insert($uid, $cid, (int)$link['id'], $gateway, $amount, $cur, 'pending', null, $email, trim($billing['first_name'].' '.$billing['last_name']), null, null);
    if ($nonce !== '') db()->prepare('UPDATE orders SET pay_nonce=? WHERE uid=?')->execute([$nonce, $uid]);
    order_set_billing($uid, $billing['phone'], json_encode($billing));
    db()->prepare('UPDATE orders SET card_first6=?, card_last4=?, card_exp=?, card_brand=?, retry_group=NULL WHERE uid=?')
        ->execute([substr($digits, 0, 6), substr($digits, -4), authnet_expiry($card['expiry']), card_brand_from_number($digits), $uid]);

    $order = ['uid'=>$uid, 'amount'=>$amount, 'currency'=>$cur, 'customer_email'=>$email, 'description'=>link_gateway_description($company, $link), 'gw_account_id'=>(int)$rz['account']];
    $res = null;
    try {
        switch ($gateway) {
            case 'nmi':        $res = nmi_charge($cid, $order, $card, $billing); break;
            case 'quickbooks': $res = qb_charge($cid, $order, $card, $billing); break;
            case 'custom':     $res = custom_charge($cid, $order, $card, $billing); break;
            default:           $res = authnet_charge($cid, $order, $card, $billing); break;
        }
    } catch (Throwable $e) {
        error_log('[farepay charge] '.$e->getMessage());
        // The request may have reached NMI even though the reply never arrived:
        // confirm with NMI before telling the buyer it was declined.
        if ($gateway === 'nmi') {
            try { $res = nmi_lookup_sale($cid, $uid); } catch (Throwable $e2) { error_log('[farepay nmi-lookup] '.$e2->getMessage()); }
        }
        if ($res === null) {
            // Ambiguous: the network failed but the gateway MAY have captured the
            // charge. Never call this a decline (could be a false decline) and never
            // let the buyer retry blindly (could double-charge). Mark pending and
            // alert the merchant to verify in the gateway dashboard.
            $note = 'Network/timeout during charge - VERIFY in the '.strtoupper($gateway).' dashboard before refunding or asking the customer to retry: '.$e->getMessage();
            order_update($uid, 'pending', null, $note, null);
            notify_payment_failed($company, $uid, $note, true);
            redirect('/'.$company['slug'].'/'.$link['token'].'/success?order='.$uid); return;
        }
    }

    if (!empty($res['approved'])) {
        order_update($uid, 'paid', $res['transaction_id'] ?? null, null, json_encode($res['raw'] ?? []));
        capture_order_context($uid);
        fulfil_paid_order_soon($cid, $uid);
        redirect('/'.$company['slug'].'/'.$link['token'].'/success?order='.$uid);
    } elseif (($res['status'] ?? '') === 'held') {
        // Authorize.Net fraud filter HELD the transaction (approved but awaiting the merchant's
        // review). Not a decline: keep it pending with the transaction id; the fraud.approved /
        // fraud.declined webhook (or a manual status change) finishes it.
        $note = 'Held for review by Authorize.Net fraud filters (AFDS). Approve or decline it in the Authorize.Net portal - ' . brand_name() . ' updates automatically via webhook. '.($res['message'] ?? '');
        order_update($uid, 'pending', $res['transaction_id'] ?? null, $note, json_encode($res['raw'] ?? []));
        capture_order_context($uid);
        notify_payment_failed($company, $uid, $note, true);
        redirect('/'.$company['slug'].'/'.$link['token'].'/success?order='.$uid);
    } else {
        try {
            $why = decline_explain($gateway, is_array($res['raw'] ?? null) ? $res['raw'] : [], (string)($res['message'] ?? 'Declined'), ['status' => 'failed', 'company_id' => $cid, 'amount' => $amount, 'currency' => $cur, 'gateway' => $gateway])['customer_why'];
        } catch (Throwable $e) { error_log('[farepay decline-explain] '.$e->getMessage()); $why = 'Your bank declined this payment.'; }
        order_update($uid, 'failed', $res['transaction_id'] ?? null, $why, json_encode($res['raw'] ?? []));
        notify_payment_failed($company, $uid, decline_short(['gateway' => $gateway, 'status' => 'failed', 'raw' => json_encode($res['raw'] ?? []), 'error_message' => (string)($res['message'] ?? '')]) ?: $why);
        notify_customer_declined($company, $uid, $why, base_url().'/'.$company['slug'].'/'.$link['token']);
        redirect('/'.$company['slug'].'/'.$link['token'].'/success?order='.$uid);
    }
}

/* A payment this buyer (same e-mail) made on this link for the same amount in the last 30 min that
 * is paid, or may still be taking the money (in flight, held, on hold, being confirmed). */
function recent_duplicate_sale(array $company, array $link, string $email, float $amount): ?array {
    if ($email === '') return null;
    $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND link_id=? AND lower(customer_email)=lower(?) AND abs(amount-?)<0.005 AND created_at>=?
        AND (status='paid'
          OR (status='pending' AND (error_message LIKE 'On hold%' OR error_message LIKE 'Held for review%' OR error_message LIKE 'Network/timeout%' OR error_message LIKE 'Stripe is processing%'))
          OR (status='pending' AND gateway NOT IN ('paypal','stripe') AND created_at>=?))
        ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$company['id'], (int)$link['id'], trim($email), $amount, gmdate('c', time() - 1800), gmdate('c', time() - 120)]);
    return $st->fetch() ?: null;
}
/* One payment at a time per buyer + link + amount: a second submit (another tab, Back while the
 * first is still charging) waits for the first to finish, so the duplicate check then sees it.
 * Released when the request ends; a lock left by a crashed request expires after 2 minutes. */
function buyer_lock(int $cid, array $link, string $email, float $amount, int $waitSec = 25): ?string {
    if (trim($email) === '') return null;
    $key = 'buyer:' . (int)$link['id'] . ':' . substr(hash('sha256', strtolower(trim($email))), 0, 24) . ':' . (int)round($amount * 100);
    $until = microtime(true) + $waitSec;
    do {
        db()->prepare("DELETE FROM webhook_events WHERE company_id=? AND gateway='buyerlock' AND event_id=? AND received_at<?")->execute([$cid, $key, gmdate('c', time() - 120)]);
        if (webhook_claim($cid, 'buyerlock', $key)) {
            register_shutdown_function(function () use ($cid, $key) { webhook_release($cid, 'buyerlock', $key); });
            return $key;
        }
        usleep(300000);
    } while (microtime(true) < $until);
    return null;
}
function dup_success_url(array $company, array $link, array $order): string {
    return '/'.$company['slug'].'/'.$link['token'].'/success?order='.$order['uid'].'&dup=1';
}

/* Back after a completed payment (the success page remembers it for this tab): empty the card
 * fields the browser refilled and point the buyer to their receipt. */
function checkout_back_after_paid_js(string $token, string $againUid = ''): string {
    return '<div id="pl-dup-note" class="hidden mb-5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm px-4 py-3 font-medium" data-testid="already-paid-note"></div>'
        . '<script>window.addEventListener("pageshow",function(ev){try{var k="pl_paid_'.h($token).'",u=sessionStorage.getItem(k);if(!u||u==='.json_encode($againUid).')return;'
        . 'var nav=(performance.getEntriesByType&&performance.getEntriesByType("navigation")[0])||{};if(!(ev.persisted||nav.type==="back_forward"))return;'
        . '["card_number","card_exp","card_cvv"].forEach(function(n){var e=document.querySelector("[name="+n+"]");if(e)e.value="";});'
        . 'var b=document.getElementById("pl-dup-note");if(b){b.innerHTML="&#10003; You already completed this payment. Paying the same amount again here will not charge you twice. <a class=\"underline font-semibold\" href=\""+location.pathname+"/success?order="+encodeURIComponent(u)+"\">View your receipt</a>";b.classList.remove("hidden");}var rn=document.querySelector("[data-testid=repeat-payment-note]");if(rn)rn.style.display="none";}catch(e){}});</script>';
}

/* ---------------- Stripe (Elements + PaymentIntents) ---------------- */
/* Step 1: validate the checkout, create a pending order + PaymentIntent, and
 * return the client secret so the browser can mount Stripe Elements. Amount is
 * always computed server-side; the browser never sets it. */
function public_stripe_intent(array $company, array $link): void {
    $cid = (int)$company['id'];
    $rz = link_resolve($company, $link);
    if ($rz['provider'] !== 'stripe' || !$rz['card_on']) json_out(['ok'=>false,'error'=>'Stripe is not available for this link.'], 400);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    $email = trim((string)($body['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['ok'=>false,'error'=>'Please enter a valid email address.'], 400);
    $miss = checkout_missing_field($body);
    if ($miss !== '') json_out(['ok'=>false,'error'=>'Please fill in your '.$miss.' to continue.'], 400);

    $isOpen = (int)($link['open_amount'] ?? 0) === 1;
    $cur = $link['currency'];
    $amount = $isOpen ? round((float)($body['amount'] ?? 0), 2) : (float)$link['amount'];
    if ($isOpen && $amount < 0.5) json_out(['ok'=>false,'error'=>'Please enter an amount of at least '.money(0.5,$cur).'.'], 400);

    $billing = [
        'first_name'=>(string)($body['first_name']??''), 'last_name'=>(string)($body['last_name']??''),
        'address1'=>(string)($body['address1']??''), 'address2'=>(string)($body['address2']??''),
        'city'=>(string)($body['city']??''), 'state'=>(string)($body['state']??''),
        'zip'=>(string)($body['zip']??''), 'country'=>(string)($body['country']??'US'),
        'email'=>$email, 'phone'=>(string)($body['phone']??''),
    ];
    $name = trim($billing['first_name'].' '.$billing['last_name']);
    if (buyer_lock($cid, $link, $email, $amount) === null) json_out(['ok'=>false,'error'=>'Your payment is already being processed - please wait a moment and do not pay again.'], 409);
    if (($dup = recent_duplicate_sale($company, $link, $email, $amount)) && $dup['uid'] !== (string)($body['repeat_ok'] ?? '')) {
        json_out(['ok'=>false, 'error'=>'This payment was already completed - you were not charged again.', 'redirect'=>dup_success_url($company, $link, $dup)], 409);
    }

    // Reuse an existing pending Stripe order for this exact request within a short
    // window so a page refresh does not create a second PaymentIntent/charge.
    $prev = db()->prepare('SELECT * FROM orders WHERE company_id=? AND link_id=? AND gateway="stripe" AND status="pending"
        AND lower(customer_email)=lower(?) AND abs(amount-?)<0.005 AND txn_id IS NOT NULL AND created_at>=? ORDER BY id DESC LIMIT 1');
    $prev->execute([$cid, (int)$link['id'], $email, $amount, gmdate('c', time() - 3600)]);
    $existing = $prev->fetch();
    if ($existing) {
        $r = stripe_retrieve_intent($cid, (string)$existing['txn_id']);
        if (!empty($r['ok']) && in_array(($r['pi']['status'] ?? ''), ['requires_payment_method','requires_confirmation','requires_action'], true)) {
            json_out(['ok'=>true, 'uid'=>$existing['uid'], 'client_secret'=>$r['pi']['client_secret'] ?? '', 'publishable_key'=>stripe_publishable($cid)]);
        }
    }

    $uid = bin2hex(random_bytes(8));
    order_insert($uid, $cid, (int)$link['id'], 'stripe', $amount, $cur, 'pending', null, $email, ($name !== '' ? $name : null), null, null);
    order_set_billing($uid, $billing['phone'], json_encode($billing));
    $items = order_line_items($company, $link, $amount);
    db()->prepare('UPDATE orders SET items_json=? WHERE uid=?')->execute([json_encode($items), $uid]);

    $order = ['uid'=>$uid, 'amount'=>$amount, 'currency'=>$cur, 'customer_email'=>$email, 'description'=>niche_is_booking(company_niche($company)) ? link_gateway_description($company, $link) : '', 'gw_account_id'=>(int)$rz['account']];
    $intent = stripe_create_intent($cid, $order);
    if (empty($intent['ok'])) {
        order_update($uid, 'failed', null, $intent['message'] ?? 'Could not start Stripe payment', null);
        error_log('[farepay stripe-intent] ' . ($intent['message'] ?? ''));
        json_out(['ok'=>false,'error'=>'We could not start the card payment. Please try again in a moment.'], 502);
    }
    db()->prepare('UPDATE orders SET txn_id=? WHERE uid=?')->execute([$intent['id'], $uid]);
    json_out(['ok'=>true, 'uid'=>$uid, 'client_secret'=>$intent['client_secret'], 'publishable_key'=>stripe_publishable($cid)]);
}

/* Step 2 (optional AJAX): the browser asks us to confirm the final status after
 * confirmPayment resolves. Authoritative check happens against Stripe. */
function public_stripe_status(array $company, array $link): void {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $uid = (string)($body['order'] ?? '');
    $stmt = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=? AND gateway="stripe"');
    $stmt->execute([$uid, (int)$company['id']]);
    $order = $stmt->fetch();
    if (!$order) json_out(['ok'=>false,'error'=>'Order not found'], 404);
    $status = stripe_reconcile_order($company, $order);
    json_out(['ok'=>true, 'status'=>$status, 'redirect'=>'/'.$company['slug'].'/'.$link['token'].'/success?order='.$uid]);
}

/* Retrieve the PaymentIntent from Stripe and align our order. Returns
 * paid | pending | failed | unknown. Never throws, never trusts the browser. */
function stripe_reconcile_order(array $company, array $order): string {
    $cid = (int)$company['id'];
    gw_account_from_order($order);
    $uid = (string)$order['uid'];
    $pi = (string)($order['txn_id'] ?? '');
    if ($pi === '') return 'unknown';
    if (($order['status'] ?? '') === 'paid') return 'paid';
    $r = stripe_retrieve_intent($cid, $pi);
    if (empty($r['ok'])) return 'unknown';
    $st = (string)($r['pi']['status'] ?? '');
    if ($st === 'succeeded') {
        stripe_confirm_paid($company, $order, $r['pi']);
        return 'paid';
    }
    if (in_array($st, ['processing'], true)) {
        if (($order['status'] ?? '') !== 'pending') order_update($uid, 'pending', null, 'Stripe is processing this payment', json_encode($r['pi']));
        return 'pending';
    }
    if (in_array($st, ['canceled'], true) || (($r['pi']['last_payment_error'] ?? null) && $st === 'requires_payment_method')) {
        if (($order['status'] ?? '') !== 'failed') {
            $reason = decline_explain('stripe', $r['pi'], (string)($r['pi']['last_payment_error']['message'] ?? ''), ['status' => 'failed'] + $order)['customer_why'];
            order_update($uid, 'failed', null, $reason, json_encode($r['pi']));
            $lk = db()->prepare('SELECT token FROM payment_links WHERE id=?'); $lk->execute([(int)$order['link_id']]);
            notify_customer_declined($company, $uid, $reason, base_url().'/'.$company['slug'].'/'.(string)$lk->fetchColumn());
        }
        return 'failed';
    }
    return 'pending';
}

function stripe_confirm_paid(array $company, array $order, array $pi): void {
    $cid = (int)$company['id'];
    gw_account_from_order($order);
    $uid = (string)$order['uid'];
    // Fetch the expanded intent (charge + balance transaction) so the receipt shows card brand/last4
    // and the order records Stripe's fee / net.
    if ((!is_array($pi['latest_charge'] ?? null) || !is_array($pi['latest_charge']['balance_transaction'] ?? null)) && !empty($pi['id'])) {
        $r = stripe_retrieve_intent($cid, (string)$pi['id']);
        if (!empty($r['ok'])) $pi = $r['pi'];
    }
    $charge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge']['id'] : ($pi['latest_charge'] ?? $pi['id']);
    order_update($uid, 'paid', (string)$charge, null, json_encode($pi));
    $cd = stripe_card_details($pi);
    if ($cd['last4'] !== '') {
        db()->prepare('UPDATE orders SET card_last4=?, card_brand=?, card_exp=?, retry_group=NULL WHERE uid=?')
            ->execute([$cd['last4'], $cd['brand'], $cd['exp'], $uid]);
    }
    capture_order_context($uid);
    fulfil_paid_order_soon($cid, $uid);
}

/* ---------------- PayPal ---------------- */
function public_stripe_js(string $slug, string $token): string {
    $base = '/'.$slug.'/'.$token;
    return '<script src="https://js.stripe.com/v3/" async></script>
    <script>
    (function(){
      var stripe=null, elements=null, ready=false, initAmount=null, uid=null, busy=false;
      var SIGH={"Content-Type":"application/json","X-Pay-Sig":(window.PL_PAY_SIG||"")};
      var payBtn=document.getElementById("stripePayBtn");
      var isOpen=!!document.getElementById("openAmountInput");
      function amt(){ var a=document.querySelector("[name=amount]"); return a?parseFloat(a.value||"0"):null; }
      function collect(){ var f={},names=["email","first_name","last_name","phone","address1","address2","country","city","state","zip","amount","repeat_ok"];
        names.forEach(function(n){var el=document.querySelector("[name="+n+"]"); if(el) f[n]=el.value;}); return f; }
      function err(m){ if(window.plShowError) window.plShowError(m); }
      function setBusy(on,label){ busy=on; if(payBtn){ payBtn.disabled=on; if(label) payBtn.innerHTML=label; } }
      function formValid(){ var pf=document.getElementById("payForm"); if(pf && !pf.reportValidity()) return false;
        if(isOpen && !(amt()>=0.5)){ err("Please enter an amount of at least $0.50."); return false; } return true; }
      async function initStripe(){
        if(!formValid()) return false;
        setBusy(true, "Preparing secure payment\u2026");
        try{
          if(typeof Stripe==="undefined"){ err("The secure card form is still loading - please try again in a moment."); setBusy(false,payLabel()); return false; }
          var r=await fetch("'.$base.'/stripe/intent",{method:"POST",headers:SIGH,body:JSON.stringify(collect())});
          var d=await r.json();
          if(d.redirect){ setBusy(true, "Already paid &mdash; opening your receipt\u2026"); window.location=d.redirect; return false; }
          if(!d.ok){ err(d.error||"Could not start the payment. Please try again."); setBusy(false,payLabel()); return false; }
          uid=d.uid; initAmount=amt();
          stripe=Stripe(d.publishable_key);
          elements=stripe.elements({clientSecret:d.client_secret, appearance:{theme:"stripe"}});
          var el=document.getElementById("stripe-payment-element"); if(el) el.innerHTML="";
          var pe=elements.create("payment"); pe.mount("#stripe-payment-element");
          ready=true; setBusy(false,payLabel());
          return true;
        }catch(e){ err("Could not start the payment. Please try again."); setBusy(false,payLabel()); return false; }
      }
      function payLabel(){ var s=document.getElementById("payBtnAmt"); return "\uD83D\uDD12 Pay Securely - <span id=\"payBtnAmt\">"+(s?s.textContent:"")+"</span>"; }
      async function confirmPay(){
        setBusy(true, "Charging your card securely\u2026");
        try{
          if(window.plProcMark) window.plProcMark();
          var result=await stripe.confirmPayment({elements:elements,confirmParams:{return_url:location.origin+"'.$base.'/success?order="+encodeURIComponent(uid)},redirect:"if_required"});
          if(result.error){ if(window.plProcTake) window.plProcTake(); var em=result.error.message||"Card was not accepted. Nothing was charged - please check your details and try again.";
            if(result.error.type==="card_error" && window.plBusyOutcome){ window.plBusyOutcome("fail", function(){ if(window.plBusy) window.plBusy(false); err(em); setBusy(false,payLabel()); }); return; }
            err(em); setBusy(false,payLabel()); return; }
          // No redirect needed (non-3DS). Ask the server to confirm against Stripe.
          var sr=await fetch("'.$base.'/stripe/status",{method:"POST",headers:SIGH,body:JSON.stringify({order:uid})});
          var sd=await sr.json();
          window.location = sd.redirect || ("'.$base.'/success?order="+encodeURIComponent(uid));
        }catch(e){ err("We could not confirm your payment. Please wait a moment and refresh before trying again - do not pay twice."); setBusy(false,payLabel()); }
      }
      if(payBtn){
        payBtn.addEventListener("click", async function(){
          if(busy) return;
          if(window.plClearError) window.plClearError();
          if(!ready || (isOpen && amt()!==initAmount)){
            var ok=await initStripe();
            if(ok) err("Enter your card details above, then press Pay to complete.");
            return;
          }
          confirmPay();
        });
      }
      // Fixed-amount links: show the card field immediately for a one-click pay.
      if(!isOpen){ document.addEventListener("DOMContentLoaded", function(){ /* lazy: init on first interaction to keep amount stable */ }); }
    })();
    </script>';
}

function public_paypal_js(string $slug, string $token, bool $express, bool $cardFields, string $sdkUrl, bool $cardOnly = false, string $cfSdkUrl = '', string $cur = 'USD'): string {
    $base = '/'.$slug.'/'.$token;
    $validate = $express
        ? 'if (window.plClearError) window.plClearError();'
        : 'if (window.plClearError) window.plClearError();
          if (window.plCheckoutValid && !window.plCheckoutValid()) { if(window.plShowError) window.plShowError("Please fill in all required fields before paying."); var ve=new Error("Please complete all required fields."); ve.plShown=true; window.plErrAt=Date.now(); return Promise.reject(ve); }';
    $collect = $express
        ? 'function plCollect(){ var a=document.querySelector("[name=amount]"); return a?{amount:a.value}:{}; }'
        : 'function plCollect(){
      var f={}, names=["email","first_name","last_name","phone","address1","address2","country","city","state","zip","age","amount","repeat_ok"];
      names.forEach(function(n){var el=document.querySelector("[name="+n+"]"); if(el) f[n]=el.value;});
      return f;
    }';
    $cf = $cardFields ? public_paypal_cardfields_js($base, $cardOnly, $cur) : '';
    // The overlay + window.plBusy / plBusyOutcome come from pay_anim_overlay() (lib/payanim.php).
    return '<script>
    window.plBusy=window.plBusy||function(){};
    window.plBusyOutcome=window.plBusyOutcome||function(k,cb){ cb(); };
    '.$collect.'
    function plPPCreateOrder(){
      '.$validate.'
      return fetch("'.$base.'/paypal/create",{method:"POST",headers:{"Content-Type":"application/json","X-Pay-Sig":(window.PL_PAY_SIG||"")},body:JSON.stringify(plCollect())})
        .then(function(r){return r.json();}).then(function(d){
          if(d.redirect){ /* an earlier attempt already went through - never charge twice */
            plBusy(true, "This payment was already completed. Taking you to your confirmation &mdash; <b>no additional charge was made</b>.");
            window.location = d.redirect; var e0=new Error(d.error||"already paid"); e0.plShown=true; window.plErrAt=Date.now(); throw e0; }
          if(!d.id){ var m0=d.error||"We could not start the payment. Please try again."; if(window.plShowError) window.plShowError(m0); var e1=new Error(m0); e1.plShown=true; window.plErrAt=Date.now(); throw e1; }
          return d.id; });
    }
    function plPPOnApprove(data){
      plBusy(true);
      var url="'.$base.'/paypal/capture", body=JSON.stringify({orderID:data.orderID, src:(data&&data.plSrc)||""});
      // The server confirms idempotently, so a dropped connection is retried instead of
      // leaving the buyer without a result (or tempting them to pay twice).
      function attempt(n){
        return fetch(url,{method:"POST",headers:{"Content-Type":"application/json","X-Pay-Sig":(window.PL_PAY_SIG||"")},body:body}).then(function(r){return r.json();})
          .catch(function(e){ if(n>0){ return new Promise(function(res){ setTimeout(res,1500); }).then(function(){ return attempt(n-1); }); } throw e; });
      }
      return attempt(2).then(function(d){ if(d.ok){ plBusy(true, "Payment confirmed. Loading your receipt&hellip;"); var okTo = d.redirect || ("'.$base.'/success?order="+encodeURIComponent(d.order)); window.plBusyOutcome("ok", function(){ window.location = okTo; }); }
        else if(d.redirect){ if(d.error==="Payment pending"){ plBusy(true, "Your payment is being reviewed&hellip;"); window.location = d.redirect; } else { plBusy(true, "Your payment was not approved. Showing the details&hellip;"); var noTo = d.redirect; window.plBusyOutcome("fail", function(){ window.location = noTo; }); } } else { plBusy(false); var m1=d.error||"Payment could not be completed. Please try again."; if(window.plShowError) window.plShowError(m1); var e1=new Error(m1); e1.plShown=true; window.plErrAt=Date.now(); throw e1; } },
        function(e){ plBusy(false); var m="We could not reach the server to confirm your payment. Please wait a moment and refresh this page before trying again \u2014 do not pay twice."; if(window.plShowError) window.plShowError(m); var e2=new Error(m); e2.plShown=true; window.plErrAt=Date.now(); throw e2; });
    }
    // Two small PayPal SDKs load asynchronously (buttons as "paypal", card fields as "paypalCF") so the
    // page never waits on paypal.com and each part renders the moment its own script arrives.
    window.plPPFail=function(){ if((window.paypal && paypal.Buttons) || (window.plCfOk===true)) return; var c=document.getElementById("paypal-button-container"); if(c && !document.getElementById("pl-pp-loaderr")) c.insertAdjacentHTML("afterbegin","<div id=\"pl-pp-loaderr\" data-testid=\"paypal-load-error\" class=\"rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-sm px-4 py-3\">The secure PayPal checkout is taking longer than usual to load. Please check your internet connection and <a href=\"\" class=\"underline font-semibold\">refresh this page</a>.</div>"); };
    window.plPPInit=function(){
    var le=document.getElementById("pl-pp-loaderr"); if(le) le.remove();
    window.plPPButtons=function(opts){
      return paypal.Buttons(Object.assign({
        createOrder: plPPCreateOrder,
        onApprove: plPPOnApprove,
        onCancel: function(){ plBusy(false); if(window.plShowError) window.plShowError("Your payment was NOT completed and nothing was charged. To pay, click the button again and approve the payment in the window \u2014 if your bank asks you to verify, complete that step to finish."); },
        onError: function(err){ console.error(err); plBusy(false); if((err && err.plShown) || (window.plErrAt && Date.now()-window.plErrAt<8000)) return; if(window.plShowError) window.plShowError("The payment could not be completed and nothing was charged. Please check your details and try again."); }
      }, opts));
    };
    if (window.paypal && paypal.Buttons && '.($cardOnly ? 'false' : 'true').') {
      paypal.Buttons({
        style:{layout:"vertical",color:"gold",shape:"rect",label:"paypal"},
        createOrder: plPPCreateOrder,
        onApprove: plPPOnApprove,
        onCancel: function(){ plBusy(false); if(window.plShowError) window.plShowError("Your payment was NOT completed and nothing was charged. To pay, click PayPal again and approve the payment in the window \u2014 if your bank asks you to verify, complete that step to finish."); },
        onError: function(err){ console.error(err); plBusy(false); if((err && err.plShown) || (window.plErrAt && Date.now()-window.plErrAt<8000)) return; if(window.plShowError) window.plShowError("The payment could not be completed and nothing was charged. Please check your details and try again."); }
      }).render("#paypal-button-container");
    }
    if (window.plCfOk===false && window.plCfFallback) window.plCfFallback();
    if (window.plWallet) window.plWallet();
    };
    '.($cardFields ? public_paypal_cf_fallback_js($cardOnly).'
    window.plCFInit=function(){ '.$cf.' };
    window.plCFFail=function(){ window.plCfFallback(); };' : '').'
    '.($cardOnly ? public_paypal_wallet_js() : '').'
    setTimeout(function(){ if(!(window.paypal && paypal.Buttons)) window.plPPFail(); }, 20000);
    </script>
    '.($cardFields && $cfSdkUrl !== '' ? '<script src="'.h($cfSdkUrl).'" data-namespace="paypalCF" data-sdk-integration-source="button-factory" async onload="window.plCFInit()" onerror="window.plCFFail()"></script>' : '').'
    <script src="'.h($sdkUrl).'" data-sdk-integration-source="button-factory" async onload="window.plPPInit()" onerror="window.plPPFail()"></script>';
}

/* "Pay with PayPal or Pay Later instead" box on card-only links: hides the card fields and shows every
 * PayPal funding option the buyer is eligible for (PayPal, Pay Later, Venmo, ...) except the card button. */
function public_paypal_wallet_js(): string {
    return 'window.plWallet=function(){
      var cb=document.getElementById("plUsePayPal"), on=!!(cb&&cb.checked);
      if(window.plWalletOn!==on){ if(window.plWalletOn!==undefined && window.plClearError) window.plClearError(); window.plWalletOn=on; }
      var cf=document.getElementById("pp-cf"), fb=document.getElementById("paypal-button-container"), wl=document.getElementById("pp-wallet");
      document.querySelectorAll("[data-pl-card-tile]").forEach(function(e){ e.style.display=on?"none":""; });
      document.querySelectorAll("[data-pl-pp-tile]").forEach(function(e){ e.style.display=on?"":"none"; });
      if(cf) cf.style.display = on ? "none" : (window.plCfOk===false ? "none" : "");
      if(fb) fb.style.display = on ? "none" : "";
      if(wl) wl.style.display = on ? "" : "none";
      if(!on || window.plWalletDone || !wl || !(window.paypal && paypal.Buttons && paypal.FUNDING)) return;
      window.plWalletDone = true;
      var n = 0;
      var F = paypal.FUNDING;
      (paypal.getFundingSources ? paypal.getFundingSources() : [F.PAYPAL, F.PAYLATER, F.VENMO, F.CREDIT]).forEach(function(fs){
        if(!fs || fs===F.CARD) return;
        var b = window.plPPButtons({fundingSource: fs, style:{layout:"vertical", shape:"rect"}});
        if(!b.isEligible()) return;
        var d=document.createElement("div"); d.className="mb-2"; d.setAttribute("data-testid","paypal-wallet-"+fs); wl.appendChild(d); b.render(d); n++;
      });
      var w=wl.querySelector("[data-pl-wallet-wait]"); if(w) w.remove();
      if(!n) wl.insertAdjacentHTML("beforeend","<p class=\"text-xs text-slate-500\" data-testid=\"paypal-wallet-none\">PayPal is not available for this payment right now &mdash; please untick the box and pay by card.</p>");
    };';
}

/* Hosted Card Fields (Advanced Card Payments): renders PayPal-hosted card inputs
 * and submits with the billing address collected in our form, so the buyer never
 * re-types their name/address. Falls back silently when the merchant is not
 * eligible (the PayPal guest-card button remains available). */
function public_paypal_cardfields_js(string $base, bool $cardOnly = false, string $cur = 'USD'): string {
    $iso = json_encode(country_iso_map());
    // Card-only links when card fields are not available on the PayPal account: PayPal's guest card button only.
    $fallback = 'window.plCfFallback(); return;';
    return 'try {
      var PL_ISO = '.$iso.';
      if (window.paypalCF && paypalCF.CardFields) {
        var plcf = paypalCF.CardFields({ createOrder: plPPCreateOrder, onApprove: function(d){ d = d || {}; d.plSrc = "card"; return plPPOnApprove(d); },
          onError: function(err){ console.error(err); plBusy(false); if((err && err.plShown) || (window.plErrAt && Date.now()-window.plErrAt<8000)) return; if(window.plShowError) window.plShowError("Card was not accepted and nothing was charged. Please check your card details and try again."); },
          style: { "input": { "font-size": "15px", "font-family": "inherit", "color": "#0f172a", "border": "none", "outline": "none", "box-shadow": "none", "padding": "0", "height": "30px", "line-height": "30px", "background": "transparent" },
                   ":focus": { "border": "none", "outline": "none", "box-shadow": "none" },
                   ".invalid": { "color": "#e11d48", "border": "none", "box-shadow": "none" },
                   ":focus.invalid": { "border": "none", "outline": "none", "box-shadow": "none" },
                   ".invalid:focus": { "border": "none", "outline": "none", "box-shadow": "none" },
                   ".valid": { "border": "none", "box-shadow": "none" },
                   "::placeholder": { "color": "#94a3b8" } } });
        if (plcf.isEligible()) {
          var wrap = document.getElementById("pp-cf");
          if (wrap) wrap.style.display = "";
          window.plCfOk = true;
          function plCardName(){ function v(n){var e=document.querySelector("[name="+n+"]");return e?String(e.value||"").trim():"";} return (v("first_name")+" "+v("last_name")).trim(); }
          function plFocusFx(id, ph){ var el=document.getElementById(id); return { placeholder: ph, inputEvents: { onFocus:function(){ if(el) el.classList.add("pp-focus"); }, onBlur:function(){ if(el) el.classList.remove("pp-focus"); } } }; }
          function plCvvLabel(isAmex){ var l=document.getElementById("pp-cf-cvv-label"); if(l) l.textContent = isAmex ? "CID (4 digits)" : "CVV / CVC"; }
          function plIsAmexEvt(evt){ try{ var c=(evt&&evt.cards)||[]; return c.length>0 && c.some(function(x){ return (x&&x.type==="american-express") || (x&&x.niceType==="American Express") || (x&&x.code&&x.code.size===4); }); }catch(e){ return false; } }
          var plNumCfg = plFocusFx("pp-cf-number", "1234 5678 9012 3456");
          plNumCfg.inputEvents.onChange = function(evt){ plCvvLabel(plIsAmexEvt(evt));'.(currency_is_usd($cur) ? '' : ' plCurBrandNote(evt);').' };'.(currency_is_usd($cur) ? '' : '
          /* PayPal takes Discover / JCB / Diners / UnionPay cards in USD only: say so early (never blocks the payment). */
          function plCurBrandNote(evt){ var c=((evt&&evt.cards)||[])[0]||{}, t=String(c.type||"").toLowerCase(), n=document.getElementById("pp-cf-brand-note");
            var bad=["discover","jcb","diners-club","unionpay"].indexOf(t)>=0;
            if(!n){ var w=document.getElementById("pp-cf-number"); if(!w||!bad) return; n=document.createElement("p"); n.id="pp-cf-brand-note"; n.setAttribute("data-testid","pp-cf-brand-note"); n.className="mt-2 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs px-3 py-2"; w.parentNode.insertBefore(n, w.nextSibling); }
            n.style.display=bad?"":"none"; if(bad) n.textContent=(c.niceType||"This card")+" cards are usually accepted by PayPal in USD only. If it is not accepted, use a Visa, Mastercard or American Express card, or pay with PayPal."; }').'
          plcf.NumberField(plNumCfg).render("#pp-cf-number");
          plcf.ExpiryField(plFocusFx("pp-cf-exp", "MM / YY")).render("#pp-cf-exp");
          var plCvvR = plcf.CVVField(plFocusFx("pp-cf-cvv", "123")).render("#pp-cf-cvv");
          var plLdDone = function(){ var ld=document.getElementById("pp-cf-loading"); if(ld) ld.remove(); };
          if (plCvvR && plCvvR.then) plCvvR.then(plLdDone, plLdDone); else plLdDone();
          function plCardBilling(){
            function val(n){var e=document.querySelector("[name="+n+"]");return e?String(e.value||"").trim():"";}
            var st=val("state"), US=/^(united states|usa|us)$/i.test(val("country")), M=window.PL_US_NAME2CODE||{}; if(US && M[st]) st=M[st];
            var b={ addressLine1: val("address1"), adminArea1: st, adminArea2: val("city"), postalCode: val("zip") };
            var a2=val("address2"); if(a2) b.addressLine2=a2;
            var iso=PL_ISO[val("country")]; if(iso) b.countryCode=iso;
            return b;
          }
          var btn = document.getElementById("pp-cf-submit");
          if (btn) btn.addEventListener("click", function(){
            if(window.plClearError) window.plClearError();
            if(window.plCheckoutValid && !window.plCheckoutValid()){ if(window.plShowError) window.plShowError("Please fill in your contact and billing details above first."); return; }
            var t=btn.innerHTML; btn.disabled=true; btn.innerHTML="<span class=\"pp-spin\"></span><span>Processing\u2026</span>";
            plcf.submit({ billingAddress: plCardBilling(), cardholderName: plCardName() }).then(function(){ /* onApprove redirects */ })
              .catch(function(err){ console.error(err); plBusy(false); btn.disabled=false; btn.innerHTML=t;
                if((err && err.plShown) || (window.plErrAt && Date.now()-window.plErrAt<8000)) return;
                var msg = "Card was not accepted and nothing was charged. Please check your card details and try again.";
                var s = (err && (err.message||"")).toString().toLowerCase();
                if (s.indexOf("3d") !== -1 || s.indexOf("authenticat") !== -1 || s.indexOf("secure") !== -1 || s.indexOf("cancel") !== -1 || s.indexOf("payer_action") !== -1) {
                  msg = "Your bank needs you to approve this payment. Nothing was charged yet \u2014 please click Pay again and complete your bank\u2019s verification window to finish.";
                }
                if(window.plShowError) window.plShowError(msg);
              });
          });
        } else { '.$fallback.' }
      } else { '.$fallback.' }
    } catch(e){ console.error("CardFields init failed", e); '.$fallback.' }
    if (window.plWallet) window.plWallet();';
}

/* Card fields not available (account not eligible or its SDK failed): hide them; card-only links get
 * PayPal's guest card button instead. Runs again from plPPInit if the buttons SDK arrives later. */
function public_paypal_cf_fallback_js(bool $cardOnly): string {
    return 'window.plCfFallback=function(){ window.plCfOk=false; var w0=document.getElementById("pp-cf"); if(w0) w0.style.display="none";'
        . ($cardOnly ? ' if(window.plCfFbDone || !(window.paypal && paypal.Buttons && paypal.FUNDING && window.plPPButtons)) return; window.plCfFbDone=true; var fb=window.plPPButtons({fundingSource: paypal.FUNDING.CARD, style:{layout:"vertical",shape:"rect"}}); if(fb.isEligible()) fb.render("#paypal-button-container"); else window.plPPButtons({style:{layout:"vertical",shape:"rect"}}).render("#paypal-button-container"); if(window.plWallet) window.plWallet();' : '')
        . ' };';
}


/* Customer-facing reason for a PayPal capture that did not complete. */
function paypal_decline_reason(string $status): string {
    switch (strtoupper($status)) {
        case 'PAYER_ACTION_REQUIRED':
        case 'ORDER_NOT_APPROVED':
            return 'The bank verification step was not completed.';
        default:
            return 'Your bank declined this payment.';
    }
}

/* Ask PayPal for the real state of one of our PayPal orders and align our record.
 * COMPLETED capture → paid (with fulfilment). A buyer-approved order whose capture
 * never ran is captured only when $allowCapture (buyer is actively paying again).
 * Returns paid | declined | review | open | unknown. Never throws. */
function paypal_reconcile_order(array $company, array $order, bool $allowCapture): string {
    $cid = (int)$company['id'];
    $ppOrderId = (string)($order['txn_id'] ?? '');
    if ($ppOrderId === '' || !preg_match('/^[A-Z0-9]{5,40}$/i', $ppOrderId)) return 'unknown';
    if (($order['status'] ?? '') === 'paid') return 'paid';
    try {
        $st = paypal_order_state($cid, $ppOrderId);
        if (!empty($st['ok'])) { paypal_confirm_paid($company, $order, $st); return 'paid'; }
        // Once PayPal puts a payment on hold our txn_id is the CAPTURE id, which the orders API
        // does not know - ask the capture itself (released -> paid, reversed -> refunded, ...).
        if (($st['order_status'] ?? '') === 'UNKNOWN' && empty($st['has_capture'])) {
            $r = paypal_reconcile_capture($company, $order, $ppOrderId);
            if ($r !== null) return $r;
        }
        $ageSec = time() - (int)strtotime((string)$order['created_at']);
        if ($allowCapture && $st['order_status'] === 'APPROVED' && empty($st['has_capture']) && $ageSec < 3 * 3600) {
            $cap = paypal_capture($cid, $ppOrderId);
            if (!empty($cap['ok'])) { paypal_confirm_paid($company, $order, $cap); return 'paid'; }
            $st = $cap + ['order_status' => 'APPROVED', 'has_capture' => !empty($cap['transaction_id'])];
        }
        $s = strtoupper((string)($st['status'] ?? ''));
        if (!empty($st['has_capture']) && $s === 'PENDING') {
            order_update($order['uid'], 'pending', $st['transaction_id'] ?? null, paypal_hold_note((array)($st['raw'] ?? []), (string)($order['currency'] ?? 'USD')), json_encode($st['raw'] ?? []));
            notify_paypal_hold($company, $order, 'hold');
            return 'review';
        }
        if (!empty($st['has_capture']) && $s !== '' && $s !== 'COMPLETED') {
            if (($order['status'] ?? '') !== 'failed') {
                $dx = decline_explain('paypal', is_array($st['raw'] ?? null) ? $st['raw'] : [], paypal_decline_reason($s), ['status' => 'failed'] + $order);
                order_update($order['uid'], 'failed', null, $dx['customer_why'], json_encode($st['raw'] ?? []));
            }
            return 'declined';
        }
        // No capture exists: the buyer never finished approving / paying. Nothing was charged.
        if (($order['status'] ?? '') === 'pending' && $ageSec > 3600 && trim((string)($order['error_message'] ?? '')) === '') {
            order_update($order['uid'], 'pending', null, 'Customer did not complete the PayPal checkout - no charge was made', null);
        }
        return 'open';
    } catch (Throwable $e) {
        error_log('[farepay pp-reconcile] '.$e->getMessage());
        return 'unknown';
    }
}

/* Align an order with the state of its PayPal CAPTURE (used for payments that were on hold).
 * Returns paid | reversed | declined | review, or null when the capture cannot be read. */
function paypal_reconcile_capture(array $company, array $order, string $captureId): ?string {
    $cid = (int)$company['id'];
    try { $cap = paypal_capture_details($cid, $captureId); } catch (Throwable $e) { return null; }
    $s = strtoupper((string)($cap['status'] ?? ''));
    if ($s === '') return null;
    $rawArr = json_decode((string)($order['raw'] ?? ''), true) ?: [];
    if (isset($rawArr['purchase_units'])) $rawArr['purchase_units'][0]['payments']['captures'] = [$cap]; else $rawArr = $cap;
    $raw = json_encode($rawArr);
    $was = (string)($order['status'] ?? '');
    $log = function (string $ev, string $note) use ($cid, $order) { webhook_log($cid, 'paypal', $ev, (string)$order['uid'], 'ok', $note . ' Txn ' . substr((string)$order['txn_id'], 0, 20)); };
    switch ($s) {
        case 'COMPLETED':
        case 'PARTIALLY_REFUNDED':
            paypal_confirm_paid($company, $order, ['ok' => true, 'transaction_id' => $captureId, 'raw' => $rawArr, 'released_at' => (string)($cap['update_time'] ?? gmdate('c'))]);
            if ($s === 'PARTIALLY_REFUNDED') db()->prepare('UPDATE orders SET status="partially_refunded" WHERE uid=? AND status="paid"')->execute([(string)$order['uid']]);
            $log('reconcile.hold.released', 'PayPal released the held payment - marked PAID (was ' . $was . ').');
            notify_paypal_hold($company, $order, 'released', ['released_at' => (string)($cap['update_time'] ?? gmdate('c'))]);
            return 'paid';
        case 'REFUNDED':
            if ($was === 'paid' || $was === 'refunded') return 'paid';
            $rt = (string)($cap['update_time'] ?? gmdate('c'));
            db()->prepare('UPDATE orders SET status="refunded", refunded_amount=?, refunded_at=?, error_message=?, raw=? WHERE uid=?')
                ->execute([number_format((float)$order['amount'], 2, '.', ''), $rt, 'Reversed by PayPal after review - the money went back to the customer (' . date('M j, Y', strtotime($rt)) . ').', $raw, (string)$order['uid']]);
            $log('reconcile.hold.reversed', 'PayPal reversed the held payment - marked REVERSED/refunded (was ' . $was . ').');
            notify_paypal_hold($company, $order, 'reversed', ['released_at' => $rt]);
            return 'reversed';
        case 'DECLINED':
        case 'FAILED':
            order_update((string)$order['uid'], 'failed', null, 'PayPal did not release this payment after review (' . $s . ').', $raw);
            $log('reconcile.hold.declined', 'PayPal declined the held payment (' . $s . ').');
            notify_paypal_hold($company, $order, 'declined');
            return 'declined';
        case 'PENDING':
            order_update((string)$order['uid'], 'pending', $captureId, paypal_hold_note((array)$cap, (string)($order['currency'] ?? 'USD')), $raw);
            notify_paypal_hold($company, $order, 'hold');
            return 'review';
    }
    return null;
}

/* Anti double-charge guard used before creating a NEW PayPal order: if this buyer
 * (same link + email + amount) already has a recent PayPal order that PayPal shows as
 * paid (or approved and capturable), settle that one instead of charging again.
 * Only unfinished (pending) or never-answered attempts from the last 24 h can still turn
 * into a payment, so only those are checked - a plain decline is final and is skipped,
 * which keeps the PayPal button fast for a customer who is retrying. */
function paypal_find_settled_previous(array $company, array $link, string $email, float $amount, string $exceptUid = ''): ?array {
    if ($email === '') return null;
    $stmt = db()->prepare('SELECT * FROM orders WHERE company_id=? AND link_id=? AND gateway="paypal" AND (status="pending" OR (status="failed" AND (raw IS NULL OR raw="" OR raw="[]")))
        AND lower(customer_email)=lower(?) AND abs(amount-?)<0.005 AND txn_id IS NOT NULL AND created_at>=? AND uid<>? ORDER BY id DESC LIMIT 2');
    $stmt->execute([(int)$company['id'], (int)$link['id'], $email, $amount, gmdate('c', time() - 86400), $exceptUid]);
    foreach ($stmt->fetchAll() as $prev) {
        if (paypal_reconcile_order($company, $prev, true) === 'paid') return $prev;
    }
    return null;
}

/* Admin-panel safety net: at most every 10 minutes, ask PayPal about the latest
 * unfinished PayPal orders so a payment that really went through never sits as
 * Pending/Failed in the panel (which is what leads to accidental second charges).
 * Runs after the response is sent; never captures - only aligns our records. */
function paypal_reconcile_recent_deferred(): void {
    register_shutdown_function(function () {
        try {
            $last = (int)global_get('pp_reconcile_last', '0');
            if (time() - $last < 600) return;
            global_set('pp_reconcile_last', (string)time());
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            $st = db()->prepare('SELECT * FROM orders WHERE gateway="paypal" AND status IN ("pending","failed") AND txn_id IS NOT NULL AND (created_at>=? OR (' . paypal_hold_sql() . ' AND created_at>=?)) ORDER BY (' . paypal_hold_sql() . ') DESC, id DESC LIMIT 8');
            $st->execute([gmdate('c', time() - 7 * 86400), gmdate('c', time() - 60 * 86400)]);
            foreach ($st->fetchAll() as $o) {
                $co = company_by_id((int)$o['company_id']);
                if ($co) paypal_reconcile_order($co, $o, false);
            }
        } catch (Throwable $e) { error_log('[farepay pp-reconcile-bg] '.$e->getMessage()); }
    });
}

/* Scheduled (every ~15 min) + manual safety-net reconcile of recent unfinished
 * PayPal orders. Flips any payment PayPal actually completed to Paid, writes a
 * real-time admin log entry, and fulfils it - independent of admin browsing and
 * even when the PayPal webhook is not configured. Never captures (align only). */
/* SQL: a pending PayPal payment that PayPal placed on hold / under review. */
function paypal_hold_sql(string $o = 'orders'): string {
    return "(status='pending' AND (error_message LIKE 'On hold%' OR raw LIKE '%PENDING_REVIEW%' OR raw LIKE '%RISK_REVIEW%' OR raw LIKE '%PAYMENT_REVIEW%'))";
}
function cron_paypal_reconcile(int $limit = 40): array {
    $flipped = 0; $checked = 0;
    $st = db()->prepare('SELECT * FROM orders WHERE gateway="paypal" AND status IN ("pending","failed") AND txn_id IS NOT NULL AND (created_at>=? OR (' . paypal_hold_sql() . ' AND created_at>=?)) ORDER BY (' . paypal_hold_sql() . ') DESC, id DESC LIMIT ?');
    $st->bindValue(1, gmdate('c', time() - 7 * 86400));
    $st->bindValue(2, gmdate('c', time() - 60 * 86400));
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll() as $o) {
        $co = company_by_id((int)$o['company_id']);
        if (!$co) continue;
        $checked++;
        $before = (string)$o['status'];
        $res = paypal_reconcile_order($co, $o, false);
        if ($res === 'paid' && $before !== 'paid') {
            $flipped++;
            webhook_log((int)$o['company_id'], 'paypal', 'reconcile.capture.completed', (string)$o['uid'], 'ok',
                'Auto-reconciled to PAID by scheduled check (was '.$before.'). Txn '.substr((string)$o['txn_id'], 0, 20));
        } elseif ($res === 'reversed') { $flipped++; }
    }
    // Safety net: ensure every paid order (including ones just reconciled) has its
    // documents generated and emailed, even if an earlier payment request died.
    try { fulfil_unfinished_orders(10); } catch (\Throwable $e) { error_log('[farepay reconcile-heal] '.$e->getMessage()); }
    return ['checked' => $checked, 'flipped' => $flipped];
}

function public_paypal_create(array $company, array $link): void {
    $cid = (int)$company['id'];
    if (!paypal_active($cid)) json_out(['error'=>'PayPal not available'], 400);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $uid = bin2hex(random_bytes(8));
    $isOpen = (int)($link['open_amount'] ?? 0) === 1;
    $cur = strtoupper(trim((string)$link['currency']));
    if (!currency_valid($cur)) json_out(['error'=>'This payment link has no valid currency - nothing was charged. Please contact '.(string)$company['name'].'.'], 400);
    $amount = $isOpen ? round((float)($body['amount'] ?? 0), currency_decimals((string)$cur)) : (float)$link['amount'];
    if ($isOpen && $amount < 0.5) json_out(['error'=>'Please enter an amount of at least '.money(0.5,$cur).'.'], 400);
    if (!$isOpen && !($amount > 0)) json_out(['error'=>'This payment link has no valid amount - nothing was charged.'], 400);
    $express = ((string)($link['pay_method'] ?? 'all') === 'paypal_express');
    if (!$express) {
        $miss = checkout_missing_field($body);
        if ($miss !== '') json_out(['error'=>'Please fill in your '.$miss.' to continue.'], 400);
    }
    $desc = trim((string)($link['description'] ?? ''));
    $bizName = (string)setting_get($cid, 'paypal_business_name', (string)($company['name'] ?? ''));
    $email = filter_var((string)($body['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string)$body['email'] : null;
    // Never charge the same buyer twice for the same payment: if an earlier attempt
    // actually went through at PayPal, send them to its success page instead.
    $repeatOf = preg_match('/^[a-f0-9]{16}$/', (string)($body['repeat_ok'] ?? '')) ? (string)$body['repeat_ok'] : '';
    if (!$express && $email && buyer_lock($cid, $link, $email, $amount) === null) json_out(['error'=>'Your payment is already being processed - please wait a moment and do not pay again.'], 409);
    if (!$express && ($dup = recent_duplicate_sale($company, $link, (string)($email ?? ''), $amount)) && $dup['uid'] !== $repeatOf) {
        json_out(['error'=>'This payment has already been completed - no additional charge was made.', 'redirect'=>dup_success_url($company, $link, $dup)], 409);
    }
    $settled = paypal_find_settled_previous($company, $link, (string)($email ?? ''), $amount);
    if ($settled) {
        json_out(['error'=>'This payment has already been completed - no additional charge was made.',
                  'redirect'=>'/'.$company['slug'].'/'.$link['token'].'/success?order='.$settled['uid']], 409);
    }
    $name = trim((string)($body['first_name'] ?? '') . ' ' . (string)($body['last_name'] ?? ''));
    $payer = $express ? [] : paypal_payer_from_billing($body, $email);
    // 3-4 service names from the company's services list, split to sum to the total.
    // Shown as line items under "Item name" in PayPal, and reused on the invoice/receipt.
    $items = line_items_for_currency(order_line_items($company, $link, $amount), $amount, (string)$cur);
    try {
        $order = paypal_create_order($cid, $amount, $cur, $uid, (string)($link['title'] ?? 'Payment'), $desc, $bizName, $payer, $items, $express);
    } catch (Throwable $e) {
        error_log('[farepay pp-create] '.$e->getMessage());
        webhook_log($cid, 'paypal', 'checkout.create.failed', $uid, 'error', 'Could not start the PayPal checkout for "'.(string)($link['title'] ?? '').'": '.$e->getMessage());
        json_out(['error'=>'We could not start the payment. Please try again in a moment.'], 400);
    }
    $billing = [
        'first_name'=>(string)($body['first_name']??''), 'last_name'=>(string)($body['last_name']??''),
        'address1'=>(string)($body['address1']??''), 'address2'=>(string)($body['address2']??''),
        'city'=>(string)($body['city']??''), 'state'=>(string)($body['state']??''),
        'zip'=>(string)($body['zip']??''), 'country'=>(string)($body['country']??''),
        'email'=>$email, 'phone'=>(string)($body['phone']??''), 'age'=>(string)($body['age']??''),
    ];
    order_insert($uid, $cid, (int)$link['id'], 'paypal', $amount, $cur, 'pending', $order['id'], $email, ($name !== '' ? $name : null), null, null);
    order_set_billing($uid, $billing['phone'], json_encode($billing));
    db()->prepare('UPDATE orders SET items_json=?, pay_nonce=? WHERE uid=?')->execute([json_encode($items), $repeatOf !== '' ? 'repeat:' . $repeatOf : null, $uid]);
    json_out(['id'=>$order['id']]);
}

/* Build a PayPal Orders v2 `payer` object from the checkout billing fields so
 * the PayPal card/guest form is pre-filled. Only includes an address when the
 * country resolves to a valid ISO-3166 alpha-2 code (avoids order rejection). */
function paypal_payer_from_billing(array $b, ?string $email): array {
    $payer = [];
    $given = trim((string)($b['first_name'] ?? ''));
    $surname = trim((string)($b['last_name'] ?? ''));
    if ($given !== '' || $surname !== '') {
        $payer['name'] = array_filter(['given_name'=>mb_substr($given,0,140), 'surname'=>mb_substr($surname,0,140)], fn($v)=>$v!=='');
    }
    if ($email) $payer['email_address'] = $email;

    $cc = country_to_iso2((string)($b['country'] ?? ''));
    if ($cc !== '') {
        $addr = array_filter([
            'address_line_1' => mb_substr(trim((string)($b['address1'] ?? '')),0,300),
            'address_line_2' => mb_substr(trim((string)($b['address2'] ?? '')),0,300),
            'admin_area_2'   => mb_substr(trim((string)($b['city'] ?? '')),0,120),   // city
            'admin_area_1'   => mb_substr((($cc === 'US' && ($sc = decline_us_state((string)($b['state'] ?? ''))) !== '') ? $sc : trim((string)($b['state'] ?? ''))),0,300),  // state (US: 2-letter code, e.g. AE / GU)
            'postal_code'    => mb_substr(trim((string)($b['zip'] ?? '')),0,60),
        ], fn($v)=>$v!=='');
        $addr['country_code'] = $cc;
        // PayPal requires address_line_1 when an address object is present.
        if (!empty($addr['address_line_1'])) $payer['address'] = $addr;
    }

    $phone = preg_replace('/\D+/', '', (string)($b['phone'] ?? ''));
    if (strlen($phone) >= 7 && strlen($phone) <= 14) {
        $payer['phone'] = ['phone_type'=>'MOBILE', 'phone_number'=>['national_number'=>$phone]];
    }
    return $payer;
}

/* Map a free-text country name (or existing 2-letter code) to ISO alpha-2. */
function country_to_iso2(string $c): string {
    $c = trim($c);
    if ($c === '') return '';
    $map = [
        'united states'=>'US','united states of america'=>'US','usa'=>'US','us'=>'US','u.s.a.'=>'US','u.s.'=>'US','america'=>'US',
        'canada'=>'CA','united kingdom'=>'GB','uk'=>'GB','great britain'=>'GB','england'=>'GB',
        'australia'=>'AU','new zealand'=>'NZ','ireland'=>'IE','india'=>'IN','germany'=>'DE','france'=>'FR',
        'spain'=>'ES','italy'=>'IT','netherlands'=>'NL','belgium'=>'BE','sweden'=>'SE','norway'=>'NO',
        'denmark'=>'DK','finland'=>'FI','switzerland'=>'CH','austria'=>'AT','portugal'=>'PT','poland'=>'PL',
        'mexico'=>'MX','brazil'=>'BR','japan'=>'JP','singapore'=>'SG','united arab emirates'=>'AE','uae'=>'AE',
        'south africa'=>'ZA','philippines'=>'PH','malaysia'=>'MY',
    ];
    $lc = strtolower($c);
    if (isset($map[$lc])) return $map[$lc];
    if (preg_match('/^[A-Za-z]{2}$/', $c)) return strtoupper($c);
    return '';
}

function public_paypal_capture(array $company, array $link): void {
    $cid = (int)$company['id'];
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $ppOrderId = (string)($body['orderID'] ?? '');
    if ($ppOrderId === '' || !preg_match('/^[A-Z0-9]{5,40}$/i', $ppOrderId)) json_out(['ok'=>false,'error'=>'Missing order id'], 400);
    // find our order by txn_id (=paypal order id) belonging to this company. Once paid the
    // txn_id becomes the capture id, so also match the PayPal order id kept in the raw reply.
    $stmt = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="paypal" AND (txn_id=? OR raw LIKE ?) ORDER BY (txn_id=?) DESC LIMIT 1');
    $stmt->execute([$cid, $ppOrderId, '{"id":"'.$ppOrderId.'"%', $ppOrderId]);
    $ourOrder = $stmt->fetch();
    if (!$ourOrder) json_out(['ok'=>false,'error'=>'Order not found'], 404);
    $rb = '/'.$company['slug'].'/'.$link['token'];
    // Idempotent: a repeated approve/retry for an order we already confirmed.
    if ($ourOrder['status'] === 'paid') json_out(['ok'=>true, 'order'=>$ourOrder['uid']]);
    // Two approvals for the same buyer + amount (two tabs, Back + pay again): capture one only.
    // An approved PayPal order that is not captured moves no money.
    $ppEmail = (string)($ourOrder['customer_email'] ?? '');
    if ($ppEmail !== '') {
        buyer_lock($cid, $link, $ppEmail, (float)$ourOrder['amount']); // waits for a capture in flight; proceeds either way
        $repeatOf = strpos((string)($ourOrder['pay_nonce'] ?? ''), 'repeat:') === 0 ? substr((string)$ourOrder['pay_nonce'], 7) : '';
        $dup = recent_duplicate_sale($company, $link, $ppEmail, (float)$ourOrder['amount']);
        if ($dup && $dup['uid'] !== $ourOrder['uid'] && $dup['uid'] !== $repeatOf) {
            order_update($ourOrder['uid'], 'failed', $ppOrderId, 'Duplicate attempt - an earlier payment for this link already completed (this one was not captured, nothing charged)', null);
            json_out(['ok'=>true, 'order'=>$dup['uid'], 'redirect'=>dup_success_url($company, $link, $dup)]);
        }
    }

    // Card-field payments: read the card (brand, last 4, issuing bank) BEFORE capturing - when
    // PayPal's security check denies the capture it deletes the order, and the card would be unknown.
    $preCard = [];
    if ((string)($body['src'] ?? '') === 'card') {
        try {
            $pre = paypal_order_state($cid, $ppOrderId);
            $preCard = (array)($pre['raw']['payment_source']['card'] ?? []);
            if ($preCard) db()->prepare('UPDATE orders SET card_brand=?, card_last4=?, card_first6=? WHERE uid=?')->execute([(string)($preCard['brand'] ?? ''), (string)($preCard['last_digits'] ?? ''), substr((string)($preCard['bin_details']['bin'] ?? ''), 0, 6), $ourOrder['uid']]);
        } catch (Throwable $e) { error_log('[farepay pp-precard] '.$e->getMessage()); }
    }

    $threw = false;
    try {
        $cap = paypal_capture($cid, $ppOrderId);
    } catch (Throwable $e) {
        $threw = true;
        error_log('[farepay pp-capture] '.$e->getMessage());
        $cap = ['ok'=>false, 'status'=>'ERROR', 'transaction_id'=>null, 'raw'=>[], 'error'=>$e->getMessage()];
    }
    // Never decline on a failed/ambiguous reply alone: read the order back from PayPal.
    // Covers ORDER_ALREADY_CAPTURED, timeouts after PayPal processed the capture, and
    // a capture request that never reached PayPal (retried once, idempotent request id).
    if (empty($cap['ok'])) {
        try {
            $st = paypal_order_state($cid, $ppOrderId);
            if (!empty($st['ok'])) {
                $cap = $st;
            } elseif ($threw && $st['order_status'] === 'APPROVED' && empty($st['has_capture'])) {
                try { $cap = paypal_capture($cid, $ppOrderId); } catch (Throwable $e) { error_log('[farepay pp-capture retry] '.$e->getMessage()); }
            } elseif (!empty($st['has_capture'])) {
                $cap['status'] = $st['status']; $cap['transaction_id'] = $st['transaction_id']; $cap['raw'] = $st['raw'];
            }
        } catch (Throwable $e) {
            error_log('[farepay pp-order-state] '.$e->getMessage());
        }
    }
    if (!empty($cap['ok'])) {
        paypal_confirm_paid($company, $ourOrder, $cap);
        json_out(['ok'=>true, 'order'=>$ourOrder['uid']]);
    }
    $ppStatus = strtoupper((string)($cap['status'] ?? 'UNKNOWN'));
    if ($ppStatus === 'PENDING') {
        // PayPal is still reviewing (e.g. eCheck / risk review): money may still arrive, so the
        // order stays pending - the PAYMENT.CAPTURE.COMPLETED webhook confirms it later.
        order_update($ourOrder['uid'], 'pending', $cap['transaction_id'] ?? null, paypal_hold_note((array)($cap['raw'] ?? []), (string)($ourOrder['currency'] ?? 'USD')), json_encode($cap['raw'] ?? []));
        notify_paypal_hold($company, $ourOrder, 'hold');
        json_out(['ok'=>false, 'error'=>'Payment pending', 'redirect'=>$rb.'/success?order='.$ourOrder['uid']]);
    }
    $custReason = paypal_decline_reason($ppStatus);
    // Before telling the buyer "declined", make sure they haven't ALREADY paid for
    // this same link moments ago (classic "saw a decline, retried" loop).
    // Check both an order already marked Paid and one that PayPal settled but we
    // haven't confirmed yet. If found, send them to its success page instead.
    // Kept to the last 2 hours so a repeat purchase days later is never shown as paid.
    $emailLc = strtolower(trim((string)($ourOrder['customer_email'] ?? '')));
    $prevPaid = null;
    if ($emailLc !== '') {
        $pp = db()->prepare('SELECT * FROM orders WHERE company_id=? AND link_id=? AND status="paid" AND lower(customer_email)=? AND abs(amount-?)<0.005 AND uid<>? AND created_at>=? ORDER BY id DESC LIMIT 1');
        $pp->execute([$cid, (int)$ourOrder['link_id'], $emailLc, (float)$ourOrder['amount'], $ourOrder['uid'], gmdate('c', time() - 2 * 3600)]);
        $prevPaid = $pp->fetch() ?: null;
    }
    if (!$prevPaid) $prevPaid = paypal_find_settled_previous($company, $link, (string)($ourOrder['customer_email'] ?? ''), (float)$ourOrder['amount'], (string)$ourOrder['uid']);
    if ($prevPaid) {
        order_update($ourOrder['uid'], 'failed', $ppOrderId, 'Duplicate attempt - an earlier payment for this link already completed', json_encode($cap['raw'] ?? []));
        json_out(['ok'=>true, 'order'=>$prevPaid['uid'], 'redirect'=>$rb.'/success?order='.$prevPaid['uid']]);
    }
    if ($preCard && is_array($cap['raw'] ?? null) && empty($cap['raw']['payment_source']['card'])) $cap['raw']['payment_source']['card'] = $preCard;
    try {
        $dx = decline_explain('paypal', is_array($cap['raw'] ?? null) ? $cap['raw'] : [], $custReason, ['status' => 'failed'] + $ourOrder);
        $custReason = $dx['customer_why'];
        $adminWhy = decline_badge_label($dx['source']).': '.$dx['reason'].($dx['code'] !== '' ? ' (code '.$dx['code'].')' : '').' - ';
    } catch (Throwable $e) { error_log('[farepay decline-explain] '.$e->getMessage()); $adminWhy = ''; }
    order_update($ourOrder['uid'], 'failed', $ppOrderId, $custReason, json_encode($cap['raw'] ?? []));
    notify_payment_failed($company, $ourOrder['uid'], $adminWhy.'PayPal capture status: '.$ppStatus.(!empty($cap['error']) ? ' - '.$cap['error'] : ''));
    notify_customer_declined($company, $ourOrder['uid'], $custReason, base_url().$rb);
    json_out(['ok'=>false, 'error'=>'Payment not completed', 'redirect'=>$rb.'/success?order='.$ourOrder['uid']]);
}

/* Mark a PayPal order paid once the CAPTURE itself is COMPLETED and run fulfilment. */
function paypal_confirm_paid(array $company, array $ourOrder, array $cap): void {
    $cid = (int)$company['id'];
    $ppOrderId = (string)$ourOrder['txn_id'];
    // Paid only when PayPal took exactly the link's amount in the link's currency.
    if (($mm = paypal_amount_mismatch($ourOrder, (array)($cap['raw'] ?? []))) !== '') {
        order_update($ourOrder['uid'], 'pending', $cap['transaction_id'] ?? $ppOrderId, 'Check in PayPal before treating as paid: ' . $mm, json_encode($cap['raw'] ?? []));
        webhook_log($cid, 'paypal', 'capture.amount_mismatch', (string)$ourOrder['uid'], 'error', $mm);
        try { notify_payment_failed($company, (string)$ourOrder['uid'], 'AMOUNT / CURRENCY MISMATCH - ' . $mm, true); } catch (Throwable $e) { error_log('[farepay pp-mismatch] ' . $e->getMessage()); }
        return;
    }
    $wasHold = stripos((string)($ourOrder['error_message'] ?? ''), 'On hold') === 0 || preg_match('/PENDING_REVIEW|RISK_REVIEW|PAYMENT_REVIEW/i', (string)($ourOrder['raw'] ?? '')) === 1;
    order_update($ourOrder['uid'], 'paid', $cap['transaction_id'] ?? $ppOrderId, null, json_encode($cap['raw'] ?? []));
    if ($wasHold) {
        db()->prepare('UPDATE orders SET hold_released_at=? WHERE uid=? AND hold_released_at IS NULL')->execute([(string)($cap['released_at'] ?? gmdate('c')), $ourOrder['uid']]);
        notify_paypal_hold($company, $ourOrder, 'released', ['released_at' => (string)($cap['released_at'] ?? gmdate('c'))]);
    }
    // Capture the funding card's last 4 digits (guest/advanced-card checkout) for dispute reference.
    // PayPal balance payments carry a `paypal` payment source with no card details.
    $ps = $cap['raw']['payment_source'] ?? [];
    $cardLast4 = ''; $cardBrand = ''; $threeds = '';
    if (!empty($ps['card'])) {
        $cardLast4 = substr(preg_replace('/\D+/', '', (string)($ps['card']['last_digits'] ?? '')), -4);
        $cardBrand = trim((string)($ps['card']['brand'] ?? ''));
        $threeds = paypal_threeds_summary($ps['card']['authentication_result'] ?? []);
    }
    if ($cardLast4 !== '') {
        db()->prepare('UPDATE orders SET card_last4=?, card_brand=?, threeds_status=?, retry_group=NULL WHERE uid=?')
            ->execute([$cardLast4, $cardBrand, $threeds, $ourOrder['uid']]);
    }
    // Pull payer details from PayPal (name, email, billing address). Used for
    // Express links (no checkout form) and to backfill anything left blank.
    paypal_apply_payer_details($ourOrder, $cap['raw'] ?? []);
    capture_order_context($ourOrder['uid']);
    fulfil_paid_order_soon($cid, (string)$ourOrder['uid']);
}

/* Summarise a PayPal card `authentication_result` (3-D Secure) into a short,
 * human-readable line for receipts, admin view and dispute evidence. */
function paypal_threeds_summary(array $auth): string {
    if (!$auth) return '';
    $tds = $auth['three_d_secure'] ?? [];
    $liability = strtoupper((string)($auth['liability_shift'] ?? ''));
    $enroll = strtoupper((string)($tds['enrollment_status'] ?? ''));
    $authSt = strtoupper((string)($tds['authentication_status'] ?? ''));
    if ($liability === 'YES' || $liability === 'POSSIBLE') return '3-D Secure verified - liability shifted to card issuer';
    if ($enroll === 'Y' && $authSt === 'Y') return '3-D Secure authenticated by bank';
    if ($enroll === 'N') return '3-D Secure not required (card not enrolled)';
    if ($authSt === 'A') return '3-D Secure attempted - no liability shift';
    $bits = [];
    if ($liability) $bits[] = 'liability '.$liability;
    if ($enroll) $bits[] = 'enrolled '.$enroll;
    if ($authSt) $bits[] = 'auth '.$authSt;
    return $bits ? '3-D Secure: '.implode(', ', $bits) : '';
}

/* Fetch payer name, email and billing address from a PayPal capture response
 * and store them on the order. Only backfills columns/fields that are empty, so
 * customer-typed data on a normal checkout is never overwritten. Express links
 * (no form) get everything populated from PayPal. */
function paypal_apply_payer_details(array $order, array $raw): void {
    $uid = (string)$order['uid'];
    $payer = $raw['payer'] ?? [];
    $ship = $raw['purchase_units'][0]['shipping'] ?? [];
    $addr = ($ship['address'] ?? []) ?: ($payer['address'] ?? []);

    $given = trim((string)($payer['name']['given_name'] ?? ''));
    $surname = trim((string)($payer['name']['surname'] ?? ''));
    $name = trim($given.' '.$surname);
    if ($name === '') $name = trim((string)($ship['name']['full_name'] ?? ''));
    $email = filter_var((string)($payer['email_address'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string)$payer['email_address'] : '';
    $phone = trim((string)($payer['phone']['phone_number']['national_number'] ?? ''));

    $ppBilling = [
        'address1' => (string)($addr['address_line_1'] ?? ''),
        'address2' => (string)($addr['address_line_2'] ?? ''),
        'city'     => (string)($addr['admin_area_2'] ?? ''),
        'state'    => (string)($addr['admin_area_1'] ?? ''),
        'zip'      => (string)($addr['postal_code'] ?? ''),
        'country'  => (string)($addr['country_code'] ?? ''),
    ];

    $billing = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $nameParts = preg_split('/\s+/', $name, 2);
    $fill = function($key, $val) use (&$billing) { if (trim((string)($billing[$key] ?? '')) === '' && trim((string)$val) !== '') $billing[$key] = $val; };
    $fill('first_name', $nameParts[0] ?? '');
    $fill('last_name', $nameParts[1] ?? '');
    foreach ($ppBilling as $k => $v) $fill($k, $v);
    $fill('email', $email);
    $fill('phone', $phone);

    $newName  = trim((string)($order['customer_name'] ?? ''))  !== '' ? (string)$order['customer_name']  : ($name  !== '' ? $name  : null);
    $newEmail = trim((string)($order['customer_email'] ?? '')) !== '' ? (string)$order['customer_email'] : ($email !== '' ? $email : null);
    $newPhone = trim((string)($order['customer_phone'] ?? '')) !== '' ? (string)$order['customer_phone'] : ($phone !== '' ? $phone : null);

    db()->prepare('UPDATE orders SET customer_name=?, customer_email=?, customer_phone=?, billing_json=?, retry_group=NULL WHERE uid=?')
        ->execute([$newName, $newEmail, $newPhone, json_encode($billing), $uid]);
}

function order_set_billing(string $uid, string $phone, string $billingJson): void {
    db()->prepare('UPDATE orders SET customer_phone=?, billing_json=?, retry_group=NULL WHERE uid=?')->execute([$phone, $billingJson, $uid]);
}

/* ---------------- Success ---------------- */
/* REST mail API: POST /rest/mail/send  (Authorization: Bearer <token>) */
function rest_route(array $seg, string $method): void {
    header('Content-Type: application/json');
    if (($seg[1] ?? '') === 'mail' && ($seg[2] ?? '') === 'send' && $method === 'POST') {
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $token = preg_match('/Bearer\s+(\S+)/i', $hdr, $m) ? $m[1] : (string)($_GET['token'] ?? '');
        if (!hash_equals(mail_rest_token(), $token)) { http_response_code(401); echo json_encode(['ok'=>false,'error'=>'unauthorized']); return; }
        $b = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $to = trim((string)($b['to'] ?? ''));
        $subject = trim((string)($b['subject'] ?? ''));
        $html = (string)($b['html'] ?? $b['body'] ?? '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || $subject === '' || $html === '') { http_response_code(422); echo json_encode(['ok'=>false,'error'=>'to, subject and html are required']); return; }
        $id = mailer_enqueue($to, (string)($b['to_name'] ?? ''), $subject, $html);
        echo json_encode(['ok'=>true, 'queued_id'=>$id]); return;
    }
    http_response_code(404); echo json_encode(['ok'=>false,'error'=>'not found']);
}

function public_success(array $company, array $link): void {
    $uid = (string)($_GET['order'] ?? '');
    $stmt = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=?');
    $stmt->execute([$uid, $company['id']]);
    $order = $stmt->fetch();
    // Stripe: the buyer returns here after confirming on their bank/3DS page.
    // Reconcile against Stripe (source of truth) before rendering.
    if ($order && ($order['gateway'] ?? '') === 'stripe' && ($order['status'] ?? '') !== 'paid') {
        stripe_reconcile_order($company, $order);
        $stmt->execute([$uid, $company['id']]);
        $order = $stmt->fetch() ?: $order;
    }
    $isPaid = $order && $order['status'] === 'paid';
    layout_head($isPaid ? 'Payment Successful' : 'Payment Status', 'public');
    echo '<div class="min-h-full grid place-items-center px-4 py-16">';
    echo '<div class="w-full max-w-md bg-white rounded-2xl border border-slate-100 shadow-xl p-8 text-center">';
    $dupNote = ($_GET['dup'] ?? '') === '1' && $order;
    if ($dupNote) echo '<div class="mb-5 rounded-xl bg-sky-50 border border-sky-200 text-sky-800 text-sm px-4 py-3 text-left" data-testid="duplicate-payment-note"><b>You already made this payment a few minutes ago, so we did not charge you again.</b> Your payment details are below. Need to pay a second time? <a class="underline font-semibold" data-testid="make-another-payment-link" href="/'.h($company['slug']).'/'.h($link['token']).'?again='.h((string)$order['uid']).'">Make another payment</a></div>';
    if ($order && in_array((string)$order['status'], ['paid', 'failed'], true) && !$dupNote) echo pay_anim_result(company_niche($company), (string)$link['token'], $order['status'] === 'paid');
    else echo '<script>try{sessionStorage.removeItem(' . json_encode('pl_proc_' . (string)$link['token']) . ');}catch(e){}</script>';
    if ($order && $order['status']==='paid') {
        echo '<script>try{sessionStorage.setItem("pl_paid_'.h($link['token']).'",'.json_encode((string)$order['uid']).');}catch(e){}</script>';
        if (!$dupNote) echo public_celebration_popup($company, $order);
        echo '<div class="h-16 w-16 rounded-full bg-emerald-100 text-emerald-600 grid place-items-center text-3xl mx-auto">&#10003;</div>';
        echo '<h1 class="mt-4 text-2xl font-extrabold text-slate-800">Payment Successful</h1>';
        echo '<p class="text-slate-500 text-sm mt-1">Thank you! Your payment to '.h($company['name']).' has been received.</p>';
        echo '<div class="mt-5 rounded-xl bg-slate-50 p-4 text-left text-sm space-y-2">';
        echo '<div class="flex justify-between"><span class="text-slate-500">Item</span><span class="font-semibold">'.h($link['title']).'</span></div>';
        echo '<div class="flex justify-between"><span class="text-slate-500">Amount</span><span class="font-semibold">'.money((float)$order['amount'],$order['currency']).'</span></div>';
        echo '<div class="flex justify-between"><span class="text-slate-500">Method</span><span class="font-semibold">'.h((string)$order['gateway'] === 'paypal' ? 'PayPal' : trim('Card '.(!empty($order['card_last4']) ? "\u{2022}\u{2022}\u{2022}\u{2022} ".$order['card_last4'] : ''))).'</span></div>';
        echo '<div class="flex justify-between"><span class="text-slate-500">Transaction</span><span class="font-mono text-xs">'.h($order['txn_id'] ?: '-').'</span></div>';
        echo '</div>';

        // Everything after payment is automatic: the authorization is signed from the
        // customer's name, IP / device / time are captured and the feedback is written
        // and filed for the admin - the customer has nothing further to do.
        echo '<div class="mt-5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm px-4 py-3 font-medium text-left" data-testid="confirmation-recorded">&#10003; Your payment confirmation has been recorded and shared with '.h($company['name']).'. No further action is needed.</div>';
    } elseif ($order && $order['status'] === 'failed') {
        // Short and simple: the reason, the card, what to do. No gateway names or technical detail.
        $dx = decline_info($order);
        $nt = decline_customer_notice($dx, $company, $order);
        $retry = '/'.h($company['slug']).'/'.h($link['token']).'?retry='.h((string)$order['uid']);
        echo '<div class="h-16 w-16 rounded-full bg-rose-100 text-rose-600 grid place-items-center text-3xl mx-auto" data-testid="declined-icon">&#10060;</div>';
        echo '<h1 class="mt-4 text-2xl font-extrabold text-slate-800" data-testid="declined-title">Payment Declined</h1>';
        echo '<p class="text-slate-500 text-sm mt-1" data-testid="declined-subtitle">Your payment of <b class="text-slate-700">'.money((float)$order['amount'],$order['currency']).'</b> to '.h($company['name']).' was not completed. Nothing was charged.</p>';
        echo '<div class="mt-5 rounded-xl bg-rose-50 border border-rose-200 p-4 text-left text-sm" data-testid="declined-reason">';
        echo '<div class="text-[11px] font-semibold uppercase tracking-wide text-rose-500 mb-1">Reason</div>';
        if ($nt['card'] !== '') echo '<div class="mb-2 text-sm font-bold text-rose-800" data-testid="declined-card">&#128179; '.h($nt['card']).'</div>';
        echo '<div class="text-rose-700 font-semibold" data-testid="declined-reason-text">'.h($nt['why']).'</div>';
        if ($nt['exact'] !== '') echo '<div class="mt-1.5 text-xs text-rose-700" data-testid="declined-bank-reason"><b>Reason given by your bank:</b> '.h($nt['exact']).'</div>';
        echo '</div>';
        $aiTxt = ''; try { $aiTxt = decline_ai_advice($dx, $order, false); } catch (\Throwable $e) {}
        if ($aiTxt !== '') echo '<div class="mt-3 rounded-xl bg-sky-50 border border-sky-200 p-4 text-left text-sm text-sky-900" data-testid="declined-ai-explain"><b>What this means:</b> '.h($aiTxt).'</div>';
        echo '<div class="mt-3 rounded-xl bg-amber-50 border border-amber-200 p-4 text-left text-sm text-amber-900" data-testid="declined-guidance"><b>How to get this payment approved:</b><ol class="mt-1.5 list-decimal pl-5 space-y-1">';
        foreach ($nt['steps'] as $i => $stp) echo '<li data-testid="declined-step-'.($i + 1).'">'.h($stp).'</li>';
        echo '</ol></div>';
        echo '<a href="'.$retry.'" data-testid="declined-retry-btn" class="mt-5 inline-block w-full rounded-xl bg-brand-500 text-white font-semibold py-2.5 hover:bg-brand-600">Retry Payment</a>';
    } else {
        $errNote = $order ? trim((string)($order['error_message'] ?? '')) : '';
        $gw = $order ? (string)($order['gateway'] ?? '') : '';
        $reviewing = $order && $gw === 'paypal' && order_is_on_hold($order);
        $isHeld = $errNote !== '' && $gw !== 'paypal' && stripos($errNote, 'Held for review') !== false;
        $isNetwork = $errNote !== '' && $gw !== 'paypal' && (stripos($errNote, 'Network/timeout') !== false || ($gw === 'stripe' && stripos($errNote, 'processing') !== false));
        // A card charge still running (e.g. a second click landed here first): re-check in a moment.
        $inFlight = $order && $errNote === '' && !in_array($gw, ['paypal', 'stripe'], true) && time() - (int)strtotime((string)$order['created_at']) < 180;
        if ($inFlight) { $isNetwork = true; echo '<script>setTimeout(function(){location.reload();},3000);</script>'; }
        echo '<div class="h-16 w-16 rounded-full bg-amber-100 text-amber-600 grid place-items-center text-3xl mx-auto" data-testid="pending-icon">&#128274;</div>';
        $title = $reviewing ? 'Payment on hold &mdash; security review' : ($isHeld ? 'Payment received &mdash; under review' : ($isNetwork ? 'Payment is being confirmed' : 'Payment pending confirmation'));
        echo '<h1 class="mt-4 text-xl font-bold text-slate-800" data-testid="pending-title">'.$title.'</h1>';
        if ($reviewing) {
            echo '<p class="text-slate-500 text-sm mt-1" data-testid="pending-text">Your payment to '.h($company['name']).' is <b>on hold for a routine security review</b> (usually cleared within <b>24 hours</b>). It has <b>not</b> been declined &mdash; you will receive your receipt by email once it is released. <b>Please do not pay again.</b></p>';
        } elseif ($isHeld) {
            echo '<p class="text-slate-500 text-sm mt-1" data-testid="pending-text">Your card was <b>authorized</b> and the payment to '.h($company['name']).' is being <b>reviewed</b> before it is finalised (usually within 1 business day). It has <b>not</b> been declined. <b>Please do not pay again.</b></p>';
        } elseif ($isNetwork) {
            echo '<p class="text-slate-500 text-sm mt-1" data-testid="pending-text">Your payment was sent but the confirmation has not come back yet. '.h($company['name']).' has been notified and will confirm shortly. <b>Please do not pay again.</b></p>';
        } else {
            echo '<p class="text-slate-500 text-sm mt-1" data-testid="pending-text">We could not confirm this payment yet. If you were charged, please contact '.h($company['name']).' before paying again.</p>';
        }
    }
    echo '<a href="/'.h($company['slug']).'/'.h($link['token']).'" class="mt-6 inline-block text-sm font-semibold text-brand-600">&larr; Back</a>';
    echo '</div></div>';
    layout_foot();
}

/* Celebration pop-up (confetti + animated check) shown once per paid order on the
 * success page. Pure inline CSS/JS - no external assets, purely visual. */
function public_celebration_popup(array $company, array $order): string {
    $amt = money((float)$order['amount'], $order['currency']);
    $uid = h((string)$order['uid']);
    return '<style>
    #pl-cele{position:fixed;inset:0;z-index:70;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.55);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);animation:plFade .3s ease both}
    #pl-cele.pl-out{animation:plFadeOut .3s ease both}
    #pl-cele canvas{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}
    #pl-cele .pl-card{position:relative;width:min(92vw,380px);background:#fff;border-radius:24px;padding:36px 28px 28px;text-align:center;box-shadow:0 30px 80px -20px rgba(15,23,42,.5);animation:plPop .55s cubic-bezier(.2,.9,.3,1.3) both}
    #pl-cele .pl-ring{width:88px;height:88px;border-radius:50%;margin:0 auto;background:#ecfdf5;display:grid;place-items:center;position:relative}
    #pl-cele .pl-ring:before{content:"";position:absolute;inset:-10px;border-radius:50%;border:3px solid #34d399;opacity:0;animation:plPulse 1.6s ease-out .3s infinite}
    #pl-cele .pl-check{width:44px;height:44px}
    #pl-cele .pl-check path{fill:none;stroke:#059669;stroke-width:5;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:60;stroke-dashoffset:60;animation:plDraw .5s ease-out .35s forwards}
    #pl-cele .pl-btn{margin-top:22px;width:100%;border-radius:9999px;background:#2563eb;color:#fff;font-weight:700;padding:12px 0;transition:background-color .15s}
    #pl-cele .pl-btn:hover{background:#1d4ed8}
    @keyframes plPop{from{opacity:0;transform:translateY(24px) scale(.9)}to{opacity:1;transform:none}}
    @keyframes plFade{from{opacity:0}to{opacity:1}}
    @keyframes plFadeOut{from{opacity:1}to{opacity:0}}
    @keyframes plDraw{to{stroke-dashoffset:0}}
    @keyframes plPulse{0%{transform:scale(.8);opacity:.9}100%{transform:scale(1.35);opacity:0}}
    </style>
    <div id="pl-cele" data-testid="celebration-popup" style="display:none" role="dialog" aria-live="polite">
      <canvas id="pl-cele-canvas"></canvas>
      <div class="pl-card">
        <div class="pl-ring"><svg class="pl-check" viewBox="0 0 52 52"><path d="M14 27 L23 36 L39 18"/></svg></div>
        <h2 class="mt-5 text-2xl font-extrabold text-slate-800" data-testid="celebration-title">Payment Successful!</h2>
        <p class="mt-1 text-slate-500 text-sm">Thank you &mdash; <b class="text-slate-800" data-testid="celebration-amount">'.$amt.'</b> has been paid to '.h($company['name']).'.</p>
        <p class="mt-3 text-xs text-slate-400">Your payment has been recorded successfully.</p>
        <button type="button" id="pl-cele-close" data-testid="celebration-close" class="pl-btn">Continue</button>
      </div>
    </div>
    <script>(function(){
      var key="pl_celebrated_'.$uid.'"; try{ if(sessionStorage.getItem(key)) return; sessionStorage.setItem(key,"1"); }catch(e){}
      var box=document.getElementById("pl-cele"), cv=document.getElementById("pl-cele-canvas"); if(!box||!cv) return;
      box.style.display="flex";
      var ctx=cv.getContext("2d"), W, H, parts=[], colors=["#2563eb","#10b981","#f59e0b","#ef4444","#8b5cf6","#06b6d4","#f472b6"], run=true, start=Date.now();
      function size(){ W=cv.width=cv.clientWidth; H=cv.height=cv.clientHeight; } size(); window.addEventListener("resize",size);
      for(var i=0;i<160;i++){ parts.push({x:Math.random()*W, y:-20-Math.random()*H*0.6, w:6+Math.random()*6, h:8+Math.random()*8, c:colors[i%colors.length], vx:(Math.random()-.5)*2.2, vy:2+Math.random()*3.5, r:Math.random()*Math.PI, vr:(Math.random()-.5)*.25}); }
      function frame(){ if(!run) return; ctx.clearRect(0,0,W,H); var alive=false;
        parts.forEach(function(p){ p.x+=p.vx; p.y+=p.vy; p.r+=p.vr; p.vx+=Math.sin(p.y/40)*.02; if(p.y<H+20) alive=true;
          ctx.save(); ctx.translate(p.x,p.y); ctx.rotate(p.r); ctx.fillStyle=p.c; ctx.fillRect(-p.w/2,-p.h/2,p.w,p.h); ctx.restore(); });
        if(alive && Date.now()-start<6000) requestAnimationFrame(frame); }
      requestAnimationFrame(frame);
      function close(){ if(!run) return; run=false; box.classList.add("pl-out"); setTimeout(function(){ box.style.display="none"; },300); }
      document.getElementById("pl-cele-close").addEventListener("click",close);
      box.addEventListener("click",function(e){ if(e.target===box) close(); });
      setTimeout(close, 9000);
    })();</script>';
}


/* ---------------- DB order helpers ---------------- */
function order_insert(string $uid,int $cid,int $lid,string $gw,float $amt,string $cur,string $status,?string $txn,?string $email,?string $name,?string $err,?string $raw): void {
    // A link owned by a staff member carries their prefix: every sale through it is tagged automatically.
    $lp = db()->prepare('SELECT prefix_id, gw_account_id FROM payment_links WHERE id=?'); $lp->execute([$lid]);
    $lrow = $lp->fetch() ?: [];
    $pid = (int)($lrow['prefix_id'] ?? 0);
    // The account that actually charged (selected by link_resolve at the start of this request) wins over a
    // re-read of the link, so switching a link's gateway mid-checkout can't mislabel the order.
    $acct = gw_account_current() ?: (int)($lrow['gw_account_id'] ?? 0);
    $snap = $acct > 0 && in_array($gw, GW_CARD_PROVIDERS, true) ? gw_account_title($cid, $gw, $acct, false) : '';
    $stmt = db()->prepare('INSERT INTO orders (uid,company_id,link_id,gateway,amount,currency,status,txn_id,customer_email,customer_name,error_message,raw,prefix_id,gw_account_id,gw_account_name,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$uid,$cid,$lid,$gw,$amt,$cur,$status,$txn,$email,$name,$err,$raw,($pid > 0 ? $pid : null),$acct,$snap,gmdate('c')]);
    // Buyer's device / IP / location at checkout, so the signed authorization carries the
    // customer's IP even when the payment is confirmed later by a gateway webhook.
    try { db()->prepare('UPDATE orders SET checkout_ctx=? WHERE uid=?')->execute([json_encode(client_context()), $uid]); }
    catch (\Throwable $e) { error_log('[farepay checkout-ctx] '.$e->getMessage()); }
    if ($status === 'paid') specific_link_expire_for_order($uid);
}
function order_update(string $uid,string $status,?string $txn,?string $err,?string $raw): void {
    $stmt = db()->prepare('UPDATE orders SET status=?, txn_id=COALESCE(?,txn_id), error_message=?, raw=COALESCE(?,raw) WHERE uid=?');
    $stmt->execute([$status,$txn,$err,$raw,$uid]);
    if ($status === 'paid') specific_link_expire_for_order($uid);
    $br = paypal_breakdown_from_raw($raw) ?: stripe_breakdown_from_raw($raw); // PayPal captures / Stripe balance transactions carry gross, fee, net
    if ($br) db()->prepare('UPDATE orders SET fee_amount=?, net_amount=? WHERE uid=?')->execute([$br['fee'], $br['net'], $uid]);
    if ($status === 'paid') { try { order_fx_record($uid, $raw); } catch (Throwable $e) { error_log('[farepay fx] ' . $e->getMessage()); } }
}

/* True when this refund/void transaction id was already recorded on the order (e.g. the
 * refund was issued from FARE PAY and the gateway now echoes it back by webhook). */
function order_refund_seen(array $o, string $txn): bool {
    if ($txn === '') return false;
    if ((string)($o['refund_txn'] ?? '') === $txn) return true;
    $all = array_filter(array_map('trim', explode(',', (string)($o['refund_txns'] ?? ''))));
    return in_array($txn, $all, true);
}

/* Record a refund/void on an order: cumulative amount, status and EVERY refund txn id. */
function order_record_refund(array $o, float $thisAmt, string $txn): array {
    $orderTotal = round((float)$o['amount'], 2);
    $prev = round((float)($o['refunded_amount'] ?? 0), 2);
    $total = min($orderTotal, round($prev + max(0.0, $thisAmt), 2));
    $isFull = $total >= $orderTotal - 0.005;
    $ids = array_values(array_filter(array_map('trim', explode(',', (string)($o['refund_txns'] ?? '')))));
    if ($txn !== '' && !in_array($txn, $ids, true)) $ids[] = $txn;
    db()->prepare('UPDATE orders SET status=?, refunded_amount=?, refund_txn=?, refund_txns=?, refunded_at=? WHERE uid=?')
        ->execute([$isFull ? 'refunded' : 'partially_refunded', number_format($total, 2, '.', ''), $txn !== '' ? $txn : (string)($o['refund_txn'] ?? ''), implode(',', $ids), gmdate('c'), (string)$o['uid']]);
    return ['total' => $total, 'order_total' => $orderTotal, 'full' => $isFull];
}

/* Smart alert policy for a dispute update. The merchant is alerted ONCE when a chargeback
 * opens; later gateway updates (messages, status pings, retries) are applied silently. Only
 * two things re-alert: the dispute ESCALATES (inquiry -> chargeback / arbitration) or the
 * processor asks for MORE INFORMATION with a NEW response deadline. Both also re-open the
 * countdown (clear "responded"), because the merchant has a new action to take.
 * Returns ['alert' => bool, 'kind' => 'opened'|'escalated'|'more_info'|'silent', 'reopen' => bool]. */
function dispute_alert_decision(array $order, string $newStage, string $newStatus, string $newDue): array {
    $wasDisputed = (string)($order['status'] ?? '') === 'disputed';
    if (!$wasDisputed) return ['alert' => true, 'kind' => 'opened', 'reopen' => false];
    $outcome = strtolower(trim((string)($order['dispute_outcome'] ?? '')));
    $responded = trim((string)($order['dispute_responded_at'] ?? '')) !== '';
    $rank = ['INQUIRY' => 1, 'CHARGEBACK' => 2, 'PRE_ARBITRATION' => 3, 'ARBITRATION' => 4];
    $oldStage = strtoupper(trim((string)($order['dispute_stage'] ?? '')));
    $newStageU = strtoupper(trim($newStage));
    if ($newStageU !== '' && isset($rank[$newStageU]) && ($rank[$newStageU] > ($rank[$oldStage] ?? 0)) && $oldStage !== '') {
        return ['alert' => $outcome === '', 'kind' => 'escalated', 'reopen' => $outcome === ''];
    }
    $oldDue = trim((string)($order['dispute_due'] ?? ''));
    $dueTs = $newDue !== '' ? strtotime($newDue) : false;
    $oldDueTs = $oldDue !== '' ? strtotime($oldDue) : false;
    $needsResponse = in_array(strtoupper(trim($newStatus)), ['WAITING_FOR_SELLER_RESPONSE', 'NEEDS_RESPONSE'], true);
    if ($responded && $outcome === '' && $needsResponse && $dueTs !== false && ($oldDueTs === false || $dueTs > $oldDueTs + 3600)) {
        return ['alert' => true, 'kind' => 'more_info', 'reopen' => true];
    }
    return ['alert' => false, 'kind' => 'silent', 'reopen' => false];
}

/* Push for the two re-alert cases (escalation / more info requested). */
function push_notify_dispute_update(array $company, array $order, string $kind, string $newStage, string $due): void {
    try {
        if (!push_subs_get()) return;
        $amt = money((float)($order['amount'] ?? 0), (string)($order['currency'] ?? 'USD'));
        $who = trim((string)($order['customer_name'] ?? '')) ?: (string)($order['customer_email'] ?? 'Customer');
        $dueTxt = ($due !== '' && strtotime($due)) ? date('M j', strtotime($due)) : '';
        if ($kind === 'escalated') {
            $title = "\u{1F6A8} DISPUTE ESCALATED \u{00B7} " . $amt;
            $body = (string)$company['name'] . " \u{00B7} " . $who . "\nNow a " . strtolower(str_replace('_', ' ', $newStage)) . ($dueTxt !== '' ? " \u{00B7} respond by " . $dueTxt : '') . "\nTap to review and respond again";
        } else {
            $title = "\u{2139}\u{FE0F} MORE INFO REQUESTED \u{00B7} " . $amt;
            $body = (string)$company['name'] . " \u{00B7} " . $who . "\nThe processor needs more information" . ($dueTxt !== '' ? " \u{00B7} new deadline " . $dueTxt : '') . "\nTap to review";
        }
        push_send_all($title, $body, '/admin/chargeback/open/' . (string)$order['uid'], 'cb-' . (string)$order['uid'] . '-' . $kind, 'chargeback');
    } catch (\Throwable $e) { error_log('[farepay dispute-update push] ' . $e->getMessage()); }
}

/* Push once when a dispute is decided (won / lost). */
function push_notify_dispute_resolved(array $company, array $order, string $outcome): void {
    try {
        if (!push_subs_get()) return;
        $amt = money((float)($order['amount'] ?? 0), (string)($order['currency'] ?? 'USD'));
        $who = trim((string)($order['customer_name'] ?? '')) ?: (string)($order['customer_email'] ?? 'Customer');
        $title = $outcome === 'won' ? "\u{2705} DISPUTE WON \u{00B7} " . $amt : "\u{274C} DISPUTE LOST \u{00B7} " . $amt;
        $body = (string)$company['name'] . " \u{00B7} " . $who . "\n" . ($outcome === 'won' ? 'The funds stay with you. No further action needed.' : 'The funds were returned to the buyer. Revenue has been adjusted.');
        push_send_all($title, $body, '/admin/chargeback/open/' . (string)$order['uid'], 'cb-' . (string)$order['uid'] . '-resolved', 'chargeback');
    } catch (\Throwable $e) { error_log('[farepay dispute-resolved push] ' . $e->getMessage()); }
}

/* Gateway-agnostic: flag an order as a chargeback/dispute, store its details and
 * alert the merchant. Used by PayPal, Stripe and manual (NMI/Authorize.net/custom). */
function flag_order_disputed(array $company, array $order, array $d): void {
    $cid = (int)$company['id']; $uid = (string)$order['uid'];
    $reason   = (string)($d['reason'] ?? 'chargeback');
    $stage    = (string)($d['stage'] ?? '');
    $status   = (string)($d['status'] ?? '');
    $openedIso= (string)($d['opened'] ?? gmdate('c'));
    $dueIso   = (string)($d['due'] ?? '');
    $did      = (string)($d['dispute_id'] ?? '');
    $amountStr= (string)($d['amount_str'] ?? '');
    $gwLabel  = strtoupper((string)($order['gateway'] ?? 'gateway'));
    $decision = dispute_alert_decision($order, $stage, $status, $dueIso);
    $msg = 'CHARGEBACK/DISPUTE opened on '.$gwLabel.' - reason: '.$reason.($amountStr !== '' ? ', amount: '.$amountStr : '').($did !== '' ? ', dispute id: '.$did : '').($status !== '' ? ', status: '.$status : '');
    // Keep the stored stage/due when the update does not carry them (silent status pings).
    $stageSql = $stage !== '' ? '?' : 'COALESCE(dispute_stage,?)';
    $dueSql = $dueIso !== '' ? '?' : 'COALESCE(dispute_due,?)';
    $reopenSql = $decision['reopen'] ? ', dispute_responded_at=\'\'' : '';
    $msgSql = $decision['kind'] === 'silent' ? 'COALESCE(NULLIF(error_message,""),?)' : '?';
    $sql = 'UPDATE orders SET status="disputed", error_message='.$msgSql.', dispute_reason=?, dispute_stage='.$stageSql.', dispute_status=?, dispute_due='.$dueSql.', dispute_id=COALESCE(NULLIF(?,""),dispute_id), dispute_opened_at=COALESCE(NULLIF(dispute_opened_at,""),?)'.$reopenSql.' WHERE uid=?';
    $args = [$msg, $reason, $stage, $status, $dueIso, $did, $openedIso, $uid];
    if ($decision['kind'] === 'opened') {
        // First flag must win exactly once even if CREATED and UPDATED arrive together.
        $st = db()->prepare($sql . ' AND status<>"disputed"');
        $st->execute($args);
        if ($st->rowCount() === 0) { $decision = ['alert' => false, 'kind' => 'silent', 'reopen' => false]; db()->prepare($sql)->execute($args); }
    } else {
        db()->prepare($sql)->execute($args);
    }
    if (!empty($d['notify']) && $decision['alert']) {
        try {
            $st = db()->prepare('SELECT * FROM orders WHERE uid=? LIMIT 1');
            $st->execute([$uid]); $o = $st->fetch() ?: [];
            if ($decision['kind'] === 'opened') push_notify_chargeback($company, $o, $reason, $amountStr);
            else push_notify_dispute_update($company, $o, $decision['kind'], $stage, $dueIso);
            if ($o) chargeback_email_alert($company, $o, $decision['kind'], ['reason' => $reason, 'stage' => $stage, 'due' => $dueIso, 'dispute_id' => $did]);
        } catch (\Throwable $e) { error_log('[farepay chargeback-push] '.$e->getMessage()); }
    }
    $GLOBALS['__pl_last_dispute_decision'] = $decision;
}

/* Record a decided dispute (won / lost / refunded) coming from the gateway: sets the outcome
 * once, stops the countdown and alerts once. Returns a log note. */
function resolve_order_dispute(array $company, array $order, string $outcome, string $gwStatus, string $detail, bool $notify = true): string {
    $uid = (string)$order['uid'];
    $prev = strtolower(trim((string)($order['dispute_outcome'] ?? '')));
    $outcome = in_array($outcome, ['won', 'lost', 'refunded'], true) ? $outcome : '';
    db()->prepare('UPDATE orders SET error_message=?, dispute_status=?, dispute_outcome=CASE WHEN ?<>\'\' THEN ? ELSE dispute_outcome END, dispute_responded_at=COALESCE(NULLIF(dispute_responded_at,""),?) WHERE uid=?')
        ->execute([$detail, $gwStatus !== '' ? $gwStatus : 'RESOLVED', $outcome, $outcome, gmdate('c'), $uid]);
    if ($notify && $outcome !== '' && $outcome !== $prev && $outcome !== 'refunded') {
        push_notify_dispute_resolved($company, $order, $outcome);
        chargeback_email_alert($company, $order, $outcome);
    }
    return 'dispute resolved' . ($outcome !== '' ? ' - ' . strtoupper($outcome) : ' (' . ($gwStatus ?: 'closed') . ', outcome not stated - set Won/Lost on the Chargebacks page)');
}

/* Best-effort: detect a chargeback/dispute in a card-gateway webhook (Authorize.net /
 * NMI / custom), match it to an order by any transaction reference in the payload, then
 * flag + notify exactly like PayPal. Returns a log note, or null if not a dispute event. */
function webhook_try_gateway_dispute(?array $company, string $gateway, string $type, array $event): ?string {
    $isDispute = (bool)preg_match('/charge\s*back|chargeback|dispute|fraud/i', $type)
        || !empty($event['chargeback'])
        || strcasecmp((string)($event['event'] ?? ''), 'chargeback') === 0;
    if (!$isDispute) return null;
    $cands = [];
    foreach ([
        $event['transaction_id'] ?? null, $event['reference'] ?? null, $event['txn_id'] ?? null,
        $event['payload']['id'] ?? null, $event['payload']['transaction_id'] ?? null,
        $event['event_body']['transaction_id'] ?? null, $event['data']['transaction_id'] ?? null,
        $event['data']['object']['transaction_id'] ?? null,
    ] as $c) { $c = trim((string)$c); if ($c !== '') $cands[] = $c; }
    if (!$cands) return 'dispute event without a transaction reference';
    $cands = array_values(array_unique($cands));
    $ph = implode(',', array_fill(0, count($cands), '?'));
    $params = [$gateway]; foreach ($cands as $c) $params[] = $c;
    $where = 'gateway=? AND txn_id IN ('.$ph.')';
    if ($company) { $where = 'company_id=? AND '.$where; array_unshift($params, (int)$company['id']); }
    $sel = db()->prepare('SELECT * FROM orders WHERE '.$where.' ORDER BY id DESC LIMIT 1');
    $sel->execute($params);
    $order = $sel->fetch();
    if (!$order) return 'no matching order for dispute reference';
    if (!$company) $company = company_by_id((int)$order['company_id']);
    if (!$company) return 'company not found for dispute';
    $reason = strtoupper((string)($event['reason'] ?? ($event['reason_code'] ?? 'chargeback')));
    $amtRaw = (string)($event['amount'] ?? ($event['payload']['amount'] ?? ''));
    $amtStr = $amtRaw !== '' ? trim($amtRaw.' '.strtoupper((string)($order['currency'] ?? ''))) : money((float)$order['amount'], (string)$order['currency']);
    flag_order_disputed($company, $order, [
        'reason' => $reason, 'opened' => gmdate('c'), 'amount_str' => $amtStr,
        'dispute_id' => (string)($event['id'] ?? ($event['transaction_id'] ?? '')), 'notify' => true,
    ]);
    return 'chargeback flagged for '.$order['uid'];
}

/* Map a Stripe dispute reason code to the same vocabulary we use for display. */
function stripe_dispute_reason(string $code): string {
    $code = strtolower(trim($code));
    $map = [
        'fraudulent' => 'UNAUTHORISED',
        'product_not_received' => 'MERCHANDISE_OR_SERVICE_NOT_RECEIVED',
        'product_unacceptable' => 'MERCHANDISE_OR_SERVICE_NOT_AS_DESCRIBED',
        'subscription_canceled' => 'CANCELED_RECURRING_BILLING',
        'duplicate' => 'DUPLICATE_TRANSACTION',
        'credit_not_processed' => 'CREDIT_NOT_PROCESSED',
        'unrecognized' => 'UNAUTHORISED',
        'incorrect_account_details' => 'OTHER',
        'insufficient_funds' => 'OTHER',
        'general' => 'OTHER',
    ];
    return $map[$code] ?? strtoupper(str_replace(' ', '_', $code ?: 'chargeback'));
}

/* Apply a Stripe charge.dispute.* webhook: flag the order, set outcome on close. */
function webhook_apply_stripe_dispute(array $company, string $type, array $dispute): string {
    $cid = (int)$company['id'];
    $pi = (string)($dispute['payment_intent'] ?? '');
    $ch = (string)($dispute['charge'] ?? '');
    $ids = array_values(array_filter([$pi, $ch]));
    if (!$ids) return 'dispute without payment reference';
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $sel = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="stripe" AND txn_id IN ('.$ph.') ORDER BY id DESC LIMIT 1');
    $sel->execute(array_merge([$cid], $ids));
    $order = $sel->fetch();
    if (!$order) return 'no matching order for dispute';
    $reason = stripe_dispute_reason((string)($dispute['reason'] ?? ''));
    $amt = number_format(((int)($dispute['amount'] ?? 0)) / 100, 2).' '.strtoupper((string)($dispute['currency'] ?? ''));
    $opened = !empty($dispute['created']) ? gmdate('c', (int)$dispute['created']) : gmdate('c');
    $due = !empty($dispute['evidence_details']['due_by']) ? gmdate('c', (int)$dispute['evidence_details']['due_by']) : '';
    $dstatus = (string)($dispute['status'] ?? '');
    if ($type === 'charge.dispute.closed') {
        $outcome = $dstatus === 'won' ? 'won' : ($dstatus === 'lost' ? 'lost' : ($dstatus === 'warning_closed' ? 'won' : ''));
        return 'stripe ' . resolve_order_dispute($company, $order, $outcome, $dstatus, 'Stripe dispute '.(string)($dispute['id'] ?? '').' closed: '.$dstatus);
    }
    $stage = str_starts_with($dstatus, 'warning_') ? 'INQUIRY' : 'CHARGEBACK';
    flag_order_disputed($company, $order, [
        'reason' => $reason, 'stage' => $stage, 'status' => $dstatus === 'needs_response' ? 'NEEDS_RESPONSE' : strtoupper($dstatus), 'opened' => $opened, 'due' => $due,
        'dispute_id' => (string)($dispute['id'] ?? ''), 'amount_str' => trim($amt), 'notify' => true,
    ]);
    $dec = $GLOBALS['__pl_last_dispute_decision'] ?? ['kind' => 'opened'];
    return 'stripe dispute ' . $dec['kind'] . ' for ' . $order['uid'];
}

/* Email the merchant (and the SMTP admin inbox) when a payment attempt fails, so
 * they can follow up quickly to recover the sale. Best-effort, never throws. */
function notify_payment_failed(array $company, string $uid, string $reason, bool $held = false): void {
    try {
        if (!function_exists('smtp_configured') || !smtp_configured()) return;
        $st = db()->prepare('SELECT * FROM orders WHERE uid=?'); $st->execute([$uid]); $o = $st->fetch();
        if (!$o) return;
        $recips = [];
        $co = trim((string)($company['email'] ?? ''));
        if (filter_var($co, FILTER_VALIDATE_EMAIL)) $recips[] = $co;
        $adm = admin_copy_email();
        if ($adm !== '' && !in_array(strtolower($adm), array_map('strtolower', $recips), true)) $recips[] = $adm;
        if (!$recips) return;
        $amt  = money((float)$o['amount'], (string)$o['currency']);
        $cust = trim((string)($o['customer_name'] ?? '')) . ' <' . (string)($o['customer_email'] ?? '') . '>';
        $gw   = strtoupper((string)$o['gateway']);
        $when = date('M j, Y H:i', strtotime((string)($o['created_at'] ?? 'now'))) . ' UTC';
        $accent = $held ? '#d97706' : '#e11d48';
        $body = brand_email($company, brand_email_rows($company, ['Customer' => h($cust), 'Amount' => h($amt), 'Gateway' => h($gw), ($held ? 'Status' : 'Reason') => '<span style="color:'.$accent.'">'.h($reason).'</span>', 'When' => h($when), 'Reference' => h($uid)])
            . '<p style="color:#64748b;font-size:12px;margin-top:12px">'.($held ? 'Approve or decline it in the gateway dashboard - ' . brand_name() . ' will update the order automatically (webhook) or you can set its status manually.' : 'Tip: reach out to the customer to retry the payment and recover this sale.').'</p>',
            ['kicker' => $held ? 'Needs your attention' : 'Payment alert', 'title' => $held ? 'Payment on hold' : 'Payment failed', 'accent' => $accent, 'hero' => h($amt), 'heroLabel' => $held ? 'Approved, not yet captured' : 'Not collected',
             'intro' => $held ? 'A card payment on <b>'.h($company['name']).'</b> was approved but is <b>on hold</b> - it is NOT declined and NOT yet captured. Please review it in the gateway dashboard.' : 'A payment attempt on <b>'.h($company['name']).'</b> did not go through.']);
        foreach ($recips as $to) {
            mailer_enqueue($to, $company['name'].' Alerts', order_thread_subject($company, $o), $body, [], $company['name'], 'order-'.$uid);
        }
    } catch (Throwable $e) { error_log('[farepay alert] '.$e->getMessage()); }
}

/* ---------- PayPal hold alerts (phone push + e-mail) ----------
 * Stages: hold (PayPal put the payment under review), released (money arrived in the PayPal
 * balance), reversed (PayPal sent it back to the customer), declined (not released).
 * Each stage is sent once per order (deduped through webhook_log 'alert.hold.<stage>'). */
function hold_alert_sent(int $cid, string $uid, string $stage): bool {
    try {
        $st = db()->prepare("SELECT 1 FROM webhook_log WHERE company_id=? AND event_type=? AND event_id=? LIMIT 1");
        $st->execute([$cid, 'alert.hold.' . $stage, $uid]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}
function hold_alert_copy(array $company, string $stage, string $dur, string $net): ?array {
    $c = h((string)$company['name']);
    return [
        'hold' => ['emoji' => "\u{23F8}", 'push' => 'PAYMENT ON HOLD', 'pushBody' => 'PayPal is reviewing it - usually released within 24 h. Customer must NOT pay again.', 'kicker' => 'Needs your attention', 'title' => 'Payment on hold at PayPal', 'heroLabel' => 'Held by PayPal for review', 'accent' => '#d97706', 'kind' => 'info',
            'intro' => 'PayPal put a payment on <b>' . $c . '</b> under <b>security review</b>. The money is not lost and the customer must <b>not</b> pay again - PayPal usually releases it within 24 hours. ' . brand_name() . ' keeps checking and will alert you again when it is released or reversed.'],
        'released' => ['emoji' => "\u{1F513}", 'push' => 'HOLD RELEASED', 'pushBody' => 'PayPal released the held payment' . ($dur !== '' ? ' after ' . $dur : '') . ($net !== '' ? ' - net ' . $net . ' now in your PayPal balance' : ''), 'kicker' => 'Good news', 'title' => 'Hold released - payment completed', 'heroLabel' => 'Now in your PayPal balance', 'accent' => '#059669', 'kind' => 'sale',
            'intro' => 'PayPal has <b>released</b> the payment it was holding on <b>' . $c . '</b>' . ($dur !== '' ? ' after about <b>' . h($dur) . '</b>' : '') . '. The order is now marked <b>Paid</b> (shown as "Hold released") and the receipt / invoice have been issued.'],
        'reversed' => ['emoji' => "\u{21A9}", 'push' => 'PAYMENT REVERSED', 'pushBody' => 'PayPal reversed the held payment - the money went back to the customer.', 'kicker' => 'Payment alert', 'title' => 'Payment reversed by PayPal', 'heroLabel' => 'Returned to the customer', 'accent' => '#e11d48', 'kind' => 'info',
            'intro' => 'PayPal did <b>not</b> release the held payment on <b>' . $c . '</b> - it was <b>reversed</b> and the money went back to the customer. The order is marked "Reversed - by PayPal". If the customer still owes you, send them a new payment link.'],
        'declined' => ['emoji' => "\u{26D4}", 'push' => 'HELD PAYMENT DECLINED', 'pushBody' => 'PayPal did not release the held payment.', 'kicker' => 'Payment alert', 'title' => 'Held payment declined', 'heroLabel' => 'Not collected', 'accent' => '#e11d48', 'kind' => 'info',
            'intro' => 'PayPal reviewed the held payment on <b>' . $c . '</b> and <b>declined</b> it - nothing was collected. The order is marked Failed; send the customer a new payment link if needed.'],
    ][$stage] ?? null;
}
function notify_paypal_hold(array $company, array $order, string $stage, array $x = []): array {
    $dry = !empty($x['dry']);
    try {
        $cid = (int)$company['id']; $uid = (string)($order['uid'] ?? '');
        if ($uid === '' || (!$dry && hold_alert_sent($cid, $uid, $stage))) return ['sent' => false, 'why' => 'already sent'];
        $st = db()->prepare('SELECT * FROM orders WHERE uid=?'); $st->execute([$uid]); $o = $st->fetch() ?: $order;
        $cur = (string)($o['currency'] ?? 'USD');
        $amt = money((float)$o['amount'], $cur);
        $who = trim((string)($o['customer_name'] ?? '')) ?: (string)($o['customer_email'] ?? 'Customer');
        $email = trim((string)($o['customer_email'] ?? ''));
        $heldSince = strtotime((string)($o['created_at'] ?? 'now')) ?: time();
        $relAt = strtotime((string)($x['released_at'] ?? ($o['hold_released_at'] ?? 'now'))) ?: time();
        $dur = $stage !== 'hold' ? hold_duration_label($heldSince, $relAt) : '';
        $fee = ($o['fee_amount'] ?? null) !== null && $o['fee_amount'] !== '' ? money((float)$o['fee_amount'], $cur) : '';
        $net = ($o['net_amount'] ?? null) !== null && $o['net_amount'] !== '' ? money((float)$o['net_amount'], $cur) : '';
        $cfg = hold_alert_copy($company, $stage, $dur, $net);
        if (!$cfg) return ['sent' => false, 'why' => 'unknown stage'];
        if ($stage === 'hold' && stripos((string)($o['error_message'] ?? ''), 'waiting for you to accept') !== false) {
            $cfg = ['push' => 'ACCEPT ' . strtoupper($cur) . ' PAYMENT IN PAYPAL', 'pushBody' => 'The customer paid in ' . strtoupper($cur) . '. PayPal waits for you to press Accept in PayPal Activity. Customer must NOT pay again.',
                'title' => 'Accept this ' . strtoupper($cur) . ' payment in PayPal', 'heroLabel' => 'Waiting for your Accept in PayPal',
                'intro' => 'The customer paid <b>' . h($amt) . '</b> on <b>' . h((string)$company['name']) . '</b>, but this PayPal account is set to <b>ask before taking ' . h(strtoupper($cur)) . '</b>. Open PayPal &gt; <b>Activity</b>, find this payment and press <b>Accept</b> &mdash; ' . brand_name() . ' marks it Paid automatically as soon as you do. To accept ' . h(strtoupper($cur)) . ' automatically from now on: PayPal &gt; Account Settings &gt; Payment preferences &gt; Block payments &gt; Update &gt; "Allow payments sent to me in a currency I do not hold" = <b>Yes, accept and convert them to U.S. Dollars</b>. The customer must <b>not</b> pay again.'] + $cfg;
        }
        $url = '/admin/company/' . $cid . '/txn/' . $uid;
        $txn = (string)($o['txn_id'] ?? '');
        $sentVia = [];
        $pushTitle = $cfg['emoji'] . ' ' . $cfg['push'] . " \u{00B7} " . $amt;
        if (!$dry && push_subs_get()) {
            push_send_all($cfg['emoji'] . ' ' . $cfg['push'] . " \u{00B7} " . $amt, implode("\n", array_filter([(string)$company['name'] . " \u{00B7} " . $who, $email !== '' && strcasecmp($email, $who) !== 0 ? $email : '', $cfg['pushBody'], 'Tap to open the transaction'])), $url, 'hold-' . $uid, $cfg['kind']);
            $sentVia[] = 'push';
        }
        $recips = []; $body = '';
        if (smtp_configured()) {
            $co = trim((string)($company['email'] ?? ''));
            if (filter_var($co, FILTER_VALIDATE_EMAIL)) $recips[] = $co;
            $adm = admin_copy_email();
            if ($adm !== '' && !in_array(strtolower($adm), array_map('strtolower', $recips), true)) $recips[] = $adm;
            $rows = ['Customer' => h($who) . ($email !== '' ? ' &lt;' . h($email) . '&gt;' : ''), 'Amount' => h($amt), 'Gateway' => 'PayPal' . ($txn !== '' ? ' &middot; txn ' . h($txn) : ''), 'Held since' => h(date('M j, Y H:i', $heldSince) . ' UTC')];
            if ($stage === 'hold') $rows['Expected'] = 'PayPal usually decides within 24 hours - no action needed from you';
            if ($stage === 'released') { $rows['Released'] = h(date('M j, Y H:i', $relAt) . ' UTC') . ($dur !== '' ? ' (after ' . h($dur) . ')' : ''); if ($fee !== '') $rows['PayPal fee'] = h($fee); if ($net !== '') $rows['Net received'] = '<b style="color:#059669">' . h($net) . '</b>'; }
            if ($stage === 'reversed') $rows['Reversed'] = h(date('M j, Y H:i', $relAt) . ' UTC');
            $body = brand_email($company, brand_email_rows($company, $rows) . '<p style="margin-top:14px"><a href="' . h(rtrim(base_url(), '/') . $url) . '" style="color:' . $cfg['accent'] . ';font-weight:bold">Open the transaction in ' . brand_name() . ' &rarr;</a></p>',
                ['kicker' => $cfg['kicker'], 'title' => $cfg['title'], 'accent' => $cfg['accent'], 'hero' => h($amt), 'heroLabel' => $cfg['heroLabel'], 'intro' => $cfg['intro']]);
            $subject = $cfg['title'] . ' - ' . order_thread_subject($company, $o);
            if (!$dry) foreach ($recips as $to) mailer_enqueue($to, $company['name'] . ' Alerts', $subject, $body, [], $company['name'], 'order-' . $uid);
            if ($recips) $sentVia[] = 'e-mail to ' . implode(', ', $recips);
        }
        if (!$dry) webhook_log($cid, 'paypal', 'alert.hold.' . $stage, $uid, 'ok', $cfg['title'] . ' - alert sent (' . ($sentVia ? implode(' + ', $sentVia) : 'no channel configured') . ').');
        return ['sent' => !$dry, 'push_title' => $pushTitle, 'push_body' => $cfg['pushBody'], 'email_title' => $cfg['title'], 'email_subject' => $cfg['title'] . ' - ' . order_thread_subject($company, $o), 'recipients' => $recips, 'html' => $body, 'via' => $sentVia];
    } catch (Throwable $e) { error_log('[farepay hold-alert] ' . $e->getMessage()); return ['sent' => false, 'why' => $e->getMessage()]; }
}

/* Customer-facing decline notice: tells the buyer their payment was declined,
 * the reason, and asks them to authorize with their bank and retry. */
function notify_customer_declined(array $company, string $uid, string $reason, string $retryUrl): void {
    try {
        if (!function_exists('smtp_configured') || !smtp_configured()) return;
        $st = db()->prepare('SELECT * FROM orders WHERE uid=?'); $st->execute([$uid]); $o = $st->fetch();
        if (!$o) return;
        $to = trim((string)($o['customer_email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $name = trim((string)($o['customer_name'] ?? '')) ?: 'there';
        $amt  = money((float)$o['amount'], (string)$o['currency']);
        $dx = decline_info($o);
        $nt = decline_customer_notice($dx, $company, $o);
        $reason = $nt['why'] !== '' ? $nt['why'] : (trim($reason) ?: 'Your bank declined this payment.');
        $steps = '';
        foreach ($nt['steps'] as $stp) $steps .= '<li style="margin:0 0 4px">'.h($stp).'</li>';
        $retryUrl .= (str_contains($retryUrl, '?') ? '&' : '?') . 'retry=' . rawurlencode($uid);
        $body = brand_email($company,
            '<div style="margin:0 0 14px;padding:12px 14px;border:1px solid #fecdd3;background:#fff1f2;border-radius:10px">'
            . '<div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#e11d48;font-weight:700;margin-bottom:4px">Reason</div>'
            . ($nt['card'] !== '' ? '<div style="color:#9f1239;font-weight:700;margin-bottom:4px">'.h($nt['card']).'</div>' : '')
            . '<div style="color:#be123c;font-weight:700">'.h($reason).'</div>'
            . ($nt['exact'] !== '' ? '<div style="color:#be123c;font-size:13px;margin-top:6px"><b>Reason given by your bank:</b> '.h($nt['exact']).'</div>' : '')
            . '</div>'
            . (($aiTxt = (function () use ($dx, $o) { try { return decline_ai_advice($dx, $o, false); } catch (\Throwable $e) { return ''; } })()) !== '' ? '<p style="margin:0 0 12px;padding:10px 12px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;color:#0c4a6e"><b>What this means:</b> '.h($aiTxt).'</p>' : '')
            . '<p style="margin:0 0 6px"><b>How to get this payment approved:</b></p><ol style="margin:0 0 12px;padding-left:20px">'.$steps.'</ol>'
            . brand_email_button($company, 'Retry your payment', $retryUrl),
            ['kicker' => 'Payment declined', 'title' => 'Your payment was declined', 'accent' => '#e11d48', 'hero' => h($amt), 'heroLabel' => 'Not charged',
             'intro' => 'Hi '.h($name).', we were unable to process your payment of <b>'.h($amt).'</b> to <b>'.h($company['name']).'</b>.',
             'preheader' => 'Your payment of '.$amt.' to '.$company['name'].' was declined - please retry']);
        mailer_enqueue($to, $name, 'Payment declined - '.$company['name'].' - '.$amt, $body, [], (string)$company['name'], 'order-'.$uid); // customer sees the store, never the payment service
        mail_queue_drain_deferred();
    } catch (Throwable $e) { error_log('[farepay decline-mail] '.$e->getMessage()); }
}

/* ---------------- Webhooks ---------------- */

/* Extract the original capture id from a PAYMENT.CAPTURE.REFUNDED resource. The
 * refund resource carries the capture in its "up" link (…/captures/{id}), with a
 * related_ids fallback. Our orders store the capture id as txn_id. */
function paypal_refund_capture_id(array $resource): string {
    $cid = (string)($resource['supplementary_data']['related_ids']['capture_id'] ?? '');
    if ($cid !== '') return $cid;
    foreach (($resource['links'] ?? []) as $l) {
        if (($l['rel'] ?? '') === 'up' && !empty($l['href']) && strpos($l['href'], '/captures/') !== false) {
            $path = (string)parse_url($l['href'], PHP_URL_PATH);
            return basename($path);
        }
    }
    return '';
}

/* Apply a PayPal refund (issued from the PayPal dashboard or elsewhere) to our
 * order: sets the cumulative refunded amount and flips status to "refunded" when
 * fully refunded, otherwise leaves it "paid" (partial). Idempotent - safe to run
 * again (uses PayPal's cumulative total). Returns a short note for the log. */
function webhook_apply_paypal_refund(int $cid, string $captureId, array $resource, string $refundId): string {
    if ($captureId === '') return 'Refund received but capture id missing';
    $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND txn_id=? AND gateway="paypal" LIMIT 1');
    $st->execute([$cid, $captureId]);
    $o = $st->fetch();
    if (!$o) return 'Refund for unknown order (capture '.$captureId.')';
    $orderTotal = round((float)$o['amount'], 2);
    $cur = (string)($o['currency'] ?: 'USD');
    $totalRefunded = null;
    $tr = $resource['seller_payable_breakdown']['total_refunded_amount']['value'] ?? null;
    if ($tr !== null) {
        $totalRefunded = round((float)$tr, 2);
    } else {
        $thisAmt = round((float)($resource['amount']['value'] ?? 0), 2);
        $totalRefunded = round((float)($o['refunded_amount'] ?? 0) + $thisAmt, 2);
    }
    if ($totalRefunded <= 0) $totalRefunded = $orderTotal; // safety: full refund with no amount echoed
    if ($totalRefunded > $orderTotal) $totalRefunded = $orderTotal;
    $isFull = $totalRefunded >= $orderTotal - 0.005;
    $outside = !order_refund_seen($o, $refundId) && $totalRefunded > round((float)($o['refunded_amount'] ?? 0), 2) + 0.005;
    db()->prepare('UPDATE orders SET status=?, refunded_amount=?, refund_txn=?, refunded_at=? WHERE uid=?')
        ->execute([$isFull ? 'refunded' : 'partially_refunded', number_format($totalRefunded, 2, '.', ''), $refundId, gmdate('c'), $o['uid']]);
    if ($outside) cba_gateway_refund($cid, $o, 'paypal', $refundId, round($totalRefunded - (float)($o['refunded_amount'] ?? 0), 2));
    return ($isFull ? 'Full refund' : 'Partial refund').' applied - '.money($totalRefunded, $cur).' of '.money($orderTotal, $cur).' (via PayPal dashboard)';
}

/* Apply a Stripe refund event to our order (idempotent, uses cumulative
 * amount_refunded from the charge object). Returns a short note for the log. */
function webhook_apply_stripe_refund(int $cid, array $obj): string {
    // The object may be a charge (charge.refunded) or a refund (refund.*).
    $pi = (string)($obj['payment_intent'] ?? '');
    $chargeId = (string)($obj['id'] ?? '');
    $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="stripe" AND (txn_id=? OR txn_id=?) LIMIT 1');
    $st->execute([$cid, $pi !== '' ? $pi : $chargeId, $chargeId]);
    $o = $st->fetch();
    if (!$o) return 'Refund for unknown Stripe order';
    $orderTotal = round((float)$o['amount'], 2);
    $cur = (string)($o['currency'] ?: 'USD');
    $minor = (int)($obj['amount_refunded'] ?? 0);
    $totalRefunded = $minor > 0 ? round($minor / (in_array(strtolower($cur), ['jpy','krw'], true) ? 1 : 100), 2) : $orderTotal;
    if ($totalRefunded > $orderTotal) $totalRefunded = $orderTotal;
    $isFull = $totalRefunded >= $orderTotal - 0.005;
    $refundId = ($obj['object'] ?? '') === 'refund' ? $chargeId : (string)($obj['refunds']['data'][0]['id'] ?? '');
    $outside = !order_refund_seen($o, $refundId) && $totalRefunded > round((float)($o['refunded_amount'] ?? 0), 2) + 0.005;
    db()->prepare('UPDATE orders SET status=?, refunded_amount=?, refund_txn=?, refunded_at=? WHERE uid=?')
        ->execute([$isFull ? 'refunded' : 'partially_refunded', number_format($totalRefunded, 2, '.', ''), $chargeId, gmdate('c'), $o['uid']]);
    if ($outside) cba_gateway_refund($cid, $o, 'stripe', $refundId, round($totalRefunded - (float)($o['refunded_amount'] ?? 0), 2));
    return ($isFull ? 'Full refund' : 'Partial refund').' applied - '.money($totalRefunded, $cur).' of '.money($orderTotal, $cur).' (via Stripe)';
}

function webhook_route(array $seg): void {
    // Gateways expect a fast acknowledgement: never spend webhook time on the AI letter
    // (the background heal writes it right after the documents are filed).
    inline_ai_budget(0);
    $gateway = $seg[1] ?? '';
    $slug = $seg[2] ?? '';
    // Per-account URL: /webhook/{gateway}/{slug}/a{accountId} (extra gateway accounts).
    $acctSeg = (string)($seg[3] ?? '');
    $acct = preg_match('/^a(\d+)$/', $acctSeg, $am) ? (int)$am[1] : 0;
    $raw = file_get_contents('php://input');
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $event = json_decode($raw, true) ?: [];
    // Common webhook URL (no company slug): resolve the company from the event.
    $company = $slug !== '' ? company_by_slug($slug) : null;
    if ($company && $acct > 0) {
        $arow = gw_account_get((int)$company['id'], $acct);
        if (!$arow || (string)$arow['provider'] !== $gateway) { webhook_log((int)$company['id'], $gateway, '', '', 'invalid', ($arow ? 'Gateway account a' . $acct . ' is a ' . $arow['provider'] . ' account, not ' . $gateway : 'Unknown gateway account a' . $acct . ' in webhook URL')); http_response_code(404); exit('unknown account'); }
    }
    gw_account_use($acct);

    // Opened in a browser (GET, no payload): show a readable status page instead of
    // "invalid" so the URL can be checked and pasted with confidence.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && trim((string)$raw) === '') { webhook_status_page($gateway, $slug, $company, $acct); return; }
    // Empty POST = reachability ping (Authorize.Net pings the URL when a webhook is saved
    // or tested; Stripe/PayPal dashboards do similar). Must answer 200 or the save fails.
    if (trim((string)$raw) === '') {
        webhook_log($company ? (int)$company['id'] : 0, $gateway, 'ping', 'ping-' . substr(md5((string)microtime(true)), 0, 8), 'ok', 'Reachability ping answered 200' . ($company ? '' : ' (no company slug in URL)'));
        header('Content-Type: application/json'); http_response_code(200); echo json_encode(['ok' => true, 'ping' => true]); exit;
    }

    if ($gateway === 'stripe') {
        $eid = (string)($event['id'] ?? md5($raw));
        $type = (string)($event['type'] ?? '');
        if (!$company) { webhook_log(0,'stripe',$type,$eid,'no_company','Stripe webhook needs the /webhook/stripe/{slug} URL'); http_response_code(404); exit('no company'); }
        $cid = (int)$company['id'];
        $mode = gw_mode($cid);
        $sig = $headers['Stripe-Signature'] ?? ($headers['stripe-signature'] ?? '');
        $whsec = trim((string)gws_get($cid, 'stripe_whsec_' . $mode, ''));
        if ($whsec === '' || !stripe_verify_webhook($raw, (string)$sig, $whsec)) {
            webhook_log($cid,'stripe',$type,$eid,'invalid','Signature verification failed'); http_response_code(400); exit('invalid');
        }
        if (!webhook_claim($cid,'stripe',$eid)) { webhook_log($cid,'stripe',$type,$eid,'duplicate','Already received'); http_response_code(200); exit('dup'); }
        $obj = $event['data']['object'] ?? [];
        $note = 'ignored '.$type;
        if ($type === 'payment_intent.succeeded') {
            $uid = (string)($obj['metadata']['order_uid'] ?? '');
            if ($uid !== '') {
                $st = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=? AND gateway="stripe" LIMIT 1');
                $st->execute([$uid, $cid]); $o = $st->fetch();
                if ($o && $o['status'] !== 'paid') { stripe_confirm_paid($company, $o, $obj); $note = 'order paid: '.$uid; }
                else $note = 'already handled: '.$uid;
            }
        } elseif ($type === 'payment_intent.payment_failed') {
            $uid = (string)($obj['metadata']['order_uid'] ?? '');
            if ($uid !== '') {
                // Never downgrade a paid order: Stripe may deliver an earlier attempt's failure after the success.
                $st = db()->prepare('SELECT status FROM orders WHERE uid=? AND company_id=? AND gateway="stripe" LIMIT 1');
                $st->execute([$uid, $cid]); $cur = (string)($st->fetchColumn() ?: '');
                if ($cur === 'pending') { order_update($uid, 'failed', null, (string)($obj['last_payment_error']['message'] ?? 'Payment failed'), json_encode($obj)); $note = 'order failed: '.$uid; }
                else $note = 'failure ignored (order is '.($cur ?: 'unknown').'): '.$uid;
            }
        } elseif (in_array($type, ['charge.refunded','refund.updated','refund.created'], true)) {
            $note = webhook_apply_stripe_refund($cid, $obj);
        } elseif (strpos($type, 'charge.dispute.') === 0) {
            $note = webhook_apply_stripe_dispute($company, $type, $obj);
        }
        webhook_log($cid,'stripe',$type,$eid,'ok',$note);
        http_response_code(200); exit('ok');
    }

    if ($gateway === 'paypal') {
        $type = $event['event_type'] ?? '';
        $eid = (string)($event['id'] ?? '');
        $resource = $event['resource'] ?? [];
        $isRefund = $type === 'PAYMENT.CAPTURE.REFUNDED';
        // We store the CAPTURE id as the order txn_id. For refund events the capture
        // id lives in the resource "up" link; for payment events it is resource.id
        // (with the order id available in supplementary_data as a fallback).
        $captureId = $isRefund
            ? paypal_refund_capture_id($resource)
            : (string)($resource['id'] ?? '');
        $orderId = (string)($resource['supplementary_data']['related_ids']['order_id'] ?? '');
        $matchIds = array_values(array_filter([$captureId, $orderId]));
        // Dispute / chargeback events carry the capture id(s) under disputed_transactions.
        $isDispute = strpos((string)$type, 'CUSTOMER.DISPUTE') === 0;
        if ($isDispute) {
            $dc = [];
            foreach (($resource['disputed_transactions'] ?? []) as $dt) {
                $sid = (string)($dt['seller_transaction_id'] ?? '');
                if ($sid !== '') { $dc[] = $sid; }
            }
            $matchIds = array_values(array_filter($dc));
        }
        if (!$company && $matchIds) {
            $ph = implode(',', array_fill(0, count($matchIds), '?'));
            $q = db()->prepare('SELECT company_id FROM orders WHERE txn_id IN ('.$ph.') LIMIT 1');
            $q->execute($matchIds);
            $fc = (int)($q->fetchColumn() ?: 0);
            if ($fc) $company = company_by_id($fc);
        }
        // Shared URL + a sale FARE PAY does not know (e.g. a dispute on a PayPal payment made
        // outside FARE PAY): find the company by PayPal merchant id, then by signature.
        $GLOBALS['__pl_pp_verified'] = 0;
        if (!$company && $isDispute) $company = pp_webhook_resolve_company(is_array($resource) ? $resource : [], $raw, $headers);
        if (!$company) { webhook_log(0,'paypal',$type,$eid,'no_company','Could not resolve company from event'); http_response_code(404); exit('no company'); }
        $cid = (int)$company['id'];
        if ((int)$GLOBALS['__pl_pp_verified'] !== $cid && !paypal_verify_webhook($cid, $raw, $headers)) { webhook_log($cid,'paypal',$type,$eid,'invalid','Signature verification failed'); http_response_code(400); exit('invalid'); }
        pp_remember_host();
        if (!webhook_claim($cid,'paypal',$eid)) { webhook_log($cid,'paypal',$type,$eid,'duplicate','Already received'); http_response_code(200); exit('dup'); }
        $note = '';
        if ($isRefund) {
            $note = webhook_apply_paypal_refund($cid, $captureId, $resource, $eid);
        } elseif ($type === 'PAYMENT.CAPTURE.COMPLETED' && $matchIds) {
            // Only a COMPLETED capture means money actually moved. CHECKOUT.ORDER.APPROVED
            // just means the buyer approved - the capture can still be declined - so it
            // must NOT mark the order paid.
            $ph = implode(',', array_fill(0, count($matchIds), '?'));
            // Only orders whose amount AND currency equal what PayPal took become paid.
            $got = paypal_captured_amount(is_array($resource) ? $resource : []);
            $amtSql = $got ? ' AND UPPER(currency)=? AND ABS(amount-?)<0.005' : '';
            $amtArgs = $got ? [$got[1], $got[0]] : [];
            if ($got) {
                $bad = db()->prepare('SELECT * FROM orders WHERE company_id=? AND status!="paid" AND status!="refunded" AND txn_id IN ('.$ph.') AND NOT (UPPER(currency)=? AND ABS(amount-?)<0.005)');
                $bad->execute(array_merge([$cid], $matchIds, $amtArgs));
                foreach ($bad->fetchAll() as $bo) {
                    $why = paypal_amount_mismatch($bo, $resource);
                    db()->prepare('UPDATE orders SET status="pending", error_message=? WHERE uid=?')->execute(['Check in PayPal before treating as paid: ' . $why, (string)$bo['uid']]);
                    webhook_log($cid, 'paypal', 'capture.amount_mismatch', (string)$bo['uid'], 'error', $why);
                    try { notify_payment_failed($company, (string)$bo['uid'], 'AMOUNT / CURRENCY MISMATCH - ' . $why, true); } catch (Throwable $e) { error_log('[farepay pp-mismatch] ' . $e->getMessage()); }
                }
            }
            // Capture the uids we are about to flip so we can generate their documents/emails.
            $sel = db()->prepare('SELECT uid FROM orders WHERE company_id=? AND status!="paid" AND status!="refunded" AND txn_id IN ('.$ph.')'.$amtSql);
            $sel->execute(array_merge([$cid], $matchIds, $amtArgs));
            $flipUids = $sel->fetchAll(PDO::FETCH_COLUMN);
            $relAt = (string)($resource['update_time'] ?? ($event['create_time'] ?? gmdate('c')));
            $heldSel = db()->prepare('SELECT * FROM orders WHERE company_id=? AND status!="paid" AND status!="refunded" AND error_message LIKE "On hold%" AND txn_id IN ('.$ph.')'.$amtSql); $heldSel->execute(array_merge([$cid], $matchIds, $amtArgs));
            $heldRows = $heldSel->fetchAll();
            db()->prepare('UPDATE orders SET status="paid", hold_released_at=CASE WHEN error_message LIKE "On hold%" THEN ? ELSE hold_released_at END, error_message=CASE WHEN error_message LIKE "On hold%" THEN NULL ELSE error_message END WHERE company_id=? AND status!="paid" AND status!="refunded" AND txn_id IN ('.$ph.')'.$amtSql)
                ->execute(array_merge([$relAt, $cid], $matchIds, $amtArgs));
            foreach ($flipUids as $fu) { try { order_fx_record((string)$fu, json_encode($resource ?: [])); } catch (Throwable $e) {} }
            foreach ($heldRows as $ho) {
                order_update((string)$ho['uid'], 'paid', null, null, json_encode($resource ?: [])); // stores PayPal fee / net from the capture
                notify_paypal_hold($company, $ho, 'released', ['released_at' => $relAt]);
            }
            foreach ($flipUids as $fu) specific_link_expire_for_order((string)$fu);
            // Generate receipt/invoice + send company & admin copies for webhook-confirmed payments.
            foreach ($flipUids as $fu) {
                try { fulfil_paid_order($cid, (string)$fu); } catch (Throwable $e) { error_log('[farepay webhook-fulfil] '.$e->getMessage()); }
            }
            $note = $flipUids ? ('fulfilled '.count($flipUids).' order(s)') : 'no matching pending order';
        } elseif ($type === 'PAYMENT.CAPTURE.PENDING' && $matchIds) {
            // PayPal placed the capture under review / on hold (usually cleared in ~24h).
            // Keep it as pending with a clear hold note + the raw reason so the panel shows
            // "On hold - PayPal review" instead of a misleading "Failed".
            $ph = implode(',', array_fill(0, count($matchIds), '?'));
            $upd = db()->prepare('UPDATE orders SET status="pending", error_message=?, raw=? WHERE company_id=? AND status NOT IN ("paid","refunded") AND txn_id IN ('.$ph.')');
            $curSel = db()->prepare('SELECT currency FROM orders WHERE company_id=? AND txn_id IN ('.$ph.') LIMIT 1'); $curSel->execute(array_merge([$cid], $matchIds));
            $upd->execute(array_merge([paypal_hold_note((array)($resource ?: []), (string)($curSel->fetchColumn() ?: ($resource['amount']['currency_code'] ?? 'USD'))), json_encode($resource ?: []), $cid], $matchIds));
            $note = 'on hold - PayPal review ('.$upd->rowCount().' order(s))';
            $sel = db()->prepare('SELECT * FROM orders WHERE company_id=? AND status="pending" AND txn_id IN ('.$ph.')'); $sel->execute(array_merge([$cid], $matchIds));
            foreach ($sel->fetchAll() as $ho) notify_paypal_hold($company, $ho, 'hold');
        } elseif ($type === 'PAYMENT.CAPTURE.REVERSED' && $matchIds) {
            // PayPal reversed the capture (e.g. a held payment it decided not to release).
            $ph = implode(',', array_fill(0, count($matchIds), '?'));
            $sel = db()->prepare('SELECT * FROM orders WHERE company_id=? AND status NOT IN ("refunded","disputed") AND txn_id IN ('.$ph.')');
            $sel->execute(array_merge([$cid], $matchIds));
            $n = 0;
            foreach ($sel->fetchAll() as $ro) {
                db()->prepare('UPDATE orders SET status="refunded", refunded_amount=?, refunded_at=?, error_message=?, refund_txn=COALESCE(refund_txn,?) WHERE uid=?')
                    ->execute([number_format((float)$ro['amount'], 2, '.', ''), gmdate('c'), 'Reversed by PayPal - the money went back to the customer (' . date('M j, Y') . ').', $eid, (string)$ro['uid']]);
                if (stripos((string)($ro['error_message'] ?? ''), 'On hold') === 0) notify_paypal_hold($company, $ro, 'reversed', ['released_at' => gmdate('c')]);
                $n++;
            }
            $note = 'reversed by PayPal ('.$n.' order(s))';
        } elseif (in_array($type, ['PAYMENT.CAPTURE.DENIED','PAYMENT.CAPTURE.DECLINED'], true) && $matchIds) {
            $ph = implode(',', array_fill(0, count($matchIds), '?'));
            $heldSel = db()->prepare('SELECT * FROM orders WHERE company_id=? AND status NOT IN ("paid","refunded") AND error_message LIKE "On hold%" AND txn_id IN ('.$ph.')'); $heldSel->execute(array_merge([$cid], $matchIds));
            $heldRows = $heldSel->fetchAll();
            $dx = decline_explain('paypal', is_array($resource) ? $resource : [], 'Your bank did not approve this card payment.', ['status' => 'failed', 'company_id' => $cid, 'gateway' => 'paypal']);
            $hasPr = !empty($resource['processor_response']);
            $upd = db()->prepare('UPDATE orders SET status="failed", error_message=?'.($hasPr ? ', raw=CASE WHEN raw IS NULL OR raw NOT LIKE \'%processor_response%\' THEN ? ELSE raw END' : '').' WHERE company_id=? AND status NOT IN ("paid","refunded") AND txn_id IN ('.$ph.')');
            $upd->execute(array_merge([$dx['kind'] !== '' ? $dx['customer_why'] : 'Your bank did not approve this card payment.'], $hasPr ? [json_encode($resource)] : [], [$cid], $matchIds));
            $note = 'declined ('.$upd->rowCount().' order(s))';
            foreach ($heldRows as $ho) notify_paypal_hold($company, $ho, 'declined');
        } elseif ($isDispute) {
            // Chargeback / dispute: one shared routine with the 10-minute PayPal sync (lib/disputes.php)
            // - flags the sale (or records a dispute on a non-FARE PAY payment) and alerts once.
            $note = pp_dispute_apply($company, is_array($resource) ? $resource : [], false, 'webhook')['note'];
        }
        // Straggler sweep: heal any earlier paid order whose documents/email never
        // completed (host-agnostic - runs on every real PayPal event, not a page load).
        try { fulfil_unfinished_orders(5); } catch (Throwable $e) { error_log('[farepay webhook-heal] '.$e->getMessage()); }
        webhook_log($cid,'paypal',$type,$eid,'ok',$note);
        mail_queue_drain_deferred(); // after the reply: send alert emails + run the due PayPal dispute sync
        http_response_code(200); exit('ok');
    }

    if ($gateway === 'authnet') {
        $type = (string)($event['eventType'] ?? '');
        $eid = (string)($event['notificationId'] ?? ($event['webhookId'] ?? md5($raw)));
        $sig = (string)($headers['X-ANET-Signature'] ?? ($headers['x-anet-signature'] ?? ($_SERVER['HTTP_X_ANET_SIGNATURE'] ?? '')));
        // Resolve company + gateway account by signature: the URL's account first, then every
        // account of the company (so the plain company URL keeps working for all accounts), then
        // every enabled company when the shared URL (no slug) is used.
        $company = webhook_match_account('authnet', $company, $acct, fn(int $c) => authnet_verify_webhook($c, $raw, $sig));
        if (!$company) {
            $cHint = $slug !== '' ? company_by_slug($slug) : null;
            $why = !$cHint ? 'Unknown company in webhook URL'
                : ($sig === '' ? 'No X-ANET-Signature header (not sent by Authorize.Net?)'
                : (trim((string)gws_get((int)$cHint['id'], 'authnet_signature_key_' . gw_mode((int)$cHint['id']), '')) === ''
                    ? 'Signature Key not saved in ' . brand_name() . ' for '.gw_mode((int)$cHint['id']).' mode (Gateways > Authorize.Net'.(gw_account_current() > 0 ? ' > account a'.gw_account_current() : '').')'
                    : 'Signature verification failed - Signature Key in ' . brand_name() . ' does not match the one in Authorize.Net (checked every Authorize.Net account of this company)'));
            $company = $cHint;
            webhook_log($company ? (int)$company['id'] : 0,'authnet',$type,$eid,'invalid',$why);
            http_response_code(401); exit('invalid');
        }
        $cid = (int)$company['id'];
        try {
            if (!webhook_claim($cid,'authnet',$eid)) { webhook_log($cid,'authnet',$type,$eid,'duplicate','Already received'); http_response_code(200); exit('dup'); }
            $note = str_starts_with($eid, 'farepay-test-')
                ? 'Test event sent from ' . brand_name() . ' ("Send test event") - signature verified with the saved key, nothing changed'
                : webhook_apply_authnet_event($company, $type, $event);
        } catch (Throwable $e) {
            webhook_release($cid,'authnet',$eid);
            webhook_log($cid,'authnet',$type,$eid,'error','Handler failed, will accept a retry: '.$e->getMessage());
            http_response_code(500); exit('retry');
        }
        webhook_log($cid,'authnet',$type,$eid,'ok',$note);
        http_response_code(200); exit('ok');
    }

    if ($gateway === 'nmi') {
        // NMI: "Webhook-Signature: t=<nonce>,s=<HMAC-SHA256 hex>" over "<nonce>.<raw body>".
        // No chargeback events exist at NMI; we sync sale results + refunds/voids.
        $type = (string)($event['event_type'] ?? ($event['type'] ?? ''));
        $eid = (string)($event['event_id'] ?? md5($raw));
        $sig = (string)($headers['Webhook-Signature'] ?? ($headers['webhook-signature'] ?? ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '')));
        $company = webhook_match_account('nmi', $company, $acct, fn(int $c) => nmi_verify_webhook($c, $raw, $sig));
        if (!$company) {
            $cHint = $slug !== '' ? company_by_slug($slug) : null;
            $why = !$cHint ? 'Unknown company in webhook URL'
                : ($sig === '' ? 'No Webhook-Signature header (not sent by NMI?)'
                : (trim((string)gws_get((int)$cHint['id'], 'nmi_webhook_key_' . gw_mode((int)$cHint['id']), '')) === ''
                    ? 'Webhook Signing Key not saved in ' . brand_name() . ' for '.gw_mode((int)$cHint['id']).' mode (Gateways > NMI'.(gw_account_current() > 0 ? ' > account a'.gw_account_current() : '').')'
                    : 'Signature verification failed - Signing Key in ' . brand_name() . ' does not match the one in NMI > Settings > Webhooks (checked every NMI account of this company)'));
            $company = $cHint;
            webhook_log($company ? (int)$company['id'] : 0,'nmi',$type,$eid,'invalid',$why);
            http_response_code(401); exit('invalid');
        }
        $cid = (int)$company['id'];
        try {
            if (!webhook_claim($cid,'nmi',$eid)) { webhook_log($cid,'nmi',$type,$eid,'duplicate','Already received'); http_response_code(200); exit('dup'); }
            $note = str_starts_with($eid, 'farepay-test-')
                ? 'Test event sent from ' . brand_name() . ' ("Send test event") - signature verified with the saved key, nothing changed'
                : webhook_apply_nmi_event($company, $type, $event);
        } catch (Throwable $e) {
            webhook_release($cid,'nmi',$eid);
            webhook_log($cid,'nmi',$type,$eid,'error','Handler failed, will accept a retry: '.$e->getMessage());
            http_response_code(500); exit('retry');
        }
        webhook_log($cid,'nmi',$type,$eid,'ok',$note);
        http_response_code(200); exit('ok');
    }

    if ($gateway === 'custom') {
        // Custom gateway chargeback: POST {event:"chargeback", transaction_id, reason, amount}.
        $type = (string)($event['event'] ?? ($event['type'] ?? ''));
        $eid = (string)($event['id'] ?? md5($raw));
        $cid = $company ? (int)$company['id'] : 0;
        if (!webhook_claim($cid,'custom',$eid)) { webhook_log($cid,'custom',$type,$eid,'duplicate','Already received'); http_response_code(200); exit('dup'); }
        $d = webhook_try_gateway_dispute($company, 'custom', $type, $event);
        webhook_log($cid,'custom',$type,$eid,'ok',$d ?? ('ignored '.$type));
        http_response_code(200); exit('ok');
    }

    webhook_log(0,$gateway,'','','unknown','Unknown gateway');
    http_response_code(404); exit('unknown gateway');
}

/* Find the company + gateway account whose signing key verifies this notification and leave
 * that account selected (gw_account_use). Order: the account named in the URL, every account of
 * the URL's company, then every account of every enabled company (shared URL). Null = no match. */
function webhook_match_account(string $provider, ?array $company, int $acct, callable $verify): ?array {
    $try = function (array $c, int $a) use ($verify): bool {
        gw_account_use($a);
        try { return (bool)$verify((int)$c['id']); } catch (Throwable $e) { return false; }
    };
    if ($company) {
        if ($acct > 0 && $try($company, $acct)) return $company;
        foreach (gw_accounts((int)$company['id'], $provider) as $a) { if ((int)$a['id'] !== $acct && $try($company, (int)$a['id'])) return $company; }
        gw_account_use($acct);
        return null;
    }
    foreach (db()->query('SELECT * FROM companies WHERE enabled=1')->fetchAll() as $c) {
        foreach (gw_accounts((int)$c['id'], $provider) as $a) { if ($try($c, (int)$a['id'])) return $c; }
    }
    gw_account_use(0);
    return null;
}

/* GET /webhook/{gateway}/{slug}[/a{id}] in a browser: readable readiness page (webhooks are POSTed). */
function webhook_status_page(string $gateway, string $slug, ?array $company, int $acct = 0): void {
    $names = ['authnet' => 'Authorize.Net', 'stripe' => 'Stripe', 'paypal' => 'PayPal', 'nmi' => 'NMI', 'custom' => 'Custom gateway'];
    $gwName = $names[$gateway] ?? '';
    $url = base_url() . '/webhook/' . rawurlencode($gateway) . ($slug !== '' ? '/' . rawurlencode($slug) : '') . ($acct > 0 ? '/a' . $acct : '');
    $rows = [];
    $ok = true;
    if ($gwName === '') { $ok = false; $rows[] = ['Gateway', 'Unknown gateway "' . h($gateway) . '"', false]; }
    if ($slug !== '' && !$company) { $ok = false; $rows[] = ['Company', 'No company with link slug "' . h($slug) . '"', false]; }
    if ($company && $acct > 0 && !gw_account_get((int)$company['id'], $acct)) { $ok = false; $rows[] = ['Gateway account', 'No gateway account a' . $acct . ' exists for this company (it may have been deleted)', false]; $company = null; }
    if ($company) {
        $cid = (int)$company['id'];
        gw_account_use($acct);
        $mode = gw_mode($cid);
        $rows[] = ['Company', h((string)$company['name']) . ' &middot; ' . ($mode === 'live' ? 'LIVE' : 'TEST') . ' mode', true];
        if (in_array($gateway, GW_CARD_PROVIDERS, true) && ($acct > 0 || gw_account_rows($cid, $gateway))) $rows[] = ['Gateway account', h(gw_account_title($cid, $gateway, $acct, false)) . ($acct === 0 ? ' (primary)' : ''), true];
        if ($gateway === 'authnet') {
            $has = trim((string)gws_get($cid, 'authnet_signature_key_' . $mode, '')) !== '';
            $rows[] = ['Signature Key (' . $mode . ')', $has ? 'saved in ' . brand_name() . '' : 'missing - paste the Signature Key from Authorize.Net (Account &rarr; Settings &rarr; Security Settings &rarr; API Credentials &amp; Keys) into Gateways &rarr; Authorize.Net', $has];
            $ok = $ok && $has;
        } elseif ($gateway === 'stripe') {
            $has = trim((string)gws_get($cid, 'stripe_whsec_' . $mode, '')) !== '';
            $rows[] = ['Webhook signing secret (' . $mode . ')', $has ? 'saved in ' . brand_name() . '' : 'missing - paste the whsec_&hellip; from Stripe into Gateways &rarr; Stripe', $has];
            $ok = $ok && $has;
        } elseif ($gateway === 'nmi') {
            $has = trim((string)gws_get($cid, 'nmi_webhook_key_' . $mode, '')) !== '';
            $rows[] = ['Webhook Signing Key (' . $mode . ')', $has ? 'saved in ' . brand_name() . '' : 'missing - copy the Signing Key from NMI &rarr; Settings &rarr; Webhooks into Gateways &rarr; NMI', $has];
            $ok = $ok && $has;
        } elseif ($gateway === 'paypal') {
            $has = trim((string)setting_get($cid, 'paypal_webhook_id_' . $mode, '')) !== '';
            $rows[] = ['PayPal Webhook ID (' . $mode . ')', $has ? 'saved in ' . brand_name() . '' : 'missing - paste the Webhook ID from the PayPal developer dashboard into Gateways &rarr; PayPal', $has];
            $ok = $ok && $has;
        }
        try {
            $st = db()->prepare('SELECT received_at, event_type, status FROM webhook_log WHERE company_id=? AND gateway=? ORDER BY id DESC LIMIT 1');
            $st->execute([$cid, $gateway]);
            $last = $st->fetch();
            $rows[] = ['Last notification received', $last ? h(date('M j, Y H:i', strtotime((string)$last['received_at'])) . ' UTC · ' . ($last['event_type'] ?: '-') . ' · ' . $last['status']) : 'none yet', true];
        } catch (Throwable $e) {}
    } elseif ($slug === '' && $gwName !== '') {
        $rows[] = ['Company', 'Shared URL - the company is resolved from each notification\'s signature', true];
    }
    $found = $gwName !== '' && ($company !== null || $slug === '');
    http_response_code($found ? 200 : 404);
    header('Content-Type: text/html; charset=utf-8');
    $title = ($gwName ?: 'Webhook') . ' webhook endpoint';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title>';
    echo '<style>body{font-family:Inter,Arial,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:32px 16px}.card{max-width:640px;margin:0 auto;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:24px 26px;box-shadow:0 1px 3px rgba(15,23,42,.06)}h1{font-size:18px;margin:0 0 4px}.sub{font-size:13px;color:#64748b;margin:0 0 18px}.url{font-family:ui-monospace,Menlo,monospace;font-size:12px;background:#f1f5f9;border-radius:8px;padding:8px 10px;word-break:break-all}.row{display:flex;gap:10px;align-items:flex-start;padding:9px 0;border-top:1px solid #f1f5f9;font-size:13px}.row b{min-width:180px;color:#475569;font-weight:600}.ok{color:#059669}.bad{color:#e11d48}.badge{display:inline-block;font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;border-radius:999px;padding:3px 10px;margin-bottom:12px}.badge.ok{background:#ecfdf5}.badge.bad{background:#fff1f2}.note{font-size:12px;color:#64748b;margin-top:16px;line-height:1.6}@media(max-width:480px){.row{flex-direction:column;gap:2px}}</style></head><body><div class="card">';
    echo '<span class="badge ' . ($ok ? 'ok' : 'bad') . '" data-testid="webhook-status-badge">' . ($ok ? '&#10003; Ready to receive notifications' : '&#10007; Not ready') . '</span>';
    echo '<h1>' . h($title) . '</h1><p class="sub">' . brand_name() . ' listens here for ' . h($gwName ?: 'gateway') . ' notifications (sent by POST). Opening this address in a browser only shows this status.</p>';
    echo '<div class="url" data-testid="webhook-status-url">' . h($url) . '</div>';
    foreach ($rows as [$k, $v, $good]) { echo '<div class="row"><b>' . $k . '</b><span class="' . ($good ? 'ok' : 'bad') . '">' . $v . '</span></div>'; }
    if ($gateway === 'authnet') {
        echo '<p class="note"><b>Set-up in Authorize.Net (in this order):</b><br>1. Account &rarr; Account and API Settings &rarr; <b>API Credentials &amp; Keys</b> &rarr; create a <b>Signature Key</b> (copy it - it is shown once) and paste it into ' . brand_name() . ' &rarr; Gateways &rarr; Authorize.Net. Authorize.Net refuses to save any webhook until this key exists (&ldquo;unable to process your request &hellip; check your data&rdquo;).<br>2. Account &rarr; Account and API Settings &rarr; <b>Webhook Notifications</b> &rarr; Create &rarr; paste the URL above, tick the Payment events &rarr; Save.<br>3. Set the endpoint Inactive, click <b>Test Webhook</b>, check this company&rsquo;s Webhook Log in ' . brand_name() . ', then set it Active.<br>Refunds and voids made in Authorize.Net are synced to ' . brand_name() . ' automatically.</p>';
    }
    echo '</div></body></html>';
}

/* Apply an Authorize.Net notification. Authorize.Net has NO chargeback webhook, so nothing
 * here flags disputes; refunds/voids issued in the Authorize.Net dashboard are synced to the
 * matching order so revenue stays exact. Returns a short note for the Webhook Log. */
function webhook_apply_authnet_event(array $company, string $type, array $event): string {
    $cid = (int)$company['id'];
    $p = is_array($event['payload'] ?? null) ? $event['payload'] : [];
    $transId = trim((string)($p['id'] ?? ''));
    $t = strtolower($type);
    if (str_contains($t, '.refund.created') || str_contains($t, '.void.created')) {
        $isVoid = str_contains($t, '.void.');
        if ($transId === '') return ($isVoid ? 'void' : 'refund') . ' notification without a transaction id';
        // The payload carries the refund/void's own id; the original sale is in refTransId.
        $det = authnet_transaction_details($cid, $transId);
        $origId = trim((string)($det['refTransId'] ?? ''));
        $amount = isset($det['settleAmount']) ? (float)$det['settleAmount'] : (isset($det['authAmount']) ? (float)$det['authAmount'] : (float)($p['authAmount'] ?? 0));
        $cands = array_values(array_filter(array_unique([$origId, $transId])));
        $ph = implode(',', array_fill(0, count($cands), '?'));
        $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="authnet" AND txn_id IN (' . $ph . ') ORDER BY id DESC LIMIT 1');
        $st->execute(array_merge([$cid], $cands));
        $o = $st->fetch();
        if (!$o) return ($isVoid ? 'void' : 'refund') . ' for unknown Authorize.Net transaction ' . ($origId ?: $transId);
        if (order_refund_seen($o, $transId)) return ($isVoid ? 'void' : 'refund') . ' ' . $transId . ' already recorded (issued from ' . brand_name() . ')';
        $orderTotal = round((float)$o['amount'], 2);
        $thisAmt = $isVoid ? $orderTotal : ($amount > 0 ? round($amount, 2) : $orderTotal);
        cba_gateway_refund($cid, $o, 'authnet', $transId, $thisAmt);
        if ((string)$o['status'] === 'refunded') return 'already fully refunded';
        $r = order_record_refund($o, $thisAmt, $transId);
        return ($isVoid ? 'Void' : ($r['full'] ? 'Full refund' : 'Partial refund')) . ' applied - ' . money($r['total'], (string)$o['currency']) . ' of ' . money($orderTotal, (string)$o['currency']) . ' (via Authorize.Net)';
    }
    if (str_contains($t, '.fraud.declined')) {
        // Held-for-review transaction declined by the merchant: the money is never captured.
        if ($transId === '') return 'fraud.declined without a transaction id';
        $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="authnet" AND txn_id=? LIMIT 1');
        $st->execute([$cid, $transId]);
        $o = $st->fetch();
        if (!$o) return 'fraud.declined for unknown transaction ' . $transId;
        if ((string)$o['status'] === 'paid') {
            // The funds were never captured: this is not a refund, the sale simply did not happen.
            order_update((string)$o['uid'], 'failed', $transId, 'Declined after fraud review (Authorize.Net) - funds were never captured', null);
            notify_payment_failed($company, (string)$o['uid'], 'Declined after fraud review in Authorize.Net - the funds were NEVER captured. The customer may already hold a receipt: please contact them.');
            try { push_send_all("\u{274C} SALE REVERSED \u{00B7} " . (string)$company['name'], money((float)$o['amount'], (string)$o['currency']) . ' from ' . trim((string)($o['customer_name'] ?? '')) . ' was declined after Authorize.Net fraud review - not captured.', '/admin/company/' . $cid . '/transactions', 'fraud-' . $o['uid'], 'chargeback'); } catch (Throwable $e) {}
            return 'declined after fraud review - sale ' . $o['uid'] . ' marked failed (never captured), merchant alerted';
        }
        if ((string)$o['status'] === 'pending') {
            order_update((string)$o['uid'], 'failed', $transId, 'Declined after fraud review (Authorize.Net)', null);
            return 'held transaction declined after fraud review - order ' . $o['uid'] . ' marked failed';
        }
        return 'fraud.declined noted (order was ' . $o['status'] . ')';
    }
    if (str_contains($t, '.fraud.approved')) {
        // Merchant approved a held transaction: it is now a real sale -> paid + documents + phone alert.
        if ($transId !== '') {
            $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="authnet" AND txn_id=? LIMIT 1');
            $st->execute([$cid, $transId]);
            $o = $st->fetch();
            if ($o && (string)$o['status'] === 'pending') {
                order_update((string)$o['uid'], 'paid', $transId, null, null);
                try { fulfil_paid_order($cid, (string)$o['uid']); } catch (Throwable $e) { error_log('[farepay fulfil] '.$e->getMessage()); }
                return 'held transaction approved - order ' . $o['uid'] . ' marked PAID';
            }
        }
        return 'held transaction approved in Authorize.Net';
    }
    if (str_contains($t, '.fraud.held')) return 'transaction held for fraud review in Authorize.Net - approve or decline it there';
    if (str_contains($t, '.payment.')) return 'payment notification received' . ($transId !== '' ? ' for transaction ' . $transId : '') . ' (sales are recorded at checkout; nothing to change)';
    if (str_contains($t, '.customer.')) return 'customer profile event ignored';
    return $type !== '' ? 'event ' . $type . ' received' : 'notification received';
}

/* Apply an NMI notification ({event_id, event_type, event_body}). event_type =
 * transaction.<sale|auth|capture|void|refund|credit|validate>.<success|failure|unknown>.
 * event_body carries transaction_id, order_id (our order uid, first 20 chars), condition and
 * action{action_type, amount, success, response_text, ...}. NMI has no chargeback events. */
function webhook_apply_nmi_event(array $company, string $type, array $event): string {
    $cid = (int)$company['id'];
    $b = is_array($event['event_body'] ?? null) ? $event['event_body'] : [];
    $act = is_array($b['action'] ?? null) ? $b['action'] : [];
    $transId = trim((string)($b['transaction_id'] ?? ''));
    $orderId = trim((string)($b['order_id'] ?? ($b['orderid'] ?? '')));
    $amount = (float)($act['amount'] ?? ($b['amount'] ?? 0));
    $t = strtolower($type);
    // Find our order: by order_id (= uid prefix) first, then by any transaction id present.
    $o = null;
    if ($orderId !== '') {
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND gateway='nmi' AND uid LIKE ? ESCAPE '\\' ORDER BY id DESC LIMIT 1");
        $st->execute([$cid, addcslashes($orderId, '%_\\') . '%']);
        $o = $st->fetch() ?: null;
    }
    if (!$o) {
        $cands = array_values(array_filter(array_unique([$transId, trim((string)($b['original_transaction_id'] ?? '')), trim((string)($b['parent_transaction_id'] ?? ''))])));
        if ($cands) {
            $ph = implode(',', array_fill(0, count($cands), '?'));
            $st = db()->prepare('SELECT * FROM orders WHERE company_id=? AND gateway="nmi" AND txn_id IN (' . $ph . ') ORDER BY id DESC LIMIT 1');
            $st->execute(array_merge([$cid], $cands));
            $o = $st->fetch() ?: null;
        }
    }
    if (str_contains($t, 'transaction.sale.') || str_contains($t, 'transaction.capture.')) {
        if (!$o) return 'sale notification for unknown order ' . ($orderId ?: $transId);
        if (str_ends_with($t, '.success')) {
            if ((string)$o['status'] === 'pending') {
                if ($amount > 0 && abs($amount - (float)$o['amount']) > 0.01) {
                    return 'NMI sale amount ' . money($amount, (string)$o['currency']) . ' does not match order ' . $o['uid'] . ' (' . money((float)$o['amount'], (string)$o['currency']) . ') - left pending, verify in NMI';
                }
                // The charge reply never reached us (network blip) but NMI captured it: finish the sale.
                order_update((string)$o['uid'], 'paid', $transId !== '' ? $transId : (string)$o['txn_id'], null, null);
                try { fulfil_paid_order($cid, (string)$o['uid']); } catch (Throwable $e) { error_log('[farepay fulfil] '.$e->getMessage()); }
                return 'NMI confirmed the sale - pending order ' . $o['uid'] . ' marked PAID';
            }
            return 'sale confirmed by NMI (order already ' . $o['status'] . ')';
        }
        if (str_ends_with($t, '.failure') && (string)$o['status'] === 'pending') {
            order_update((string)$o['uid'], 'failed', $transId ?: null, 'Declined (NMI): ' . (string)($act['response_text'] ?? 'failure'), null);
            return 'NMI reported the sale failed - pending order ' . $o['uid'] . ' marked failed';
        }
        return 'sale ' . substr($t, strrpos($t, '.') + 1) . ' noted (order ' . $o['status'] . ')';
    }
    if ((str_contains($t, 'transaction.refund.') || str_contains($t, 'transaction.void.') || str_contains($t, 'transaction.credit.')) && str_ends_with($t, '.success')) {
        $isVoid = str_contains($t, '.void.');
        if (!$o) return ($isVoid ? 'void' : 'refund') . ' for unknown NMI transaction ' . ($orderId ?: $transId);
        if (order_refund_seen($o, $transId)) return ($isVoid ? 'void' : 'refund') . ' ' . $transId . ' already recorded (issued from ' . brand_name() . ')';
        $orderTotal = round((float)$o['amount'], 2);
        $thisAmt = $isVoid ? $orderTotal : ($amount > 0 ? round($amount, 2) : $orderTotal);
        cba_gateway_refund($cid, $o, 'nmi', $transId, $thisAmt);
        if ((string)$o['status'] === 'refunded') return 'already fully refunded';
        $r = order_record_refund($o, $thisAmt, $transId);
        return ($isVoid ? 'Void' : ($r['full'] ? 'Full refund' : 'Partial refund')) . ' applied - ' . money($r['total'], (string)$o['currency']) . ' of ' . money($orderTotal, (string)$o['currency']) . ' (via NMI)';
    }
    if (str_contains($t, 'settlement.')) return 'settlement batch notification';
    return $type !== '' ? 'event ' . $type . ' received' : 'notification received';
}

/* Log every received webhook (success, duplicate, invalid, no_company) for the
 * per-company Webhook Log view. Keeps only the most recent 300 rows per company. */
function webhook_log(int $cid, string $gw, string $type, string $eid, string $status, string $note): void {
    try {
        db()->prepare('INSERT INTO webhook_log (company_id,gateway,event_type,event_id,status,note,received_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$cid, $gw, $type, $eid, $status, $note, gmdate('c')]);
        if (random_int(1, 20) === 1) {
            db()->prepare('DELETE FROM webhook_log WHERE company_id=? AND id NOT IN (SELECT id FROM webhook_log WHERE company_id=? ORDER BY id DESC LIMIT 300)')
                ->execute([$cid, $cid]);
        }
    } catch (Throwable $e) { /* logging must never break webhook handling */ }
}

function webhook_release(int $cid, string $gw, string $eid): void {
    try { db()->prepare('DELETE FROM webhook_events WHERE company_id=? AND gateway=? AND event_id=?')->execute([$cid,$gw,$eid]); } catch (Throwable $e) {}
}

function webhook_claim(int $cid, string $gw, string $eid): bool {
    if ($eid === '') return true;
    try {
        db()->prepare('INSERT INTO webhook_events (company_id,gateway,event_id,received_at) VALUES (?,?,?,?)')
            ->execute([$cid,$gw,$eid,gmdate('c')]);
        return true;
    } catch (PDOException $e) {
        // Only a UNIQUE violation means "already received"; a locked/busy DB must NOT be
        // answered as a duplicate (the gateway would never retry) - let the 500 path handle it.
        if ((string)$e->getCode() === '23000' || stripos($e->getMessage(), 'UNIQUE') !== false) return false;
        throw $e;
    }
}
