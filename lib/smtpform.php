<?php
declare(strict_types=1);

/* SMTP page: provider presets, server fields and the backup Gmail. */

function smtp_zoho_regions(): array {
    return ['com' => 'zoho.com (USA / global)', 'in' => 'zoho.in (India)', 'eu' => 'zoho.eu (Europe)', 'com.au' => 'zoho.com.au (Australia)',
        'jp' => 'zoho.jp (Japan)', 'ca' => 'zohocloud.ca (Canada)', 'sa' => 'zoho.sa (Saudi Arabia)', 'uk' => 'zoho.uk (United Kingdom)'];
}
function smtp_ses_regions(): array {
    return ['us-east-1', 'us-east-2', 'us-west-1', 'us-west-2', 'ca-central-1', 'eu-west-1', 'eu-west-2', 'eu-central-1', 'ap-south-1', 'ap-southeast-1', 'ap-southeast-2', 'ap-northeast-1'];
}
function smtp_zoho_host(string $region, bool $org): string {
    $d = $region === 'ca' ? 'zohocloud.ca' : 'zoho.' . $region;
    return ($org ? 'smtppro.' : 'smtp.') . $d;
}

function smtp_help_html(): array {
    $a = fn($u, $t) => '<a href="' . $u . '" target="_blank" rel="noopener" class="text-brand-600 font-semibold underline">' . $t . '</a>';
    return [
        'cpanel' => '<b>cPanel / Plesk mailbox.</b> Host is usually <code>mail.yourdomain.com</code> (cPanel &rarr; Email Accounts &rarr; Connect Devices shows it). Port 465 + SSL. Username = the full mailbox address, password = that mailbox&rsquo;s password. If the test says the certificate does not match, untick <b>Strict TLS</b>. Most shared hosts allow 100&ndash;500 e-mails per hour.',
        'gmail' => '<b>Gmail / Google Workspace.</b> Needs an <b>App Password</b>, not the normal password: turn on 2-Step Verification at ' . $a('https://myaccount.google.com/security', 'myaccount.google.com/security') . ', then create one at ' . $a('https://myaccount.google.com/apppasswords', 'myaccount.google.com/apppasswords') . ' and paste the 16 letters. Daily cap about 500 (Gmail) / 2,000 (Workspace).',
        'zoho' => '<b>Zoho Mail.</b> 1) Pick the <b>region</b> your Zoho account lives in (the address you log in at: zoho.com, zoho.in, zoho.eu&hellip;). 2) Pick <b>Business e-mail on your own domain</b> (uses smtppro) or <b>Free @zoho.com</b> (uses smtp). 3) Username = the full Zoho e-mail address. 4) If two-factor login is on, create an <b>App Password</b> in Zoho Accounts &rarr; Security &rarr; App Passwords and use it here. 5) <b>From Email</b> must be that address or one of its aliases (otherwise it is sent from the login address). Zoho&rsquo;s admin can block SMTP for a user: Admin Console &rarr; Users &rarr; the user &rarr; Mail settings &rarr; allow IMAP/SMTP. The daily limit depends on the Zoho plan; when it is reached, mail goes out through the backup Gmail.',
        'office365' => '<b>Microsoft 365 / Outlook.</b> Username = the full mailbox address. The admin must turn on <b>Authenticated SMTP</b> for this mailbox (Microsoft 365 admin center &rarr; Users &rarr; the user &rarr; Mail &rarr; Manage email apps). With multi-factor login, use an app password. Up to 10,000 recipients a day.',
        'sendgrid' => '<b>SendGrid.</b> Username is literally <code>apikey</code>; password = an API key with &ldquo;Mail Send&rdquo; permission (Settings &rarr; API Keys). <b>From Email</b> must be a verified sender or on an authenticated domain.',
        'ses' => '<b>Amazon SES.</b> Pick the region of your SES account. Use the <b>SMTP credentials</b> from SES &rarr; SMTP settings (not your AWS access keys). The <b>From Email</b> / domain must be verified, and the account must be out of the SES sandbox to send to customers.',
        'custom' => '<b>Any other mail server.</b> Enter the host, port and encryption from your provider: 465 = SSL, 587 = TLS (STARTTLS), 25 = none.',
    ];
}

