<?php
declare(strict_types=1);

/**
 * Public marketing homepage + machine-readable endpoints (robots.txt, sitemap.xml).
 * Server-rendered raw HTML (no JS needed) so AI crawlers and agents can read it.
 * Supports Accept: text/markdown content negotiation (acceptmarkdown.com).
 */

/* Highest q-value in an Accept header that matches $type (exact, a type wildcard
 * like "text/" star, or the all-types wildcard). Returns -1 when not acceptable. */
function accept_q(string $accept, string $type): float {
    $accept = strtolower($accept);
    [$maj] = explode('/', $type);
    $best = -1.0;
    foreach (explode(',', $accept) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        $bits = explode(';', $part);
        $mt = trim($bits[0]);
        $q = 1.0;
        for ($i = 1; $i < count($bits); $i++) {
            $b = trim($bits[$i]);
            if (strpos($b, 'q=') === 0) { $q = (float)substr($b, 2); }
        }
        if ($mt === $type || $mt === $maj . '/*' || $mt === '*/*') {
            if ($q > $best) $best = $q;
        }
    }
    return $best;
}

/* True when the client explicitly prefers text/markdown over text/html. Browsers
 * (which send text/html and the all-types wildcard but never text/markdown) always
 * get false. */
function prefers_markdown(): bool {
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    if (stripos($accept, 'markdown') === false) return false;
    $md = accept_q($accept, 'text/markdown');
    if ($md <= 0) return false;
    $html = accept_q($accept, 'text/html');
    return $md >= ($html < 0 ? 0.0 : $html);
}

/* Structured product copy reused by both the HTML and Markdown representations. */
function home_content(): array {
    return [
        'brand' => '' . brand_name() . '',
        'tagline' => 'Secure hosted payment links for every brand you run.',
        'intro' => '' . brand_name() . ' is a multi-tenant payment-link platform that lets agencies and merchants collect card and PayPal payments through branded, hosted checkout pages. Each company you add gets its own logo, service catalogue, terms and gateway credentials, so a single dashboard can bill customers under many different brands without mixing their data.',
        'features' => [
            ['Branded hosted checkout', 'Share a simple link and customers pay on a secure, mobile-friendly page carrying your company logo, colours and business name - no code or plugins to install.'],
            ['Card and PayPal gateways', 'Accept Visa, Mastercard, American Express and Discover through NMI or Authorize.Net, plus PayPal and guest card checkout, with 3-D Secure support where the bank requires it.'],
            ['Automatic receipts and invoices', 'Every successful payment generates a PDF receipt and itemised invoice, emailed to the customer and your team, with matching records kept in your admin panel.'],
            ['Dispute and chargeback protection', 'We capture the signed authorisation, IP address, device, location and timestamp for each payment and bundle them into a dispute-shield report you can use as evidence.'],
            ['Multi-company dashboard', 'Manage unlimited companies, staff logins, prefixes and payment links from one place, with cross-company search by name, phone, email or card and CSV exports for accounting.'],
            ['Built-in webmail and reports', 'Connect each company mailbox to read customer replies inline and receive daily settlement reports broken down by card brand and gateway.'],
        ],
        'steps' => [
            'Add a company with its branding, services and payment gateway keys.',
            'Create a payment link for a fixed price or let the customer choose the amount.',
            'Send the link - the customer pays on your branded, PCI-conscious checkout page.',
            'Receipts, invoices and a signed authorisation record are generated automatically.',
        ],
    ];
}

