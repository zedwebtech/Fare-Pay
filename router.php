<?php
declare(strict_types=1);

// Static file passthrough for the PHP built-in server.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $file = __DIR__ . $path;
    // Never serve anything under /data (SQLite DB, secret.key, generated PDFs/receipts).
    // Documents are delivered only through the authenticated /admin/.../doc route.
    if (preg_match('#^/data(/|$)#i', (string)$path)) { http_response_code(404); echo 'Not found'; return true; }
    if (preg_match('#^/assets/mascots/[a-z]+\.webp$#', (string)$path) && is_file($file)) { header('Content-Type: image/webp'); header('Cache-Control: public, max-age=604800'); readfile($file); return true; }
    if ($path !== '/' && $path !== '/manifest.webmanifest' && is_file($file) && !preg_match('/\.php$/', $file)) {
        return false; // let the server serve the asset
    }
}

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/controllers/admin.php';
require_once __DIR__ . '/controllers/publicpay.php';
require_once __DIR__ . '/controllers/staff.php';
require_once __DIR__ . '/controllers/home.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uri = rawurldecode($uri);
$seg = array_values(array_filter(explode('/', trim($uri, '/')), fn($s) => $s !== ''));

// Health check
if (($seg[0] ?? '') === 'health') { header('Content-Type: application/json'); echo json_encode(['ok'=>true]); exit; }

// Machine-readable discovery files.
if (($seg[0] ?? '') === 'robots.txt' && count($seg) === 1) { serve_robots_txt(); exit; }
if (($seg[0] ?? '') === 'sitemap.xml' && count($seg) === 1) { serve_sitemap_xml(); exit; }
if (($seg[0] ?? '') === 'brand' && ($seg[1] ?? '') === 'wordmark.png' && count($seg) === 2) { header('Content-Type: image/png'); header('Cache-Control: public, max-age=300'); readfile(brand_wordmark_png()); exit; }
if (($seg[0] ?? '') === 'manifest.webmanifest' && count($seg) === 1) { header('Content-Type: application/manifest+json; charset=utf-8'); header('Cache-Control: public, max-age=86400'); echo str_replace('FARE PAY', brand_name(), (string)file_get_contents(__DIR__ . '/manifest.webmanifest')); exit; }

// Public legal & QuickBooks connection pages (no login) - real URLs for the Intuit app form.
if (($seg[0] ?? '') === 'terms' && count($seg) === 1) { serve_terms_page(); exit; }
if (($seg[0] ?? '') === 'privacy-policy' && count($seg) === 1) { serve_privacy_page(); exit; }
if (($seg[0] ?? '') === 'quickbooks' && ($seg[1] ?? '') === 'connect' && count($seg) === 2) { serve_qb_connect_page(); exit; }
if (($seg[0] ?? '') === 'quickbooks' && ($seg[1] ?? '') === 'disconnected' && count($seg) === 2) { serve_qb_disconnected_page(); exit; }

// Root -> public marketing homepage (agent-readable HTML + Markdown negotiation).
if (count($seg) === 0) { public_home($method); exit; }

$first = $seg[0];