function smtp_server_form_html(array $s): string {
    $presets = smtp_presets(); $p = $s['provider'];
    $zr = (string)global_get('smtp_zoho_region', 'com'); $zorg = (string)global_get('smtp_zoho_org', '1') === '1';
    $sr = (string)global_get('smtp_ses_region', 'us-east-1');
    $in = 'w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none bg-white';
    $lb = 'block text-xs font-semibold text-slate-500 mb-1';
    $o = '<input type="hidden" name="smtp_provider" id="smtp_provider" value="' . h($p) . '" data-testid="smtp-provider-input">';
    $o .= '<div><div class="' . $lb . '">QUICK PRESET</div><div class="flex flex-wrap gap-2" data-testid="smtp-presets">';
    foreach ($presets as $k => $v) {
        $o .= '<button type="button" data-p="' . $k . '" data-testid="smtp-preset-' . $k . '" class="smtp-pill px-4 py-1.5 rounded-full text-xs font-bold border transition-colors ' . ($k === $p ? 'bg-brand-500 text-white border-brand-500' : 'bg-slate-100 text-slate-600 border-slate-200 hover:bg-slate-200') . '">' . h($v['label']) . '</button>';
    }
    $o .= '</div></div>';
    foreach (smtp_help_html() as $k => $t) {
        $o .= '<div data-help="' . $k . '" data-testid="smtp-help-' . $k . '" class="' . ($k === $p ? '' : 'hidden ') . 'rounded-xl bg-brand-50/70 border border-brand-100 p-3 text-xs text-slate-600 leading-relaxed">' . $t . '</div>';
    }
    $zo = ''; foreach (smtp_zoho_regions() as $k => $v) $zo .= '<option value="' . h($k) . '"' . ($k === $zr ? ' selected' : '') . '>' . h($v) . '</option>';
    $o .= '<div data-only="zoho" class="' . ($p === 'zoho' ? '' : 'hidden ') . 'grid grid-cols-1 sm:grid-cols-2 gap-4">'
        . '<div><label class="' . $lb . '">ZOHO REGION</label><select name="smtp_zoho_region" id="smtp_zoho_region" data-testid="smtp-zoho-region" class="' . $in . '">' . $zo . '</select></div>'
        . '<div><label class="' . $lb . '">ZOHO ACCOUNT TYPE</label><select name="smtp_zoho_org" id="smtp_zoho_org" data-testid="smtp-zoho-type" class="' . $in . '"><option value="1"' . ($zorg ? ' selected' : '') . '>Business e-mail on your own domain</option><option value="0"' . ($zorg ? '' : ' selected') . '>Free Zoho address (@zoho.com / @zoho.in / ...)</option></select></div></div>';
    $so = ''; foreach (smtp_ses_regions() as $r) $so .= '<option' . ($r === $sr ? ' selected' : '') . '>' . h($r) . '</option>';
    $o .= '<div data-only="ses" class="' . ($p === 'ses' ? '' : 'hidden ') . '"><label class="' . $lb . '">AMAZON SES REGION</label><select name="smtp_ses_region" id="smtp_ses_region" data-testid="smtp-ses-region" class="' . $in . ' sm:w-64">' . $so . '</select></div>';
    $enc = ''; foreach (['tls' => 'TLS (STARTTLS - 587)', 'ssl' => 'SSL (465)', 'none' => 'None (25)'] as $k => $v) $enc .= '<option value="' . $k . '"' . ($k === $s['secure'] ? ' selected' : '') . '>' . $v . '</option>';
    $o .= '<div class="grid grid-cols-1 sm:grid-cols-3 gap-4">'
        . '<div class="sm:col-span-2"><label class="' . $lb . '">SMTP HOST</label><input name="smtp_host" id="smtp_host" value="' . h($s['host']) . '" placeholder="mail.yourdomain.com" data-testid="smtp-host" class="' . $in . '"></div>'
        . '<div><label class="' . $lb . '">PORT</label><input type="number" name="smtp_port" id="smtp_port" value="' . (int)$s['port'] . '" data-testid="smtp-port" class="' . $in . '"></div>'
        . '<div><label class="' . $lb . '">ENCRYPTION</label><select name="smtp_secure" id="smtp_secure" data-testid="smtp-secure" class="' . $in . '">' . $enc . '</select></div>'
        . '<div><label class="' . $lb . '">USERNAME</label><input name="smtp_user" id="smtp_user" value="' . h($s['user']) . '" placeholder="you@yourdomain.com" autocomplete="off" data-testid="smtp-user" class="' . $in . '"></div>'
        . '<div><label class="' . $lb . '">PASSWORD <span class="text-slate-400 normal-case">(blank = keep)</span></label><input type="password" name="smtp_pass" value="" placeholder="' . ($s['pass'] !== '' ? 'Saved' : 'password / app password') . '" autocomplete="new-password" data-testid="smtp-pass" class="' . $in . '"></div>'
        . '</div>';
    $o .= '<input type="hidden" name="smtp_strict_tls_shown" value="1"><label class="inline-flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="smtp_strict_tls" value="1" data-testid="smtp-strict-tls"' . ($s['strict_tls'] ? ' checked' : '') . '> Strict TLS certificate check (untick only if your own server&rsquo;s certificate does not match its name)</label>';
    // Backup Gmail
    $fbU = (string)global_get('smtp_fb_user', ''); $fbP = (string)global_get('smtp_fb_pass', '') !== '';
    $last = json_decode((string)global_get('smtp_fb_last', ''), true);
    $o .= '<div data-fb class="' . ($p === 'gmail' ? 'hidden ' : '') . 'rounded-xl border border-emerald-200 bg-emerald-50/50 p-4" data-testid="smtp-fallback">'
        . '<div class="text-xs font-semibold text-slate-700 mb-1">&#128260; BACKUP GMAIL</div>'
        . '<p class="text-[11px] text-slate-500 mb-3 leading-relaxed">If the server above cannot send an e-mail (down, wrong login, daily limit reached), it is tried again and then sent through this Gmail, so the customer still gets the link. Replies still go to your main address. Each e-mail&rsquo;s log shows which server sent it.</p>'
        . '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4"><div><label class="' . $lb . '">BACKUP GMAIL ADDRESS</label><input name="smtp_fb_user" value="' . h($fbU) . '" placeholder="you@gmail.com" data-testid="smtp-fb-user" class="' . $in . '"></div>'
        . '<div><label class="' . $lb . '">GMAIL APP PASSWORD <span class="text-slate-400 normal-case">(blank = keep)</span></label><input type="password" name="smtp_fb_pass" value="" placeholder="' . ($fbP ? 'Saved' : '16-letter app password') . '" autocomplete="new-password" data-testid="smtp-fb-pass" class="' . $in . '"></div></div>'
        . ($fbU !== '' && $fbP ? '<p class="mt-2 text-[11px] text-emerald-700 font-semibold" data-testid="smtp-fb-ready">&#10003; Backup is ready</p>' : ($p === 'gmail' && $s['user'] !== '' && $s['pass'] !== '' ? '<p class="mt-2 text-[11px] text-emerald-700 font-semibold" data-testid="smtp-fb-auto">If you leave this empty, your current Gmail (' . h($s['user']) . ') becomes the backup when you save.</p>' : '<p class="mt-2 text-[11px] text-amber-700 font-semibold" data-testid="smtp-fb-missing">No backup set: if the main server fails, e-mails wait in the queue and are retried.</p>'))
        . (is_array($last) ? '<p class="mt-1 text-[11px] text-slate-500" data-testid="smtp-fb-last">Backup last used ' . h(date('M j, H:i', strtotime((string)$last['at']))) . ' UTC (' . ($last['ok'] ? 'sent' : 'also failed') . ') because: ' . h((string)$last['error']) . '</p>' : '')
        . '</div>';
    $js = json_encode(['p' => $presets]);
    $o .= '<script>(function(){var D=' . $js . ',$=function(i){return document.getElementById(i)};'
        . 'function zoho(){return ($("smtp_zoho_org").value==="1"?"smtppro.":"smtp.")+($("smtp_zoho_region").value==="ca"?"zohocloud.ca":"zoho."+$("smtp_zoho_region").value)}'
        . 'function pick(k,fill){$("smtp_provider").value=k;document.querySelectorAll(".smtp-pill").forEach(function(b){var on=b.dataset.p===k;b.className=b.className.replace(/bg-brand-500 text-white border-brand-500|bg-slate-100 text-slate-600 border-slate-200 hover:bg-slate-200/g,"")+(on?" bg-brand-500 text-white border-brand-500":" bg-slate-100 text-slate-600 border-slate-200 hover:bg-slate-200")});'
        . 'document.querySelectorAll("[data-help]").forEach(function(e){e.classList.toggle("hidden",e.dataset.help!==k)});document.querySelectorAll("[data-only]").forEach(function(e){e.classList.toggle("hidden",e.dataset.only!==k)});document.querySelector("[data-fb]").classList.toggle("hidden",k==="gmail");'
        . 'if(!fill)return;var c=D.p[k];$("smtp_port").value=c.port;$("smtp_secure").value=c.secure;'
        . 'if(k==="zoho")$("smtp_host").value=zoho();else if(k==="ses")$("smtp_host").value="email-smtp."+$("smtp_ses_region").value+".amazonaws.com";else if(k==="cpanel"){var u=$("smtp_user").value,d=u.indexOf("@")>0?u.split("@")[1].toLowerCase():"";$("smtp_host").value=d&&!/^(gmail|googlemail|zoho|zohomail|outlook|hotmail|live|yahoo|icloud|aol)\\./.test(d)?"mail."+d:""}else $("smtp_host").value=c.host;'
        . 'if(k==="sendgrid")$("smtp_user").value="apikey";else if($("smtp_user").value==="apikey")$("smtp_user").value="";}'
        . 'document.querySelectorAll(".smtp-pill").forEach(function(b){b.addEventListener("click",function(){pick(b.dataset.p,true)})});'
        . '["smtp_zoho_region","smtp_zoho_org"].forEach(function(i){$(i).addEventListener("change",function(){$("smtp_host").value=zoho()})});'
        . '$("smtp_ses_region").addEventListener("change",function(){$("smtp_host").value="email-smtp."+this.value+".amazonaws.com"});'
        . '$("smtp_secure").addEventListener("change",function(){if(this.value==="none"&&$("smtp_provider").value==="zoho")this.value="ssl";var p={ssl:465,tls:587,none:25}[this.value];if(p)$("smtp_port").value=p});'
        . '})();</script>';
    return $o;
}

