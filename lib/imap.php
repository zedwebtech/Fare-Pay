<?php
declare(strict_types=1);

/**
 * Minimal pure-PHP IMAP client (SSL) for reading a company mailbox.
 * Uses only openssl stream sockets - the `imap` PHP extension is NOT required,
 * keeping deployment portable (openssl is already a required extension).
 */

class ImapClient
{
    private $stream;
    private int $tag = 0;

    public function __construct(string $host, int $port, string $user, string $pass, float $timeout = 15.0, string $security = 'ssl')
    {
        $sslOpts = ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'SNI_enabled' => true, 'peer_name' => $host];
        $ctx = stream_context_create(['ssl' => $sslOpts]);
        $errno = 0; $errstr = '';
        $scheme = ($security === 'starttls') ? 'tcp' : 'ssl';
        $target = $scheme . '://' . $host . ':' . $port;
        $this->stream = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->stream) {
            throw new RuntimeException('Cannot connect to ' . $host . ':' . $port . ' (' . trim($errstr) . ')');
        }
        stream_set_timeout($this->stream, (int)$timeout);
        $greet = fgets($this->stream);
        if ($greet === false || stripos($greet, 'OK') === false) {
            throw new RuntimeException('IMAP server did not greet as expected.');
        }
        if ($security === 'starttls') {
            $res = $this->cmd('STARTTLS');
            if ($res['status'] !== 'OK') {
                throw new RuntimeException('STARTTLS not supported by server.');
            }
            $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) { $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT; }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) { $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT; }
            if (@stream_socket_enable_crypto($this->stream, true, $crypto) !== true) {
                throw new RuntimeException('Could not start TLS on the connection.');
            }
        }
        $res = $this->cmd('LOGIN ' . $this->quote($user) . ' ' . $this->quote($pass));
        if ($res['status'] !== 'OK') {
            throw new RuntimeException('Login failed: ' . ($res['message'] ?: 'check email ID / app password'));
        }
    }

    public function close(): void
    {
        try { if ($this->stream) { $this->cmd('LOGOUT'); } } catch (\Throwable $e) {}
        if ($this->stream) { @fclose($this->stream); $this->stream = null; }
    }

    private function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    private function nextTag(): string
    {
        $this->tag++;
        return 'A' . str_pad((string)$this->tag, 4, '0', STR_PAD_LEFT);
    }

    /** Send a command and read the full (literal-aware) response until tagged completion. */
    private function cmd(string $command): array
    {
        $tag = $this->nextTag();
        fwrite($this->stream, $tag . ' ' . $command . "\r\n");
        $raw = '';
        while (true) {
            $line = fgets($this->stream);
            if ($line === false) { throw new RuntimeException('Connection closed by server.'); }
            // A server literal {n} means: read exactly n more bytes as raw payload.
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                $raw .= $line;
                $raw .= $this->readBytes((int)$m[1]);
                continue;
            }
            if (preg_match('/^' . preg_quote($tag, '/') . ' (OK|NO|BAD)\b(.*)$/i', $line, $mm)) {
                return ['status' => strtoupper($mm[1]), 'message' => trim($mm[2]), 'raw' => $raw];
            }
            $raw .= $line;
        }
    }

    private function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->stream, $n - strlen($buf));
            if ($chunk === '' || $chunk === false) { break; }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** Number of messages in the mailbox. */
    public function selectCount(string $mailbox = 'INBOX'): int
    {
        $res = $this->cmd('SELECT ' . $this->quote($mailbox));
        if ($res['status'] !== 'OK') { throw new RuntimeException('Cannot open mailbox: ' . $res['message']); }
        if (preg_match('/\* (\d+) EXISTS/i', $res['raw'], $m)) { return (int)$m[1]; }
        return 0;
    }

    /**
     * Return the newest $limit messages (newest first) with envelope basics.
     * Each item: seq, uid, from_name, from_email, subject, date (unix ts), seen (bool).
     */
    public function listMessages(int $limit = 40, string $mailbox = 'INBOX'): array
    {
        $total = $this->selectCount($mailbox);
        if ($total === 0) { return []; }
        $start = max(1, $total - $limit + 1);
        $out = $this->fetchHeaderSet($start . ':' . $total);
        usort($out, fn($a, $b) => $b['seq'] <=> $a['seq']);
        return $out;
    }

    /** FETCH envelope headers for a sequence-set (e.g. "10:40" or "3,7,12"). */
    private function fetchHeaderSet(string $seqSet): array
    {
        if ($seqSet === '') { return []; }
        $res = $this->cmd('FETCH ' . $seqSet . ' (UID FLAGS BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE)])');
        if ($res['status'] !== 'OK') { throw new RuntimeException('Fetch failed: ' . $res['message']); }
        $out = [];
        $parts = preg_split('/^\* (\d+) FETCH /m', $res['raw'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $seq = (int)$parts[$i];
            $block = $parts[$i + 1];
            $uid = 0;
            if (preg_match('/UID (\d+)/', $block, $mu)) { $uid = (int)$mu[1]; }
            $seen = (bool)preg_match('/\\\\Seen/', $block);
            $headers = '';
            if (preg_match('/\{(\d+)\}\r?\n/', $block, $mh, PREG_OFFSET_CAPTURE)) {
                $n = (int)$mh[1][0];
                $offset = $mh[0][1] + strlen($mh[0][0]);
                $headers = substr($block, $offset, $n);
            }
            $parsed = self::parseHeaderBlock($headers);
            $out[] = [
                'seq' => $seq, 'uid' => $uid, 'seen' => $seen,
                'from_name' => $parsed['from_name'], 'from_email' => $parsed['from_email'],
                'subject' => $parsed['subject'], 'date' => $parsed['date'],
            ];
        }
        return $out;
    }

    /** Sequence numbers matching a free-text search (headers + body). Empty query -> all. */
    private function searchSeqs(string $q): array
    {
        $q = trim($q);
        $cmd = $q === '' ? 'SEARCH ALL' : 'SEARCH TEXT ' . $this->quote($q);
        $res = $this->cmd($cmd);
        if ($res['status'] !== 'OK') { return []; }
        if (preg_match('/^\* SEARCH([0-9 ]*)/mi', $res['raw'], $m)) {
            $ids = preg_split('/\s+/', trim($m[1]));
            return array_values(array_filter(array_map('intval', $ids)));
        }
        return [];
    }

    /** Newest messages whose From contains $needle (e.g. a sender domain), newest first. */
    public function listFrom(string $needle, int $limit = 100, string $mailbox = 'INBOX'): array
    {
        if ($this->selectCount($mailbox) === 0 || trim($needle) === '') { return []; }
        $res = $this->cmd('SEARCH FROM ' . $this->quote(trim($needle)));
        $seqs = ($res['status'] === 'OK' && preg_match('/^\* SEARCH([0-9 ]*)/mi', $res['raw'], $m)) ? array_values(array_filter(array_map('intval', preg_split('/\s+/', trim($m[1]))))) : [];
        rsort($seqs);
        $seqs = array_slice($seqs, 0, max(1, $limit));
        $out = $seqs ? $this->fetchHeaderSet(implode(',', $seqs)) : [];
        usort($out, fn($a, $b) => $b['seq'] <=> $a['seq']);
        return $out;
    }

    /** Newest messages from $from since a date whose subject has any of $subjects (header search only). */
    public function listFromSubjects(string $from, array $subjects, int $sinceTs, int $limit = 400, string $mailbox = 'INBOX'): array
    {
        $subjects = array_values(array_filter(array_map('trim', $subjects)));
        if ($this->selectCount($mailbox) === 0 || trim($from) === '' || !$subjects) { return []; }
        $subj = 'SUBJECT ' . $this->quote($subjects[0]);
        foreach (array_slice($subjects, 1) as $s) { $subj = 'OR ' . $subj . ' SUBJECT ' . $this->quote($s); }
        $res = $this->cmd('SEARCH FROM ' . $this->quote(trim($from)) . ' SINCE ' . gmdate('j-M-Y', $sinceTs) . ' ' . $subj);
        $seqs = ($res['status'] === 'OK' && preg_match('/^\* SEARCH([0-9 ]*)/mi', $res['raw'], $m)) ? array_values(array_filter(array_map('intval', preg_split('/\s+/', trim($m[1]))))) : [];
        rsort($seqs);
        $seqs = array_slice($seqs, 0, max(1, $limit));
        $out = $seqs ? $this->fetchHeaderSet(implode(',', $seqs)) : [];
        usort($out, fn($a, $b) => $b['seq'] <=> $a['seq']);
        return $out;
    }

    /**
     * One page of the mailbox (newest first), optionally filtered by a search query.
     * Returns ['items'=>[...], 'total'=>int, 'page'=>int, 'pages'=>int].
     */
    public function listPage(int $page, int $perPage = 25, string $q = '', string $mailbox = 'INBOX'): array
    {
        $total = $this->selectCount($mailbox);
        $perPage = max(1, $perPage);
        if ($total === 0) { return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1]; }

        if (trim($q) !== '') {
            $seqs = $this->searchSeqs($q);
            rsort($seqs); // newest (highest seq) first
            $totalItems = count($seqs);
            $pages = max(1, (int)ceil($totalItems / $perPage));
            $page = max(1, min($page, $pages));
            $slice = array_slice($seqs, ($page - 1) * $perPage, $perPage);
            $items = $slice ? $this->fetchHeaderSet(implode(',', $slice)) : [];
        } else {
            $totalItems = $total;
            $pages = max(1, (int)ceil($total / $perPage));
            $page = max(1, min($page, $pages));
            $high = $total - ($page - 1) * $perPage;
            $low = max(1, $high - $perPage + 1);
            $items = $this->fetchHeaderSet($low . ':' . $high);
        }
        usort($items, fn($a, $b) => $b['seq'] <=> $a['seq']);
        return ['items' => $items, 'total' => $totalItems, 'page' => $page, 'pages' => $pages];
    }

    /** Mark the given message UIDs as read (\Seen). */
    public function markSeenUids(array $uids, string $mailbox = 'INBOX'): void
    {
        $uids = array_values(array_filter(array_map('intval', $uids)));
        if (!$uids) { return; }
        $this->selectCount($mailbox);
        $this->cmd('UID STORE ' . implode(',', $uids) . ' +FLAGS (\\Seen)');
    }

    /** Permanently delete the given message UIDs (\Deleted + EXPUNGE). */
    public function deleteUids(array $uids, string $mailbox = 'INBOX'): void
    {
        $uids = array_values(array_filter(array_map('intval', $uids)));
        if (!$uids) { return; }
        $this->selectCount($mailbox);
        $this->cmd('UID STORE ' . implode(',', $uids) . ' +FLAGS (\\Deleted)');
        $this->cmd('EXPUNGE');
    }


    /** Fetch a full message by sequence number and return decoded body for display. */
    public function fetchMessage(int $seq, string $mailbox = 'INBOX', bool $markSeen = true): array
    {
        $this->selectCount($mailbox);
        $res = $this->cmd('FETCH ' . $seq . ' (UID BODY.PEEK[])');
        if ($res['status'] !== 'OK') { throw new RuntimeException('Fetch failed: ' . $res['message']); }
        $raw = $res['raw'];
        $rfc = '';
        if (preg_match('/\{(\d+)\}\r?\n/', $raw, $mh, PREG_OFFSET_CAPTURE)) {
            $n = (int)$mh[1][0];
            $offset = $mh[0][1] + strlen($mh[0][0]);
            $rfc = substr($raw, $offset, $n);
        }
        // Mark as read now that it's opened (not when a background scanner peeks at it).
        if ($markSeen) { try { $this->cmd('STORE ' . $seq . ' +FLAGS (\\Seen)'); } catch (\Throwable $e) {} }

        [$headerText, $bodyText] = self::splitHeadersBody($rfc);
        $hdr = self::parseHeaderBlock($headerText);
        $to = self::decodeMimeHeader(self::headerValue($headerText, 'To'));
        $parsed = self::parseStructure($headerText, $bodyText);
        $content = $parsed['content'];
        $isHtml = $parsed['is_html'];
        if (trim(strip_tags($content)) === '' && trim($content) === '') { $content = '(No message body.)'; $isHtml = false; }
        $atts = [];
        foreach ($parsed['attachments'] as $i => $a) {
            $atts[] = ['index' => $i, 'name' => $a['name'], 'mime' => $a['mime'], 'size' => $a['size'], 'cid' => $a['cid'] ?? ''];
        }
        return [
            'from_name' => $hdr['from_name'],
            'from_email' => $hdr['from_email'],
            'subject' => $hdr['subject'],
            'date' => $hdr['date'],
            'to' => $to,
            'is_html' => $isHtml,
            'content' => $content,
            'attachments' => $atts,
        ];
    }

    /** Fetch the raw bytes of the Nth attachment (0-based) of a message. */
    public function fetchAttachment(int $seq, int $index, string $mailbox = 'INBOX'): ?array
    {
        $this->selectCount($mailbox);
        $res = $this->cmd('FETCH ' . $seq . ' (BODY.PEEK[])');
        if ($res['status'] !== 'OK') { return null; }
        $raw = $res['raw']; $rfc = '';
        if (preg_match('/\{(\d+)\}\r?\n/', $raw, $mh, PREG_OFFSET_CAPTURE)) {
            $n = (int)$mh[1][0]; $offset = $mh[0][1] + strlen($mh[0][0]);
            $rfc = substr($raw, $offset, $n);
        }
        [$headerText, $bodyText] = self::splitHeadersBody($rfc);
        $parsed = self::parseStructure($headerText, $bodyText);
        $a = $parsed['attachments'][$index] ?? null;
        if ($a === null) { return null; }
        return ['name' => $a['name'], 'mime' => $a['mime'], 'bytes' => $a['bytes']];
    }

    /* ---------------- parsing helpers ---------------- */

    private static function parseHeaderBlock(string $headers): array
    {
        $fromRaw = self::decodeMimeHeader(self::headerValue($headers, 'From'));
        $subject = self::decodeMimeHeader(self::headerValue($headers, 'Subject'));
        $dateRaw = self::headerValue($headers, 'Date');
        $fromName = $fromRaw; $fromEmail = '';
        if (preg_match('/^(.*)<([^>]+)>\s*$/', $fromRaw, $m)) {
            $fromName = trim(trim($m[1]), '"');
            $fromEmail = trim($m[2]);
        } elseif (filter_var(trim($fromRaw), FILTER_VALIDATE_EMAIL)) {
            $fromEmail = trim($fromRaw);
            $fromName = '';
        }
        $ts = $dateRaw !== '' ? strtotime($dateRaw) : false;
        return [
            'from_name' => $fromName !== '' ? $fromName : $fromEmail,
            'from_email' => $fromEmail,
            'subject' => $subject !== '' ? $subject : '(no subject)',
            'date' => $ts ?: 0,
        ];
    }

    private static function headerValue(string $headers, string $name): string
    {
        // Unfold header continuations, then match the named header.
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        if (preg_match('/^' . preg_quote($name, '/') . ':\s*(.*)$/im', (string)$unfolded, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    private static function decodeMimeHeader(string $v): string
    {
        if ($v === '') { return ''; }
        if (function_exists('mb_decode_mimeheader')) {
            $d = @mb_decode_mimeheader($v);
            if ($d !== '' && $d !== false) { return $d; }
        }
        return $v;
    }

    private static function splitHeadersBody(string $rfc): array
    {
        $pos = strpos($rfc, "\r\n\r\n");
        $sep = 4;
        if ($pos === false) { $pos = strpos($rfc, "\n\n"); $sep = 2; }
        if ($pos === false) { return [$rfc, '']; }
        return [substr($rfc, 0, $pos), substr($rfc, $pos + $sep)];
    }

    /**
     * Recursively parse a MIME part into the best displayable body + a flat list
     * of attachments. Boundary is read from the ORIGINAL-case Content-Type (the
     * boundary token is case-sensitive - lowercasing it breaks multipart splitting).
     * Returns ['is_html'=>bool,'content'=>string,'attachments'=>[['name','mime','size','bytes']],'is_attachment'=>bool].
     */
    private static function parseStructure(string $headerText, string $bodyText): array
    {
        $ctypeRaw = self::headerValue($headerText, 'Content-Type');
        $ctype = strtolower($ctypeRaw);
        $enc = strtolower(self::headerValue($headerText, 'Content-Transfer-Encoding'));
        $dispRaw = self::headerValue($headerText, 'Content-Disposition');
        $disp = strtolower($dispRaw);

        if (str_contains($ctype, 'multipart/')) {
            $atts = []; $html = null; $plain = null;
            if (preg_match('/boundary="?([^";\r\n]+)"?/i', $ctypeRaw, $mb)) {
                foreach (self::splitMultipart($bodyText, $mb[1]) as $seg) {
                    [$segHead, $segBody] = self::splitHeadersBody($seg);
                    $r = self::parseStructure($segHead, $segBody);
                    foreach ($r['attachments'] as $a) { $atts[] = $a; }
                    if (!$r['is_attachment'] && $r['content'] !== '') {
                        if ($r['is_html'] && $html === null) { $html = $r; }
                        elseif (!$r['is_html'] && $plain === null) { $plain = $r; }
                    }
                }
            }
            $body = $html ?? $plain ?? ['is_html' => false, 'content' => ''];
            return ['is_html' => $body['is_html'], 'content' => $body['content'], 'attachments' => $atts, 'is_attachment' => false];
        }

        // Leaf part. Decide whether it's an attachment or the displayable body.
        $filename = '';
        if (preg_match('/name\*?="?([^";\r\n]+)"?/i', $ctypeRaw, $mn)) { $filename = $mn[1]; }
        if (preg_match('/filename\*?="?([^";\r\n]+)"?/i', $dispRaw, $mf)) { $filename = $mf[1]; }
        $isText = str_contains($ctype, 'text/html') || str_contains($ctype, 'text/plain');
        $isAttachment = str_contains($disp, 'attachment') || ($filename !== '' && !$isText);
        if ($isAttachment) {
            $bytes = self::decodeRaw($bodyText, $enc);
            $mime = trim(explode(';', $ctype)[0]);
            return ['is_html' => false, 'content' => '', 'is_attachment' => true,
                'attachments' => [['name' => self::decodeMimeHeader($filename) ?: 'attachment', 'mime' => $mime ?: 'application/octet-stream', 'size' => strlen($bytes), 'bytes' => $bytes, 'cid' => trim(self::headerValue($headerText, 'Content-ID'), " <>\t")]]];
        }
        $isHtml = str_contains($ctype, 'text/html');
        return ['is_html' => $isHtml, 'content' => self::decodeContent($bodyText, $enc, $ctype), 'attachments' => [], 'is_attachment' => false];
    }

    /** Decode a part body to raw bytes (no charset conversion) for attachments. */
    private static function decodeRaw(string $body, string $enc): string
    {
        $body = trim($body);
        if ($enc === 'base64') { return base64_decode(preg_replace('/\s+/', '', $body) ?? '', true) ?: ''; }
        if ($enc === 'quoted-printable') { return quoted_printable_decode($body); }
        return $body;
    }

    private static function splitMultipart(string $body, string $boundary): array
    {
        $delim = '--' . $boundary;
        $chunks = explode($delim, $body);
        $out = [];
        foreach ($chunks as $c) {
            $c = ltrim($c, "\r\n");
            if ($c === '' || str_starts_with($c, '--')) { continue; }
            $out[] = $c;
        }
        return $out;
    }

    private static function decodeContent(string $body, string $enc, string $ctype): string
    {
        $body = rtrim($body, "\r\n");
        if ($enc === 'base64') {
            $body = base64_decode(preg_replace('/\s+/', '', $body) ?? '', true) ?: '';
        } elseif ($enc === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }
        // Normalize charset to UTF-8 when declared and non-UTF-8.
        if (preg_match('/charset="?([^";\r\n]+)"?/i', $ctype, $mc)) {
            $cs = strtoupper(trim($mc[1]));
            if ($cs !== 'UTF-8' && $cs !== 'US-ASCII' && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($body, 'UTF-8', $cs);
                if ($conv !== false && $conv !== '') { $body = $conv; }
            }
        }
        return $body;
    }
}

/* ---------------- Company IMAP settings ---------------- */

/**
 * Map a known provider/webmail brand host (e.g. spacemail.com, gmail.com,
 * hostinger.com) to its real IMAP server. Returns '' if not a known brand.
 */
function imap_known_host(string $host): string
{
    $host = strtolower(trim($host));
    $host = preg_replace('/^www\./', '', $host) ?? $host;
    $map = [
        'gmail.com' => 'imap.gmail.com',
        'googlemail.com' => 'imap.gmail.com',
        'outlook.com' => 'outlook.office365.com',
        'hotmail.com' => 'outlook.office365.com',
        'live.com' => 'outlook.office365.com',
        'msn.com' => 'outlook.office365.com',
        'office365.com' => 'outlook.office365.com',
        'office.com' => 'outlook.office365.com',
        'yahoo.com' => 'imap.mail.yahoo.com',
        'yahoo.co.in' => 'imap.mail.yahoo.com',
        'aol.com' => 'imap.aol.com',
        'icloud.com' => 'imap.mail.me.com',
        'me.com' => 'imap.mail.me.com',
        'zoho.com' => 'imap.zoho.com',
        'zohomail.com' => 'imap.zoho.com',
        'spacemail.com' => 'mail.spacemail.com',       // Namecheap Spacemail
        'privateemail.com' => 'mail.privateemail.com', // Namecheap Private Email
        'hostinger.com' => 'imap.hostinger.com',       // Hostinger
        'hpanel.hostinger.com' => 'imap.hostinger.com',
        'titan.email' => 'imap.titan.email',           // Titan
        'zeptomail.com' => 'imap.zoho.com',
    ];
    return $map[$host] ?? '';
}

/**
 * Guess the IMAP host + port from an email address. Known providers map to their
 * real IMAP server; unknown/custom domains fall back to mail.<domain>.
 */
function imap_guess_host(string $email): array
{
    $email = strtolower(trim($email));
    $at = strrpos($email, '@');
    $domain = $at !== false ? substr($email, $at + 1) : $email;
    if ($domain === '') { return ['host' => '', 'port' => 993]; }
    $known = imap_known_host($domain);
    return ['host' => $known !== '' ? $known : ('mail.' . $domain), 'port' => 993];
}

/* Clean a user-entered "email URL" into a bare hostname: strips scheme (https://),
   any /path and any :port (e.g. a cPanel webmail URL https://domain.com:2096/). */
function imap_sanitize_host(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') { return ''; }
    if (stripos($raw, '://') !== false) {
        $p = @parse_url($raw);
        $raw = (string)($p['host'] ?? '');
    } else {
        $raw = explode('/', $raw)[0];
    }
    $raw = explode(':', $raw)[0];
    return strtolower(trim($raw));
}

/* Ordered list of IMAP host candidates. Crucially, we derive candidates from BOTH
   the webmail/server URL the operator typed AND the email's own domain, because for
   hosted webmail (Spacemail, Namecheap, Hostinger, cPanel...) the IMAP server lives
   at the PROVIDER host (e.g. mail.spacemail.com), not at the email's custom domain. */
function imap_candidate_hosts(string $rawHost, string $user): array
{
    $c = [];
    $add = function (string $h) use (&$c) {
        $h = strtolower(trim($h));
        if ($h !== '' && strpos($h, '.') !== false) { $c[] = $h; }
    };

    // 1) From the typed webmail/server URL.
    $typed = imap_sanitize_host($rawHost);
    if ($typed !== '') {
        $typed = preg_replace('/^www\./', '', $typed) ?? $typed;
        $known = imap_known_host($typed);
        if ($known !== '') { $add($known); }
        if (!preg_match('/^(mail|imap|imap4|mx|webmail)\./', $typed)) {
            $add('mail.' . $typed);
            $add('imap.' . $typed);
        }
        $add($typed);
    }

    // 2) From the email address / its domain.
    $g = imap_guess_host($user);
    $add($g['host']);
    $at = strrpos($user, '@');
    $domain = $at !== false ? strtolower(substr($user, $at + 1)) : '';
    if ($domain !== '') {
        $known = imap_known_host($domain);
        if ($known !== '') { $add($known); }
        $add('mail.' . $domain);
        $add('imap.' . $domain);
        $add($domain);
    }

    return array_values(array_unique($c));
}

/* Best single IMAP host to store for a mailbox (first candidate) - used when we
   cannot verify online (e.g. host blocks outbound IMAP) but must still save. */
function imap_primary_host(string $rawHost, string $user): string
{
    $c = imap_candidate_hosts($rawHost, $user);
    return $c[0] ?? imap_sanitize_host($rawHost);
}

/* Try to connect+login to one host across both IMAP transports:
   993 (implicit SSL) then 143 (STARTTLS). Returns:
   ['client'=>ImapClient|null,'port'=>int,'auth_failed'=>bool,'error'=>string]. */
function imap_try_host(string $host, string $user, string $pass, float $timeout): array
{
    $attempts = [[993, 'ssl'], [143, 'starttls']];
    $lastErr = '';
    foreach ($attempts as [$port, $sec]) {
        try {
            $c = new ImapClient($host, $port, $user, $pass, $timeout, $sec);
            return ['client' => $c, 'port' => $port, 'auth_failed' => false, 'error' => ''];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $lastErr = $msg;
            if (stripos($msg, 'Login failed') !== false || stripos($msg, 'AUTHENTICATIONFAILED') !== false || stripos($msg, 'Invalid credentials') !== false) {
                return ['client' => null, 'port' => $port, 'auth_failed' => true, 'error' => 'Login failed - the email ID or password is incorrect.'];
            }
        }
    }
    return ['client' => null, 'port' => 993, 'auth_failed' => false, 'error' => $lastErr];
}

/* Validate mailbox credentials by actually logging in, resolving the correct IMAP
   host across candidates and transports (993 SSL / 143 STARTTLS).
   Returns ['ok'=>bool,'host'=>string,'port'=>int,'error'=>string,'auth_failed'=>bool]. */
function imap_resolve_login(string $rawHost, string $user, string $pass, float $timeout = 8.0): array
{
    $user = trim($user);
    if ($user === '' || $pass === '') {
        return ['ok' => false, 'host' => '', 'port' => 993, 'error' => 'Email ID and password are both required.', 'auth_failed' => false];
    }
    $cands = imap_candidate_hosts($rawHost, $user);
    if (!$cands) {
        return ['ok' => false, 'host' => '', 'port' => 993, 'error' => 'Enter a valid Email URL (IMAP host) or a recognised email address.', 'auth_failed' => false];
    }
    $lastErr = '';
    foreach ($cands as $host) {
        $r = imap_try_host($host, $user, $pass, $timeout);
        if ($r['client'] !== null) {
            $r['client']->close();
            return ['ok' => true, 'host' => $host, 'port' => $r['port'], 'error' => '', 'auth_failed' => false];
        }
        if ($r['auth_failed']) {
            return ['ok' => false, 'host' => $host, 'port' => $r['port'], 'error' => $r['error'], 'auth_failed' => true];
        }
        $lastErr = $r['error'];
    }
    return ['ok' => false, 'host' => imap_primary_host($rawHost, $user), 'port' => 993, 'error' => 'Could not reach a mail server (' . $lastErr . ').', 'auth_failed' => false];
}

/* Open a connected ImapClient for a company, trying candidate hosts + transports and
   persisting whichever host/port works. Throws RuntimeException on failure. */
function imap_connect_for_company(int $cid, float $timeout = 15.0): ImapClient
{
    $s = company_imap_settings($cid);
    if ($s['user'] === '' || $s['pass'] === '') {
        throw new RuntimeException('Mailbox is not configured.');
    }
    $cands = imap_candidate_hosts($s['host'], $s['user']);
    $lastErr = '';
    foreach ($cands as $host) {
        $r = imap_try_host($host, $s['user'], $s['pass'], $timeout);
        if ($r['client'] !== null) {
            if ($host !== $s['host']) { setting_set($cid, 'imap_host', $host); }
            setting_set($cid, 'imap_port', (string)$r['port']);
            return $r['client'];
        }
        if ($r['auth_failed']) {
            throw new RuntimeException('Login failed - the saved email password may be wrong.');
        }
        $lastErr = $r['error'];
    }
    throw new RuntimeException('Could not reach the mail server on port 993 (SSL) or 143 (STARTTLS). If this works in the demo but not on your live domain, your hosting is blocking outbound IMAP - ask your host to allow outbound connections to your mail server on port 993 and 143. (' . $lastErr . ')');
}

function company_imap_settings(int $cid): array
{
    return [
        'host' => imap_sanitize_host((string)setting_get($cid, 'imap_host', '')),
        'port' => 993,
        'user' => trim((string)setting_get($cid, 'imap_user', '')),
        'pass' => (string)setting_get($cid, 'imap_pass', ''),
    ];
}

function company_imap_configured(int $cid): bool
{
    $s = company_imap_settings($cid);
    return $s['host'] !== '' && $s['user'] !== '' && $s['pass'] !== '';
}
