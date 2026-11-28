<?php
declare(strict_types=1);

function ai_emergent_key(): string {
    return ai_emergent_keys()[0] ?? '';
}
/* Every Emergent key available, in order: API Keys page, data/secrets.env, server environment. */
function ai_emergent_keys(): array {
    $keys = [];
    if (function_exists('global_get')) $keys[] = trim((string)global_get('emergent_llm_key', ''));
    $f = DATA_DIR . '/secrets.env';
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) as $line) {
            if (strpos($line, 'EMERGENT_LLM_KEY=') === 0) { $keys[] = trim(substr($line, strlen('EMERGENT_LLM_KEY='))); break; }
        }
    }
    $keys[] = trim((string)(getenv('EMERGENT_LLM_KEY') ?: ''));
    return array_values(array_unique(array_filter($keys, fn($k) => $k !== '')));
}

function ai_available(): bool {
    return ai_provider_chain() !== [];
}

/* Providers to try, in order: the selected one first, then every other provider with a saved key -
 * so one blocked / out-of-balance / missing key never stops logos, terms, services or feedback. */
function ai_provider_chain(): array {
    $has = ['emergent' => ai_emergent_keys() !== [], 'openai' => ai_openai_key() !== '', 'gemini' => ai_gemini_key() !== ''];
    $first = ai_provider();
    $chain = $has[$first] ? [$first] : [];
    foreach ($has as $p => $ok) if ($ok && $p !== $first) $chain[] = $p;
    return $chain;
}
function ai_provider_name(string $p): string {
    return ['openai' => 'OpenAI (ChatGPT) key', 'gemini' => 'Google Gemini key'][$p] ?? 'Emergent Universal Key';
}
/* Runs $call for each provider until one answers. Remembers which one answered and why the others failed. */
function ai_with_fallback(callable $call): string {
    $GLOBALS['ai_key_fallback'] = ''; $GLOBALS['ai_provider_used'] = '';
    $fails = [];
    foreach (ai_provider_chain() as $p) {
        $out = '';
        for ($try = 0; $try < 2; $try++) { // one retry for a passing network / busy-server hiccup
            ai_last_error(''); ai_last_code(-1);
            $out = (string)$call($p);
            if ($out !== '' || !ai_is_transient()) break;
            sleep(2);
        }
        if ($out !== '') {
            $GLOBALS['ai_provider_used'] = $p;
            if ($fails) $GLOBALS['ai_key_fallback'] = implode(' | ', $fails) . ' - so your ' . ai_provider_name($p) . ' answered instead';
            ai_last_error('');
            return $out;
        }
        $fails[] = ai_provider_name($p) . ': ' . (ai_last_error() !== '' ? ai_last_error() : 'no answer');
    }
    ai_last_error(implode(' | ', $fails));
    return '';
}
/* HTTP status of the last provider call (0 = could not connect, -1 = none yet). */
function ai_last_code(?int $set = null): int {
    static $c = -1;
    if ($set !== null) $c = $set;
    return $c;
}
function ai_is_transient(): bool {
    $c = ai_last_code();
    if ($c === 0 || $c === 408 || $c === 425 || $c >= 500) return true;
    return $c === 429 && !preg_match('/balance|budget|quota|billing/i', ai_last_error());
}

/* Which AI provider is active: 'emergent' (default), 'openai' or 'gemini'. */
function ai_provider(): string {
    $p = function_exists('global_get') ? trim((string)global_get('ai_provider', 'emergent')) : 'emergent';
    return in_array($p, ['openai', 'gemini'], true) ? $p : 'emergent';
}

/* The user's own OpenAI (ChatGPT) API key, if saved. */
function ai_openai_key(): string {
    if (function_exists('global_get')) {
        $k = trim((string)global_get('openai_api_key', ''));
        if ($k !== '') return $k;
    }
    return (string)(getenv('OPENAI_API_KEY') ?: '');
}

/* The user's own Google Gemini (AI Studio) API key, if saved. */
function ai_gemini_key(): string {
    if (function_exists('global_get')) {
        $k = trim((string)global_get('gemini_api_key', ''));
        if ($k !== '') return $k;
    }
    return (string)(getenv('GEMINI_API_KEY') ?: '');
}

/* The key for the currently-selected provider. */
function ai_active_key(): string {
    switch (ai_provider()) {
        case 'openai': return ai_openai_key();
        case 'gemini': return ai_gemini_key();
        default:       return ai_emergent_key();
    }
}