/* Save the server part of the SMTP form; returns an error message or ''. Nothing is saved when there is an error. */
function smtp_server_save(array $in): string {
    $presets = smtp_presets();
    $p = (string)($in['smtp_provider'] ?? 'gmail');
    if (!isset($presets[$p])) $p = 'custom';
    $oldP = smtp_provider(); $old = smtp_settings();
    $host = strtolower(trim((string)preg_replace('#^[a-z]+://|/.*$#i', '', trim((string)($in['smtp_host'] ?? '')))));
    $port = (int)($in['smtp_port'] ?? 0);
    if (preg_match('/^(.+):(\d{1,5})$/', $host, $m)) { $host = $m[1]; $port = (int)$m[2]; }
    $sec = (string)($in['smtp_secure'] ?? 'tls'); if (!in_array($sec, ['tls', 'ssl', 'none'], true)) $sec = 'tls';
    $user = trim((string)($in['smtp_user'] ?? ''));
    $pass = str_replace(' ', '', trim((string)($in['smtp_pass'] ?? '')));
    $extra = [];
    if ($p === 'gmail') { $host = 'smtp.gmail.com'; $port = 587; $sec = 'tls'; }
    if ($p === 'zoho') {
        $zr = (string)($in['smtp_zoho_region'] ?? 'com'); if (!isset(smtp_zoho_regions()[$zr])) $zr = 'com';
        $org = (string)($in['smtp_zoho_org'] ?? '1') === '1';
        $extra = ['smtp_zoho_region' => $zr, 'smtp_zoho_org' => $org ? '1' : '0'];
        if (!preg_match('/^smtp(pro)?\.(zoho\.[a-z.]+|zohocloud\.ca)$/', $host)) $host = smtp_zoho_host($zr, $org);
        if ($sec === 'none') $sec = 'ssl';
        $port = $sec === 'ssl' ? 465 : 587;
    }
    if ($p === 'ses') {
        $sr = (string)($in['smtp_ses_region'] ?? 'us-east-1'); if (!in_array($sr, smtp_ses_regions(), true)) $sr = 'us-east-1';
        $extra = ['smtp_ses_region' => $sr];
        if (!preg_match('/^email-smtp\.[a-z0-9-]+\.amazonaws\.com$/', $host)) $host = 'email-smtp.' . $sr . '.amazonaws.com';
    }
    if ($p === 'sendgrid') { $host = 'smtp.sendgrid.net'; if ($user === '') $user = 'apikey'; }
    if ($p === 'office365' && $host === '') $host = 'smtp.office365.com';
    if ($port < 1 || $port > 65535) $port = $presets[$p]['port'];
    if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) return 'Enter the SMTP host of your mail server, only the name (for example mail.yourdomain.com) - the port goes in the Port box.';
    if ($user === '') return 'Enter the username (usually the full e-mail address) for the mail server.';
    $from = trim((string)($in['smtp_from_email'] ?? ''));
    if (in_array($p, ['sendgrid', 'ses'], true) && !filter_var($from, FILTER_VALIDATE_EMAIL)) return $presets[$p]['label'] . ' needs a verified From Email address under Sender Identity.';
    if (!filter_var($user, FILTER_VALIDATE_EMAIL) && !filter_var($from, FILTER_VALIDATE_EMAIL)) return 'Enter a From Email address (the username is not an e-mail address).';
    $changed = $host !== strtolower($old['host']) || $user !== $old['user'];
    if ($pass === '' && $changed && $old['pass'] !== '' && $oldP !== $p) return 'Enter the password for the new ' . $presets[$p]['label'] . ' account - the saved one belongs to the previous server.';
    $fu = trim((string)($in['smtp_fb_user'] ?? ''));
    $fp = str_replace(' ', '', trim((string)($in['smtp_fb_pass'] ?? '')));
    $auto = $oldP === 'gmail' && $p !== 'gmail' && trim((string)global_get('smtp_fb_user', '')) === '' && $old['user'] !== '' && $old['pass'] !== '' && $fu === '';
    if ($p !== 'gmail' && !$auto && $fu !== '' && !filter_var($fu, FILTER_VALIDATE_EMAIL)) return 'The backup Gmail address is not a valid e-mail address.';
    // All checks passed: save.
    foreach ($extra as $k => $v) global_set($k, $v);
    if ($auto) { global_set('smtp_fb_user', $old['user']); global_set('smtp_fb_pass', $old['pass']); } // the old Gmail becomes the backup
    elseif ($p !== 'gmail' && isset($in['smtp_fb_user'])) {
        global_set('smtp_fb_user', $fu);
        if ($fu === '') global_set('smtp_fb_pass', ''); elseif ($fp !== '') global_set('smtp_fb_pass', $fp);
    }
    global_set('smtp_provider', $p); global_set('smtp_host', $host); global_set('smtp_port', (string)$port); global_set('smtp_secure', $sec);
    global_set('smtp_user', $user);
    if ($pass !== '') global_set('smtp_pass', $pass);
    if (!empty($in['smtp_strict_tls_shown'])) global_set('smtp_strict_tls', !empty($in['smtp_strict_tls']) ? '1' : '0');
    global_set('smtp_down_until', '0'); global_set('smtp_main_skip_until', '0');
    return '';
}

