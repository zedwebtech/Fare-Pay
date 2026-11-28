<?php
declare(strict_types=1);

/**
 * Chargeback mail watcher.
 * Authorize.Net and NMI send NO chargeback webhooks - the processor notifies the merchant by
 * EMAIL. This scans each company's connected inbox (IMAP) for chargeback / dispute / retrieval
 * notices, matches them to the sale (transaction id, then amount + card last 4, then unique
 * amount) and flags the order as disputed exactly like a PayPal webhook would - which fires the
 * phone alert, the 10-day countdown and the Chargebacks page entry. Unmatched notices still
 * raise an alert so nothing is missed. Runs from the background job (mail_background_job).
 */

const CB_MAIL_SCAN_INTERVAL = 600; // seconds per company

function chargeback_mail_subject_pattern(): string {
    return '/charge\s*back|dispute|retrieval\s+request|pre-?arbitration|representment|case\s*(?:id|number|#)|unauthori[sz]ed\s+transaction|transaction\s+(?:has\s+been\s+)?(?:disputed|reversed)/i';
}

/* True when at least one company inbox is due for a scan (cheap: settings reads only). */
function chargeback_mail_scan_due(): bool {
    if (!pp_on_primary_host()) return false; // only the live site scans (no duplicate alerts from a preview copy)
    try {
        foreach (db()->query('SELECT id FROM companies WHERE enabled=1')->fetchAll() as $c) {
            $cid = (int)$c['id'];
            if (!company_imap_configured($cid)) continue;
            if (time() - (int)setting_get($cid, 'cb_mail_scan_last', '0') >= CB_MAIL_SCAN_INTERVAL) return true;
        }
    } catch (\Throwable $e) {}
    return false;
}

/* Scan every due company inbox (bounded). Returns a per-company report. */
function chargeback_mail_scan_all(int $maxCompanies = 3): array {
    $out = [];
    if (!pp_on_primary_host()) return $out;
    try {
        foreach (db()->query('SELECT * FROM companies WHERE enabled=1')->fetchAll() as $c) {
            if (count($out) >= $maxCompanies) break;
            $cid = (int)$c['id'];
            if (!company_imap_configured($cid)) continue;
            if (time() - (int)setting_get($cid, 'cb_mail_scan_last', '0') < CB_MAIL_SCAN_INTERVAL) continue;
            setting_set($cid, 'cb_mail_scan_last', (string)time());
            try { $out[$cid] = chargeback_mail_scan_company($c); }
            catch (\Throwable $e) { $out[$cid] = ['error' => $e->getMessage()]; setting_set($cid, 'cb_mail_scan_error', gmdate('c') . ' ' . $e->getMessage()); }
        }
    } catch (\Throwable $e) {}
    return $out;
}

/* True for FARE PAY's OWN alert e-mails (they are sent to the company address, which is often the
 * very inbox being scanned). Reading them back as "new chargeback notices" caused an endless
 * alert -> inbox -> alert loop, so they are always ignored. */
function chargeback_mail_is_own_alert(string $subject, string $fromEmail, string $fromName, string $companyName = ''): bool {
    $own = array_filter(array_map(fn($e) => strtolower(trim((string)$e)), [global_get('smtp_from_email', ''), global_get('smtp_user', ''), admin_copy_email()]));
    if ($fromEmail !== '' && in_array(strtolower(trim($fromEmail)), $own, true)) return true;
    $subject = trim($subject);
    if (preg_match('/\[(?:mail|notice|cba)-\d+\]/i', $subject) === 1) return true;
    // Our alert titles always carry the company name - a processor's own "chargeback alert" does not.
    $co = trim($companyName);
    if ($co === '' || stripos($subject . ' ' . $fromName, $co) === false) return false;
    return preg_match('/\sAlerts$/i', trim($fromName)) === 1
        || preg_match('/^(?:(?:re|fwd?|aw|tr)\s*:\s*)*(?:chargeback notice received|chargeback opened|dispute escalated|more information requested|dispute won|dispute lost|alert refund|chargeback pre-alert|refunded outside .+?)\s+-\s+/i', $subject) === 1;
}

/* Scan one company's inbox: newest messages above the last-seen UID whose subject or sender
 * looks like a chargeback notice. */