/* Public homepage. Serves Markdown to agents that ask for it, HTML otherwise. */
function public_home(string $method = 'GET'): void {
    $c = home_content();
    $url = rtrim(base_url(), '/') . '/';

    // Content negotiation: caches must key on Accept so a CDN never serves the
    // HTML variant to an agent asking for Markdown (acceptmarkdown.com).
    header('Vary: Accept, Accept-Encoding');

    if (prefers_markdown()) {
        header('Content-Type: text/markdown; charset=utf-8');
        echo home_markdown($c, $url);
        return;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo home_html($c, $url);
}

/* Markdown representation of the homepage (clean prose, no layout markup). */
function home_markdown(array $c, string $url): string {
    $md  = '# ' . $c['brand'] . "\n\n";
    $md .= '> ' . $c['tagline'] . "\n\n";
    $md .= $c['intro'] . "\n\n";
    $md .= "## Features\n\n";
    foreach ($c['features'] as $f) {
        $md .= '- **' . $f[0] . '** — ' . $f[1] . "\n";
    }
    $md .= "\n## How it works\n\n";
    foreach ($c['steps'] as $i => $s) {
        $md .= ($i + 1) . '. ' . $s . "\n";
    }
    $md .= "\n## Get started\n\n";
    $md .= 'Sign in to the admin control panel at ' . $url . "admin/login to add a company and create your first payment link.\n";
    return $md;
}

/* HTML representation: server-rendered, no JavaScript required, with SEO meta and
 * JSON-LD identity so AI agents can parse the product programmatically. */
function home_html(array $c, string $url): string {
    $brand = h($c['brand']);
    $desc  = h($c['tagline'] . ' ' . $c['intro']);
    $descShort = h($c['tagline'] . ' ' . 'Collect card and PayPal payments through branded hosted checkout pages, with automatic receipts, invoices and dispute protection.');
    $canonical = h($url);

    $ld = [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'SoftwareApplication',
                'name' => $c['brand'],
                'applicationCategory' => 'FinanceApplication',
                'operatingSystem' => 'Web',
                'url' => $url,
                'description' => $c['tagline'] . ' ' . $c['intro'],
                'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
            ],
            [
                '@type' => 'Organization',
                'name' => $c['brand'],
                'url' => $url,
                'description' => $c['tagline'],
            ],
        ],
    ];
    $ldJson = json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $features = '';
    foreach ($c['features'] as $f) {
        $features .= '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6">'
            . '<h3 class="font-bold text-slate-800 mb-1">' . h($f[0]) . '</h3>'
            . '<p class="text-sm text-slate-500 leading-relaxed">' . h($f[1]) . '</p></div>';
    }
    $steps = '';
    foreach ($c['steps'] as $i => $s) {
        $steps .= '<li class="flex gap-3"><span class="shrink-0 h-7 w-7 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-bold text-sm">' . ($i + 1) . '</span>'
            . '<span class="text-slate-600 leading-relaxed pt-0.5">' . h($s) . '</span></li>';
    }

    $out = '<!doctype html>
<html lang="en" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $brand . ' — Secure Hosted Payment Links</title>
<meta name="description" content="' . $descShort . '">
<link rel="canonical" href="' . $canonical . '">
<meta property="og:type" content="website">
<meta property="og:site_name" content="' . $brand . '">
<meta property="og:title" content="' . $brand . ' — Secure Hosted Payment Links">
<meta property="og:description" content="' . $descShort . '">
<meta property="og:url" content="' . $canonical . '">
<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="' . $brand . ' — Secure Hosted Payment Links">
<meta name="twitter:description" content="' . $descShort . '">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Great+Vibes&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/app.css">
<style>
  html{-webkit-text-size-adjust:100%}
  body{overflow-x:hidden}
  img,svg,video,canvas{max-width:100%;height:auto}
  code{overflow-wrap:anywhere;word-break:break-word}
  input,select,textarea{max-width:100%}
</style>
<script type="application/ld+json">' . $ldJson . '</script>
</head>
<body class="h-full bg-slate-50 text-slate-800 antialiased">
<header class="bg-white border-b border-slate-200">
  <div class="max-w-6xl mx-auto px-4 h-16 flex items-center justify-between">
    <span class="flex items-center">' . brand_wordmark_html('pl-wm-md', true, 'home-wordmark') . '</span>
    <a href="/admin/login" data-testid="home-admin-login" class="rounded-xl bg-brand-500 text-white text-sm font-semibold px-4 py-2 hover:bg-brand-600">Sign in</a>
  </div>