/* IMAP servers of a sending account (for bounce notices); [] when the service has no mailbox. */
function smtp_imap_hosts(array $s): array {
    $h = strtolower((string)$s['host']);
    if (preg_match('/^smtp(pro)?\.(zoho\.[a-z.]+|zohocloud\.ca)$/', $h, $m)) return [($m[1] ? 'imappro.' : 'imap.') . $m[2]];
    if (str_contains($h, 'gmail.com')) return ['imap.gmail.com'];
    if (str_contains($h, 'office365') || str_contains($h, 'outlook')) return ['outlook.office365.com'];
    if (str_contains($h, 'sendgrid') || str_contains($h, 'amazonaws') || $h === '' || !filter_var($s['user'], FILTER_VALIDATE_EMAIL)) return [];
    return array_slice(imap_candidate_hosts((string)preg_replace('/^smtp\./i', 'imap.', $h), (string)$s['user']), 0, 3);
}

/* Zoho SPF include per region; '' when it must be copied from the Zoho console. */
function smtp_zoho_spf(string $host): string {
    if (str_ends_with($host, 'zohocloud.ca')) return 'include:zohocloud.ca';
    foreach (['zoho.com.au' => 'include:zohomail.com.au', 'zoho.com' => 'include:zohomail.com', 'zoho.in' => 'include:zohomail.in', 'zoho.eu' => 'include:zohomail.eu'] as $d => $inc) if (str_ends_with($host, $d)) return $inc;
    return '';
}