/* Low-level POST to OpenAI-direct (user's own key). Returns decoded JSON or null. */
function ai_openai_post(string $endpoint, array $payload, int $timeout = 120): ?array {
    $key = ai_openai_key();
    if ($key === '') return null;
    return ai_curl_json($endpoint, ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json'], $payload, $timeout, 'OpenAI');
}

/* Low-level POST to Gemini-direct (user's own key). Returns decoded JSON or null. */
function ai_gemini_post(string $endpoint, array $payload, int $timeout = 120): ?array {
    $key = ai_gemini_key();
    if ($key === '') return null;
    return ai_curl_json($endpoint, ['x-goog-api-key: ' . $key, 'Content-Type: application/json', 'Accept: application/json'], $payload, $timeout, 'Gemini');
}

/* Shared cURL JSON POST helper. */
function ai_curl_json(string $endpoint, array $headers, array $payload, int $timeout, string $tag): ?array {
    if (!function_exists('curl_init')) { error_log('[farepay ai] php-curl not available'); return null; }
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    ai_last_code($raw === false ? 0 : (int)$code);
    if ($raw === false) { error_log('[farepay ai/' . $tag . '] curl error: ' . $err); ai_last_error('Could not reach ' . $tag . ': ' . $err); return null; }
    $json = json_decode((string)$raw, true);
    if (!is_array($json) || $code < 200 || $code >= 300) {
        error_log('[farepay ai/' . $tag . '] HTTP ' . $code . ': ' . substr((string)$raw, 0, 300));
        ai_last_error(ai_error_message($json, $code, $tag, (string)$raw));
        return null;
    }
    return $json;
}
/* Last provider error of this request ('' when the last call succeeded). */
function ai_last_error(?string $set = null): string {
    static $last = '';
    if ($set !== null) $last = $set;
    return $last;
}
function ai_error_message($json, int $code, string $tag, string $raw = ''): string {
    $m = is_array($json) ? (string)($json['error']['message'] ?? ($json['message'] ?? ($json['detail'] ?? ''))) : '';
    if ($m === '' && $raw !== '') $m = trim(strip_tags($raw)); // an HTML block page or plain-text reply
    $m = trim((string)preg_replace('/\s+/', ' ', $m));
    if ($tag === 'Emergent AI' && $code === 403) {
        return 'Emergent refused this server (HTTP 403). The Emergent Universal Key only works on your own hosting with a paid Emergent plan '
            . '(after upgrading, regenerate the key in Emergent and paste it here) - or save your own OpenAI or Gemini key on this page and it is used automatically';
    }
    if ($code === 401) return ucfirst($tag) . ' says the key is not valid (HTTP 401) - paste the key again';
    return ucfirst($tag) . ' replied HTTP ' . $code . ($m !== '' ? ': ' . mb_strimwidth($m, 0, 220, '…') : '');
}
/* Some models only accept their default sampling settings (Claude 5.x: temperature must be 1; OpenAI reasoning
 * models: no temperature at all). When a provider rejects a request for that reason, retry once without them. */
function ai_is_param_error(): bool {
    return (bool)preg_match('/unsupported.?param|does not support (?:temperature|top_p|sampling)|unrecognized request argument|unknown parameter|unsupported value.*temperature|temperature=.*(?:is|only).*supported/i', ai_last_error());
}

/**
 * Low-level call to the Emergent LLM proxy (OpenAI-compatible) via cURL.
 * Returns the decoded JSON array, or null on transport/HTTP failure.
 */
function ai_http_chat(array $payload, int $timeout = 120): ?array {
    $keys = ai_emergent_keys();
    if (!$keys) return null;
    if (!function_exists('curl_init')) { error_log('[farepay ai] php-curl extension not available'); return null; }
    $first = '';
    foreach ($keys as $i => $key) {
        [$json, $code] = ai_http_chat_once($key, $payload, $timeout);
        if ($json !== null) { ai_last_error(''); if ($i > 0) $GLOBALS['ai_key_fallback'] = $first; return $json; }
        if ($i === 0) $first = ai_last_error();
        // Only an out-of-balance / rejected key is worth retrying with the next available key.
        if (!in_array($code, [401, 402, 403, 429], true)) break;
    }
    if ($first !== '') ai_last_error($first);
    return null;
}
function ai_http_chat_once(string $key, array $payload, int $timeout): array {
    $ch = curl_init('https://integrations.emergentagent.com/llm/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    ai_last_code($raw === false ? 0 : (int)$code);
    if ($raw === false) { error_log('[farepay ai] curl error: ' . $err); ai_last_error('Could not reach the Emergent AI service: ' . $err); return [null, 0]; }
    $json = json_decode((string)$raw, true);
    if (!is_array($json) || $code < 200 || $code >= 300) {
        error_log('[farepay ai] HTTP ' . $code . ': ' . substr((string)$raw, 0, 300));
        $budget = $code === 429 && preg_match('/budget/i', (string)$raw);
        ai_last_error($budget ? 'Your Emergent AI key (ending ' . substr($key, -4) . ') has run out of balance. Add balance in Emergent (Profile → Universal Key → Add Balance, or turn on auto top-up), or save your own OpenAI or Gemini key on the API Keys page (used automatically)' : ai_error_message($json, $code, 'Emergent AI', (string)$raw));
        return [null, $code];
    }
    return [$json, $code];
}

/**
 * Generate a company logo via the Emergent LLM key (Gemini Nano Banana) over
 * HTTP (pure PHP cURL). Returns a "data:image/...;base64,..." URI, or ''.
 */
function ai_generate_logo(string $companyName, string $brief = ''): string {
    if (!ai_available()) return '';

    $prompt = 'Design a clean, modern, professional company logo for "' . $companyName . '". '
        . ($brief !== '' ? ('Brand/context: ' . $brief . '. ') : '')
        . 'Flat vector style, simple icon or lettermark, strong solid colors, centered, on a plain white background, '
        . 'no photograph, no text paragraphs, no watermark. Square composition suitable for use on invoices and receipts.';
    return ai_with_fallback(fn(string $p) => ai_logo_with($p, $prompt));
}
function ai_logo_with(string $provider, string $prompt): string {
    if ($provider === 'openai') {
        $json = ai_openai_post('https://api.openai.com/v1/images/generations', [
            'model'         => 'gpt-image-2',
            'prompt'        => $prompt,
            'size'          => '1024x1024',
            'quality'       => 'medium',
            'output_format' => 'png',
        ], 120);
        if ($json === null) return '';
        $b64 = (string)($json['data'][0]['b64_json'] ?? '');
        $bytes = $b64 !== '' ? base64_decode($b64, true) : false;
        if ($bytes === false || strlen($bytes) < 50) { error_log('[farepay logo] no image in OpenAI response'); return ''; }
        return 'data:image/png;base64,' . $b64;
    }

    if ($provider === 'gemini') {
        $json = ai_gemini_post('https://generativelanguage.googleapis.com/v1/models/gemini-3.1-flash-image:generateContent', [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseModalities' => ['IMAGE']],
        ], 120);
        if ($json === null) return '';
        foreach (($json['candidates'][0]['content']['parts'] ?? []) as $part) {
            $data = $part['inlineData']['data'] ?? ($part['inline_data']['data'] ?? null);
            if ($data !== null && $data !== '') {
                $mime = $part['inlineData']['mimeType'] ?? ($part['inline_data']['mime_type'] ?? 'image/png');
                $bytes = base64_decode((string)$data, true);
                if ($bytes === false || strlen($bytes) < 50) { error_log('[farepay logo] bad Gemini image data'); return ''; }
                return 'data:' . $mime . ';base64,' . $data;
            }
        }
        error_log('[farepay logo] no image in Gemini response');
        return '';
    }

    $json = ai_http_chat([
        'model'      => 'gemini/gemini-3.1-flash-image-preview',
        'messages'   => [['role' => 'user', 'content' => $prompt]],
        'modalities' => ['image', 'text'],
        'stream'     => false,
    ], 120);
    if ($json === null) return '';

    $images = $json['choices'][0]['message']['images'] ?? [];
    $url = is_array($images) && $images ? (string)($images[0]['image_url']['url'] ?? '') : '';
    if (!preg_match('#^data:(image/[^;]+);base64,(.+)$#s', $url, $m)) { error_log('[farepay logo] no image in response'); return ''; }
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) < 50) return '';
    return 'data:' . $m[1] . ';base64,' . $m[2];
}