function chargeback_mail_scan_company(array $company, int $lookback = 40): array {
    $cid = (int)$company['id'];
    $client = $GLOBALS['PL_IMAP_MOCK'] ?? imap_connect_for_company($cid, 10); // mock hook for QA scripts, like PL_GW_CURL_MOCK
    $items = $client->listMessages($lookback);
    $lastUid = (int)setting_get($cid, 'cb_mail_last_uid', '0');
    $maxUid = $lastUid;
    $hits = 0; $flagged = 0; $unmatched = 0; $unmatchedSubjects = [];
    $first = $lastUid === 0; // first run: learn the high-water mark, do not alert on history
    foreach ($items as $it) {
        $uid = (int)($it['uid'] ?? 0);
        if ($uid > $maxUid) $maxUid = $uid;
        if ($first || $uid <= $lastUid) continue;
        $subject = (string)($it['subject'] ?? '');
        $from = (string)($it['from_email'] ?? '') . ' ' . (string)($it['from_name'] ?? '');
        // Chargebacks911 / Pinpoint alert e-mails go to the alert-protection list (only when switched on), never here.
        if (($prov = cba_provider_for_sender($cid, (string)($it['from_email'] ?? ''), (string)($it['from_name'] ?? ''))) !== '') {
            if (cba_cfg($cid, $prov)['on']) {
                $r = cba_from_email($company, $prov, $it, $client->fetchMessage((int)$it['seq'], 'INBOX', false), true);
                webhook_log($cid, 'email', 'cb-alert', 'mail-' . $uid, empty($r['id']) ? 'ignored' : 'ok', empty($r['id']) ? cba_provider_name($prov) . ' e-mail skipped (' . ($r['skipped'] ?? '') . '): ' . mb_substr($subject, 0, 120) : cba_provider_name($prov) . ' alert #' . $r['id'] . ' recorded (' . $r['kind'] . ($r['matched'] ? '' : ', sale not matched') . ')');
            }
            continue;
        }
        // PayPal and Stripe disputes arrive by webhook already - their e-mails would only duplicate the alert.
        if (preg_match('/paypal|stripe\.com/i', $from) === 1) continue;
        if (chargeback_mail_is_own_alert($subject, (string)($it['from_email'] ?? ''), (string)($it['from_name'] ?? ''), (string)$company['name'])) continue;
        $looks = preg_match(chargeback_mail_subject_pattern(), $subject) === 1
            || preg_match('/chargeback|dispute/i', $from) === 1;
        if (!$looks) continue;
        $hits++;
        $msg = $client->fetchMessage((int)$it['seq'], 'INBOX', false);
        $text = $subject . "\n" . html_entity_decode(strip_tags((string)($msg['content'] ?? '')), ENT_QUOTES, 'UTF-8');
        // A case id we already track (any gateway) means this dispute is already flagged - never re-alert.
        $caseId = chargeback_mail_extract_case($text);
        $ppCase = preg_match('/\b(PP-[A-Z]-[A-Z0-9-]{6,})\b/', $text, $pm) ? $pm[1] : '';
        if ($caseId !== '' || $ppCase !== '') {
            $known = db()->prepare("SELECT uid FROM orders WHERE company_id=? AND status='disputed' AND dispute_id IN (?,?) LIMIT 1");
            $known->execute([$cid, $caseId, $ppCase]);
            if ($ku = $known->fetchColumn()) {
                webhook_log($cid, 'email', 'chargeback-notice', 'mail-' . $uid, 'duplicate', 'E-mail about dispute ' . ($caseId ?: $ppCase) . ' - already tracked on order ' . $ku . ', no alert');
                continue;
            }
        }
        $order = chargeback_mail_match_order($cid, $text);
        $when = !empty($it['date']) ? gmdate('c', (int)$it['date']) : gmdate('c');
        $gwGuess = preg_match('/authorize\.?net/i', $text) ? 'Authorize.Net' : (preg_match('/\bNMI\b|network merchants/i', $text) ? 'NMI' : 'processor');
        if ($order) {
            if ((string)$order['status'] !== 'disputed') {
                $amtStr = money((float)$order['amount'], (string)$order['currency']);
                flag_order_disputed($company, $order, [
                    'reason' => 'Chargeback notice email (' . $gwGuess . '): ' . mb_substr($subject, 0, 120),
                    'stage' => 'chargeback', 'status' => 'open', 'opened' => $when,
                    'due' => gmdate('c', strtotime($when) + 10 * 86400),
                    'dispute_id' => chargeback_mail_extract_case($text), 'amount_str' => $amtStr, 'notify' => true,
                ]);
                $flagged++;
                webhook_log($cid, 'email', 'chargeback-notice', 'mail-' . $uid, 'ok', 'Chargeback email matched order ' . $order['uid'] . ' (' . $amtStr . ') - flagged + alerted');
            } else {
                webhook_log($cid, 'email', 'chargeback-notice', 'mail-' . $uid, 'duplicate', 'Chargeback email for order ' . $order['uid'] . ' (already disputed)');
            }
        } else {
            $unmatched++;
            $unmatchedSubjects[] = mb_substr($subject, 0, 140);
            webhook_log($cid, 'email', 'chargeback-notice', 'mail-' . $uid, 'unmatched', 'Chargeback notice email could not be matched to a sale: ' . mb_substr($subject, 0, 140) . ' - review it in the Inbox');
        }
    }
    $client->close();
    // Unmatched notices: ONE phone alert + ONE e-mail per scan, however many arrived.
    if ($unmatchedSubjects) {
        $n = count($unmatchedSubjects);
        $headline = $unmatchedSubjects[0] . ($n > 1 ? ' (+' . ($n - 1) . ' more)' : '');
        try {
            push_send_all("\u{26A0}\u{FE0F} CHARGEBACK NOTICE \u{00B7} " . (string)$company['name'],
                mb_substr($headline, 0, 110) . " \u{00B7} Could not match it to a sale automatically - open the Inbox and mark the transaction.",
                '/admin/company/' . $cid . '/inbox', 'cb-mail-' . $cid . '-' . $maxUid, 'chargeback');
        } catch (\Throwable $e) {}
        chargeback_email_alert($company, [], 'notice', ['subject' => mb_substr($headline, 0, 160), 'link' => '/admin/company/' . $cid . '/inbox', 'dispute_id' => 'notice-' . $maxUid]);
    }
    if ($maxUid > $lastUid) setting_set($cid, 'cb_mail_last_uid', (string)$maxUid);
    setting_set($cid, 'cb_mail_scan_error', '');
    return ['scanned' => count($items), 'hits' => $hits, 'flagged' => $flagged, 'unmatched' => $unmatched, 'first_run' => $first];
}