try {
    if ($first === 'admin') {
        admin_route($seg, $method);
    } elseif ($first === 'staff') {
        staff_route($seg, $method);
    } elseif ($first === 'cron') {
        // Platform-scheduled PayPal reconcile: flips completed-but-unconfirmed
        // PayPal orders to Paid + logs, so confirmations never lag by hours.
        // Cron endpoints must ack 2xx immediately; enqueue/background the actual work.
        if (($seg[1] ?? '') === 'chargeback-mail') {
            header('Content-Type: application/json');
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $tok = preg_match('/Bearer\s+(\S+)/i', $auth, $m) ? $m[1] : '';
            $secret = webhook_cron_secret();
            if ($secret === '' || $tok === '' || !hash_equals($secret, $tok)) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit;
            }
            http_response_code(202);
            echo json_encode(['ok' => true, 'accepted' => true]);
            @ob_end_flush(); @flush();
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            ignore_user_abort(true);
            @set_time_limit(110);
            $rep = chargeback_mail_scan_all(10);
            error_log('[farepay chargeback-mail-cron] ' . json_encode($rep));
            exit;
        }
        if (($seg[1] ?? '') === 'paypal-reconcile') {
            header('Content-Type: application/json');
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $tok = preg_match('/Bearer\s+(\S+)/i', $auth, $m) ? $m[1] : '';
            $secret = webhook_cron_secret();
            if ($secret === '' || $tok === '' || !hash_equals($secret, $tok)) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit;
            }
            http_response_code(202);
            echo json_encode(['ok' => true, 'accepted' => true]);
            @ob_end_flush(); @flush();
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            ignore_user_abort(true);
            @set_time_limit(110);
            $rep = cron_paypal_reconcile();
            error_log('[farepay pp-reconcile-cron] ' . json_encode($rep));
            exit;
        }
        // Platform-scheduled weekly database backup email (Bearer-authed).
        // Cron endpoints must ack 2xx immediately; enqueue/background the actual work.
        if (($seg[1] ?? '') === 'backup') {
            header('Content-Type: application/json');
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $tok = preg_match('/Bearer\s+(\S+)/i', $auth, $m) ? $m[1] : '';
            $secret = webhook_cron_secret();
            if ($secret === '' || $tok === '' || !hash_equals($secret, $tok)) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit;
            }
            // Acknowledge right away, then run the backup after flushing the response.
            http_response_code(202);
            echo json_encode(['ok' => true, 'accepted' => true]);
            @ob_end_flush(); @flush();
            ignore_user_abort(true);
            @set_time_limit(120);
            $rep = scheduled_backup_email();
            error_log('[farepay backup] ' . json_encode($rep));
            exit;
        }
        // Platform-scheduled daily chargeback deadline reminder (Bearer-authed).
        // Cron endpoints must ack 2xx immediately; enqueue/background the actual work.
        if (($seg[1] ?? '') === 'dispute-reminders') {
            header('Content-Type: application/json');
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $tok = preg_match('/Bearer\s+(\S+)/i', $auth, $m) ? $m[1] : '';
            $secret = webhook_cron_secret();
            if ($secret === '' || $tok === '' || !hash_equals($secret, $tok)) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit;
            }
            http_response_code(202);
            echo json_encode(['ok' => true, 'accepted' => true]);
            @ob_end_flush(); @flush();
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            ignore_user_abort(true);
            @set_time_limit(60);
            $rep = dispute_deadline_reminders();
            error_log('[farepay dispute-reminders] ' . json_encode($rep));
            exit;
        }
        // Platform-scheduled monthly statement email (1st of the month, Bearer-authed).
        // Cron endpoints must ack 2xx immediately; enqueue/background the actual work.
        if (($seg[1] ?? '') === 'monthly-statement') {
            header('Content-Type: application/json');
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $tok = preg_match('/Bearer\s+(\S+)/i', $auth, $m) ? $m[1] : '';
            $secret = webhook_cron_secret();
            if ($secret === '' || $tok === '' || !hash_equals($secret, $tok)) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit;
            }
            http_response_code(202);
            echo json_encode(['ok' => true, 'accepted' => true]);
            @ob_end_flush(); @flush();
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            ignore_user_abort(true);
            @set_time_limit(90);
            $rep = monthly_statement_send();
            error_log('[farepay monthly-statement] ' . json_encode($rep));
            exit;
        }
        // Background mail-queue drain (protect with token). e.g. /cron?token=XXX
        header('Content-Type: application/json');
        if ((string)($_GET['token'] ?? '') !== mail_cron_token()) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }
        if ((string)($_GET['job'] ?? '') === 'mail') {
            // Kicked by a page load on hosts that cannot finish the response early: just drain + heal.
            if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
            echo json_encode(['ok' => true] + mail_background_job()); exit;
        }
        if ((string)($_GET['job'] ?? '') === 'finfill') {
            if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
            echo json_encode(['ok' => true, 'filled' => finance_fill_run()]); exit;
        }
        if ((string)($_GET['job'] ?? '') === 'ppbank') {
            // Finance > Withdrawn to bank: read PayPal's transfer e-mails for bank name + last 4 digits.
            if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
            @ignore_user_abort(true); @set_time_limit(120);
            try { $r = ppbank_scan((int)($_GET['cid'] ?? 0)); } catch (\Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
            echo json_encode($r); exit;
        }
        if ((string)($_GET['job'] ?? '') === 'ppd') {
            // PayPal Direct Customers: read PayPal for one company, then build missing documents.
            if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
            @ignore_user_abort(true); @set_time_limit(240);
            echo json_encode(['ok' => true] + ppd_work((int)($_GET['cid'] ?? 0), PPD_RUN_SECS)); exit;
        }
        if ((string)($_GET['job'] ?? '') === 'fulfil') {
            // Kicked right after a successful payment: documents + emails for that one order.
            if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }
            @ignore_user_abort(true);
            $fo = db()->prepare('SELECT company_id FROM orders WHERE uid=? AND status="paid"');
            $fo->execute([(string)($_GET['uid'] ?? '')]);
            $fcid = (int)($fo->fetchColumn() ?: 0);
            $fr = $fcid > 0 ? fulfil_paid_order($fcid, (string)$_GET['uid']) : ['ok' => false, 'error' => 'not a paid order'];
            echo json_encode(['ok' => true, 'fulfil' => $fr]); exit;
        }
        $rep = daily_reports_run();
        mail_queue_purge_old(365);
        try { $rep['cb_mail'] = chargeback_mail_scan_all(); } catch (\Throwable $e) {}
        try { $rep['cb911'] = cb911_sync_due(); } catch (\Throwable $e) {}
        try { $rep['pp_disputes'] = pp_dispute_sync_all(4); } catch (\Throwable $e) {}
        try { $rep['pp_direct'] = ppd_work(0, 40); } catch (\Throwable $e) {}
        try { if (ppbank_scan_due()) $rep['pp_bank'] = ppbank_scan_run(2); } catch (\Throwable $e) {}
        try { if (upd_scan_due()) $rep['updates'] = upd_scan_run(3); } catch (\Throwable $e) {}
        try { $rep['pp_sdk'] = pp_sdk_warm_due(); } catch (\Throwable $e) {}
        // Finish anything a payment request could not complete (documents / AI feedback).
        try { $rep['healed'] = fulfil_unfinished_orders(5); } catch (\Throwable $e) {}
        try { if (auto_feedback_pending_count() > 0) { $rep['feedback_healed'] = auto_feedback_heal(3); } } catch (\Throwable $e) {}
        try { if (feedback_rewrite_pending_count() > 0) { $rep['feedback_rewritten'] = feedback_rewrite_run(2); } } catch (\Throwable $e) {}
        echo json_encode(['ok'=>true] + $rep + mail_queue_process()); exit;
    } elseif ($first === 'rest') {
        rest_route($seg, $method);
    } elseif ($first === 'webhook') {
        webhook_route($seg);
    } elseif ($first === 'go') {
        link_send_route($seg);
    } elseif (in_array($first, ['favicon.ico'], true)) {
        http_response_code(404);
    } else {
        public_route($seg, $method);
    }
} catch (Throwable $e) {
    error_log('[farepay] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    // A missing table/column means the database is older than the code: re-run the schema next load.
    if (preg_match('/no such (table|column)|Unknown column|doesn\'t exist|Base table or view not found/i', $e->getMessage())) { db_schema_markers_clear(); }
    http_response_code(500);
    echo 'Server error. Please try again.';
}