/**
 * Generate a list of professional SERVICE offering names (not brand names)
 * for a company, optionally steered by a comma-separated hint of focus areas
 * (e.g. "coding, UI/UX, digital marketing"). Returns an array of names.
 */
function ai_generate_services(string $hint = '', int $count = 20): array {
    $count = max(1, min(40, $count));
    $hint = trim($hint);
    if ($hint === '') {
        $hint = 'digital services, coding services, UI design, UX design, software development';
    }
    $system = 'You generate a list of professional SERVICE offering names that a digital / software / design agency sells to clients. '
        . 'Output ONLY the service names, one per line. No numbering, no bullets, no descriptions, no explanations, no brand names, no company names, no headings. '
        . 'Each service name must be 2 to 5 words, in Title Case, and be a real deliverable (a thing a client can buy).';
    $prompt = 'Generate exactly ' . $count . ' distinct, non-duplicate service offerings for one company.' . "\n"
        . 'Focus areas / categories: ' . $hint . "\n"
        . 'Style examples (do NOT copy these verbatim, use as a guide): '
        . 'Custom Web Development, Responsive UI Design, UX Research & Wireframing, REST API Development, '
        . 'Database Management, CRM Development, Mobile App Development, E-Commerce Development, SEO Optimization, '
        . 'Cloud Deployment, Logo & Brand Design, Landing Page Design.' . "\n"
        . 'The services must clearly relate to the focus areas above. Return ONLY the ' . $count . ' names, one per line.';

    $raw = ai_generate($prompt, $system);
    if ($raw === '') return [];

    $out = [];
    foreach (preg_split('/[\r\n]+/', $raw) as $line) {
        $line = trim($line);
        // strip leading numbering / bullets like "1.", "1)", "- ", "* "
        $line = preg_replace('/^\s*(?:\d+[\.\)]\s*|[-*•]\s*)/u', '', $line);
        $line = trim($line, "\"'` \t");
        if ($line === '' || mb_strlen($line) > 60) continue;
        $out[$line] = true; // dedupe (case-sensitive key)
    }
    return array_slice(array_keys($out), 0, $count);
}

/* Generate comprehensive Terms & Conditions for a digital-services business,
 * tuned to strengthen chargeback/dispute defence. Returns numbered clauses. */