/* Match a notice to one of this company's captured card sales. */
function chargeback_mail_match_order(int $cid, string $text): ?array {
    $sale = "status IN ('paid','disputed','partially_refunded') AND gateway <> 'paypal'";
    // 1) Gateway transaction id (Authorize.Net transId 9-12 digits, NMI 10 digits)
    preg_match_all('/\b(\d{9,13})\b/', $text, $m);
    $ids = array_values(array_unique($m[1] ?? []));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND txn_id IN ($ph) ORDER BY id DESC LIMIT 1");
        $st->execute(array_merge([$cid], $ids));
        if ($o = $st->fetch()) return $o;
    }
    // 2) Amount (+ card last 4 when present)
    preg_match_all('/(?:USD|\$)\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2})|[0-9]+\.[0-9]{2})/', $text, $am);
    $amounts = array_values(array_unique(array_map(fn($a) => round((float)str_replace(',', '', $a), 2), $am[1] ?? [])));
    preg_match_all('/(?:ending(?:\s+in)?|last\s*4|last\s+four|x{4}|\*{4}|\x{2022}{4})\s*:?\s*(\d{4})\b/iu', $text, $lm);
    $last4s = array_values(array_unique($lm[1] ?? []));
    foreach ($amounts as $amt) {
        if ($amt <= 0) continue;
        if ($last4s) {
            $ph = implode(',', array_fill(0, count($last4s), '?'));
            $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND abs(amount-?)<0.005 AND card_last4 IN ($ph) ORDER BY id DESC LIMIT 2");
            $st->execute(array_merge([$cid, $amt], $last4s));
            $rows = $st->fetchAll();
            if (count($rows) >= 1) return $rows[0];
        }
        $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND $sale AND abs(amount-?)<0.005 AND created_at>=? ORDER BY id DESC LIMIT 2");
        $st->execute([$cid, $amt, gmdate('c', time() - 180 * 86400)]);
        $rows = $st->fetchAll();
        if (count($rows) === 1) return $rows[0]; // only when unambiguous
    }
    return null;
}

function chargeback_mail_extract_case(string $text): string {
    if (preg_match('/(?:case|dispute|chargeback)\s*(?:id|number|no\.?|#)\s*:?\s*([A-Z0-9-]{4,30})/i', $text, $m)) return $m[1];
    return '';
}