</header>
<main class="max-w-6xl mx-auto px-4">
  <section class="py-16 text-center">
    <div class="flex items-end justify-center gap-3 sm:gap-5 mb-8" aria-hidden="true" data-testid="home-mascots"><img src="/assets/mascots/plane.webp" alt="" class="h-16 sm:h-20 w-auto pl-bob"><img src="/assets/mascots/car.webp" alt="" class="h-14 sm:h-20 w-auto pl-bob pl-bob-2"><img src="/assets/mascots/ticket.webp" alt="" class="h-12 sm:h-14 w-auto pl-bob pl-bob-3"><img src="/assets/mascots/megaphone.webp" alt="" class="h-14 sm:h-20 w-auto pl-bob"></div>
    <h1 class="text-4xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight text-slate-900">Secure hosted payment links<br class="hidden sm:block"> for every brand you run</h1>
    <p class="mt-6 max-w-2xl mx-auto text-base sm:text-lg text-slate-500 leading-relaxed">' . h($c['intro']) . '</p>
    <div class="mt-8 flex items-center justify-center gap-3">
      <a href="/admin/login" class="rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-bold px-6 py-3 shadow-lg shadow-indigo-200 hover:opacity-95">Open the dashboard</a>
    </div>
  </section>

  <section class="pb-12" aria-labelledby="features-heading">
    <h2 id="features-heading" class="text-2xl font-extrabold text-slate-800 mb-6 text-center">What you can do</h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">' . $features . '</div>
  </section>

  <section class="pb-16" aria-labelledby="how-heading">
    <h2 id="how-heading" class="text-2xl font-extrabold text-slate-800 mb-6 text-center">How it works</h2>
    <ol class="max-w-2xl mx-auto space-y-4 bg-white rounded-2xl border border-slate-100 shadow-sm p-6">' . $steps . '</ol>
  </section>
</main>
<footer class="border-t border-slate-200 bg-white">
  <div class="max-w-6xl mx-auto px-4 py-8 text-sm text-slate-400 flex flex-col sm:flex-row items-center justify-between gap-3">
    <span>&copy; ' . date('Y') . ' ' . $brand . '. All rights reserved.</span>
    <nav class="flex flex-wrap items-center gap-4">
      <a href="/terms" class="font-semibold text-slate-500 hover:text-brand-700">Terms</a>
      <a href="/privacy-policy" class="font-semibold text-slate-500 hover:text-brand-700">Privacy Policy</a>
      <a href="/quickbooks/connect" class="font-semibold text-slate-500 hover:text-brand-700">Connect QuickBooks</a>
      <a href="/admin/login" class="font-semibold text-brand-600 hover:text-brand-700">Admin login</a>
    </nav>
  </div>
</footer>
</body>
</html>';
    return $out;
}

/* robots.txt: allow known AI agents to read the public site while keeping the
 * admin/staff areas and internal folders out of crawls. */
function serve_robots_txt(): void {
    header('Content-Type: text/plain; charset=utf-8');
    $sitemap = rtrim(base_url(), '/') . '/sitemap.xml';
    $agents = ['GPTBot', 'ChatGPT-User', 'OAI-SearchBot', 'ClaudeBot', 'Claude-Web', 'anthropic-ai',
               'Google-Extended', 'PerplexityBot', 'PerplexityBot/1.0', 'DeepSeekBot', 'Applebot-Extended',
               'Bytespider', 'CCBot', 'cohere-ai', 'Meta-ExternalAgent'];
    $disallow = "Disallow: /admin\nDisallow: /staff\nDisallow: /rest\nDisallow: /cron\nDisallow: /webhook\nDisallow: /data\nDisallow: /vendor\nDisallow: /lib\nDisallow: /controllers\nDisallow: /scripts\n";
    $out  = "User-agent: *\n" . $disallow . "Allow: /$\n\n";
    foreach ($agents as $a) {
        $out .= 'User-agent: ' . $a . "\n" . $disallow . "Allow: /\n\n";
    }
    $out .= 'Sitemap: ' . $sitemap . "\n";
    echo $out;
}

/* Minimal sitemap listing the public homepage (helps brand-name indexing). */
function serve_sitemap_xml(): void {
    header('Content-Type: application/xml; charset=utf-8');
    $url = h(rtrim(base_url(), '/') . '/');
    $base = h(rtrim(base_url(), '/'));
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
        . '  <url><loc>' . $url . '</loc><changefreq>weekly</changefreq><priority>1.0</priority></url>' . "\n"
        . '  <url><loc>' . $base . '/terms</loc><changefreq>yearly</changefreq><priority>0.3</priority></url>' . "\n"
        . '  <url><loc>' . $base . '/privacy-policy</loc><changefreq>yearly</changefreq><priority>0.3</priority></url>' . "\n"
        . '  <url><loc>' . $base . '/quickbooks/connect</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>' . "\n"
        . '</urlset>' . "\n";
}