function ai_generate_terms(string $companyName, string $services = '', string $cardMerchant = '', string $ppMerchant = '', string $niche = 'digital'): string {
    if (!ai_available()) return '';
    $names = array_values(array_unique(array_filter([trim($cardMerchant), trim($ppMerchant)])));
    $merchantLine = '';
    if ($names) {
        $merchantLine = 'IMPORTANT: In the clauses, refer to the merchant using the exact payment-gateway billing name(s): '
            . implode(' / ', array_map(fn($n) => '"'.$n.'"', $names)) . '. '
            . 'This is the name that appears on the customer\'s card or PayPal statement - use it (not any other trading name) so the terms match the billing descriptor.'."\n";
    }
    $primary = $cardMerchant !== '' ? $cardMerchant : ($ppMerchant !== '' ? $ppMerchant : $companyName);
    $book = niche_is_booking(niche_clean($niche));
    $biz = $niche === 'ticket' ? 'TICKET BOOKING' : ($niche === 'car' ? 'CAR RENTAL' : 'DIGITAL / professional services');
    $system = 'You are a legal assistant drafting clear, enforceable Terms & Conditions for a ' . $biz . ' business, '
        . 'written to strengthen the merchant\'s position if a customer later files a payment dispute or chargeback. '
        . 'Output ONLY the terms as a numbered list (1., 2., 3., ...), one clause per line, no headings, no preamble, no markdown, no bold. '
        . 'Each clause is 1-3 sentences of plain, professional English.';
    $prompt = 'Draft 7 to 9 concise Terms & Conditions clauses for "'.$primary.'".'."\n"
        . $merchantLine
        . (!$book && $services !== '' ? ('The services offered include: '.$services.".\n") : '')
        . ($book
            ? 'Cover: authorization of the specific charge; that the payment is for the ' . ($niche === 'ticket' ? 'ticket booking' : 'car rental reservation') . ' described on the payment page and is confirmed electronically by e-mail; '
                . 'confirmation and acceptance of the booking details by the customer; changes / cancellations under the merchant\'s policy;'
            : 'Cover: authorization of the specific charge; that services are digital/non-tangible and delivered electronically; '
                . 'delivery and acceptance by the customer;')
        . ' a clear no-chargeback / no-dispute waiver; refunds handled by the merchant only; '
        . 'electronic signature and captured evidence (IP/device/time) being legally binding; and contacting the merchant before the bank/PayPal. '
        . 'Return ONLY the numbered clauses.';
    return trim(ai_generate($prompt, $system, 0.2));
}

/**
 * Generate text via the Emergent LLM key (Anthropic Claude) over HTTP
 * (pure PHP cURL). Returns the generated text or '' on failure.
 */