/* ---------- Legal & QuickBooks connection pages (public, no login) ----------
 * Real, publicly reachable URLs that Intuit's app-connection form requires
 * (EULA, Privacy Policy, Launch, Connect/Reconnect, Disconnect). */

function pup_company(): array {
    return [
        'brand'   => '' . brand_name() . '',
        'legal'   => 'Synorix Solutions LLC',
        'email'   => 'info@synorixsolutions.com',
        'phone'   => '(832) 655-2347',
        'address' => '304 Kay St, Belton, SC 29627, USA',
        'state'   => 'South Carolina',
    ];
}

function pup_page_shell(string $title, string $desc, string $main): string {
    $co = pup_company();
    $brand = h($co['brand']);
    $t = h($title);
    $d = h($desc);
    $canonical = h(rtrim(base_url(), '/') . ($_SERVER['REQUEST_URI'] ?? '/'));
    return '<!doctype html>
<html lang="en" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $t . ' — ' . $brand . '</title>
<meta name="description" content="' . $d . '">
<link rel="canonical" href="' . $canonical . '">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png?v=3">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Great+Vibes&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/app.css">
<style>
  html{-webkit-text-size-adjust:100%}
  body{overflow-x:hidden}
  .prose-legal h2{font-weight:800;color:#1e293b;margin:1.75rem 0 .5rem;font-size:1.125rem}
  .prose-legal h3{font-weight:700;color:#334155;margin:1.25rem 0 .35rem;font-size:1rem}
  .prose-legal p,.prose-legal li{color:#475569;line-height:1.7;font-size:.925rem}
  .prose-legal ul{list-style:disc;padding-left:1.25rem;margin:.5rem 0}
  .prose-legal a{color:#0284c7;font-weight:600}
</style>
</head>
<body class="h-full bg-slate-50 text-slate-800 antialiased">
<header class="bg-white border-b border-slate-200">
  <div class="max-w-6xl mx-auto px-4 h-16 flex items-center justify-between">
    <a href="/" class="flex items-center">' . brand_wordmark_html('pl-wm-md', true, 'home-wordmark') . '</a>
    <a href="/admin/login" class="rounded-xl bg-brand-500 text-white text-sm font-semibold px-4 py-2 hover:bg-brand-600">Sign in</a>
  </div>
</header>
<main class="max-w-3xl mx-auto px-4 py-12">' . $main . '</main>
<footer class="border-t border-slate-200 bg-white">
  <div class="max-w-6xl mx-auto px-4 py-8 text-sm text-slate-400 flex flex-col sm:flex-row items-center justify-between gap-3">
    <span>&copy; ' . date('Y') . ' ' . $brand . '. All rights reserved.</span>
    <nav class="flex flex-wrap items-center gap-4">
      <a href="/terms" class="font-semibold text-slate-500 hover:text-brand-700">Terms</a>
      <a href="/privacy-policy" class="font-semibold text-slate-500 hover:text-brand-700">Privacy Policy</a>
      <a href="/quickbooks/connect" class="font-semibold text-slate-500 hover:text-brand-700">Connect QuickBooks</a>
      <a href="/admin/login" class="font-semibold text-brand-600 hover:text-brand-700">Admin login</a>
    </nav>
  </div>
</footer>
</body>
</html>';
}

/* EULA / Terms of Service. Public URL: /terms */
function serve_terms_page(): void {
    $co = pup_company();
    $brand = h($co['brand']); $legal = h($co['legal']); $email = h($co['email']);
    $phone = h($co['phone']); $addr = h($co['address']); $state = h($co['state']);
    $updated = date('F j, Y');
    header('Content-Type: text/html; charset=utf-8');
    $main = '
<h1 class="text-3xl font-extrabold text-slate-900">Terms of Service &amp; End User License Agreement</h1>
<p class="text-sm text-slate-400 mt-1">Last updated ' . $updated . '</p>
<div class="prose-legal mt-6">
  <p>These Terms of Service and End User License Agreement (the &ldquo;Agreement&rdquo;) govern your access to and use of ' . $brand . ', a hosted payment-link platform operated by ' . $legal . ' (&ldquo;we&rdquo;, &ldquo;us&rdquo; or &ldquo;the Company&rdquo;). By creating an account, connecting a payment provider, or using the service, you agree to this Agreement.</p>

  <h2>1. The Service</h2>
  <p>' . $brand . ' lets merchants and agencies create branded, hosted checkout pages (&ldquo;payment links&rdquo;) and collect card and wallet payments through third-party payment processors that you connect, including Intuit QuickBooks Payments, Stripe, PayPal, Authorize.Net and NMI. We provide the software and hosting; we are not a bank, money transmitter, or payment processor and we do not take custody of your customers&rsquo; funds.</p>

  <h2>2. Accounts &amp; Eligibility</h2>
  <p>You must be at least 18 years old and authorized to bind your business to this Agreement. You are responsible for the accuracy of the information you provide, for maintaining the confidentiality of your credentials, and for all activity that occurs under your account.</p>

  <h2>3. Third-Party Payment Providers</h2>
  <p>When you connect a processor such as Intuit QuickBooks Payments, your use of that processor is also governed by that processor&rsquo;s own terms and privacy policy. You authorize ' . $brand . ' to transmit transaction and connection data to and from the processor solely to enable the payment services you request. You are responsible for holding a valid account in good standing with each processor you connect.</p>

  <h2>4. Acceptable Use</h2>
  <ul>
    <li>Do not use the service for any unlawful, fraudulent, or deceptive activity, or for any business category prohibited by your connected payment processors.</li>
    <li>Do not attempt to gain unauthorized access to the service, other tenants&rsquo; data, or our systems.</li>
    <li>Do not store, transmit, or request full card data outside the hosted checkout pages provided by the service.</li>
    <li>You are responsible for complying with all applicable laws, card-network rules, and PCI-DSS obligations that apply to your business.</li>
  </ul>

  <h2>5. Fees</h2>
  <p>Any subscription or usage fees for ' . $brand . ' will be communicated to you separately. Fees charged by your connected payment processors are governed by your agreements with those processors.</p>

  <h2>6. Intellectual Property</h2>
  <p>The service, including its software, design and content, is owned by ' . $legal . ' and its licensors. We grant you a limited, non-exclusive, non-transferable, revocable license to use the service for your internal business purposes during your subscription. You retain ownership of the content and data you submit.</p>

  <h2>7. Disclaimers</h2>
  <p>The service is provided &ldquo;as is&rdquo; and &ldquo;as available&rdquo; without warranties of any kind, whether express or implied, including merchantability, fitness for a particular purpose and non-infringement. We do not warrant that the service will be uninterrupted or error-free.</p>

  <h2>8. Limitation of Liability</h2>
  <p>To the maximum extent permitted by law, ' . $legal . ' will not be liable for any indirect, incidental, special, consequential or punitive damages, or for lost profits or revenues, arising out of or related to your use of the service. Our aggregate liability for any claim will not exceed the amount you paid us for the service in the twelve months preceding the claim.</p>

  <h2>9. Termination</h2>
  <p>You may stop using the service and disconnect any payment provider at any time. We may suspend or terminate your access if you breach this Agreement or if required to protect the service or comply with law. Upon termination, your right to use the service ends.</p>

  <h2>10. Governing Law</h2>
  <p>This Agreement is governed by the laws of the State of ' . $state . ', United States, without regard to its conflict-of-laws rules.</p>

  <h2>11. Changes</h2>
  <p>We may update this Agreement from time to time. Material changes will be reflected by updating the &ldquo;Last updated&rdquo; date on this page, and continued use of the service constitutes acceptance of the revised Agreement.</p>

  <h2>12. Contact</h2>
  <p>' . $legal . '<br>' . $addr . '<br>Email: <a href="mailto:' . $email . '">' . $email . '</a><br>Phone: ' . $phone . '</p>
</div>';
    echo pup_page_shell('Terms of Service', 'Terms of Service and End User License Agreement for ' . $co['brand'] . ', operated by ' . $co['legal'] . '.', $main);
}

/* Privacy Policy. Public URL: /privacy-policy */
function serve_privacy_page(): void {
    $co = pup_company();
    $brand = h($co['brand']); $legal = h($co['legal']); $email = h($co['email']);
    $phone = h($co['phone']); $addr = h($co['address']);
    $updated = date('F j, Y');
    header('Content-Type: text/html; charset=utf-8');
    $main = '
<h1 class="text-3xl font-extrabold text-slate-900">Privacy Policy</h1>
<p class="text-sm text-slate-400 mt-1">Last updated ' . $updated . '</p>
<div class="prose-legal mt-6">
  <p>This Privacy Policy explains how ' . $legal . ' (&ldquo;we&rdquo;, &ldquo;us&rdquo;) collects, uses and protects information in connection with ' . $brand . ', our hosted payment-link platform. By using the service you agree to the practices described here.</p>

  <h2>1. Information We Collect</h2>
  <ul>
    <li><strong>Account information</strong> &mdash; names, business details, email addresses and login credentials of platform users.</li>
    <li><strong>Payment-connection data</strong> &mdash; OAuth tokens and company (realm) identifiers issued by processors such as Intuit QuickBooks Payments when you connect them. Gateway secrets are stored encrypted.</li>
    <li><strong>Transaction data</strong> &mdash; amounts, order references, timestamps, payment status, and the last four digits and brand of a card. We do not store full card numbers or CVV codes; card data is handled by the connected processor.</li>
    <li><strong>Technical data</strong> &mdash; IP address, device and browser details, and timestamps captured for security and dispute-evidence purposes.</li>
  </ul>

  <h2>2. How We Use Information</h2>
  <ul>
    <li>To provide, operate and secure the payment-link service and generate receipts and invoices.</li>
    <li>To transmit the data necessary to complete payments through the processors you connect.</li>
    <li>To prevent fraud, resolve disputes and comply with legal and card-network obligations.</li>
    <li>To communicate with you about your account and the service.</li>
  </ul>

  <h2>3. Intuit QuickBooks Data</h2>
  <p>When you connect Intuit QuickBooks Payments, we access and store only the tokens and identifiers needed to process the payments you initiate and to keep the connection active. We use QuickBooks data solely to provide the payment features you request and do not sell it or use it for advertising. You can disconnect QuickBooks at any time, after which we stop using the connection and remove the stored tokens.</p>

  <h2>4. How We Share Information</h2>
  <p>We share information only with: (a) the payment processors and service providers required to deliver the service; (b) authorized users within your own organization; and (c) authorities when required by law. We do not sell personal information.</p>

  <h2>5. Data Retention</h2>
  <p>We retain account and transaction records for as long as your account is active and as required for accounting, dispute-resolution and legal compliance. You may request deletion of data that we are not legally required to keep.</p>

  <h2>6. Security</h2>
  <p>We use encryption for stored gateway secrets, transport-layer security for data in transit, and access controls to protect information. No method of transmission or storage is completely secure, and we cannot guarantee absolute security.</p>

  <h2>7. Cookies</h2>
  <p>We use strictly necessary cookies to keep you signed in and to protect against cross-site request forgery. We do not use third-party advertising cookies.</p>

  <h2>8. Your Rights</h2>
  <p>Depending on your location, you may have the right to access, correct, or delete your personal information, or to object to certain processing. Contact us using the details below to exercise these rights.</p>

  <h2>9. Children</h2>
  <p>The service is intended for businesses and is not directed to children under 13, and we do not knowingly collect their information.</p>

  <h2>10. Changes</h2>
  <p>We may update this Privacy Policy from time to time. The &ldquo;Last updated&rdquo; date above reflects the latest revision.</p>

  <h2>11. Contact</h2>
  <p>' . $legal . '<br>' . $addr . '<br>Email: <a href="mailto:' . $email . '">' . $email . '</a><br>Phone: ' . $phone . '</p>
</div>';
    echo pup_page_shell('Privacy Policy', 'Privacy Policy for ' . $co['brand'] . ', operated by ' . $co['legal'] . '.', $main);
}

/* QuickBooks Launch + Connect/Reconnect landing. Public URL: /quickbooks/connect */
function serve_qb_connect_page(): void {
    $co = pup_company();
    $brand = h($co['brand']);
    header('Content-Type: text/html; charset=utf-8');
    $main = '
<div class="text-center">
  <span class="inline-flex h-14 w-14 rounded-2xl bg-[#2ca01c] text-white items-center justify-center font-extrabold text-2xl shadow-lg">qb</span>
  <h1 class="mt-4 text-3xl font-extrabold text-slate-900">Connect QuickBooks to ' . $brand . '</h1>
  <p class="mt-3 max-w-xl mx-auto text-slate-500 leading-relaxed">Link your Intuit QuickBooks Payments account so ' . $brand . ' can process card payments on your branded checkout pages. The connection uses Intuit&rsquo;s secure OAuth sign-in &mdash; we never see your QuickBooks password.</p>
</div>

<div class="mt-8 bg-white rounded-2xl border border-slate-100 shadow-sm p-6">
  <h2 class="font-bold text-slate-800 mb-4">How to connect</h2>
  <ol class="space-y-4">
    <li class="flex gap-3"><span class="shrink-0 h-7 w-7 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-bold text-sm">1</span><span class="text-slate-600 leading-relaxed pt-0.5">Sign in to your ' . $brand . ' admin dashboard.</span></li>
    <li class="flex gap-3"><span class="shrink-0 h-7 w-7 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-bold text-sm">2</span><span class="text-slate-600 leading-relaxed pt-0.5">Open the company you want to bill under and go to its Payment Gateways &rarr; QuickBooks section.</span></li>
    <li class="flex gap-3"><span class="shrink-0 h-7 w-7 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-bold text-sm">3</span><span class="text-slate-600 leading-relaxed pt-0.5">Enter your QuickBooks Client ID and Secret, save, then click <strong>Connect to QuickBooks</strong> to authorize with Intuit.</span></li>
    <li class="flex gap-3"><span class="shrink-0 h-7 w-7 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-bold text-sm">4</span><span class="text-slate-600 leading-relaxed pt-0.5">Intuit returns you to ' . $brand . ' and the connection is marked active. You can reconnect here any time.</span></li>
  </ol>
  <div class="mt-6 flex flex-col sm:flex-row gap-3">
    <a href="/admin/login" data-testid="qb-connect-signin" class="flex-1 text-center rounded-xl bg-[#2ca01c] text-white font-bold px-6 py-3 shadow-lg hover:opacity-90">Sign in to connect QuickBooks</a>
    <a href="/quickbooks/disconnected" class="flex-1 text-center rounded-xl bg-slate-100 text-slate-600 font-semibold px-6 py-3 hover:bg-slate-200">Disconnected? Learn more</a>
  </div>
</div>

<p class="mt-6 text-center text-sm text-slate-400">By connecting you agree to our <a href="/terms" class="font-semibold text-brand-600">Terms</a> and <a href="/privacy-policy" class="font-semibold text-brand-600">Privacy Policy</a>.</p>';
    echo pup_page_shell('Connect QuickBooks', 'Connect your Intuit QuickBooks Payments account to ' . $co['brand'] . '.', $main);
}

/* QuickBooks disconnect confirmation. Public URL: /quickbooks/disconnected */
function serve_qb_disconnected_page(): void {
    $co = pup_company();
    $brand = h($co['brand']);
    header('Content-Type: text/html; charset=utf-8');
    $main = '
<div class="text-center">
  <span class="inline-flex h-14 w-14 rounded-full bg-amber-100 text-amber-600 items-center justify-center text-2xl font-bold shadow-sm">&times;</span>
  <h1 class="mt-4 text-3xl font-extrabold text-slate-900">QuickBooks has been disconnected</h1>
  <p class="mt-3 max-w-xl mx-auto text-slate-500 leading-relaxed">Your Intuit QuickBooks Payments account is no longer connected to ' . $brand . '. Existing payment links that relied on QuickBooks will stop processing new payments until you reconnect. No further data is exchanged with QuickBooks once disconnected.</p>
  <div class="mt-8 flex flex-col sm:flex-row gap-3 justify-center">
    <a href="/quickbooks/connect" data-testid="qb-reconnect" class="rounded-xl bg-[#2ca01c] text-white font-bold px-6 py-3 shadow-lg hover:opacity-90">Reconnect QuickBooks</a>
    <a href="/admin/login" class="rounded-xl bg-slate-100 text-slate-600 font-semibold px-6 py-3 hover:bg-slate-200">Go to admin sign-in</a>
  </div>
</div>';
    echo pup_page_shell('QuickBooks Disconnected', 'Your QuickBooks account has been disconnected from ' . $co['brand'] . '. Reconnect any time.', $main);
}