function ai_generate(string $prompt, string $system, float $temperature = 0.0, int $timeout = 90): string {
    if (!ai_available()) return '';
    ai_last_error('');
    $messages = [];
    if ($system !== '') $messages[] = ['role' => 'system', 'content' => $system];
    $messages[] = ['role' => 'user', 'content' => $prompt];
    return ai_with_fallback(fn(string $p) => ai_text_with($p, $messages, $prompt, $system, $temperature, $timeout));
}
function ai_text_with(string $provider, array $messages, string $prompt, string $system, float $temperature, int $timeout): string {
    if ($provider === 'openai') {
        $payload = ['model' => 'gpt-6-astra', 'messages' => $messages, 'max_completion_tokens' => 2000];
        if ($temperature > 0) $payload['temperature'] = $temperature;
        $json = ai_openai_post('https://api.openai.com/v1/chat/completions', $payload, $timeout);
        if ($json === null && isset($payload['temperature']) && ai_is_param_error()) { unset($payload['temperature']); $json = ai_openai_post('https://api.openai.com/v1/chat/completions', $payload, $timeout); }
        if ($json === null) return '';
        return trim((string)($json['choices'][0]['message']['content'] ?? ''));
    }

    if ($provider === 'gemini') {
        $body = ['contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]], 'generationConfig' => ['maxOutputTokens' => 4096]];
        if ($system !== '') $body['systemInstruction'] = ['parts' => [['text' => $system]]];
        if ($temperature > 0) $body['generationConfig']['temperature'] = $temperature;
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent';
        $json = ai_gemini_post($url, $body, $timeout);
        if ($json === null && isset($body['generationConfig']['temperature']) && ai_is_param_error()) { unset($body['generationConfig']['temperature']); $json = ai_gemini_post($url, $body, $timeout); }
        if ($json === null) return '';
        $text = '';
        foreach (($json['candidates'][0]['content']['parts'] ?? []) as $part) if (isset($part['text'])) $text .= $part['text'];
        return trim($text);
    }

    // Emergent key -> Claude Sonnet 5.5. Claude 5.x accepts only its default temperature (1), so a custom
    // value is never sent; low-temperature callers (terms, services) still get consistent output from the prompt.
    $json = ai_http_chat(['model' => 'claude-sonnet-5-5', 'messages' => $messages, 'stream' => false], $timeout);
    if ($json === null) return '';
    return trim((string)($json['choices'][0]['message']['content'] ?? ''));
}

/**
 * Write a customer feedback letter purely from the purchase details, as if the customer
 * wrote it. Every letter gets its own randomly drawn "recipe" - length (short / medium /
 * long), opening, voice, what they focus on, structure and sign-off - and is checked
 * against recent letters so no two read alike. Returns '' on failure.
 */
function ai_generate_feedback(array $company, array $order, array $link, int $rating = 5, array $serviceNames = [], int $timeout = 90): string {
    $rating = max(1, min(5, $rating));
    $svc = $serviceNames ? array_values(array_filter(array_map('trim', $serviceNames))) : [];
    if (!$svc) $svc = [(string)($link['title'] ?? 'the service')];
    $b = json_decode((string)($order['billing_json'] ?? ''), true) ?: [];
    $custName = trim((string)($order['customer_name'] ?? '')) ?: 'Valued Customer';
    $custCompany = trim((string)($b['company'] ?? ''));
    $city = trim((string)($b['city'] ?? '')); $country = trim((string)($b['country'] ?? ''));
    $coName = (string)($company['name'] ?? 'the company');
    $recent = feedback_recent_letters((int)($company['id'] ?? 0), 40);

    $niche = company_niche($company);
    $book = niche_is_booking($niche);
    $items = json_decode((string)($order['items_json'] ?? ''), true) ?: [];
    $desc = trim((string)($items[0]['description'] ?? '')) ?: trim((string)($link['description'] ?? ''));
    $text = '';
    for ($try = 0; $try < ($book ? 4 : 3) && $text === ''; $try++) {
        $recipe = $book ? feedback_recipe_booking($rating, $coName, $city, $country, $svc, $desc, $recent, $niche)
            : feedback_recipe($rating, $coName, $custName, $custCompany, $city, $country, $svc, $recent, $niche);
        $out = trim(ai_generate($recipe['prompt'], $recipe['system'], 1.0, $timeout));
        $out = feedback_clean($out);
        if ($out === '' || str_word_count($out) < ($book ? 5 : 20)) continue;
        // Too close to something already sent? Draw a new recipe and write again.
        if (feedback_similarity_max($out, $recent) > ($book ? 0.15 : 0.22) || ($book && feedback_same_opening($out, $recent))) { error_log('[farepay ai] feedback too similar to a recent letter - rewriting'); continue; }
        $text = $out;
    }
    return $text;
}

/* Random writing recipe: ['system'=>..., 'prompt'=>...]. */
function feedback_recipe(int $rating, string $coName, string $custName, string $custCompany, string $city, string $country, array $svc, array $recent, string $niche = 'digital'): array {
    $pick = fn(array $a) => $a[random_int(0, count($a) - 1)];
    $r = random_int(1, 100);
    if ($r <= 32)      { $tier = 'short';  $words = [random_int(35, 50), random_int(60, 85)]; $paras = $pick(['exactly one paragraph', 'one paragraph, or two very short ones']); }
    elseif ($r <= 75)  { $tier = 'medium'; $words = [random_int(95, 120), random_int(140, 180)]; $paras = $pick(['one paragraph', 'two paragraphs', 'two paragraphs of different length']); }
    else               { $tier = 'long';   $words = [random_int(190, 230), random_int(260, 330)]; $paras = $pick(['two paragraphs', 'three paragraphs', 'three or four paragraphs, the last one short']); }

    $firstCo = preg_replace('/\s+(LLC|INC|LTD|CORP|CO)\.?$/i', '', $coName);
    $book = niche_is_booking(niche_clean($niche));
    $thing = $niche === 'ticket' ? 'booking' : 'car rental';
    $openings = [
        'Begin with the greeting line "Hello ' . $coName . '," on its own line.',
        'Begin with the greeting line "Hi ' . $firstCo . ' team," on its own line.',
        'Begin with the greeting line "Dear ' . $firstCo . '," on its own line.',
        'Begin with "Hi there," on its own line.',
        'Begin with "Good morning," or "Good afternoon," on its own line.',
        'No greeting line at all: open directly with the first sentence of the letter.',
        'No greeting line: open with what the customer needed before they found ' . $firstCo . ', in one plain sentence.',
        'No greeting line: open with a short remark about how the finished work is being used now.',
        'Begin with "To the ' . $firstCo . ' team," on its own line.',
        'No greeting line: open with the date-free sentence "This is some feedback on the work ' . $firstCo . ' did for me." written in the customer\'s own words (do not copy it literally).',
    ];
    if ($book) {
        $openings = array_values(array_filter($openings, fn($x) => !str_contains($x, 'work')));
        $openings[] = 'No greeting line: open with a short remark about the ' . $thing . ' itself, in one plain sentence.';
        $openings[] = 'No greeting line: open with the sentence "Some feedback on my ' . $thing . ' with ' . $firstCo . '." written in the customer\'s own words (do not copy it literally).';
    }
    $opening = $pick($openings);
    $voice = $pick([
        'plain and matter-of-fact, short sentences',
        'warm and chatty, like talking to a friend',
        'brief and businesslike, no small talk',
        'reflective, telling the little story of the job',
        'polite and slightly formal',
        'relaxed and informal, using contractions and everyday words',
        'measured and careful, the way an older customer might write',
        'upbeat but understated',
        'practical, focused on what was delivered and whether it does the job',
    ]);
    $angles = ['how quickly things got done', 'how clear the communication was', 'the value for the money', 'the end result and how it is being used now',
        'how easy and hassle-free the process felt', 'how their questions were handled', 'how it compares with someone they used before',
        'one specific small moment that stood out', 'how a change or extra request mid-way was handled', 'the peace of mind of having it sorted',
        'how well the team listened to what they actually wanted', 'the first impression versus the final result', 'how straightforward the payment and paperwork were'];
    if ($book) $angles = $niche === 'ticket'
        ? ['how quickly the booking was confirmed', 'getting the confirmation / e-ticket details by e-mail', 'the price compared with other places', 'how their questions about dates or seats were handled',
           'how easy and hassle-free booking felt', 'how straightforward the payment was', 'the peace of mind before the trip', 'one specific small moment that stood out', 'how a change to the booking was handled', 'how friendly and clear the communication was']
        : ['how easy the reservation was', 'how quickly the rental was confirmed', 'the pick-up being straightforward', 'the price for the rental period', 'how their questions about dates or the car were handled',
           'the condition of the car', 'how straightforward the payment was', 'one specific small moment that stood out', 'how a change of dates or pick-up was handled', 'how friendly and clear the communication was'];
    shuffle($angles);
    $focus = $tier === 'short' ? [$angles[0]] : ($tier === 'medium' ? [$angles[0], $angles[1]] : [$angles[0], $angles[1], $angles[2]]);
    $closing = $pick([
        'Close with "Thanks," on its own line, then the name on the next line.',
        'Close with "Best regards," then the name.',
        'Close with "Regards," then the name.',
        'Close with "Kind regards," then the name.',
        'Close with "Cheers," then the name.',
        'Close with "Thank you again," then the name.',
        'Close with "Many thanks," then the name.',
        'Close with "All the best," then the name.',
        'Close with just the name on its own line, no sign-off word.',
        'Close with "Sincerely," then the name.',
        'Close with "Take care," then the name.',
    ]);
    $signExtra = '';
    if ($custCompany !== '' && random_int(0, 2) > 0) $signExtra = ' Put "' . $custCompany . '" on the line under the name.';
    elseif ($city !== '' && random_int(0, 1) === 1) $signExtra = ' Put "' . trim($city . ($country !== '' ? ', ' . $country : '')) . '" on the line under the name.';
    $extras = [];
    if ($rating === 4) $extras[] = $pick(['Mention one small, specific thing that could have gone slightly better (a delay, a detail, a late update) without making it a complaint.', 'Keep it clearly positive but a notch short of glowing - the customer is pleased, not amazed.', 'Include one honest reservation, in a single sentence, then move on.']);
    if ($rating === 5) $extras[] = $pick(['Let the satisfaction show through specifics rather than adjectives.', 'The customer is genuinely pleased; say so plainly, without hype.', 'Include one sentence about why they would come back or recommend ' . $firstCo . ' - in their own words.']);
    if ($rating <= 3) $extras[] = 'Tone: ' . [1 => 'unhappy and disappointed but polite', 2 => 'let down with a few reservations', 3 => 'neutral - a fair mix of good points and letdowns'][$rating] . '.';
    if (random_int(0, 3) === 0) $extras[] = 'Mention the customer\'s first name is ' . explode(' ', $custName)[0] . ' only if it fits naturally (never introduce yourself formally).';
    if ($book) $extras[] = 'Mention the ' . $thing . ' (' . implode(', ', $svc) . ') once, in plain words.';
    elseif (random_int(0, 2) === 0) $extras[] = 'Name only ' . (count($svc) > 1 ? 'one or two' : 'the') . ' service(s) in passing; do not list them all.';
    else $extras[] = 'Refer to the service(s) by name at least once: ' . implode(', ', $svc) . '.';
    if (random_int(0, 1) === 1) $extras[] = 'Use at most one exclamation mark.'; else $extras[] = 'No exclamation marks at all.';

    $avoid = [];
    foreach ($recent as $t) { $first = trim((string)preg_replace('/\s+/', ' ', strtok($t, "\n"))); if ($first !== '') $avoid[] = $first; }
    $avoid = array_slice(array_values(array_unique($avoid)), 0, 12);
    $banned = ['I just wanted to', 'drop a quick note', 'share a little feedback', 'I came to you', 'from start to finish', 'look forward to working with', 'needing help with', 'I am happy with the service', 'honestly I walked away', 'the whole process', 'exceeded my expectations', 'highly recommend', 'went above and beyond', 'I wanted to take a moment', 'a quick note to say'];

    $system = 'You ghost-write SHORT customer feedback letters in the first person, as if the customer typed them. '
        . 'They must read like a real, ordinary person - specific, sincere, a little imperfect - never like marketing copy, never like a review template. '
        . 'Plain text only: no markdown, no headings, no bullet points, no emojis, no placeholders, no subject line. '
        . 'Never invent prices, dates, names of staff, or technical details that were not given. '
        . 'The sentiment must match a ' . $rating . '/5 rating. '
        . 'Vary sentence length and sentence openings; do not start two sentences the same way. '
        . 'Forbidden stock phrases (do not use them or close paraphrases): ' . implode('; ', $banned) . '.'
        . ($book ? ' The purchase was a ' . $thing . ' - write about the ' . $thing . ', never about a project, deliverables or "work done".' : '');
    $prompt = "Write one feedback letter following THIS recipe exactly.\n"
        . "Length: {$tier} - between {$words[0]} and {$words[1]} words in total, laid out as {$paras}.\n"
        . "Opening: {$opening}\n"
        . "Voice: {$voice}.\n"
        . 'Focus on: ' . implode('; ', $focus) . ".\n"
        . "Closing: {$closing}{$signExtra}\n"
        . ($extras ? implode("\n", $extras) . "\n" : '')
        . "Facts you may use:\n"
        . "- Company the customer paid: {$coName}\n"
        . "- Customer name (for the sign-off): {$custName}\n"
        . ($custCompany !== '' ? "- Customer's business: {$custCompany}\n" : '')
        . ($city !== '' ? "- Customer's location: " . trim($city . ($country !== '' ? ', ' . $country : '')) . "\n" : '')
        . ($book ? '- ' . ucfirst($thing) . ': ' : '- Service(s) received: ') . implode(', ', $svc) . "\n"
        . "- Rating: {$rating}/5\n"
        . ($avoid ? "Do NOT open the way any of these earlier letters did (different first sentence, different rhythm):\n- " . implode("\n- ", $avoid) . "\n" : '')
        . 'Random seed (never mention it): ' . random_int(100000, 999999) . "\n"
        . 'Output only the letter text.';
    return ['system' => $system, 'prompt' => $prompt, 'tier' => $tier];
}

/* Ticket Booking / Car Rental: a short review (one to three lines) written about the link's title and
 * description - no letter greeting or sign-off - with a fresh length, voice and angle every time. */
function feedback_recipe_booking(int $rating, string $coName, string $city, string $country, array $svc, string $desc, array $recent, string $niche): array {
    $pick = fn(array $a) => $a[random_int(0, count($a) - 1)];
    $thing = $niche === 'ticket' ? 'booking' : 'car rental';
    $firstCo = preg_replace('/\s+(LLC|INC|LTD|CORP|CO)\.?$/i', '', $coName);
    $r = random_int(1, 100);
    if ($r <= 38)     { $tier = 'one line';    $shape = 'ONE short sentence of ' . random_int(6, 9) . ' to ' . random_int(12, 16) . ' words'; }
    elseif ($r <= 74) { $tier = 'two lines';   $shape = 'TWO short sentences, ' . random_int(18, 24) . ' to ' . random_int(30, 38) . ' words in total'; }
    else              { $tier = 'three lines'; $shape = 'THREE short sentences, ' . random_int(30, 38) . ' to ' . random_int(46, 58) . ' words in total'; }
    $voice = $pick(['casual and quick, like a text message', 'plain and matter-of-fact', 'warm and friendly', 'brief and businesslike', 'relaxed, with contractions',
        'polite and a little formal', 'upbeat but understated', 'practical, a frequent traveller who books a lot', 'a first-time customer, slightly relieved it all worked',
        'a parent booking for the family', 'someone in a hurry who appreciated the speed', 'dry and to the point']);
    $angles = $niche === 'ticket'
        ? ['how fast the booking was confirmed', 'getting the tickets / confirmation by e-mail', 'the price', 'the seats or class they got', 'the route or travel dates being exactly right',
           'how simple the payment was', 'peace of mind before the trip', 'a question that was answered quickly', 'a small change that was handled', 'how clear everything was']
        : ['how easy the reservation was', 'how fast it was confirmed', 'the pick-up', 'the car itself', 'the price for the dates', 'the rental dates being exactly right',
           'how simple the payment was', 'a question that was answered quickly', 'a small change of time or place that was handled', 'the return / drop-off'];
    $angle = $pick($angles);
    $start = $pick(['Start with the ' . $thing . ' itself.', 'Start with how it felt.', 'Start with a short verdict (2-4 words), then explain.', 'Start with what they needed.',
        'Start with a detail from the description.', 'Start with the company name ' . $firstCo . '.', 'Start mid-thought, like a quick comment left after paying.', 'Start with the result.']);
    $useDetail = $desc !== '' && random_int(1, 100) <= 75;
    $tone = [1 => 'unhappy and disappointed but polite', 2 => 'let down, with reservations', 3 => 'neutral - a mix of good and not so good', 4 => 'pleased, with one tiny reservation', 5 => 'genuinely pleased, without hype'][$rating];
    $avoid = [];
    foreach ($recent as $t) { $w = preg_split('/\s+/', trim((string)preg_replace('/\s+/', ' ', $t))); if (count($w) >= 3) $avoid[] = implode(' ', array_slice($w, 0, 5)); }
    $avoid = array_slice(array_values(array_unique($avoid)), 0, 15);
    $banned = ['highly recommend', 'exceeded my expectations', 'went above and beyond', 'smooth process', 'seamless', 'hassle-free experience', 'top-notch', 'five stars', '10/10',
        'will definitely use again', 'great service', 'excellent service', 'from start to finish', 'the whole process', 'I just wanted to', 'a quick note'];
    $system = 'You write very short, real-sounding customer feedback in the first person, as if the customer typed it right after paying. '
        . 'Plain text only: no greeting, no sign-off, no name, no quotes, no emojis, no hashtags, no markdown. '
        . 'It is about a ' . $thing . ' - never about a project, deliverables or "work". Never invent prices, dates, staff names or facts that were not given. '
        . 'The sentiment must match a ' . $rating . '/5 rating. Forbidden phrases (or close paraphrases): ' . implode('; ', $banned) . '.';
    $prompt = "Write the feedback now.\n"
        . "Length: {$shape}.\n"
        . "Voice: {$voice}.\nTone: {$tone}.\n"
        . "Focus on: {$angle}.\n"
        . "{$start}\n"
        . "Facts:\n- Company: {$coName}\n- " . ucfirst($thing) . ': ' . implode(', ', $svc) . "\n"
        . ($desc !== '' ? '- Details: ' . $desc . "\n" : '')
        . ($city !== '' && random_int(0, 3) === 0 ? '- Customer is from ' . trim($city . ($country !== '' ? ', ' . $country : '')) . " (mention only if natural)\n" : '')
        . ($useDetail ? "Mention one concrete detail from the Details line in your own words (not copied word for word).\n" : 'Mention the ' . $thing . " by what it is, in plain words.\n")
        . (random_int(0, 2) === 0 ? "You may use one exclamation mark.\n" : "No exclamation marks.\n")
        . ($avoid ? "Must NOT begin like any of these earlier feedbacks:\n- " . implode("\n- ", $avoid) . "\n" : '')
        . 'Random seed (never mention it): ' . random_int(100000, 999999) . "\n"
        . 'Output only the feedback text.';
    return ['system' => $system, 'prompt' => $prompt, 'tier' => $tier];
}

/* True when $text opens with the same first three words as a recent feedback. */
function feedback_same_opening(string $text, array $recent): bool {
    $key = fn(string $t) => implode(' ', array_slice(preg_split('/[^a-z0-9\']+/', strtolower($t), -1, PREG_SPLIT_NO_EMPTY), 0, 3));
    $k = $key($text);
    if ($k === '') return false;
    foreach ($recent as $r) if ($key((string)$r) === $k) return true;
    return false;
}

/* Strip wrappers the model sometimes adds (quotes, "Subject:" lines, code fences). */
function feedback_clean(string $t): string {
    $t = trim($t);
    $t = preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $t);
    $t = preg_replace('/^(Subject|Re|Feedback)\s*:[^\n]*\n+/i', '', $t);
    $t = trim($t, " \t\n\r\"'“”");
    $t = str_replace(["\r\n", "\r"], "\n", $t);
    return preg_replace("/\n{3,}/", "\n\n", $t);
}

/* Recent letters (newest first) used for the "do not resemble" check; rating prefix removed. */
function feedback_recent_letters(int $cid, int $limit = 40): array {
    $sql = "SELECT feedback_text FROM orders WHERE feedback_text IS NOT NULL AND feedback_text<>'' " . ($cid > 0 ? 'AND company_id=' . $cid . ' ' : '') . 'ORDER BY id DESC LIMIT ' . (int)$limit;
    $out = [];
    foreach (db()->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $t = trim((string)preg_replace('/^\[\d\/5\]\s*/', '', (string)$t));
        if ($t !== '') $out[] = $t;
    }
    if (count($out) < 10 && $cid > 0) { // young company: compare against everyone's letters too
        foreach (db()->query("SELECT feedback_text FROM orders WHERE feedback_text IS NOT NULL AND feedback_text<>'' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $t = trim((string)preg_replace('/^\[\d\/5\]\s*/', '', (string)$t));
            if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
        }
    }
    return $out;
}

/* Highest Jaccard similarity of 3-word shingles between $text and any recent letter (0..1). */
function feedback_similarity_max(string $text, array $recent): float {
    $sh = fn(string $t): array => (function (string $t): array {
        $w = preg_split('/[^a-z0-9]+/', strtolower($t), -1, PREG_SPLIT_NO_EMPTY);
        $set = [];
        for ($i = 0; $i + 2 < count($w); $i++) $set[$w[$i] . ' ' . $w[$i + 1] . ' ' . $w[$i + 2]] = true;
        return $set;
    })($t);
    $a = $sh($text);
    if (!$a) return 0.0;
    $max = 0.0;
    foreach ($recent as $r) {
        $b = $sh($r);
        if (!$b) continue;
        $inter = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $inter;
        if ($union > 0) $max = max($max, $inter / $union);
    }
    return $max;
}
