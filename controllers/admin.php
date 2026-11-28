<?php
declare(strict_types=1);

require_once APP_ROOT . '/views/layout.php';
require_once __DIR__ . '/admin_design.php';
require_once __DIR__ . '/admin_finance.php';
require_once __DIR__ . '/admin_chargebacks.php';
require_once __DIR__ . '/admin_cbalerts.php';
require_once __DIR__ . '/admin_linksends.php';
require_once __DIR__ . '/admin_ppdirect.php';
require_once __DIR__ . '/admin_cbreview.php';
require_once __DIR__ . '/admin_ppmoney.php';
require_once __DIR__ . '/admin_updates.php';
require_once __DIR__ . '/admin_staffip.php';
require_once __DIR__ . '/admin_prefixreport.php';

function admin_route(array $seg, string $method): void {
    // /admin/login (public)
    if (($seg[1] ?? '') === 'login') { admin_login($method); return; }
    if (($seg[1] ?? '') === 'logout') { $_SESSION = []; session_destroy(); redirect('/admin/login'); }
    // Password-reset-by-email removed: send these routes back to the login page.
    if (($seg[1] ?? '') === 'forgot') { admin_forgot($method); return; }
    if (($seg[1] ?? '') === 'reset')  { admin_reset($method); return; }

    require_admin();
    pp_remember_host(); // the domain the admin works on becomes the live domain (never a preview copy)
    $isJsonPing = ($seg[1] ?? '') === 'push';
    if (!$isJsonPing) {
        // Keep admin page loads instant: the only background work allowed here is the
        // cheap, self-throttling mail-queue drain, and it runs only AFTER the response
        // is delivered and the session lock is released (or in a separate background
        // request on hosts that cannot finish a response early). PayPal reconciliation
        // is NOT run on page loads - it made every admin request wait on PayPal API calls.
        // The same background job also (re)generates/sends documents for any paid order
        // whose fulfilment never completed. Cheap no-op when there's no backlog.
        mail_queue_drain_deferred();
    }

    // Open (acknowledge) a chargeback alert: clears it from the banner, then jumps to
    // that order's company Recent Transactions (where it stays flagged red).
    if (($seg[1] ?? '') === 'chargeback' && ($seg[2] ?? '') === 'open' && !empty($seg[3])) {
        $uid = (string)$seg[3];
        chargeback_ack($uid);
        $row = db()->prepare('SELECT company_id FROM orders WHERE uid=?');
        $row->execute([$uid]);
        $ocid = (int)($row->fetchColumn() ?: 0);
        header('Location: '.($ocid ? '/admin/company/'.$ocid.'/txn/'.rawurlencode($uid) : '/admin'));
        return;
    }
    // Open a PayPal dispute not made through FARE PAY: mark it seen, jump to that company's list.
    if (($seg[1] ?? '') === 'chargeback' && ($seg[2] ?? '') === 'ppd' && !empty($seg[3]) && !empty($seg[4])) {
        $pcid = (int)$seg[3]; $pdid = (string)$seg[4];
        chargeback_ack(cb_ppd_key($pcid, $pdid));
        header('Location: /admin/company/'.$pcid.'/chargebacks?view=respond&ppd=all#ppd-'.rawurlencode($pdid));
        return;
    }
    // Save manual chargeback tracking (dates / responded / won-loss).
    if (($seg[1] ?? '') === 'chargeback' && !empty($seg[2]) && ($seg[2] ?? '') !== 'open' && ($seg[3] ?? '') === 'update' && $method === 'POST') {
        admin_chargeback_update((string)$seg[2]); return;
    }
    // Global chargeback manager (all companies).
    if (($seg[1] ?? '') === 'chargebacks' && ($seg[2] ?? '') === 'sync' && $method === 'POST') { admin_chargebacks_sync(); return; }
    if (($seg[1] ?? '') === 'chargebacks') { if (($_GET['view'] ?? '') === 'alerts') { admin_cba_page(); return; } if (($_GET['view'] ?? '') === 'review') { admin_cb_review_page(); return; } admin_chargebacks_page(); return; }
    // A file we sent PayPal for a dispute (Resolution Center evidence).
    if (($seg[1] ?? '') === 'cbdoc' && !empty($seg[2]) && !empty($seg[3])) { admin_cb_doc((int)$seg[2], (string)$seg[3], (int)($seg[4] ?? -1), (int)($seg[5] ?? -1)); return; }
    if (($seg[1] ?? '') === 'cba' && ($seg[3] ?? '') === 'update' && $method === 'POST') { admin_cba_update((int)($seg[2] ?? 0)); return; }

    // Web Push (new-sale phone alerts): device subscribe / unsubscribe / test / remove.
    if (($seg[1] ?? '') === 'push') {
        $action = (string)($seg[2] ?? '');
        if ($method !== 'POST') { header('Content-Type: application/json'); http_response_code(405); echo json_encode(['ok' => false]); return; }
        if (in_array($action, ['test-all', 'remove'], true)) {
            // Form posts from the Settings > Alert devices panel.
            csrf_check();
            if ($action === 'remove') {
                push_unsubscribe((string)($_POST['endpoint'] ?? ''));
                flash_set('success', 'Device removed from alerts.');
            } else {
                $r = push_send_all("\u{1F514} " . brand_name() . " alerts are ON", 'Test alert from ' . brand_name() . '. You will get one like this for every PAID TRANSACTION and CHARGEBACK.', '/admin', 'farepay-test-' . time(), 'test');
                if ((int)$r['devices'] === 0) flash_set('error', 'No devices are registered for alerts yet. Open the site on your phone and tap "Enable alerts".');
                elseif ((int)$r['sent'] === (int)$r['devices']) flash_set('success', 'Test alert delivered to all ' . (int)$r['sent'] . ' device(s).');
                else flash_set('error', 'Test alert: ' . (int)$r['sent'] . ' delivered, ' . ((int)$r['failed'] + (int)$r['pruned']) . ' failed - see the device list below.');
            }
            redirect('/admin/settings#alert-devices');
        }
        @session_write_close();
        header('Content-Type: application/json');
        // JSON calls come from the page script (X-CSRF) or from the service worker on
        // pushsubscriptionchange (no CSRF token available there - same-origin check instead).
        $tok = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $sameOrigin = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin'
            || (($o = (string)($_SERVER['HTTP_ORIGIN'] ?? '')) !== '' && strcasecmp(rtrim($o, '/'), base_url()) === 0);
        if (!($tok !== '' && hash_equals(csrf_token(), $tok)) && !$sameOrigin) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'forbidden']); return; }
        if ($action === 'subscribe') {
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $sub = $in['subscription'] ?? $in;
            push_subscribe(is_array($sub) ? $sub : [], ['ua' => (string)($in['ua'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 'standalone' => !empty($in['standalone'])]);
            echo json_encode(['ok' => true, 'devices' => count(push_subs_get())]); return;
        }
        if ($action === 'unsubscribe') {
            $sub = json_decode((string)file_get_contents('php://input'), true) ?: [];
            push_unsubscribe((string)($sub['endpoint'] ?? ''));
            echo json_encode(['ok' => true]); return;
        }
        if ($action === 'test') {
            $r = push_send_all("\u{1F514} " . brand_name() . " alerts are ON", "You will get a separate alert for every PAID TRANSACTION and every CHARGEBACK on this phone.", '/admin', 'farepay-test-' . time(), 'test');
            echo json_encode(['ok' => true] + $r); return;
        }
        http_response_code(404); echo json_encode(['ok' => false]); return;
    }
    if (($seg[1] ?? '') === 'services' && ($seg[2] ?? '') === 'generate' && $method === 'POST') {
        admin_services_generate(); return;
    }

    // /admin/terms/generate (AI Terms & Conditions generator for the company edit form)
    if (($seg[1] ?? '') === 'terms' && ($seg[2] ?? '') === 'generate' && $method === 'POST') {
        admin_terms_generate(); return;
    }

    // /admin/design/generate (AI document designer - invoice/receipt/signature proposals)
    if (($seg[1] ?? '') === 'design' && ($seg[2] ?? '') === 'generate' && $method === 'POST') { admin_design_generate(); return; }

    // /admin/logo/generate (AI company-logo generator - used by the new/edit company forms)
    if (($seg[1] ?? '') === 'logo' && ($seg[2] ?? '') === 'generate' && $method === 'POST') {
        admin_logo_generate(); return;
    }

    // /admin/quickbooks/callback (Intuit OAuth redirect target - company/mode from session)
    if (($seg[1] ?? '') === 'quickbooks' && ($seg[2] ?? '') === 'callback') { admin_quickbooks_callback(); return; }

    // /admin
    if (count($seg) === 1) { admin_companies_grid(); return; }

    // /admin/settings (global SMTP / mail)
    if (($seg[1] ?? '') === 'settings') {
        if (($seg[2] ?? '') === 'save' && $method === 'POST') { admin_settings_save(); return; }
        admin_settings_page(); return;
    }

    // /admin/apikeys (AI provider / Emergent universal key)
    if (($seg[1] ?? '') === 'apikeys') {
        if (($seg[2] ?? '') === 'save' && $method === 'POST') { admin_apikeys_save(); return; }
        if (($seg[2] ?? '') === 'test' && $method === 'POST') { admin_apikeys_test(); return; }
        admin_apikeys_page(); return;
    }

    // /admin/finance (one Finance view across every company)
    if (($seg[1] ?? '') === 'finance') {
        if (($seg[2] ?? '') === 'refresh' && $method === 'POST') {
            csrf_check();
            foreach (db()->query('SELECT id FROM companies')->fetchAll(PDO::FETCH_COLUMN) as $fcid) finance_cache_refresh((int)$fcid);
            flash_set('success', 'PayPal figures refreshed for every company.');
            $fq = http_build_query(array_intersect_key($_GET, ['period'=>1,'from'=>1,'to'=>1,'view'=>1,'range'=>1,'m'=>1])); redirect('/admin/finance'.($fq !== '' ? '?'.$fq : ''));
        }
        if (isset(PPM_ALL_VIEWS[(string)($_GET['view'] ?? '')])) { admin_all_finance_money((string)$_GET['view']); return; }
        admin_all_finance(); return;
    }

    // /admin/updates (withdrawals, money sent, Working Capital, chargebacks, direct PayPal payments)
    if (($seg[1] ?? '') === 'updates') {
        if (($seg[2] ?? '') === 'ping') { admin_updates_ping(); return; }
        if (($seg[2] ?? '') === 'check' && $method === 'POST') { admin_updates_check(); return; }
        admin_updates_page(); return;
    }

    // /admin/prefix-report (sales per prefix / staff user, company by company)
    if (($seg[1] ?? '') === 'prefix-report') { admin_prefix_report_page(); return; }

    // /admin/ai-search: "Ask FARE PAY AI" customer finder (JSON)
    if (($seg[1] ?? '') === 'ai-search' && $method === 'POST') { ais_endpoint(null); return; }

    // /admin/customers (all customers across every company) + detail
    if (($seg[1] ?? '') === 'customers') {
        if (($seg[2] ?? '') === 'ping') { admin_customers_ping(); return; }
        if (($seg[2] ?? '') === 'export') { admin_all_customers_export(); return; }
        if (($seg[2] ?? '') === 'order-prefix' && $method === 'POST') { admin_order_prefix_assign(); return; }
        if (($seg[2] ?? '') === 'detail' && !empty($seg[3])) { admin_customer_detail_page((string)$seg[3], true); return; }
        if (!empty($seg[2])) { admin_customer_detail_page((string)$seg[2]); return; }
        admin_all_customers_page(); return;
    }

    // /admin/emails (unified hub: every company's mailbox in one place)
    if (($seg[1] ?? '') === 'emails') {
        if (($seg[2] ?? '') === 'inbox' && !empty($seg[3])) { admin_emails_inbox_fragment((int)$seg[3]); return; }
        if (($seg[2] ?? '') === 'message' && !empty($seg[3]) && isset($seg[4])) { admin_emails_message_fragment((int)$seg[3], (int)$seg[4]); return; }
        admin_all_emails_page(); return;
    }

    // /admin/backup (download / restore the whole database - portable across domains)
    if (($seg[1] ?? '') === 'backup') {
        if (($seg[2] ?? '') === 'download' && $method === 'GET')  { admin_backup_download(); return; }
        if (($seg[2] ?? '') === 'restore'  && $method === 'POST') { admin_backup_restore(); return; }
        if (($seg[2] ?? '') === 'project'  && $method === 'GET')  { admin_project_download(); return; }
        if (($seg[2] ?? '') === 'sql'      && $method === 'GET')  { admin_sql_export(); return; }
        if (($seg[2] ?? '') === 'compact'  && $method === 'POST') { admin_backup_compact(); return; }
        admin_backup_page(); return;
    }

    // /admin/statement (monthly net-revenue statement: preview in browser / send now)
    if (($seg[1] ?? '') === 'statement') {
        if (($seg[2] ?? '') === 'send' && $method === 'POST') { admin_statement_send(); return; }
        admin_statement_preview(); return;
    }

    // /admin/password (super-admin changes own password while logged in)
    if (($seg[1] ?? '') === 'password' && $method === 'POST') { admin_password_change(); return; }

    // /admin/users (super-admin only: manage restricted staff users)
    if (($seg[1] ?? '') === 'users') {
        if (($seg[2] ?? '') === 'create' && $method === 'POST') { admin_user_create(); return; }
        $suid = (int)($seg[2] ?? 0);
        if ($suid > 0) {
            $sub = $seg[3] ?? '';
            if ($sub === 'delete'    && $method === 'POST') { admin_user_delete($suid); return; }
            if ($sub === 'setactive' && $method === 'POST') { admin_user_setactive($suid); return; }
            if ($sub === 'assign'    && $method === 'POST') { admin_user_assign($suid); return; }
            if ($sub === 'password'  && $method === 'POST') { admin_user_password($suid); return; }
            if ($sub === 'ip') { admin_user_ip_route($suid, $seg, $method); return; }
            if ($sub === '' && $method === 'GET') { admin_user_overview($suid); return; }
        }
        admin_users_page(); return;
    }

    // /admin/prefixes (global, shared across all companies)
    if (($seg[1] ?? '') === 'prefixes') {
        if (($seg[2] ?? '') === 'add' && $method === 'POST') { admin_prefix_add(); return; }
        if (isset($seg[2]) && ($seg[3] ?? '') === 'delete' && $method === 'POST') { admin_prefix_delete((int)$seg[2]); return; }
        admin_prefixes_page(); return;
    }

    // /admin/export (cross-company transaction CSV per dashboard filters)
    if (($seg[1] ?? '') === 'export') { admin_dashboard_export(); return; }

    if (($seg[1] ?? '') === 'company') {
        // /admin/company/new
        if (($seg[2] ?? '') === 'new' && $method === 'POST') { admin_company_create(); return; }

        $cid = (int)($seg[2] ?? 0);
        $company = company_by_id($cid);
        if (!$company) { http_response_code(404); echo 'Company not found'; return; }
        $action = $seg[3] ?? '';

        switch ($action) {
            case '':          admin_company_overview($company); return;
            case 'transactions': admin_company_transactions($company); return;
            case 'finance':
                if (($seg[4] ?? '') === 'refresh' && $method === 'POST') { csrf_check(); finance_cache_refresh((int)$company['id']); flash_set('success', 'PayPal figures refreshed.'); $fq = http_build_query(array_intersect_key($_GET, ['period'=>1,'from'=>1,'to'=>1,'pp_range'=>1,'pp_per'=>1])); redirect('/admin/company/'.$company['id'].'/finance'.($fq !== '' ? '?'.$fq : '').'#pp-activity'); }
                if (($seg[4] ?? '') === 'bankscan' && $method === 'POST') { admin_company_bankscan($company); return; }
                if (($seg[4] ?? '') === 'bankauto' && $method === 'POST') { admin_company_bankauto($company); return; }
                if (in_array($_GET['view'] ?? '', ['withdrawals', 'sent'], true)) { admin_company_finance_money($company, (string)$_GET['view']); return; }
                admin_company_finance($company); return;
            case 'chargebacks': admin_company_chargebacks($company); return;
            case 'protection': if ($method==='POST') { admin_cba_setup_save($company); return; } break;
            case 'edit':      if ($method==='POST') { admin_company_edit($company); return; } break;
            case 'delete':    if ($method==='POST') { admin_company_delete($company); return; } break;
            case 'setactive': if ($method==='POST') { admin_company_setactive($company); return; } break;
            case 'doc':       admin_doc_download($company, (string)($seg[4] ?? ''), (string)($seg[5] ?? '')); return;
            case 'design':
                if (($seg[4] ?? '') === 'pdf') { admin_design_pdf($company); return; }
                if ($method === 'POST') { admin_design_save($company); return; }
                break;
            case 'gateway':
                $sub = $seg[4] ?? '';
                if ($sub === 'save' && $method === 'POST') { admin_gateway_save($company); return; }
                if ($sub === 'validate' && $method === 'POST') { admin_gateway_validate($company); return; }
                if ($sub === 'card') {
                    if (($seg[5] ?? '') === 'account' && $method === 'POST') {
                        $aid = (int)($seg[6] ?? 0); $act = (string)($seg[7] ?? '');
                        if ($aid <= 0) { admin_gateway_account_create($company); return; }
                        if ($act === 'save') { admin_gateway_account_save($company, $aid); return; }
                        if ($act === 'default') { admin_gateway_account_default($company, $aid); return; }
                        if ($act === 'delete') { admin_gateway_account_delete($company, $aid); return; }
                    }
                    admin_gateway_card_page($company); return;
                }
                if ($sub === 'paypal') {
                    if (($seg[5] ?? '') === 'save' && $method === 'POST') { admin_gateway_paypal_save($company); return; }
                    if (($seg[5] ?? '') === 'remove' && $method === 'POST') { admin_gateway_paypal_remove($company); return; }
                    if (($seg[5] ?? '') === 'webhook-fix' && $method === 'POST') { admin_paypal_webhook_fix($company); return; }
                    admin_gateway_paypal_page($company); return;
                }
                admin_gateway_page($company); return;
            case 'webhooks':
                if (($seg[4] ?? '') === 'clear' && $method === 'POST') { admin_webhooks_clear($company); return; }
                if (($seg[4] ?? '') === 'test' && ($seg[5] ?? '') === 'check') { admin_webhook_test_check($company); return; }
                if (($seg[4] ?? '') === 'test' && $method === 'POST') { admin_webhook_test_sign($company); return; }
                admin_webhooks_page($company); return;
            case 'golive':    if ($method==='POST') { admin_golive_check($company); return; } break;
            case 'quickbooks':
                if (($seg[4] ?? '') === 'connect') { admin_quickbooks_connect($company); return; }
                break;
            case 'toggle':    if ($method==='POST') { admin_toggle($company); return; } break;
            case 'customers':
                if (($seg[4] ?? '') === 'export') { admin_customers_export($company); return; }
                if (($seg[4] ?? '') === 'report' && $method === 'POST') { admin_company_send_report($company); return; }
                admin_customers_page($company); return;
            case 'ppstatus': if ($method === 'POST') { admin_ppst_post($company); return; } break;
            case 'direct':
                if (($seg[4] ?? '') === 'sync' && $method === 'POST') { admin_ppd_sync($company); return; }
                if (($seg[4] ?? '') === 'seen' && $method === 'POST') { admin_ppd_seen($company); return; }
                if (($seg[4] ?? '') !== '') {
                    if (($seg[5] ?? '') === 'doc') { admin_ppd_doc($company, (string)$seg[4], (string)($seg[6] ?? '')); return; }
                    if ($method === 'POST' && in_array($seg[5] ?? '', ['send', 'docs', 'hide'], true)) { admin_ppd_action($company, (string)$seg[4], (string)$seg[5]); return; }
                    admin_ppd_detail($company, (string)$seg[4]); return;
                }
                admin_ppd_page($company); return;
            case 'customer':
                if (($seg[5] ?? '') === 'senddocs' && $method === 'POST') { admin_customer_send_docs($company, (string)($seg[4] ?? '')); return; }
                admin_customer_detail($company, (string)($seg[4] ?? '')); return;
            case 'txn':
                if (($seg[5] ?? '') === 'verify' && $method === 'POST') { admin_txn_verify($company, (string)($seg[4] ?? '')); return; }
                admin_txn_detail($company, (string)($seg[4] ?? '')); return;
            case 'refund':    if ($method==='POST') { admin_refund($company, (string)($seg[4] ?? '')); return; } break;
            case 'status':    if ($method==='POST') { admin_status_update($company, (string)($seg[4] ?? '')); return; } break;
            case 'customer-prefix': if ($method==='POST') { admin_customer_prefix_assign($company); return; } break;
            case 'links':
                if (($seg[4] ?? '') === 'send' && $method === 'POST') { admin_link_send_create($company); return; }
                if (($seg[4] ?? '') === 'sent') {
                    if (isset($seg[5]) && ($seg[6] ?? '') === 'resend' && $method === 'POST') { admin_link_send_resend($company, (int)$seg[5]); return; }
                    if (isset($seg[5]) && ($seg[6] ?? '') === 'edit' && $method === 'POST') { admin_link_send_edit($company, (int)$seg[5]); return; }
                    if (isset($seg[5]) && ($seg[6] ?? '') === 'delete' && $method === 'POST') { admin_link_send_delete($company, (int)$seg[5]); return; }
                    admin_link_sends_page($company); return;
                }
                if (($seg[4] ?? '') === 'add' && $method === 'POST') { admin_link_add($company); return; }
                if (isset($seg[4]) && ($seg[5] ?? '') === 'delete' && $method === 'POST') { admin_link_delete($company, (int)$seg[4]); return; }
                if (isset($seg[4]) && ($seg[5] ?? '') === 'toggle' && $method === 'POST') { admin_link_toggle($company, (int)$seg[4]); return; }
                if (isset($seg[4]) && ($seg[5] ?? '') === 'gateway' && $method === 'POST') { admin_link_set_gateway($company, (int)$seg[4]); return; }
                if (isset($seg[4]) && ($seg[5] ?? '') === 'passcode' && $method === 'POST') { admin_link_set_passcode($company, (int)$seg[4]); return; }
                admin_links_page($company, ($seg[4] ?? '') === 'specific' ? 'specific' : 'general'); return;
            case 'inbox':
                if (($seg[4] ?? '') === 'disconnect' && $method === 'POST') { admin_company_inbox_disconnect($company); return; }
                if (($seg[4] ?? '') === 'action' && $method === 'POST') { admin_company_inbox_action($company); return; }
                if (($seg[4] ?? '') !== '' && ($seg[5] ?? '') === 'attachment') { admin_inbox_attachment($company, (int)$seg[4], (int)($seg[6] ?? 0)); return; }
                if (($seg[4] ?? '') !== '') { admin_company_inbox_message($company, (int)$seg[4]); return; }
                admin_company_inbox($company); return;
            case 'mailbox':
                if ($method === 'POST') { admin_company_mailbox_save($company); return; }
                redirect('/admin/company/'.$company['id']); return;
        }
    }
    http_response_code(404);
    echo 'Not found';
}

/* ---------------- Login ---------------- */
function admin_login(string $method): void {
    $err = '';
    $restrictedIp = (string)($_SESSION['staff_ip_blocked'] ?? '');
    unset($_SESSION['staff_ip_blocked']);
    if ($method === 'POST') {
        csrf_check();
        $restrictedIp = '';
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        $stmt = db()->prepare('SELECT * FROM admins WHERE username = ?');
        $stmt->execute([$u]);
        $admin = $stmt->fetch();
        if ($admin && password_verify($p, $admin['password_hash'])) {
            session_regenerate_id(true);
            unset($_SESSION['staff_id']);
            $_SESSION['admin_id'] = (int)$admin['id'];
            redirect('/admin');
        }
        $sstmt = db()->prepare('SELECT * FROM staff_users WHERE username = ? AND enabled = 1');
        $sstmt->execute([$u]);
        $staff = $sstmt->fetch();
        if ($staff && password_verify($p, $staff['password_hash'])) {
            if (staff_ip_allowed($staff)) {
                session_regenerate_id(true);
                unset($_SESSION['admin_id']);
                $_SESSION['staff_id'] = (int)$staff['id'];
                redirect('/staff');
            }
            $restrictedIp = access_client_ip() ?: 'unknown';
            error_log('[farepay] staff "' . $staff['username'] . '" sign-in blocked by IP restriction from ' . $restrictedIp);
            $block = staff_ip_block_record($staff, $restrictedIp);
        } else {
            $err = 'Invalid username or password.';
        }
    }
    layout_head('Admin Login');
    echo '<div class="min-h-full grid place-items-center px-4 py-16">';
    echo '<div class="w-full max-w-sm relative">';
    echo '<div class="hidden md:block" aria-hidden="true" data-testid="login-mascots">'.pl_mascot('car', 'absolute -left-40 bottom-4 h-20 w-auto pl-bob pl-bob-2').pl_mascot('ticket', 'absolute -left-32 top-48 h-14 w-auto pl-bob').pl_mascot('megaphone', 'absolute -right-36 top-40 h-20 w-auto pl-bob pl-bob-3').pl_mascot('suitcase', 'absolute -right-32 bottom-6 h-16 w-auto pl-bob pl-bob-2').'</div>';
    echo '<div class="flex flex-col items-center mb-6">';
    echo auth_brand_head().'</div>';
    if ($restrictedIp !== '') { echo staff_ip_restricted_html($restrictedIp, $block ?? null); echo '</div></div>'; layout_foot(); return; }
    echo '<div class="bg-white rounded-2xl shadow-xl border border-slate-100 p-6">';
    if (isset($_GET['reset'])) echo '<div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm px-3 py-2" data-testid="reset-success-banner">Your admin username &amp; password were updated. Sign in with your new details.</div>';
    if ($err) echo '<div class="mb-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-sm px-3 py-2">'.h($err).'</div>';
    echo '<form method="post" action="/admin/login" class="space-y-4">'.csrf_field();
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">USERNAME</label>
        <input name="username" value="" placeholder="Enter username" autocomplete="username" data-testid="login-username" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PASSWORD</label>
        <input type="password" name="password" placeholder="Enter password" autocomplete="current-password" data-testid="login-password" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none"></div>';
    echo '<button type="submit" data-testid="login-submit" class="w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold py-2.5 hover:opacity-95 shadow-lg shadow-indigo-200">Sign in</button>';
    echo '</form>';
    echo '<div class="mt-4 text-center text-xs">';
    echo '<a href="/admin/forgot" data-testid="forgot-link" class="font-semibold text-brand-600 hover:text-brand-700">Forgot username or password?</a>';
    echo '</div>';
    echo '</div></div></div>';
    layout_foot();
}

/* ---------------- Password reset (admin) ---------------- */
function send_password_changed_email(string $how): void {
    $recovery = admin_recovery_target();
    if ($recovery === '') return;
    $when = gmdate('Y-m-d H:i:s') . ' UTC';
    $ip = h(client_ip());
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;padding:28px 30px;color:#0f172a;line-height:1.6">'
        . brand_email_head() . '<h2 style="font-size:22px;font-weight:800;margin:0 0 14px">Your admin password was changed</h2>'
        . '<p style="margin:0 0 10px;color:#334155">The password for your ' . brand_name() . ' admin account was just changed '.h($how).'.</p>'
        . '<ul style="margin:0 0 16px;padding-left:20px;color:#334155"><li style="margin:4px 0">When: <b>'.$when.'</b></li><li style="margin:4px 0">From IP: <b>'.$ip.'</b></li></ul>'
        . '<p style="margin:0;color:#b91c1c;font-size:14px"><b>If this wasn&rsquo;t you</b>, use the "Forgot password?" link on the login page immediately to reset it and lock the intruder out.</p>'
        . '</div>';
    try { mailer_send($recovery, 'Admin', 'Your ' . brand_name() . ' admin password was changed', $html); }
    catch (\Throwable $e) { error_log('[farepay] password-changed email failed: '.$e->getMessage()); }
}

function mask_email(string $email): string {
    $at = strpos($email, '@');
    if ($at === false || $at < 1) return $email;
    $user = substr($email, 0, $at); $domain = substr($email, $at);
    $keep = min(2, strlen($user));
    return substr($user, 0, $keep).str_repeat('*', max(3, strlen($user) - $keep)).$domain;
}

/* Login / recovery header: big plane, then the brand wordmark beside ADMIN CONTROL PANEL. */
function auth_brand_head(): string {
    return pl_mascot('plane', 'h-20 w-auto pl-bob', 'login-mascot')
        . '<div class="mt-3 flex flex-col sm:flex-row items-center gap-2 sm:gap-4 whitespace-nowrap">' . brand_wordmark_html('pl-wm-lg', false, 'login-wordmark')
        . '<span class="hidden sm:block h-11 w-0.5 rounded-full bg-slate-300" aria-hidden="true"></span><div class="text-center sm:text-left"><h1 class="text-base sm:text-lg tracking-[0.2em] font-extrabold text-slate-700">ADMIN CONTROL PANEL</h1>'
        . '<p class="text-sm text-slate-400" data-testid="login-brand">Payment Gateway Manager</p></div></div>';
}

function auth_card_head(string $title): void {
    layout_head($title);
    echo '<div class="min-h-full grid place-items-center px-4 py-16"><div class="w-full max-w-sm">';
    echo '<div class="flex flex-col items-center mb-6">';
    echo auth_brand_head().'</div>';
    echo '<div class="bg-white rounded-2xl shadow-xl border border-slate-100 p-6">';
}
function auth_card_foot(): void { echo '</div></div></div>'; layout_foot(); }

/* Recovery links and password notices go to the Gmail configured under SMTP / Mail Server. */
function admin_recovery_target(): string {
    return admin_copy_email();
}

function admin_forgot(string $method): void {
    if ($method === 'POST') {
        csrf_check();
        $recovery = admin_recovery_target();
        $admin = db()->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetch();
        if ($admin && filter_var($recovery, FILTER_VALIDATE_EMAIL)) {
            $now = time();
            $raw = bin2hex(random_bytes(32));
            $hash = hash('sha256', $raw);
            $db = db();
            $db->beginTransaction();
            try {
                $db->prepare('UPDATE password_resets SET used_at=? WHERE admin_id=? AND used_at IS NULL')->execute([$now, (int)$admin['id']]);
                $db->prepare('INSERT INTO password_resets (admin_id, token_hash, expires_at, used_at, created_at) VALUES (?,?,?,NULL,?)')->execute([(int)$admin['id'], $hash, $now + 3600, $now]);
                $db->commit();
                $url = base_url().'/admin/reset?token='.rawurlencode($raw);
                $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;padding:28px 30px;color:#0f172a;line-height:1.6">'
                    . brand_email_head() . '<h2 style="font-size:22px;font-weight:800;margin:0 0 14px">Recover your admin account</h2>'
                    . '<p style="margin:0 0 14px;color:#334155">A recovery was requested for your ' . brand_name() . ' admin login. Click the button below to set a <b>new username and a new password</b>. Sign in with the new details afterwards.</p>'
                    . '<p style="margin:0 0 18px"><a href="'.h($url).'" style="display:inline-block;background:#0ea5e9;color:#fff;font-weight:700;text-decoration:none;padding:11px 22px;border-radius:10px;border:2px solid #0f172a">Reset username &amp; password</a></p>'
                    . '<p style="margin:0 0 6px;color:#64748b;font-size:13px">Or paste this link into your browser:</p>'
                    . '<p style="margin:0 0 16px;word-break:break-all"><a href="'.h($url).'" style="color:#2563eb;text-decoration:underline">'.h($url).'</a></p>'
                    . '<p style="margin:0;color:#94a3b8;font-size:13px">This link expires in 60 minutes and can be used once. If you did not request this, you can safely ignore this email &mdash; nothing will change.</p>'
                    . '</div>';
                mailer_send($recovery, 'Admin', 'Recover your ' . brand_name() . ' admin account', $html);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('[farepay] admin recovery request failed: '.$e->getMessage());
            }
        }
        redirect('/admin/forgot?sent=1');
    }

    $recovery = admin_recovery_target();
    auth_card_head('Recover Admin Access');
    if (isset($_GET['sent'])) {
        echo '<div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm px-3 py-2" data-testid="forgot-sent-banner">A recovery link has been sent to your registered email address. Open it to set a new username and password (the link expires in 60 minutes).</div>';
        echo '<a href="/admin/login" class="block text-center text-sm font-semibold text-brand-600 hover:text-brand-700">&larr; Back to sign in</a>';
        auth_card_foot(); return;
    }
    $kind = ($_GET['kind'] ?? '') === 'username' ? 'username' : 'password';
    echo '<h2 class="font-bold text-slate-800 mb-1">Forgot username or password?</h2>';
    echo '<p class="text-sm text-slate-500 mb-4">We&rsquo;ll email a secure recovery link to your registered address'.($recovery!==''?' <b class="text-slate-700">'.h(mask_email($recovery)).'</b>':'').'. Open it to set a <b>new username and password</b>, then sign in.</p>';
    if ($recovery === '') echo '<div class="mb-4 rounded-lg bg-amber-50 border border-amber-200 text-amber-700 text-xs px-3 py-2">No sender email is configured yet. Set up SMTP under "SMTP / Mail Server" first so the recovery link can be delivered.</div>';
    echo '<form method="post" action="/admin/forgot" class="space-y-4" data-testid="forgot-form">'.csrf_field();
    echo '<button data-testid="forgot-submit" class="w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold py-2.5 hover:opacity-95 shadow-lg shadow-indigo-200">Email me a recovery link</button>';
    echo '</form>';
    echo '<p class="text-center text-xs text-slate-400 mt-4"><a href="/admin/login" class="font-semibold text-brand-600 hover:text-brand-700">Back to sign in</a></p>';
    auth_card_foot();
}

function admin_reset(string $method): void {
    if ($method === 'POST') {
        csrf_check();
        $raw = (string)($_POST['token'] ?? '');
        $pw = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        $username = trim((string)($_POST['username'] ?? ''));
        $backReset = '/admin/reset?token='.rawurlencode($raw);
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) { flash_set('error','This recovery link is invalid or has expired.'); redirect('/admin/forgot'); }
        if (!preg_match('/^[A-Za-z0-9_.\-]{3,190}$/', $username)) { flash_set('error','Username must be 3-190 characters (letters, numbers, . _ -).'); redirect($backReset); }
        if (strlen($pw) < 6) { flash_set('error','Password must be at least 6 characters.'); redirect($backReset); }
        if ($pw !== $confirm) { flash_set('error','Passwords do not match.'); redirect($backReset); }
        $hash = hash('sha256', $raw);
        $now = time();
        $db = db();
        // Resolve the token first so we know which admin this is (for uniqueness check).
        $tk = $db->prepare('SELECT id, admin_id, token_hash FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at > ?');
        $tk->execute([$hash, $now]);
        $trow = $tk->fetch();
        if (!$trow || !hash_equals((string)$trow['token_hash'], $hash)) { flash_set('error','This recovery link is invalid, expired, or already used. Please request a new one.'); redirect('/admin/forgot'); }
        // Username must stay unique across admins (other rows) and staff logins.
        $dup = $db->prepare('SELECT 1 FROM admins WHERE LOWER(username)=LOWER(?) AND id<>? UNION SELECT 1 FROM staff_users WHERE LOWER(username)=LOWER(?)');
        $dup->execute([$username, (int)$trow['admin_id'], $username]);
        if ($dup->fetchColumn()) { flash_set('error','That username is already taken. Please choose another.'); redirect($backReset); }
        $db->beginTransaction();
        try {
            // Re-check + claim the token inside the transaction (single-use, race-safe).
            $mark = $db->prepare('UPDATE password_resets SET used_at=? WHERE id=? AND used_at IS NULL AND expires_at > ?');
            $mark->execute([$now, (int)$trow['id'], $now]);
            if ($mark->rowCount() !== 1) { throw new \RuntimeException('token already used'); }
            $db->prepare('UPDATE admins SET username=?, password_hash=? WHERE id=?')
               ->execute([$username, password_hash($pw, PASSWORD_DEFAULT), (int)$trow['admin_id']]);
            $db->prepare('UPDATE password_resets SET used_at=? WHERE admin_id=? AND used_at IS NULL')->execute([$now, (int)$trow['admin_id']]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error','This recovery link is invalid, expired, or already used. Please request a new one.');
            redirect('/admin/forgot');
        }
        send_password_changed_email('via an emailed recovery link');
        redirect('/admin/login?reset=1');
    }

    // GET - validate token then show the new username + password form
    $raw = (string)($_GET['token'] ?? '');
    $curUser = '';
    $valid = false;
    if (preg_match('/^[a-f0-9]{64}$/', $raw)) {
        $st = db()->prepare('SELECT admin_id FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at > ?');
        $st->execute([hash('sha256', $raw), time()]);
        $tr = $st->fetch();
        if ($tr) { $valid = true; $au = db()->prepare('SELECT username FROM admins WHERE id=?'); $au->execute([(int)$tr['admin_id']]); $curUser = (string)($au->fetchColumn() ?: ''); }
    }
    header('Referrer-Policy: no-referrer');
    auth_card_head('Set New Username & Password');
    render_flashes();
    if (!$valid) {
        echo '<div class="rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-sm px-3 py-2 mb-4" data-testid="reset-invalid">This recovery link is invalid or has expired.</div>';
        echo '<a href="/admin/forgot" class="block text-center text-sm font-semibold text-brand-600 hover:text-brand-700" data-testid="reset-request-new">Request a new recovery link</a>';
        auth_card_foot(); return;
    }
    echo '<h2 class="font-bold text-slate-800 mb-1">Set a new username &amp; password</h2>';
    echo '<p class="text-sm text-slate-500 mb-4">Choose a new admin username and password, then sign in with the new details.</p>';
    echo '<form method="post" action="/admin/reset" class="space-y-4" data-testid="reset-form">'.csrf_field();
    echo '<input type="hidden" name="token" value="'.h($raw).'">';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">NEW USERNAME</label>
        <input name="username" value="'.h($curUser).'" required minlength="3" maxlength="190" autocomplete="username" placeholder="Choose a username" data-testid="reset-username" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">NEW PASSWORD</label>
        <input type="password" name="password" required minlength="6" autocomplete="new-password" placeholder="Min 6 characters" data-testid="reset-password" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">CONFIRM PASSWORD</label>
        <input type="password" name="password_confirm" required minlength="6" autocomplete="new-password" placeholder="Re-enter password" data-testid="reset-password-confirm" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<button data-testid="reset-submit" class="w-full rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold py-2.5 hover:opacity-95 shadow-lg shadow-indigo-200">Update username &amp; password</button>';
    echo '</form>';
    auth_card_foot();
}

/* ---------------- Companies grid (screenshot 3) ---------------- */
function admin_companies_grid(): void {
    $prefixes = all_prefixes();
    $fName = trim((string)($_GET['name'] ?? ''));
    $fPrefix = (string)($_GET['prefix'] ?? '');
    $fFrom = trim((string)($_GET['from'] ?? ''));
    $fTo = trim((string)($_GET['to'] ?? ''));
    $fLast4 = substr(preg_replace('/\D+/', '', (string)($_GET['last4'] ?? '')), -4);
    $where = []; $params = [];
    $viewParam = (string)($_GET['view'] ?? 'dashboard');
    $view = in_array($viewParam, ['hidden', 'dashboard', 'active'], true) ? $viewParam : 'dashboard';
    $where[] = 'enabled = ?'; $params[] = ($view === 'hidden') ? 0 : 1;
    if ($fName !== '')   { $where[] = 'name = ?'; $params[] = $fName; }
    if ($fFrom !== '')   { $where[] = 'date(created_at) >= date(?)'; $params[] = $fFrom; }
    if ($fTo !== '')     { $where[] = 'date(created_at) <= date(?)'; $params[] = $fTo; }
    if ($fPrefix !== '' && $fPrefix !== 'all') { $where[] = '(id IN (SELECT company_id FROM customer_prefixes WHERE prefix_id = ?) OR id IN (SELECT company_id FROM orders WHERE prefix_id = ?))'; $params[] = (int)$fPrefix; $params[] = (int)$fPrefix; }
    $coCntStmt = db()->prepare('SELECT COUNT(*) FROM companies'.($where ? ' WHERE '.implode(' AND ', $where) : ''));
    $coCntStmt->execute($params);
    $coTotal = (int)$coCntStmt->fetchColumn();
    [$coPer, $coPage, $coAllowed] = pager_params(10);
    $coOff = ($coPage - 1) * $coPer;
    $sql = 'SELECT * FROM companies'.($where ? ' WHERE '.implode(' AND ', $where) : '').' ORDER BY created_at DESC LIMIT '.$coPer.' OFFSET '.$coOff;
    $stmt = db()->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $allCompanies = db()->query('SELECT name FROM companies ORDER BY name')->fetchAll();
    $hasFilter = ($fName !== '' || $fPrefix !== '' || $fFrom !== '' || $fTo !== '');
    $dashQs = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
    $dashExport = '/admin/export'.($dashQs ? '?'.$dashQs : '');
    $isDash = ($view === 'dashboard');
    layout_head($isDash ? 'Dashboard' : 'Companies');
    admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    echo '<div class="flex items-center justify-between gap-3 flex-wrap mb-6">';
    if ($isDash) {
        echo '<div><h1 class="text-2xl font-extrabold text-slate-800" data-testid="page-heading">Dashboard</h1>';
        echo '<p class="text-sm text-slate-500">Revenue &amp; performance across all companies</p></div>';
        echo '<div class="order-last w-full sm:order-none sm:w-auto" data-testid="ais-bar">' . ais_bar_html(null) . '</div>';
    } else {
        echo '<div><h1 class="text-2xl font-extrabold text-slate-800" data-testid="page-heading">'.($view==='hidden'?'Hidden Companies':'Active Companies').'</h1>';
        echo '<p class="text-sm text-slate-500">'.$coTotal.($hasFilter?' matching':'').' compan'.($coTotal===1?'y':'ies').'</p></div>';
    }
    echo '<div class="flex items-center gap-2">';
    echo '<a href="'.h($dashExport).'" data-testid="dashboard-export-btn" class="text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-full px-4 py-2.5 shadow-sm">&#8681; Download CSV</a>';
    echo '<button onclick="document.getElementById(\'newModal\').classList.remove(\'hidden\')" title="Add company" data-testid="add-company-btn"
        class="h-11 w-11 rounded-full bg-gradient-to-br from-brand-500 to-indigo-700 text-white text-2xl leading-none grid place-items-center shadow-lg shadow-indigo-200 hover:scale-105 transition">+</button>';
    echo '</div>';
    echo '</div>';


    if ($isDash) {
        admin_dashboard_section();
        echo '</main>';
        admin_new_company_modal();
        return;
    }

    // Filter bar
    echo '<form method="get" action="/admin" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-3 mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2 items-end" data-testid="companies-filter-form">';
    echo '<input type="hidden" name="view" value="'.h($view).'">';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Company name</label><select name="name" data-testid="co-filter-name" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500"><option value="">All companies</option>';
    foreach ($allCompanies as $c) echo '<option value="'.h($c['name']).'"'.($fName===$c['name']?' selected':'').'>'.h($c['name']).'</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">From (added)</label><input type="date" name="from" value="'.h($fFrom).'" data-testid="co-filter-from" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">To (added)</label><input type="date" name="to" value="'.h($fTo).'" data-testid="co-filter-to" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Prefix</label><select name="prefix" data-testid="co-filter-prefix" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500"><option value="">All</option>';
    foreach ($prefixes as $p) echo '<option value="'.(int)$p['id'].'"'.($fPrefix===(string)$p['id']?' selected':'').'>'.h($p['code']).'</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Card last 4</label><input type="text" name="last4" value="'.h($fLast4).'" maxlength="4" inputmode="numeric" placeholder="1234" data-testid="co-filter-last4" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div class="flex gap-2"><button data-testid="co-filter-apply" class="flex-1 rounded-lg bg-brand-500 text-white text-xs font-bold px-3 py-2 hover:bg-brand-600">Apply</button><a href="/admin" class="rounded-lg border border-slate-200 text-slate-500 text-xs font-semibold px-3 py-2 hover:bg-slate-100">Clear</a></div>';
    echo '</form>';

    // ---- Card last-4 lookup (cross-company) ----
    if ($fLast4 !== '') {
        $cs = db()->prepare('SELECT o.*, c.name company_name FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.card_last4=? AND '.sql_visible_orders('o').' ORDER BY o.created_at DESC');
        $cs->execute([$fLast4]);
        $cardRows = $cs->fetchAll();
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mb-6" data-testid="card-search-results">';
        echo '<div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">';
        echo '<div><h3 class="font-bold text-slate-800">Transactions charged to card &bull;&bull;&bull;&bull; '.h($fLast4).'</h3><p class="text-xs text-slate-400">'.count($cardRows).' matching transaction(s) across all companies</p></div>';
        echo '<a href="/admin" class="text-xs font-semibold text-slate-500 bg-slate-100 hover:bg-slate-200 rounded-lg px-3 py-2">Clear card search</a>';
        echo '</div>';
        if (!$cardRows) {
            echo '<p class="px-5 py-10 text-center text-slate-400 text-sm" data-testid="card-search-empty">No transactions found for a card ending in '.h($fLast4).'.</p>';
        } else {
            echo '<div class="overflow-x-auto"><table class="w-full text-sm pl-cards"><thead class="text-xs text-slate-400 uppercase bg-slate-50"><tr>';
            echo '<th class="text-left px-5 py-2.5">Date</th><th class="text-left px-3">Company</th><th class="text-left px-3">Customer</th><th class="text-right px-3">Amount</th><th class="text-left px-3">Status</th><th class="text-left px-3">Source</th><th class="text-left px-3">Card</th><th class="px-5"></th>';
            echo '</tr></thead><tbody>';
            foreach ($cardRows as $o) {
                $ocid = (int)$o['company_id'];
                echo '<tr class="border-t border-slate-50 hover:bg-slate-50/60">';
                echo '<td class="px-5 py-3 text-slate-500 whitespace-nowrap">'.h(date('M j, Y', strtotime($o['created_at']))).'<div class="text-[11px] text-slate-400">'.h(date('H:i', strtotime($o['created_at']))).'</div></td>';
                echo '<td class="px-3"><span class="font-semibold text-slate-700">'.h($o['company_name'] ?? '').'</span></td>';
                echo '<td class="px-3 pl-full"><div class="font-semibold text-slate-800">'.h($o['customer_name']?:'Customer').'</div><div class="text-xs text-slate-400">'.h($o['customer_email']?:'-').'</div></td>';
                echo '<td class="px-3 text-right whitespace-nowrap pl-amt">'.amount_cell_html($o).'</td>';
                echo '<td class="px-3"><span class="inline-flex flex-col items-start gap-1"><span class="text-xs font-semibold px-2 py-0.5 rounded-full '.status_badge_class((string)$o['status']).'">'.h(ucfirst((string)$o['status'])).'</span>'.order_status_chips($o).'</span></td>';
                echo '<td class="px-3">'.gateway_badge((string)$o['gateway'], $o).'</td>';
                echo '<td class="px-3 whitespace-nowrap">'.card_display($o).'</td>';
                echo '<td class="px-5 text-right whitespace-nowrap"><a href="/admin/company/'.$ocid.'/txn/'.h($o['uid']).'" class="text-xs font-semibold text-brand-600 hover:underline">Details</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }

    if (!$rows) {
        if ($view === 'hidden') {
            echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-14 text-center"><div class="text-slate-400 text-5xl mb-3">&#128065;</div><p class="text-slate-600 font-semibold">'.($hasFilter?'No hidden companies match these filters':'No hidden companies').'</p><p class="text-slate-400 text-sm">Disabled companies will appear here. <a href="/admin" class="underline">Back to active</a></p></div>';
        } else {
            echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-14 text-center">
                <div class="text-slate-400 text-5xl mb-3">&#128188;</div>
                <p class="text-slate-600 font-semibold">'.($hasFilter?'No companies match these filters':'No companies yet').'</p>
                <p class="text-slate-400 text-sm mb-4">'.($hasFilter?'<a href="/admin" class="underline">Clear filters</a> to see all.':'Click the + button to add your first company.').'</p>'
                .($hasFilter?'':'<button onclick="document.getElementById(\'newModal\').classList.remove(\'hidden\')" class="rounded-xl bg-brand-500 text-white px-5 py-2.5 font-semibold hover:bg-brand-600">Add Company</button>').'
            </div>';
        }
    } else {
        // Companies one per row, in order.
        echo '<div class="space-y-3" data-testid="companies-list">';
        $pos = 0;
        foreach ($rows as $c) {
            $pos++;
            $cid = (int)$c['id'];
            $url = base_url() . '/' . $c['slug'];
            $linkCount = (int)db()->query("SELECT COUNT(*) FROM payment_links WHERE company_id=".$cid." AND COALESCE(link_kind,'general')<>'sent'")->fetchColumn();
            $paidRow = db()->query("SELECT SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) n, SUM(CASE WHEN status='disputed' THEN 1 ELSE 0 END) cb, ".sql_net()." amt FROM orders WHERE company_id=".$cid)->fetch();
            $cardOn = card_active($cid); $ppOn = paypal_active($cid);
            $mode = company_mode($cid);
            $isHidden = ((int)($c['enabled'] ?? 1) === 0);
            $hold = (float)($c['hold_amount'] ?? 0);
            $holdPlat = trim((string)($c['hold_platform'] ?? ''));
            $logo = trim((string)($c['logo'] ?? ''));
            echo '<div class="'.ppst_tone(ppst_state($cid)).' rounded-2xl border shadow-sm card-hover overflow-hidden'.($isHidden?' opacity-70':'').'" data-testid="company-row-'.$cid.'" data-ppst="'.h(ppst_state($cid) ?: 'normal').'">';
            echo '<div class="p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center gap-3 sm:gap-4">';
            echo '<div class="flex items-center gap-3 sm:gap-4 min-w-0 w-full sm:flex-1">';
            echo '<span class="text-xs font-bold text-slate-300 w-5 text-center shrink-0">'.$pos.'</span>';
            if ($logo !== '' && str_starts_with($logo, 'data:image')) {
                echo '<img src="'.h($logo).'" alt="" class="h-12 w-12 rounded-xl object-contain bg-white border border-slate-100 shrink-0">';
            } else {
                echo '<span class="h-12 w-12 rounded-xl bg-brand-50 text-brand-600 grid place-items-center font-extrabold text-lg shrink-0">'.h(strtoupper(substr($c['name'],0,1))).'</span>';
            }
            echo '<div class="min-w-0 flex-1">';
            echo '<div class="flex items-center gap-2 flex-wrap"><h3 class="font-bold text-slate-800 leading-tight text-base">'.h($c['name']).'</h3>';
            echo '<span class="text-xs px-2 py-0.5 rounded-full '.($mode==='live'?'bg-emerald-100 text-emerald-700':'bg-amber-100 text-amber-700').' font-semibold uppercase">'.$mode.'</span>';
            if ($isHidden) echo '<span class="text-xs px-2 py-0.5 rounded-full bg-slate-200 text-slate-600 font-semibold uppercase">Hidden</span>';
            if (($ppdNew = ppd_new_count($cid)) > 0) echo '<a href="/admin/company/'.$cid.'/direct" data-testid="company-direct-bell-'.$cid.'" title="New customers who paid directly in PayPal" class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded-full bg-rose-600 text-white font-bold hover:bg-rose-700">'.PPD_BELL_SVG.$ppdNew.' new PayPal direct</a>';
            echo '</div>';
            echo '<div class="mt-1 flex items-center gap-2 flex-wrap text-xs text-slate-400">';
            echo '<a href="'.h($url).'" target="_blank" rel="noopener" class="hover:text-brand-600 break-words max-w-[260px]">'.h(preg_replace('~^https?://~','',$url)).'</a>';
            echo '<span class="text-slate-300">&bull;</span><span>'.$linkCount.' link'.($linkCount===1?'':'s').'</span>';
            echo '<span class="text-slate-300">&bull;</span><span>'.(int)$paidRow['n'].' paid</span>';
            echo '<span class="text-slate-300">&bull;</span><span class="font-semibold text-slate-600">'.h(money((float)$paidRow['amt'])).'</span>';
            if ((int)$paidRow['cb'] > 0) echo '<a href="/admin/company/'.$cid.'/chargebacks" class="inline-flex items-center gap-1 rounded-full bg-rose-50 border border-rose-200 text-rose-600 font-bold px-2 py-0.5" data-testid="company-cb-badge-'.$cid.'" title="View chargebacks">&#9888; '.(int)$paidRow['cb'].' chargeback'.((int)$paidRow['cb']===1?'':'s').'</a>';
            echo '</div>';
            echo '<div class="mt-2 flex items-center gap-2 flex-wrap text-xs">'.gw_pill('Card', $cardOn).gw_pill('PayPal', $ppOn);
            if ($hold > 0) echo '<span class="inline-flex items-center gap-1 rounded-full bg-rose-50 border border-rose-100 text-rose-600 font-semibold px-2 py-0.5" data-testid="hold-info-'.$cid.'">Hold '.h(money($hold)).($holdPlat!==''?' &middot; '.h($holdPlat):'').'</span>';
            echo '</div>';
            echo '</div>';
            echo '</div>';
            echo '<div class="flex items-center gap-1.5 flex-wrap w-full sm:w-auto sm:shrink-0 justify-end">';
            echo '<a href="/admin/company/'.$cid.'" data-testid="company-overview-'.$cid.'" class="inline-flex items-center h-9 px-4 rounded-lg bg-brand-500 text-white text-xs font-bold shadow-sm hover:bg-brand-600">Overview &rarr;</a>';
            // Enable / Disable toggle
            $newState = $isHidden ? 1 : 0;
            echo '<form method="post" action="/admin/company/'.$cid.'/setactive" class="inline">'.csrf_field();
            echo '<input type="hidden" name="enabled" value="'.$newState.'"><input type="hidden" name="back" value="'.h($_SERVER['REQUEST_URI'] ?? '/admin').'">';
            if ($isHidden) {
                echo '<button data-testid="enable-company-'.$cid.'" class="flex items-center justify-center h-9 px-3 rounded-lg bg-emerald-50 text-emerald-600 border border-emerald-200 text-xs font-bold shadow-sm hover:bg-emerald-600 hover:text-white hover:border-emerald-600 transition-all" title="Enable company">Enable</button>';
            } else {
                echo '<button data-testid="disable-company-'.$cid.'" class="flex items-center justify-center h-9 w-9 rounded-lg bg-amber-50 text-amber-600 border border-amber-200 shadow-sm hover:bg-amber-500 hover:text-white hover:border-amber-500 transition-all" title="Disable / hide company"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg></button>';
            }
            echo '</form>';
            echo '<form method="post" action="/admin/company/'.$cid.'/delete" onsubmit="return confirm(\'Delete '.h(addslashes($c['name'])).'? This permanently deletes its links, settings, gateway accounts, ALL payment records, documents/PDFs and queued emails. This cannot be undone.\')">'.csrf_field();
            echo '<button data-testid="delete-company-'.$cid.'" class="flex items-center justify-center h-9 w-9 rounded-lg bg-rose-50 text-rose-500 border border-rose-200 shadow-sm hover:bg-rose-500 hover:text-white hover:border-rose-500 hover:shadow-md transition-all" title="Delete company"><svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg></button></form>';
            echo '</div>';
            echo '</div>';
            echo '</div>';
        }
        echo '</div>';
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mt-3">'.pager_bar($coTotal, $coPage, $coPer, $coAllowed, '/admin', $_GET, 'companies-pager').'</div>';
    }

    // When a specific prefix is selected, list every customer/transaction tagged with it across all companies.
    if ($fPrefix !== '' && $fPrefix !== 'all') {
        $pcode = ''; foreach ($prefixes as $p) { if ((string)$p['id'] === $fPrefix) $pcode = $p['code']; }
        $ps = db()->prepare('SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id, c.name AS company_name
            FROM orders o
            LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email
            JOIN companies c ON c.id=o.company_id
            WHERE CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) = ? AND '.sql_visible_orders('o').' ORDER BY o.created_at DESC');
        $ps->execute([(int)$fPrefix]);
        $prows = $ps->fetchAll();
        echo '<div class="mt-8 bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="prefix-customers-table">';
        echo '<div class="px-5 py-4 border-b border-slate-100"><h3 class="font-bold text-slate-800">Customers tagged <span class="inline-block rounded-md bg-brand-50 text-brand-700 font-extrabold px-2 py-0.5">'.h($pcode).'</span></h3><p class="text-xs text-slate-400">'.count($prows).' transaction(s) across all companies with this prefix</p></div>';
        render_txn_table($prows, $prefixes, true, $_SERVER['REQUEST_URI'] ?? '/admin');
        echo '</div>';
    }
    echo '</main>';
    admin_new_company_modal();
}

function admin_new_company_modal(): void {
    // Add-company modal
    echo '<div id="newModal" class="hidden fixed inset-0 z-50 bg-slate-900/50 grid place-items-center px-4 py-6 overflow-y-auto">';
    echo '<div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl p-6 max-h-[88vh] overflow-y-auto my-auto">';
    echo '<div class="flex items-center justify-between mb-4"><h3 class="text-lg font-bold text-slate-800">Add Company</h3>';
    echo '<button onclick="document.getElementById(\'newModal\').classList.add(\'hidden\')" class="text-slate-400 hover:text-slate-600 text-xl">&times;</button></div>';
    echo '<form method="post" action="/admin/company/new" class="space-y-4">'.csrf_field();
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">COMPANY NAME</label>
        <input name="name" id="newCoName" required placeholder="e.g. Coding Folio" oninput="document.getElementById(\'slugPrev\').textContent=this.value.toLowerCase().replace(/[^a-z0-9]+/g,\'-\').replace(/^-|-$/g,\'\')||\'company\'"
        class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">COMPANY EMAIL <span class="text-slate-400 normal-case">(receives receipts, invoices & feedback)</span></label>
        <input name="email" type="email" required placeholder="billing@company.com" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div class="grid grid-cols-2 gap-3">';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PHONE</label>
        <input name="phone" placeholder="(888) 000-0000" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">ADDRESS</label>
        <input name="address" placeholder="123 Main St, City, ST" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '</div>';
    echo '<div class="grid grid-cols-2 gap-3">';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">HOLD AMOUNT <span class="text-slate-400 normal-case">(optional)</span></label>
        <input name="hold_amount" type="number" step="0.01" min="0" placeholder="0.00" data-testid="new-hold-amount" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">HOLD PLATFORM</label>
        <input name="hold_platform" list="holdPlatforms" placeholder="e.g. PayPal" data-testid="new-hold-platform" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none">
        <datalist id="holdPlatforms"><option value="PayPal"><option value="Stripe"><option value="Authorize.net"><option value="NMI"></datalist></div>';
    echo '</div>';
    echo niche_picker_html('new', 'digital');
    echo '<div data-niche-services="new">' . services_ai_widget('new', 'services', true, 20) . '</div>';
    echo '<div data-niche-services="new"><label class="block text-xs font-semibold text-slate-500 mb-1">SERVICES / DESCRIPTION <span class="text-slate-400 normal-case">(one per line - invoices pick random items from this list)</span></label>
        <textarea name="services" rows="5" placeholder="Custom UI Design&#10;React Web Development&#10;Logo Design&#10;SEO Optimization&#10;Landing Page Design&#10;..." class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></textarea></div>';
    echo logo_picker_widget('new', '', 'newCoName');
    echo design_picker_widget('new', 0);
    echo '<div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3">';
    echo '<div><span class="text-sm font-bold text-slate-700">Company Mailbox</span><p class="text-xs text-slate-400 normal-case mt-0.5">Optional. Enter the same <b>webmail URL</b>, <b>email address</b> and <b>password</b> you use to log in to your webmail (Spacemail, Namecheap, Hostinger, cPanel, Gmail, Outlook...). We find the mail server automatically. Saved only if the login is correct.</p></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">WEBMAIL / SERVER URL</label>
        <input name="imap_host" list="imapHosts" placeholder="e.g. spacemail.com" data-testid="new-imap-host" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none">
        <datalist id="imapHosts"><option value="spacemail.com"><option value="privateemail.com"><option value="hostinger.com"><option value="gmail.com"><option value="outlook.com"><option value="mail.yourdomain.com"></datalist></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">EMAIL ADDRESS (MAILBOX)</label>
        <input name="imap_user" type="email" placeholder="mailbox@yourdomain.com" data-testid="new-imap-user" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PASSWORD</label>
        <input name="imap_pass" type="password" autocomplete="new-password" placeholder="your mailbox password" data-testid="new-imap-pass" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '</div>';
    echo '<div class="text-xs text-slate-500">Payment URL: <span class="font-mono text-brand-600">'.h(base_url()).'/<span id="slugPrev">company</span></span></div>';
    echo '<div class="flex gap-2 justify-end pt-2">';
    echo '<button type="button" onclick="document.getElementById(\'newModal\').classList.add(\'hidden\')" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-semibold">Cancel</button>';
    echo '<button type="submit" data-testid="new-company-submit" class="px-5 py-2 rounded-xl bg-brand-500 text-white font-semibold hover:bg-brand-600">Create</button>';
    echo '</div></form></div></div>';
    echo '<script>document.addEventListener("keydown",function(e){if(e.key==="Escape"){var m=document.getElementById("newModal");if(m)m.classList.add("hidden");}});</script>';
    echo services_ai_js();
    echo niche_picker_js();
    echo logo_picker_js();
    echo design_picker_js();
    layout_foot();
}

function gw_pill(string $label, bool $on): string {
    if ($on) return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-semibold">'.h($label).' &#10003;</span>';
    return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-slate-100 text-slate-400 font-semibold">'.h($label).'</span>';
}

/* Dashboard tab on /admin: KPI cards, charts and a per-company revenue table. */
function admin_dashboard_section(): void {
    fx_backfill();
    $mNow = date('Y-m');
    $SALE = sql_sale(); $CB = sql_cb(); $RF = sql_refund(); $SM = sql_sale_month(); $CM = sql_cb_month(); $RM = sql_refund_month();
    // Net revenue = captured sales minus chargebacks (hit the month they were OPENED) minus refunds (hit the month they were ISSUED)
    $t = db()->query("SELECT ".sql_sale_sum('', $mNow)." m_sales, ".sql_cb_sum('', $mNow)." m_cb, ".sql_refund_sum('', $mNow)." m_rf,
            ".sql_sale_sum()." a_sales, ".sql_cb_sum()." a_cb, ".sql_refund_sum()." a_rf,
            SUM(CASE WHEN $SALE THEN 1 ELSE 0 END) sales_n FROM orders")->fetch();
    $monthSales = (float)$t['m_sales']; $monthCb = (float)$t['m_cb']; $monthRf = (float)$t['m_rf'];
    $monthRev   = $monthSales - $monthCb - $monthRf;
    $allSales   = (float)$t['a_sales']; $allCb = (float)$t['a_cb']; $allRf = (float)$t['a_rf'];
    $allRev     = $allSales - $allCb - $allRf;
    $txnCount = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status='paid'")->fetchColumn();
    $monthTxn = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status='paid' AND $SM='$mNow'")->fetchColumn();
    $failed   = (int)db()->query("SELECT COUNT(*) FROM orders o WHERE o.status='failed' AND ".sql_visible_orders('o'))->fetchColumn(); // declines that were later paid are folded
    $pending  = (int)db()->query("SELECT COUNT(*) FROM orders o WHERE o.status='pending' AND ".sql_visible_orders('o'))->fetchColumn(); // abandoned checkouts that were later paid are folded too
    $today = gmdate('Y-m-d');
    $todayRev = (float)db()->query("SELECT COALESCE(SUM(".sql_amt()."),0) FROM orders WHERE $SALE AND substr(created_at,1,10)='$today'")->fetchColumn()
              - (float)db()->query("SELECT COALESCE(SUM(".sql_cb_amt()."),0) FROM orders WHERE $CB AND ".sql_cb_day()."='$today'")->fetchColumn()
              - (float)db()->query("SELECT COALESCE(SUM(".sql_refund_amt()."),0) FROM orders WHERE $RF AND ".sql_refund_day()."='$today'")->fetchColumn();
    $cbCount  = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status='disputed'")->fetchColumn();
    $cbSum    = (float)db()->query("SELECT COALESCE(SUM(".sql_amt()."),0) FROM orders WHERE status='disputed'")->fetchColumn();
    $activeCos = (int)db()->query('SELECT COUNT(*) FROM companies WHERE enabled=1')->fetchColumn();
    $successCount = (int)$t['sales_n']; // captured sales (paid + later disputed / refunded)
    $avg = $successCount > 0 ? $allSales / $successCount : 0.0;
    $approval = ($successCount + $failed) > 0 ? round($successCount / ($successCount + $failed) * 100) : 0;

    $bySrc = db()->query("SELECT gateway, ".sql_net()." amt, COUNT(*) n FROM orders WHERE $SALE GROUP BY gateway ORDER BY amt DESC")->fetchAll();
    $byPrefix = db()->query("SELECT COALESCE(p.code,'No prefix') code, ".sql_net('o')." amt
        FROM orders o
        LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email
        LEFT JOIN prefixes p ON p.id=COALESCE(o.prefix_id, cp.prefix_id)
        WHERE ".sql_sale('o')." GROUP BY COALESCE(p.code,'No prefix') ORDER BY amt DESC")->fetchAll();
    $months = [];
    for ($i = 5; $i >= 0; $i--) { $months[date('Y-m', strtotime("first day of -$i month"))] = 0.0; }
    foreach (db()->query("SELECT $SM ym, COALESCE(SUM(".sql_amt()."),0) amt FROM orders WHERE $SALE GROUP BY ym")->fetchAll() as $r) { if (isset($months[$r['ym']])) $months[$r['ym']] += (float)$r['amt']; }
    foreach (db()->query("SELECT $CM ym, COALESCE(SUM(".sql_cb_amt()."),0) amt FROM orders WHERE $CB GROUP BY ym")->fetchAll() as $r) { if (isset($months[$r['ym']])) $months[$r['ym']] -= (float)$r['amt']; }
    foreach (db()->query("SELECT $RM ym, COALESCE(SUM(".sql_refund_amt()."),0) amt FROM orders WHERE $RF GROUP BY ym")->fetchAll() as $r) { if (isset($months[$r['ym']])) $months[$r['ym']] -= (float)$r['amt']; }
    $byCompany = db()->query("SELECT c.id, c.name, c.enabled,
            ".sql_net('o')." amt,
            ".sql_cb_sum('o')." cb_amt,
            ".sql_refund_sum('o')." rf_amt,
            SUM(CASE WHEN ".sql_refund('o')." THEN 1 ELSE 0 END) refunds,
            SUM(CASE WHEN o.status='paid' THEN 1 ELSE 0 END) paid,
            SUM(CASE WHEN o.status='disputed' THEN 1 ELSE 0 END) chargebacks,
            SUM(CASE WHEN o.status='failed' AND ".sql_visible_orders('o')." THEN 1 ELSE 0 END) failed,
            SUM(CASE WHEN o.status='pending' AND ".sql_visible_orders('o')." THEN 1 ELSE 0 END) pending,
            MAX(CASE WHEN o.status IN ('paid','disputed') THEN o.created_at END) last_paid
        FROM companies c LEFT JOIN orders o ON o.company_id=c.id GROUP BY c.id ORDER BY amt DESC, c.name")->fetchAll();

    $srcLabels = array_map(fn($r) => gateway_label((string)$r['gateway']), $bySrc);
    $srcData   = array_map(fn($r) => max(0.0, round((float)$r['amt'], 2)), $bySrc);
    $pfxLabels = array_map(fn($r) => $r['code'], $byPrefix);
    $pfxData   = array_map(fn($r) => round((float)$r['amt'], 2), $byPrefix);
    $mLabels   = array_map(fn($k) => date('M y', strtotime($k.'-01')), array_keys($months));
    $mData     = array_values(array_map(fn($v) => round($v, 2), $months));

    echo '<style>
    .kpi{position:relative;overflow:hidden;background:#fff;border:1px solid #f1f5f9;border-radius:1rem;padding:1.25rem 1.25rem 1.1rem;box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 30px -18px rgba(15,23,42,.18);transition:transform .2s,box-shadow .2s}
    .kpi:hover{transform:translateY(-2px);box-shadow:0 14px 34px -18px rgba(79,70,229,.35)}
    .kpi::before{content:"";position:absolute;inset:0 0 auto 0;height:4px;background:var(--kpi,#4f46e5)}
    .kpi .kpi-ico{position:absolute;top:1rem;right:1rem;height:2.25rem;width:2.25rem;border-radius:.75rem;display:grid;place-items:center;font-size:1rem;background:color-mix(in srgb,var(--kpi,#4f46e5) 12%,#fff);color:var(--kpi,#4f46e5)}
    .kpi .kpi-label{font-size:.68rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#475569}
    .kpi .kpi-value{margin-top:.5rem;font-size:1.75rem;line-height:1;font-weight:800;color:#0f172a;font-variant-numeric:tabular-nums;letter-spacing:-.02em}
    .kpi .kpi-sub{margin-top:.55rem;font-size:.72rem;color:#334155}
    .dash-card{background:#fff;border:1px solid #f1f5f9;border-radius:1rem;box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 30px -18px rgba(15,23,42,.18);padding:1.25rem;display:flex;flex-direction:column}
    .dash-card h4{font-size:.85rem;font-weight:800;color:#1e293b;margin:0}
    .dash-card .dash-sub{font-size:.7rem;color:#475569;margin-top:.15rem}
    .dash-chart{position:relative;flex:1;min-height:220px;margin-top:.75rem}
    .dash-chart canvas{position:absolute;inset:0}
    .dash-top{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem;margin-bottom:1.25rem}
    .dash-kpis{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.65rem}
    .dash-charts{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem}
    .dash-charts .dash-card{padding:1rem 1.1rem}
    @media (min-width:1024px){
      .dash-top{grid-template-columns:13.5rem minmax(0,1fr);align-items:stretch}
      .dash-kpis{grid-template-columns:minmax(0,1fr);align-content:start}
      .dash-charts{grid-template-columns:repeat(3,minmax(0,1fr))}
    }
    .dash-table{width:100%;font-size:.85rem;border-collapse:collapse}
    .dash-table th{text-align:left;font-size:.65rem;letter-spacing:.1em;text-transform:uppercase;color:#475569;font-weight:700;padding:.6rem .9rem;border-bottom:1px solid #f1f5f9;white-space:nowrap}
    .dash-table td{padding:.75rem .9rem;border-bottom:1px solid #f8fafc;vertical-align:middle}
    .dash-table tr:last-child td{border-bottom:0}
    .dash-table tr:hover td{background:#f8fafc}
    .dash-table tr[data-ppst=review] td{background:#fff7ed}.dash-table tr[data-ppst=limited] td{background:#fef2f2}
    .dash-bar{height:6px;border-radius:999px;background:#eef2ff;overflow:hidden;min-width:90px}
    .dash-bar>span{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,#6366f1,#818cf8)}
    .dash-num{font-variant-numeric:tabular-nums}
    @media (max-width:640px){
      .dash-table th:nth-child(1),.dash-table td:nth-child(1),.dash-table th:nth-child(5),.dash-table td:nth-child(5),
      .dash-table th:nth-child(6),.dash-table td:nth-child(6),.dash-table th:nth-child(7),.dash-table td:nth-child(7),
      .dash-table th:nth-child(9),.dash-table td:nth-child(9){display:none}
      .dash-table th,.dash-table td{padding:.6rem .5rem}
      .dash-table th{letter-spacing:.04em;font-size:.6rem}
      .dash-table td:nth-child(2){min-width:6.5rem}
    }
    @media (max-width:640px){.kpi{padding:1.05rem 3.1rem 1rem 1.1rem}.kpi .kpi-value{font-size:1.3rem}.kpi .kpi-ico{top:.8rem;right:.8rem;height:2rem;width:2rem;font-size:.9rem}.kpi .kpi-label{padding-right:.25rem}}
    .dash-kpis .kpi{padding:.75rem .85rem .7rem}
    .dash-kpis .kpi .kpi-label{font-size:.58rem;letter-spacing:.08em;padding-right:2rem}
    .dash-kpis .kpi .kpi-value{font-size:1.35rem;margin-top:.3rem}
    @media (max-width:420px){.dash-kpis .kpi .kpi-value{font-size:1.12rem}}
    .dash-kpis .kpi .kpi-sub{margin-top:.3rem;font-size:.66rem}
    .dash-kpis .kpi .kpi-ico{height:1.7rem;width:1.7rem;font-size:.75rem;top:.65rem;right:.65rem;border-radius:.55rem}
    .dash-kpis a{display:block;text-decoration:none}
    </style>';

    $kpi = function(string $label, string $value, string $sub, string $color, string $icon, string $tid): string {
        return '<div class="kpi" style="--kpi:'.$color.'" data-testid="'.$tid.'"><span class="kpi-ico">'.$icon.'</span><div class="kpi-label">'.h($label).'</div><div class="kpi-value">'.h($value).'</div><div class="kpi-sub">'.$sub.'</div></div>';
    };
    echo '<div data-testid="dashboard-analytics">';
    // TOP ROW: tiny KPI boxes stacked on the LEFT, the three charts fill the RIGHT (same row)
    echo '<div class="dash-top">';
    echo '<div class="dash-kpis" data-testid="dashboard-kpis">';
    echo $kpi('Revenue This Month', money($monthRev), $monthTxn.' paid in '.date('M').deduction_note($monthCb, $monthRf), $monthRev < 0 ? '#ef4444' : '#10b981', '&#128197;', 'kpi-month-revenue');
    echo $kpi('All-Time Revenue', money($allRev), 'Today <b class="text-slate-700">'.h(money($todayRev)).'</b>'.(($allCb > 0 || $allRf > 0) ? ' &middot; <span class="text-slate-500">net of</span>'.deduction_note($allCb, $allRf, ' ', false) : ''), '#0ea5e9', '&#128176;', 'kpi-all-revenue');
    echo $kpi('Paid Transactions', number_format($txnCount), 'Avg. <b class="text-slate-700">'.h(money($avg)).'</b>', '#0ea5e9', '&#9989;', 'kpi-paid-txns');
    echo $kpi('Approval Rate', $approval.'%', $failed.' failed &middot; '.$pending.' pending', $approval >= 60 ? '#f59e0b' : '#ef4444', '&#128202;', 'kpi-approval');
    $cbSub = $cbCount > 0
        ? '<b class="text-slate-700">'.h(money($cbSum)).'</b> &middot; <span class="text-rose-600 font-semibold">manage &rarr;</span>'
        : 'All clear';
    echo '<a href="/admin/chargebacks" data-testid="kpi-chargebacks-link">'
        . $kpi('Chargebacks', number_format($cbCount), $cbSub, '#ef4444', '&#9888;&#65039;', 'kpi-chargebacks')
        . '</a>';
    $cbaT = cba_totals(cba_rows(null));
    echo '<a href="/admin/chargebacks?view=alerts" data-testid="kpi-alert-refunds-link">'
        . $kpi('Alert Refunds · '.date('M'), number_format($cbaT['m_n']), $cbaT['m_n'] > 0 ? '<b class="text-slate-700">'.h(money($cbaT['m_refunded'])).'</b> refunded &middot; fees <b class="text-slate-700">'.h(money($cbaT['m_fees'])).'</b>' : 'None this month &middot; <span class="text-indigo-600 font-semibold">view &rarr;</span>', '#6366f1', '&#128737;&#65039;', 'kpi-alert-refunds')
        . '</a>';
    echo '</div>'; // end KPI rail
    if ($txnCount === 0) {
        echo '<div class="dash-card flex flex-col items-center justify-center text-center text-sm text-slate-400" style="padding:2.5rem;min-height:18rem" data-testid="dashboard-main">'.pl_mascot('chart', 'h-24 w-auto pl-bob mb-4').'<p class="font-semibold text-slate-600">No paid transactions yet</p><p class="mt-1">Charts will appear once payments start coming in.</p></div>';
    } else {
        echo '<div class="dash-charts" data-testid="dashboard-charts">';
        echo '<div class="dash-card" data-testid="chart-source-card"><h4>Revenue by Source</h4><div class="dash-sub">Net volume per payment gateway</div><div class="dash-chart"><canvas id="chartSource"></canvas></div></div>';
        echo '<div class="dash-card" data-testid="chart-prefix-card"><h4>Revenue by Prefix</h4><div class="dash-sub">Which agent / prefix brought the sale</div><div class="dash-chart"><canvas id="chartPrefix"></canvas></div></div>';
        echo '<div class="dash-card" data-testid="chart-month-card"><h4>Monthly Revenue</h4><div class="dash-sub">Last 6 months, net of chargebacks &amp; refunds</div><div class="dash-chart"><canvas id="chartMonth"></canvas></div></div>';
        echo '</div>';
    }
    echo '</div>'; // end top row
    echo ppst_dashboard_strip();

    // BELOW: company table full width
    if ($txnCount > 0) {
        // Per-company table
        $maxAmt = 0.0; foreach ($byCompany as $r) { $maxAmt = max($maxAmt, (float)$r['amt']); }
        echo '<div class="dash-card" style="padding:0;overflow:hidden" data-testid="dashboard-company-table">';
        echo '<div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-slate-100"><div><h4>Revenue by Company</h4><div class="dash-sub">Net revenue (sales minus chargebacks &amp; refunds) and share per company</div></div><a href="/admin?view=active" class="shrink-0 whitespace-nowrap text-xs font-semibold text-brand-600 hover:underline">Manage companies &rarr;</a></div>';
        echo '<div class="overflow-x-auto"><table class="dash-table"><thead><tr><th>#</th><th>Company</th><th>Paid</th><th>Chargebacks</th><th>Failed</th><th>Pending</th><th>Last sale</th><th class="text-right">Revenue</th><th>Share</th></tr></thead><tbody>';
        $i = 0;
        foreach ($byCompany as $r) {
            $i++; $amt = (float)$r['amt']; $share = $allRev > 0 ? $amt / $allRev * 100 : 0; $w = $maxAmt > 0 ? max(2, $amt / $maxAmt * 100) : 0;
            $pst = ppst_state((int)$r['id']);
            echo '<tr data-testid="dash-company-row-'.(int)$r['id'].'" data-ppst="'.h($pst ?: 'normal').'"'.($pst === 'review' ? ' style="background:#fff7ed"' : ($pst === 'limited' ? ' style="background:#fef2f2"' : '')).'>';
            echo '<td class="text-slate-300 font-bold">'.$i.'</td>';
            echo '<td><a href="/admin/company/'.(int)$r['id'].'" class="font-bold text-slate-800 hover:text-brand-600">'.h($r['name']).'</a> '.ppst_badge((int)$r['id']).((int)$r['enabled']===0?' <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-600 font-semibold uppercase">Hidden</span>':'').'</td>';
            echo '<td class="dash-num font-semibold text-emerald-600">'.(int)$r['paid'].'</td>';
            echo '<td class="dash-num">'.((int)$r['chargebacks'] > 0 ? '<a href="/admin/company/'.(int)$r['id'].'/chargebacks" class="font-bold text-rose-600 hover:underline" data-testid="dash-company-cb-'.(int)$r['id'].'">'.(int)$r['chargebacks'].'</a><div class="text-[10px] text-rose-500 whitespace-nowrap">-'.h(money((float)$r['cb_amt'])).'</div>' : '<span class="text-slate-300">0</span>').'</td>';
            echo '<td class="dash-num text-rose-500">'.(int)$r['failed'].'</td>';
            echo '<td class="dash-num text-amber-500">'.(int)$r['pending'].'</td>';
            echo '<td class="text-slate-500 whitespace-nowrap text-xs">'.($r['last_paid'] ? h(date('M j, Y', strtotime((string)$r['last_paid']))) : '&mdash;').'</td>';
            echo '<td class="dash-num text-right font-extrabold '.($amt < 0 ? 'text-rose-600' : 'text-slate-800').' whitespace-nowrap" title="Net of chargebacks and refunds">'.h(money($amt)).((float)$r['rf_amt'] > 0.004 ? '<div class="text-[10px] font-semibold text-amber-600" data-testid="dash-company-rf-'.(int)$r['id'].'">-'.h(money((float)$r['rf_amt'])).' refunds ('.(int)$r['refunds'].')</div>' : '').'</td>';
            echo '<td><div class="flex items-center gap-2"><div class="dash-bar flex-1"><span style="width:'.round($w,1).'%"></span></div><span class="text-xs text-slate-500 dash-num w-10 text-right">'.round($share).'%</span></div></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
    } // end company table

    if ($txnCount > 0) {
        echo '<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>';
        echo '<script>
        (function(){
          var palette=["#0ea5e9","#fb7185","#14b8a6","#f59e0b","#ef4444","#8b5cf6","#10b981","#ec4899","#64748b"];
          function fmt(v){return "$"+Number(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}
          var money={callbacks:{label:function(c){return " "+fmt(c.parsed.y!=null?c.parsed.y:c.parsed);}}};
          var base={responsive:true,maintainAspectRatio:false};
          var grid={color:"#f1f5f9"};
          new Chart(document.getElementById("chartSource"),{type:"doughnut",data:{labels:'.json_encode($srcLabels).',datasets:[{data:'.json_encode($srcData).',backgroundColor:palette,borderWidth:2,borderColor:"#fff",hoverOffset:6}]},options:Object.assign({cutout:"62%",plugins:{legend:{position:"bottom",labels:{font:{size:11},usePointStyle:true,boxWidth:8}},tooltip:money}},base)});
          new Chart(document.getElementById("chartPrefix"),{type:"bar",data:{labels:'.json_encode($pfxLabels).',datasets:[{label:"Revenue",data:'.json_encode($pfxData).',backgroundColor:"#fbbf24",borderColor:"#0f172a",borderWidth:2,borderRadius:8,maxBarThickness:42}]},options:Object.assign({plugins:{legend:{display:false},tooltip:money},scales:{x:{grid:{display:false}},y:{grid:grid,border:{display:false},ticks:{callback:function(v){return "$"+Number(v).toLocaleString();}}}}},base)});
          new Chart(document.getElementById("chartMonth"),{type:"bar",data:{labels:'.json_encode($mLabels).',datasets:[{label:"Net revenue",data:'.json_encode($mData).',backgroundColor:'.json_encode(array_map(fn($v) => $v < 0 ? '#ef4444' : '#10b981', $mData)).',borderRadius:8,maxBarThickness:42}]},options:Object.assign({plugins:{legend:{display:false},tooltip:money},scales:{x:{grid:{display:false}},y:{grid:grid,border:{display:false},ticks:{callback:function(v){return (v<0?"-$":"$")+Math.abs(Number(v)).toLocaleString();}}}}},base)});
        })();
        </script>';
    }
    echo '</div>';
}

/* AI service-name generator endpoint (JSON). Used by the new/edit company forms. */
function admin_services_generate(): void {
    csrf_check();
    if (!ai_available()) json_out(['ok'=>false, 'error'=>'AI is not configured on this server.'], 400);
    @set_time_limit(120);
    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    if (!is_array($body)) $body = [];
    $hint = trim((string)($body['hint'] ?? ''));
    $count = (int)($body['count'] ?? 20);
    $services = ai_generate_services($hint, $count > 0 ? $count : 20);
    if (!$services) json_out(['ok'=>false, 'error'=>'Could not generate services right now. Please try again.'], 502);
    json_out(['ok'=>true, 'services'=>implode("\n", $services), 'count'=>count($services)]);
}

/* AI Terms & Conditions generator endpoint (JSON). */
function admin_terms_generate(): void {
    csrf_check();
    if (!ai_available()) json_out(['ok'=>false, 'error'=>'AI is not configured on this server.'], 400);
    @set_time_limit(120);
    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    if (!is_array($body)) $body = [];
    $cid = (int)($body['company_id'] ?? 0);
    $gwIn = (string)($body['gateway'] ?? '');
    $gateway = ($gwIn === 'paypal') ? 'paypal' : 'card';
    // 'card_authnet' / 'card_nmi' … = terms for one card provider (its own billing name).
    $provider = (string)($body['provider'] ?? (str_starts_with($gwIn, 'card_') ? substr($gwIn, 5) : ''));
    // The name typed in the form wins (it may not be saved yet) - the terms must carry exactly
    // the billing name of THIS gateway (e.g. "Five Code Lab LLC" for NMI, not the company name).
    $typed = trim((string)($body['merchant_name'] ?? ''));
    $services = $cid > 0 ? trim((string)(company_by_id($cid)['services'] ?? '')) : '';
    $cardMerchant = ''; $ppMerchant = '';
    if ($gateway === 'paypal') {
        $ppMerchant = $typed !== '' ? $typed : ($cid > 0 ? trim((string)setting_get($cid, 'paypal_business_name', '')) : '');
        $name = $ppMerchant;
    } else {
        $cardMerchant = $typed !== '' ? $typed : ($cid > 0 ? card_business_name($cid, is_card_provider($provider) ? $provider : '') : '');
        $name = $cardMerchant;
    }
    if ($name === '') $name = $cid > 0 ? trim((string)(company_by_id($cid)['name'] ?? 'This Company')) : 'This Company';
    $terms = ai_generate_terms($name, $services, $cardMerchant, $ppMerchant, niche_of_cid($cid));
    if ($terms === '') { $why = ai_last_error(); json_out(['ok'=>false, 'error'=>'Could not generate terms right now' . ($why !== '' ? ' - ' . $why : '') . '. Please try again or check the AI key on the API Keys page.'], 502); }
    json_out(['ok'=>true, 'terms'=>$terms, 'merchant'=>$name]);
}

/* AI company-logo generator endpoint (JSON). Returns a data:image URI. */
function admin_logo_generate(): void {
    csrf_check();
    if (!ai_available()) json_out(['ok'=>false, 'error'=>'AI is not configured on this server.'], 400);
    @set_time_limit(120);
    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    if (!is_array($body)) $body = [];
    $name = trim((string)($body['name'] ?? 'Company'));
    if ($name === '') $name = 'Company';
    $brief = trim((string)($body['brief'] ?? ''));
    $uri = ai_generate_logo($name, $brief);
    $uri = sanitize_logo_data_uri($uri);
    if ($uri === '') { $why = ai_last_error(); json_out(['ok'=>false, 'error'=>'Could not generate a logo right now' . ($why !== '' ? ' - ' . $why : '') . '. Please try again.'], 502); }
    json_out(['ok'=>true, 'logo'=>$uri]);
}

/* Reusable logo picker: Upload (client-side base64) OR Generate with AI + preview.
 * Writes a data URI into a hidden input name="logo_data". $suffix keeps ids unique;
 * $nameFieldId is the id of the company-name input used to steer AI generation. */
function logo_picker_widget(string $suffix, string $current = '', string $nameFieldId = ''): string {
    $hasLogo = trim($current) !== '';
    $genBtn = ai_available()
        ? '<button type="button" data-testid="logo-generate-'.h($suffix).'" onclick="plGenLogo(this,\''.h($suffix).'\',\''.h($nameFieldId).'\')" class="rounded-lg bg-gradient-to-r from-brand-500 to-indigo-700 text-white text-xs font-semibold px-3 py-2 hover:opacity-95 disabled:opacity-60">&#10024; Generate with AI</button>'
        : '';
    return '<div data-testid="logo-widget-'.h($suffix).'">
        <label class="block text-xs font-semibold text-slate-500 mb-1">COMPANY LOGO <span class="text-slate-400 normal-case">(shown on invoices, receipts & checkout)</span></label>
        <div class="flex items-center gap-3">
          <div id="logoPrev_'.h($suffix).'" class="h-16 w-16 rounded-xl border border-slate-200 bg-slate-50 grid place-items-center overflow-hidden shrink-0">'
            . ($hasLogo ? '<img src="'.h($current).'" class="h-full w-full object-contain">' : '<span class="text-slate-300 text-xs">No logo</span>')
          . '</div>
          <div class="flex flex-col gap-2">
            <div class="flex flex-wrap gap-2">
              <label class="cursor-pointer rounded-lg border border-slate-300 bg-white text-slate-600 text-xs font-semibold px-3 py-2 hover:bg-slate-50">Upload image
                <input type="file" accept="image/png,image/jpeg,image/webp" class="hidden" data-testid="logo-upload-'.h($suffix).'" onchange="plUploadLogo(this,\''.h($suffix).'\')"></label>
              '.$genBtn.'
              <button type="button" data-testid="logo-clear-'.h($suffix).'" onclick="plClearLogo(\''.h($suffix).'\')" class="rounded-lg border border-slate-200 text-slate-500 text-xs font-semibold px-3 py-2 hover:bg-slate-50">Remove</button>
            </div>
            <span id="logoMsg_'.h($suffix).'" class="text-[11px] text-slate-400"></span>
          </div>
        </div>
        <input type="hidden" name="logo_data" id="logoData_'.h($suffix).'" value="'.h($current).'">
      </div>';
}

function logo_picker_js(): string {
    return '<script>
    function plSetLogo(suffix,uri){var d=document.getElementById("logoData_"+suffix);var p=document.getElementById("logoPrev_"+suffix);if(d)d.value=uri||"";if(p)p.innerHTML=uri?("<img src=\""+uri+"\" class=\"h-full w-full object-contain\">"):"<span class=\"text-slate-300 text-xs\">No logo</span>";}
    function plClearLogo(suffix){plSetLogo(suffix,"");var m=document.getElementById("logoMsg_"+suffix);if(m)m.textContent="";}
    function plUploadLogo(inp,suffix){var f=inp.files&&inp.files[0];var m=document.getElementById("logoMsg_"+suffix);if(!f)return;if(f.size>3*1024*1024){if(m){m.textContent="Image too large (max 3MB).";m.className="text-[11px] text-rose-500";}inp.value="";return;}var r=new FileReader();r.onload=function(){plSetLogo(suffix,r.result);if(m){m.textContent="Logo ready.";m.className="text-[11px] text-emerald-600";}};r.readAsDataURL(f);inp.value="";}
    async function plGenLogo(btn,suffix,nameId){var m=document.getElementById("logoMsg_"+suffix);var nm=nameId&&document.getElementById(nameId)?document.getElementById(nameId).value:"";var form=btn.closest("form");if(!nm&&form){var ni=form.querySelector("input[name=name]");if(ni)nm=ni.value;}if(!nm){if(m){m.textContent="Enter a company name first.";m.className="text-[11px] text-rose-500";}return;}
      var orig=btn.innerHTML;btn.disabled=true;btn.innerHTML="\u2726 Generating\u2026";if(m){m.textContent="Generating logo with AI (may take ~15s)\u2026";m.className="text-[11px] text-slate-400";}
      try{var r=await fetch("/admin/logo/generate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify({name:nm})});var d=await r.json();
        if(d.ok&&d.logo){plSetLogo(suffix,d.logo);if(m){m.textContent="AI logo generated.";m.className="text-[11px] text-emerald-600";}}else{if(m){m.textContent=d.error||"Could not generate logo.";m.className="text-[11px] text-rose-500";}}
      }catch(e){if(m){m.textContent="Generation failed.";m.className="text-[11px] text-rose-500";}}
      btn.disabled=false;btn.innerHTML=orig;}
    </script>';
}

/* Reusable "Generate with AI" control shown above a services textarea.
 * $suffix keeps element ids unique when several forms exist on one page. */
function services_ai_widget(string $suffix, string $targetName = 'services', bool $withCount = false, int $defaultCount = 20): string {
    if (!ai_available()) return '';
    $countField = $withCount
        ? '<input id="svcCount_'.h($suffix).'" data-testid="ai-services-count-'.h($suffix).'" type="number" min="1" max="40" value="'.$defaultCount.'" title="How many services to generate"
             class="w-16 rounded-lg border border-brand-200 bg-white px-2 py-2 text-xs text-center focus:ring-2 focus:ring-brand-500 outline-none">'
        : '';
    $btnLabel = $withCount ? '&#10024; Generate' : '&#10024; Generate 20 Services';
    $hintPh = $withCount ? 'Focus areas e.g. web development, UI, data management' : 'Focus areas e.g. coding, UI/UX, digital services, development';
    $help = $withCount
        ? 'Set how many services to generate and (optionally) the focus areas, then generate - or just type them below.'
        : 'Type 3-4 categories to steer the results, or leave blank for a general digital-agency mix. This replaces the list below.';
    return '<div class="rounded-xl border border-brand-200 bg-brand-50/60 p-3 mb-2" data-testid="ai-services-widget-'.h($suffix).'">
        <div class="flex items-center gap-1.5 mb-2"><span class="text-brand-600">&#10024;</span>
            <span class="text-xs font-bold text-brand-700">Generate services with AI</span></div>
        <div class="flex flex-col sm:flex-row gap-2">
            '.$countField.'
            <input id="svcHint_'.h($suffix).'" data-testid="ai-services-hint-'.h($suffix).'" type="text"
                placeholder="'.h($hintPh).'"
                class="flex-1 min-w-0 rounded-lg border border-brand-200 bg-white px-3 py-2 text-xs focus:ring-2 focus:ring-brand-500 outline-none">
            <button type="button" data-testid="ai-services-generate-'.h($suffix).'"
                data-target="'.h($targetName).'" data-count="'.($withCount ? '1' : '0').'"
                onclick="plGenServices(this,\''.h($suffix).'\')"
                class="shrink-0 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white text-sm font-bold px-5 py-2.5 shadow-lg shadow-indigo-300/60 ring-1 ring-white/25 hover:shadow-xl hover:shadow-indigo-400/60 hover:-translate-y-0.5 active:translate-y-0 transition-all disabled:opacity-60 disabled:cursor-not-allowed disabled:shadow-none disabled:translate-y-0">'
                .$btnLabel.'</button>
        </div>
        <p class="text-[11px] text-brand-500/80 mt-1.5">'.$help.'</p>
    </div>';
}

function services_ai_js(): string {
    return '<script>
    async function plGenServices(btn, suffix){
      var hint=(document.getElementById("svcHint_"+suffix)||{}).value||"";
      var target=btn.getAttribute("data-target")||"services";
      var count=20;
      if(btn.getAttribute("data-count")==="1"){var ci=document.getElementById("svcCount_"+suffix);count=parseInt(ci&&ci.value?ci.value:"4",10);if(isNaN(count)||count<1)count=4;if(count>40)count=40;}
      var form=btn.closest("form");
      var ta=form?form.querySelector("textarea[name="+target+"]"):null;
      if(!ta){alert("Field not found");return;}
      var orig=btn.innerHTML; btn.disabled=true; btn.innerHTML="\u2726 Generating\u2026";
      try{
        var r=await fetch("/admin/services/generate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify({hint:hint.trim(),count:count})});
        var d=await r.json();
        if(d.ok && d.services){ ta.value=d.services; ta.focus(); }
        else { alert(d.error||"Could not generate services."); }
      }catch(e){ alert("Generation failed. Please try again."); }
      btn.disabled=false; btn.innerHTML=orig;
    }
    </script>';
}

function admin_company_create(): void {
    csrf_check();
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') { flash_set('error','Company name is required.'); redirect('/admin'); }
    $base = slugify($name); $slug = $base; $i = 2;
    while (company_by_slug($slug)) { $slug = $base . '-' . $i; $i++; }
    $niche = niche_clean((string)($_POST['niche'] ?? 'digital'));
    $stmt = db()->prepare('INSERT INTO companies (uid, name, slug, address, phone, email, services, logo, hold_amount, hold_platform, enabled, created_at, niche) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,?)');
    $stmt->execute([bin2hex(random_bytes(8)), $name, $slug,
        trim((string)($_POST['address'] ?? '')), trim((string)($_POST['phone'] ?? '')), trim((string)($_POST['email'] ?? '')),
        niche_is_booking($niche) ? '' : trim((string)($_POST['services'] ?? '')),
        sanitize_logo_data_uri((string)($_POST['logo_data'] ?? '')),
        (float)($_POST['hold_amount'] ?? 0), trim((string)($_POST['hold_platform'] ?? '')),
        gmdate('c'), $niche]);
    $cid = (int)db()->lastInsertId();
    // Document design: the picked proposal, else a fresh AI/auto design distinct from every other company.
    $dj = json_decode((string)($_POST['design_json'] ?? ''), true);
    try { if (is_array($dj)) company_doc_design_save($cid, $dj, 'admin'); else design_auto_assign($cid, true); }
    catch (\Throwable $e) { error_log('[farepay design] ' . $e->getMessage()); try { design_auto_assign($cid, false); } catch (\Throwable $e2) { error_log('[farepay design] ' . $e2->getMessage()); } }
    // sensible defaults
    setting_set($cid, 'gw_mode', 'test');
    setting_set($cid, 'card_provider', 'authnet');
    setting_set($cid, 'card_enabled', '0');
    setting_set($cid, 'paypal_enabled', '0');
    // Optional company mailbox (IMAP) for the Inbox tab - validated (only saved if it logs in).
    $mb = company_imap_save_from_post($cid);
    if ($mb['status'] === 'error') {
        flash_set('error', 'Company created, but the email was NOT connected (credentials not saved): '.$mb['error']);
        redirect('/admin/company/'.$cid);
    }
    if ($mb['status'] === 'saved') { flash_set('success', 'Company "'.$name.'" created and mailbox connected.'); redirect('/admin/company/'.$cid); }
    if ($mb['status'] === 'saved_unverified') { flash_set('success', 'Company "'.$name.'" created. Mailbox details saved, but could not be verified from here right now ('.$mb['error'].'). They will work once the server can reach the mail host.'); redirect('/admin/company/'.$cid); }
    flash_set('success', 'Company "'.$name.'" created. Configure its gateways next.');
    redirect('/admin/company/'.$cid.'/gateway');
}

/* Persist the per-company mailbox (IMAP) settings from a submitted form ONLY when
   the credentials actually log in. Returns ['status'=>'saved'|'cleared'|'skipped'|'error', 'error'=>string].
   The EMAIL URL (host) is auto-resolved; the password is kept if left blank on edit. */
function company_imap_save_from_post(int $cid): array {
    $rawHost = trim((string)($_POST['imap_host'] ?? ''));
    $user    = trim((string)($_POST['imap_user'] ?? ''));
    $newPass = str_replace(' ', '', (string)($_POST['imap_pass'] ?? '')); // Gmail app pwds shown spaced
    $existing = company_imap_settings($cid);

    // Nothing entered and nothing stored -> nothing to do.
    if ($user === '' && $rawHost === '' && $newPass === '' && $existing['user'] === '') {
        return ['status' => 'skipped', 'error' => ''];
    }
    // Email ID cleared -> clear the whole mailbox config.
    if ($user === '') {
        setting_set($cid, 'imap_host', '');
        setting_set($cid, 'imap_user', '');
        setting_set($cid, 'imap_pass', '');
        return ['status' => 'cleared', 'error' => ''];
    }
    // Effective password: the newly typed one, else the stored one (edit without changing pwd).
    $effPass = $newPass !== '' ? $newPass : $existing['pass'];
    if ($effPass === '') {
        return ['status' => 'error', 'error' => 'Enter the mailbox password to connect this email.'];
    }
    // Try to validate by logging in (resolves the correct IMAP host across candidates).
    $res = imap_resolve_login($rawHost, $user, $effPass, 8.0);
    if (!$res['ok'] && $res['auth_failed']) {
        // Server was reached but the password is wrong -> reject, keep existing creds.
        return ['status' => 'error', 'error' => $res['error']];
    }
    // Save the credentials. If we could verify online, store the resolved host; if the
    // server was simply unreachable from here (e.g. host blocks outbound IMAP), still
    // save the best-guess host so the details "take" and can work once egress is allowed.
    $host = $res['ok'] ? $res['host'] : imap_primary_host($rawHost, $user);
    setting_set($cid, 'imap_host', $host);
    setting_set($cid, 'imap_user', $user);
    setting_set($cid, 'imap_port', '993');
    if ($newPass !== '') { setting_set($cid, 'imap_pass', $newPass); }
    if ($res['ok']) {
        return ['status' => 'saved', 'error' => ''];
    }
    return ['status' => 'saved_unverified', 'error' => $res['error']];
}

/* JS: as the operator types the mailbox EMAIL ID, auto-fill the EMAIL URL (IMAP host)
   for known providers (Gmail/Outlook/Yahoo/Zoho/Namecheap/Hostinger/...) or mail.<domain>. */
function imap_autofill_js(): string {
    return '<script>(function(){var M={"gmail.com":"imap.gmail.com","googlemail.com":"imap.gmail.com","outlook.com":"outlook.office365.com","hotmail.com":"outlook.office365.com","live.com":"outlook.office365.com","msn.com":"outlook.office365.com","office365.com":"outlook.office365.com","yahoo.com":"imap.mail.yahoo.com","yahoo.co.in":"imap.mail.yahoo.com","aol.com":"imap.aol.com","icloud.com":"imap.mail.me.com","me.com":"imap.mail.me.com","zoho.com":"imap.zoho.com","zohomail.com":"imap.zoho.com","spacemail.com":"mail.spacemail.com","privateemail.com":"mail.privateemail.com","hostinger.com":"imap.hostinger.com","titan.email":"imap.titan.email"};window.imapAutofill=function(el){var host=document.getElementById(el.getAttribute("data-host-target"));if(!host)return;var v=(el.value||"").toLowerCase().trim();var at=v.lastIndexOf("@");if(at<0)return;var d=v.slice(at+1);if(!d)return;var g=M[d]||("mail."+d);if(!host.value||host.getAttribute("data-autofilled")==="1"){host.value=g;host.setAttribute("data-autofilled","1");}};})();</script>';
}

function admin_company_edit(array $company): void {
    csrf_check();
    $name = trim((string)($_POST['name'] ?? $company['name']));
    if ($name === '') $name = $company['name'];
    // Logo: keep existing unless a new one is provided or an explicit clear is sent.
    $logo = $company['logo'] ?? '';
    if (isset($_POST['logo_data'])) {
        $raw = (string)$_POST['logo_data'];
        $logo = $raw === '' ? '' : sanitize_logo_data_uri($raw);
    }
    $niche = niche_clean((string)($_POST['niche'] ?? company_niche($company)));
    // Niche changed but saved Terms still describe the old business -> tell the admin to regenerate them.
    if ($niche !== company_niche($company)) {
        $hasTerms = (int)db()->query("SELECT COUNT(*) FROM settings WHERE company_id=".(int)$company['id']." AND skey LIKE '%terms_conditions%' AND COALESCE(svalue,'')<>''")->fetchColumn() > 0;
        if ($hasTerms) flash_set('info', 'Niche changed to '.NICHES[$niche].'. This company still has saved Terms & Conditions written for the old niche - open its Gateway settings and click Generate with AI (or clear them to use the built-in '.strtolower(NICHES[$niche]).' terms).');
    }
    $stmt = db()->prepare('UPDATE companies SET name=?, address=?, phone=?, email=?, services=?, logo=?, hold_amount=?, hold_platform=?, niche=? WHERE id=?');
    $stmt->execute([$name,
        trim((string)($_POST['address'] ?? '')),
        trim((string)($_POST['phone'] ?? '')),
        trim((string)($_POST['email'] ?? '')),
        trim((string)($_POST['services'] ?? $company['services'] ?? '')),
        $logo,
        (float)($_POST['hold_amount'] ?? ($company['hold_amount'] ?? 0)),
        trim((string)($_POST['hold_platform'] ?? ($company['hold_platform'] ?? ''))),
        $niche, $company['id']]);
    $dj = json_decode((string)($_POST['design_json'] ?? ''), true);
    if (is_array($dj)) { try { company_doc_design_save((int)$company['id'], $dj, 'admin'); } catch (\Throwable $e) { flash_set('error', 'Document design not saved: ' . $e->getMessage()); } }
    // Save mailbox (IMAP) settings when the edit form includes them (validated).
    if (isset($_POST['imap_host']) || isset($_POST['imap_user']) || isset($_POST['imap_pass'])) {
        $mb = company_imap_save_from_post((int)$company['id']);
        if ($mb['status'] === 'error') {
            flash_set('error', 'Company details saved, but the email was NOT connected (credentials not saved): '.$mb['error']);
            redirect('/admin/company/'.$company['id']);
        }
        if ($mb['status'] === 'saved') {
            flash_set('success', 'Company details updated and mailbox connected.');
            redirect('/admin/company/'.$company['id']);
        }
        if ($mb['status'] === 'saved_unverified') {
            flash_set('success', 'Company details updated. Mailbox saved, but could not be verified from here right now ('.$mb['error'].'). It will work once the server can reach the mail host.');
            redirect('/admin/company/'.$company['id']);
        }
        if ($mb['status'] === 'cleared') {
            flash_set('success', 'Company details updated. Mailbox removed.');
            redirect('/admin/company/'.$company['id']);
        }
    }
    flash_set('success','Company details updated.');
    redirect('/admin/company/'.$company['id']);
}

function admin_company_setactive(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $en = ((int)($_POST['enabled'] ?? 1) === 1) ? 1 : 0;
    db()->prepare('UPDATE companies SET enabled=? WHERE id=?')->execute([$en, $cid]);
    flash_set('success', $en ? 'Company "'.$company['name'].'" enabled and back on the dashboard.' : 'Company "'.$company['name'].'" disabled and moved to Hidden.');
    redirect((string)($_POST['back'] ?? '/admin'));
}

function admin_company_delete(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $uids = db()->prepare('SELECT uid FROM orders WHERE company_id=?'); $uids->execute([$cid]);
    foreach ($uids->fetchAll(PDO::FETCH_COLUMN) as $u) {
        db()->prepare('DELETE FROM mail_queue WHERE thread_key=?')->execute(['order-'.$u]); // unsent copies must not go out later
    }
    try {
        $pu = db()->prepare('SELECT uid FROM pp_direct WHERE company_id=?'); $pu->execute([$cid]);
        foreach ($pu->fetchAll(PDO::FETCH_COLUMN) as $u) db()->prepare('DELETE FROM mail_queue WHERE thread_key=?')->execute(['ppd-' . $u]);
    } catch (\Throwable $e) {}
    $docs = db()->prepare('SELECT pdf_path FROM documents WHERE company_id=?'); $docs->execute([$cid]);
    foreach ($docs->fetchAll(PDO::FETCH_COLUMN) as $p) { if ($p && is_file($p)) @unlink($p); }
    foreach (['settings','payment_links','orders','webhook_events','documents','gateway_accounts'] as $t) {
        db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([$cid]);
    }
    foreach (['doc_counters','webhook_log','paypal_disputes','cb_alerts','pp_direct','pp_bank_mail','pl_updates'] as $t) {
        try { db()->prepare("DELETE FROM $t WHERE company_id=?")->execute([$cid]); } catch (\Throwable $e) {}
    }
    db()->prepare('DELETE FROM companies WHERE id=?')->execute([$cid]);
    flash_set('success','Company deleted.');
    redirect('/admin');
}

/* ---------------- Overview ---------------- */
function admin_company_overview(array $company): void {
    $cid = (int)$company['id'];
    $mNow = date('Y-m');
    $t = db()->query('SELECT '.sql_net().' net, '.sql_cb_sum().' cb_amt, '.sql_refund_sum().' rf_amt, '.sql_net('', $mNow).' month_net,
        SUM(CASE WHEN '.sql_sale()." THEN 1 ELSE 0 END) sales_n, SUM(CASE WHEN status='disputed' THEN 1 ELSE 0 END) cb_n FROM orders WHERE company_id=".$cid)->fetch();
    $paid = (float)$t['net'];
    $count = (int)$t['sales_n'];
    $cbN = (int)$t['cb_n'];
    $cbAmt = (float)$t['cb_amt']; $rfAmt = (float)$t['rf_amt'];
    $monthNet = (float)$t['month_net'];
    layout_head($company['name']); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'overview');
    echo ppst_card_html($company);
    echo chargeback_alert_html($cid);
    echo '<div class="grid grid-cols-2 sm:grid-cols-'.($cbN > 0 ? '5' : '4').' gap-4 mb-6">';
    echo stat_card('Revenue This Month', money($monthNet), $monthNet < 0 ? 'rose' : 'emerald');
    echo stat_card('Total Collected'.(($cbAmt > 0 || $rfAmt > 0) ? ' (net)' : ''), money($paid), $paid < 0 ? 'rose' : 'emerald');
    echo stat_card('Successful Payments', (string)$count, 'brand');
    echo stat_card('Mode', strtoupper(company_mode($cid)), company_mode($cid)==='live'?'emerald':'amber');
    if ($cbN > 0) echo '<a href="/admin/company/'.$cid.'/chargebacks" class="block" style="text-decoration:none" data-testid="overview-cb-stat">'.stat_card('Chargebacks', (string)$cbN, 'rose').'</a>';
    echo '</div>';

    // Company info (used on invoices & receipts + destination for emails)
    $mailOk = smtp_configured();
    $emailSet = trim((string)($company['email'] ?? '')) !== '';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 mb-6">';
    echo '<div class="flex items-center justify-between mb-3"><h3 class="font-bold text-slate-800">Company Info <span class="text-xs font-normal text-slate-400">(shown on invoices & receipts)</span></h3></div>';
    if (!$emailSet) echo '<div class="mb-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-700 text-xs px-3 py-2">Add a company email so receipts, invoices & feedback can be delivered.</div>';
    if (!$mailOk) echo '<div class="mb-3 rounded-lg bg-sky-50 border border-sky-200 text-sky-700 text-xs px-3 py-2">Email sending is not configured yet. Set up the mail server (SMTP) in <a href="/admin/settings" class="font-semibold underline">Settings</a>.</div>';
    echo '<form method="post" action="/admin/company/'.$cid.'/edit" class="grid grid-cols-1 sm:grid-cols-2 gap-3">'.csrf_field();
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">NAME</label><input name="name" value="'.h($company['name']).'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">EMAIL (receives receipts/invoices/feedback)</label><input name="email" type="email" value="'.h($company['email'] ?? '').'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PHONE</label><input name="phone" value="'.h($company['phone'] ?? '').'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">ADDRESS</label><input name="address" value="'.h($company['address'] ?? '').'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">HOLD AMOUNT</label><input name="hold_amount" type="number" step="0.01" min="0" value="'.h((string)(float)($company['hold_amount'] ?? 0)).'" data-testid="edit-hold-amount" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">HOLD PLATFORM</label><input name="hold_platform" list="holdPlatformsEdit" value="'.h($company['hold_platform'] ?? '').'" placeholder="e.g. PayPal" data-testid="edit-hold-platform" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"><datalist id="holdPlatformsEdit"><option value="PayPal"><option value="Stripe"><option value="Authorize.net"><option value="NMI"></datalist></div>';
    echo '<div class="sm:col-span-2">'.niche_picker_html('edit', company_niche($company)).'</div>';
    echo '<div class="sm:col-span-2" data-niche-services="edit">'.services_ai_widget('edit', 'services', true, 20).'<label class="block text-xs font-semibold text-slate-500 mb-1">SERVICES / DESCRIPTION <span class="text-slate-400 normal-case">(one per line - invoices randomly pick items from this list)</span></label><textarea name="services" rows="5" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none">'.h($company['services'] ?? '').'</textarea></div>';
    echo '<div class="sm:col-span-2">'.logo_picker_widget('edit', (string)($company['logo'] ?? '')).'</div>';
    echo '<div class="sm:col-span-2">'.design_picker_widget('edit', $cid).'</div>';
    echo '<div class="sm:col-span-2 flex justify-end"><button data-testid="company-info-save-btn" class="px-5 py-2 rounded-xl bg-brand-500 text-white font-semibold text-sm hover:bg-brand-600">Save Company Info</button></div>';
    echo '</form></div>';
    echo services_ai_js();
    echo niche_picker_js();
    echo logo_picker_js();
    echo design_picker_js();

    // ---- Company Mailbox card (standalone, its own forms) ----
    $imap = company_imap_settings($cid);
    $imapConnected = company_imap_configured($cid);
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 mb-6" data-testid="mailbox-card">';
    echo '<h3 class="font-bold text-slate-800 mb-1">Company Mailbox</h3>';
    if ($imapConnected) {
        echo '<div data-testid="mailbox-connected" class="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4">';
        echo '<div class="flex items-center gap-2 mb-2"><span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold">CONNECTED</span></div>';
        echo '<p class="text-sm text-slate-700"><span class="font-semibold">'.h($imap['user']).'</span></p>';
        echo '<p class="text-xs text-slate-400 mb-3">Server: '.h($imap['host'] ?: 'auto').'</p>';
        echo '<p class="text-xs text-slate-500 mb-3">This email is connected. Its emails appear in the <a href="/admin/company/'.$cid.'/inbox" class="text-brand-600 underline font-semibold">Inbox</a> tab. To connect a different email, log out first.</p>';
        echo '<div class="flex items-center gap-2">';
        echo '<a href="/admin/company/'.$cid.'/inbox" class="text-sm font-semibold px-4 py-2 rounded-xl bg-brand-500 text-white hover:bg-brand-600">Open Inbox</a>';
        echo '<form method="post" action="/admin/company/'.$cid.'/inbox/disconnect" onsubmit="return confirm(\'Log out and disconnect this email? The saved credentials will be removed.\')">'.csrf_field();
        echo '<input type="hidden" name="return" value="overview">';
        echo '<button type="submit" data-testid="mailbox-logout-btn" class="text-sm font-semibold px-4 py-2 rounded-xl bg-rose-50 text-rose-600 hover:bg-rose-100">&#9211; Log out</button></form>';
        echo '</div></div>';
    } else {
        echo '<div data-testid="mailbox-not-configured" class="rounded-xl border border-slate-200 bg-slate-50/60 p-4">';
        echo '<div class="flex items-center gap-2 mb-2"><span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-600 font-bold">EMAIL NOT CONFIGURED</span></div>';
        echo '<p class="text-xs text-slate-500 mb-3">Enter the same <b>webmail URL</b>, <b>email address</b> and <b>password</b> you use to log in to your webmail (Spacemail, Namecheap, Hostinger, cPanel, Gmail, Outlook...). We find the mail server automatically.</p>';
        echo '<form method="post" action="/admin/company/'.$cid.'/mailbox" class="space-y-3">'.csrf_field();
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">WEBMAIL / SERVER URL</label><input name="imap_host" list="imapHostsEdit" placeholder="e.g. spacemail.com" data-testid="edit-imap-host" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"><datalist id="imapHostsEdit"><option value="spacemail.com"><option value="privateemail.com"><option value="hostinger.com"><option value="gmail.com"><option value="outlook.com"><option value="mail.yourdomain.com"></datalist></div>';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">EMAIL ADDRESS (MAILBOX)</label><input name="imap_user" type="email" placeholder="mailbox@yourdomain.com" data-testid="edit-imap-user" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PASSWORD</label><input name="imap_pass" type="password" autocomplete="new-password" placeholder="your mailbox password" data-testid="edit-imap-pass" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
        echo '<div class="flex justify-end"><button type="submit" data-testid="mailbox-connect-btn" class="px-5 py-2 rounded-xl bg-brand-500 text-white font-semibold text-sm hover:bg-brand-600">Connect Email</button></div>';
        echo '</form></div>';
    }
    echo '</div>';
    echo '</main>';
    layout_foot();
}

/* Recent Transactions - moved out of Overview into its own company tab. */
function admin_company_transactions(array $company): void {
    $cid = (int)$company['id'];
    [$per, $page, $allowed] = pager_params(10);
    $totalTx = (int)db()->query("SELECT COUNT(*) FROM orders o WHERE o.company_id=$cid AND ".sql_visible_orders('o'))->fetchColumn();
    $off = ($page - 1) * $per;
    $orders = db()->query("SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE o.company_id=$cid AND ".sql_visible_orders('o')." ORDER BY o.created_at DESC LIMIT $per OFFSET $off")->fetchAll();
    $pmapTx = prefix_code_map();
    layout_head($company['name'].' - Recent Transactions'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'transactions');
    echo chargeback_alert_html($cid);

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">';
    echo '<div class="px-5 py-4 border-b border-slate-100"><h3 class="font-bold text-slate-800">Recent Transactions</h3></div>';
    if (!$orders) { echo '<p class="px-5 py-8 text-center text-slate-400 text-sm">No transactions yet.</p>'; }
    else {
        echo '<div class="overflow-x-auto">';
        echo '<table class="w-full text-sm min-w-[640px] pl-cards"><thead class="text-xs text-slate-400 uppercase bg-slate-50"><tr>
            <th class="text-left px-5 py-2.5">Date</th><th class="text-left px-3">Customer</th><th class="text-left px-3">Gateway</th>
            <th class="text-right px-3">Amount</th><th class="text-left px-3">Status</th><th class="text-left px-3">Documents</th><th class="text-left px-5">Feedback</th></tr></thead><tbody>';
        foreach ($orders as $o) {
            $sc = ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700'][$o['status']] ?? 'bg-slate-100 text-slate-600';
            echo '<tr class="border-t '.(($o['status'] ?? '')==='disputed' ? 'bg-rose-50' : 'border-slate-50').'" data-testid="txn-row-'.h($o['uid']).'">';
            echo '<td class="px-5 py-3 text-slate-500">'.h(date('M j, H:i', strtotime($o['created_at']))).'</td>';
            echo '<td class="px-3 text-slate-700 pl-full">'.h($o['customer_email'] ?: '-')
                .((int)($o['prefix_id'] ?? 0) > 0 && isset($pmapTx[(int)$o['prefix_id']]) ? ' <span class="inline-block align-middle rounded-md bg-brand-50 text-brand-700 font-bold text-[10px] px-1.5 py-0.5" title="Sale tagged to this prefix" data-testid="txn-prefix-'.h($o['uid']).'">'.h($pmapTx[(int)$o['prefix_id']]).'</span>' : '').'</td>';
            echo '<td class="px-3">'.gateway_badge((string)$o['gateway'], $o).'</td>';
            echo '<td class="px-3 text-right pl-amt">'.amount_cell_html($o).'</td>';
            echo '<td class="px-3">'.order_badge_html($o).'</td>';
            echo '<td class="px-3 text-xs pl-full">';
            if (!empty($o['invoice_no'])) {
                echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/invoice" target="_blank" class="text-brand-600 font-semibold hover:underline" title="Preview invoice">Invoice</a> <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/invoice?dl=1" class="text-slate-400 hover:text-brand-600" title="Download invoice" data-testid="dl-invoice-'.h($o['uid']).'">&#8681;</a> &middot; ';
                echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/receipt" target="_blank" class="text-brand-600 font-semibold hover:underline" title="Preview receipt">Receipt</a> <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/receipt?dl=1" class="text-slate-400 hover:text-brand-600" title="Download receipt" data-testid="dl-receipt-'.h($o['uid']).'">&#8681;</a>';
                if ((int)$o['docs_emailed'] === 1) {
                    $emAt = trim((string)($o['docs_emailed_at'] ?? ''));
                    $emTxt = $emAt !== '' ? date('M j, Y H:i', strtotime($emAt)) : '';
                    echo ' <span class="inline-flex items-center gap-0.5 text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 align-middle" data-testid="docs-emailed-'.h($o['uid']).'" title="Documents emailed'.($emTxt!==''?' on '.h($emTxt):'').'">&#9993; Emailed'.($emTxt!==''?' &middot; '.h($emTxt):'').'</span>';
                } else {
                    echo ' <span class="inline-flex items-center text-[10px] font-semibold px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-400 align-middle" data-testid="docs-not-emailed-'.h($o['uid']).'" title="Documents not emailed yet">Not sent</span>';
                }
            } else { echo '<span class="text-slate-300">-</span>'; }
            echo '</td>';
            echo '<td class="px-5 text-xs whitespace-nowrap pl-full">';
            $hasFb = trim((string)($o['feedback_text'] ?? '')) !== '' || trim((string)($o['feedback_meta'] ?? '')) !== '' || trim((string)($o['feedback_signature'] ?? '')) !== '';
            if ($hasFb) {
                if (trim((string)($o['feedback_text'] ?? '')) !== '') echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback_letter" target="_blank" class="text-amber-600 font-semibold hover:underline" data-testid="txn-feedback-letter-'.h($o['uid']).'">Feedback</a> <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback_letter?dl=1" class="text-slate-400 hover:text-amber-600" title="Download">&#8681;</a> &middot; ';
                echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback" target="_blank" class="text-amber-600 font-semibold hover:underline" data-testid="txn-feedback-ip-'.h($o['uid']).'">IP Report</a> <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback?dl=1" class="text-slate-400 hover:text-amber-600" title="Download">&#8681;</a>';
            } else { echo '<span class="text-slate-300" data-testid="txn-feedback-none-'.h($o['uid']).'">-</span>'; }
            echo '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        echo '</div>';
    }
    if ($totalTx > 0) echo pager_bar($totalTx, $page, $per, $allowed, '/admin/company/'.$cid.'/transactions', $_GET, 'overview-pager');
    echo '</div></main>';
    layout_foot();
}

/* Human label for a PayPal dispute reason enum. */
function dispute_reason_label(string $code): string {
    $code = strtoupper(trim($code));
    if ($code === '' || $code === 'CHARGEBACK') return 'Chargeback';
    $map = [
        'MERCHANDISE_OR_SERVICE_NOT_RECEIVED' => 'Item / service not received',
        'MERCHANDISE_OR_SERVICE_NOT_AS_DESCRIBED' => 'Not as described',
        'UNAUTHORISED' => 'Unauthorised transaction',
        'UNAUTHORIZED' => 'Unauthorised transaction',
        'CREDIT_NOT_PROCESSED' => 'Credit not processed',
        'DUPLICATE_TRANSACTION' => 'Duplicate transaction',
        'INCORRECT_AMOUNT' => 'Incorrect amount',
        'PAYMENT_BY_OTHER_MEANS' => 'Paid by other means',
        'CANCELED_RECURRING_BILLING' => 'Cancelled recurring billing',
        'PROBLEM_WITH_REMITTANCE' => 'Problem with remittance',
        'OTHER' => 'Other',
    ];
    return $map[$code] ?? ucwords(strtolower(str_replace('_', ' ', $code)));
}

/* Human label for a PayPal dispute life-cycle stage. */
function dispute_stage_label(string $s): string {
    $s = strtoupper(trim($s));
    if ($s === '') return '';
    return ['INQUIRY'=>'Inquiry','CHARGEBACK'=>'Chargeback','PRE_ARBITRATION'=>'Pre-arbitration','ARBITRATION'=>'Arbitration'][$s]
        ?? ucwords(strtolower(str_replace('_', ' ', $s)));
}

/* Response deadline: the gateway's own due date (PayPal seller_response_due_date / Stripe
 * evidence due_by) when it was sent, otherwise 10 days from the chargeback-opened date. */
function dispute_deadline_ts(array $o): ?int {
    $due = trim((string)($o['dispute_due'] ?? ''));
    $dts = $due !== '' ? strtotime($due) : false;
    if ($dts !== false && $dts > 0) return $dts;
    $opened = trim((string)($o['dispute_opened_at'] ?? ''));
    $ts = $opened !== '' ? strtotime($opened) : false;
    if ($ts === false) return null;
    return $ts + 10 * 86400;
}
function dispute_deadline_is_gateway(array $o): bool {
    $due = trim((string)($o['dispute_due'] ?? ''));
    return $due !== '' && strtotime($due) !== false;
}

/* Count of disputes still needing a response whose 10-day window is overdue or <=3 days out. */
function chargebacks_attention_count(): int {
    try { $rows = db()->query("SELECT dispute_opened_at, dispute_responded_at, dispute_outcome FROM orders WHERE status='disputed'")->fetchAll(); }
    catch (\Throwable $e) { return 0; }
    $n = 0; $now = time();
    foreach ($rows as $o) {
        if (strtolower((string)($o['dispute_outcome'] ?? '')) !== '') continue;
        if (trim((string)($o['dispute_responded_at'] ?? '')) !== '') continue;
        $ddl = dispute_deadline_ts($o);
        if ($ddl === null) continue;
        if ($ddl < $now || ($ddl - $now) <= 3 * 86400) $n++;
    }
    return $n;
}

/* Coloured state badge for a dispute: outcome > responded > 10-day countdown. */
function dispute_due_badge(array $o): string {
    $base = 'inline-flex items-center gap-1 text-xs font-bold px-2 py-0.5 rounded-full ';
    $outcome = strtolower(trim((string)($o['dispute_outcome'] ?? '')));
    if ($outcome === 'won')  return '<span class="'.$base.'bg-emerald-100 text-emerald-700" title="You won this dispute">&#10003; Won</span>';
    if ($outcome === 'lost') return '<span class="'.$base.'bg-rose-100 text-rose-700" title="This dispute was lost">&#10007; Lost</span>';
    if ($outcome === 'refunded') return '<span class="'.$base.'bg-slate-200 text-slate-600" title="You refunded the customer">&#8617; Refunded</span>';
    $resp = trim((string)($o['dispute_responded_at'] ?? ''));
    if ($resp !== '') { $rd = strtotime($resp); return '<span class="'.$base.'bg-sky-100 text-sky-700" title="You marked this responded - awaiting PayPal decision">Responded'.($rd ? ' &middot; '.h(date('M j', $rd)) : '').'</span>'; }
    $ddl = dispute_deadline_ts($o);
    if ($ddl === null) return '<span class="'.$base.'bg-slate-100 text-slate-400" title="Waiting for PayPal to send the chargeback date">Awaiting dispute date</span>';
    $dateTxt = date('M j, Y', $ddl);
    if ($ddl < time()) return '<span class="'.$base.'bg-rose-600 text-white" title="10-day response window passed">Overdue &middot; was due '.h($dateTxt).'</span>';
    $days = (int)ceil(($ddl - time()) / 86400);
    $cls = $days <= 3 ? 'bg-rose-100 text-rose-700' : ($days <= 7 ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-600');
    return '<span class="'.$base.$cls.'" title="Respond on PayPal before this date">'.$days.' day'.($days === 1 ? '' : 's').' left &middot; by '.h($dateTxt).'</span>';
}

/* Scheduled reminder: one daily phone push if any open chargeback is overdue or
 * due within 3 days, so a merchant never lets a dispute lapse. Throttled once/day. */
function dispute_deadline_reminders(): array {
    $rows = db()->query("SELECT dispute_opened_at, dispute_responded_at, dispute_outcome FROM orders WHERE status='disputed'")->fetchAll();
    $now = time(); $overdue = 0; $soon = 0;
    foreach ($rows as $o) {
        if (trim((string)($o['dispute_responded_at'] ?? '')) !== '') continue;
        if (strtolower((string)($o['dispute_outcome'] ?? '')) !== '') continue;
        $ts = dispute_deadline_ts($o);
        if ($ts === null) continue;
        if ($ts < $now) { $overdue++; }
        elseif (($ts - $now) <= 3 * 86400) { $soon++; }
    }
    $n = $overdue + $soon;
    if ($n === 0) return ['ok' => true, 'due' => 0];
    $mark = gmdate('Y-m-d');
    if (global_get('dispute_reminder_sent', '') === $mark) return ['ok' => true, 'due' => $n, 'skipped' => 'already-sent-today'];
    $parts = [];
    if ($overdue) $parts[] = $overdue.' overdue';
    if ($soon) $parts[] = $soon.' due within 3 days';
    $title = "\u{23F0} CHARGEBACK DEADLINE \u{00B7} ".$n." need".($n === 1 ? 's' : '')." a response";
    $body = implode(' · ', $parts)."\nRespond before the deadline so you don't lose the funds.";
    $res = push_send_all($title, $body, '/admin/chargebacks', 'cb-deadline-'.$mark, 'reminder');
    global_set('dispute_reminder_sent', $mark);
    return ['ok' => true, 'due' => $n, 'overdue' => $overdue, 'soon' => $soon, 'push' => $res];
}

/* One manageable chargeback card (used by the global page and each company tab). */
function chargeback_card_html(array $o, bool $showCompany = false): string {
    $cid = (int)$o['company_id'];
    $uid = (string)$o['uid'];
    $reasonLbl = dispute_reason_label((string)($o['dispute_reason'] ?? ''));
    $stageLbl = dispute_stage_label((string)($o['dispute_stage'] ?? ''));
    $rawReason = trim((string)($o['error_message'] ?? ''));
    $openedRaw = trim((string)($o['dispute_opened_at'] ?? ''));
    $dueRaw = trim((string)($o['dispute_due'] ?? ''));
    $openedDate = ($openedRaw !== '' && strtotime($openedRaw)) ? date('Y-m-d', strtotime($openedRaw)) : '';
    $dueDate = ($dueRaw !== '' && strtotime($dueRaw)) ? date('Y-m-d', strtotime($dueRaw)) : '';
    $outcome = strtolower(trim((string)($o['dispute_outcome'] ?? '')));
    $responded = trim((string)($o['dispute_responded_at'] ?? '')) !== '';
    $back = $_SERVER['REQUEST_URI'] ?? '/admin/chargebacks';
    $ddl = dispute_deadline_ts($o);
    $who = (string)($o['customer_name'] ?: $o['customer_email'] ?: 'Customer');

    // Collapsed one-line summary; the details expand on click (native <details>).
    $h = '<details class="cb-row rounded-xl border border-rose-100 bg-white shadow-sm" data-testid="chargeback-card-'.h($uid).'">';
    $h .= '<summary class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 cursor-pointer select-none" data-testid="cb-summary-'.h($uid).'">';
    $h .= '<span class="font-extrabold text-rose-700">'.money((float)$o['amount'], $o['currency']).'</span>';
    $h .= dispute_due_badge($o);
    if ($showCompany) $h .= '<span class="text-[11px] font-bold uppercase tracking-wide text-slate-400">'.h((string)($o['company_name'] ?? '')).'</span>';
    $h .= '<span class="text-sm text-slate-600 break-words max-w-[160px] sm:max-w-[220px]">'.h($who).'</span>';
    $pd = db()->prepare('SELECT dispute_id, evidence_json FROM paypal_disputes WHERE company_id=? AND order_uid=? ORDER BY opened_at DESC LIMIT 1'); $pd->execute([$cid, $uid]);
    $pdr = $pd->fetch(); $pev = $pdr ? (json_decode((string)$pdr['evidence_json'], true) ?: []) : [];
    if ($pev) { $nf = 0; foreach ($pev as $e) $nf += count($e['docs'] ?? []); $h .= '<span class="text-[11px] font-semibold text-emerald-700 bg-emerald-50 rounded-full px-2 py-0.5" data-testid="cb-files-badge-'.h($uid).'">&#128206; '.($nf ?: 'reply').($nf ? ' file'.($nf === 1 ? '' : 's') : '').' sent to PayPal</span>'; }
    $h .= '<span class="ml-auto inline-flex items-center gap-1 text-xs font-semibold text-slate-400"><span class="hidden sm:inline cb-open-label">Details</span><svg class="cb-chev w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg></span>';
    $h .= '</summary>';
    $h .= '<div class="px-4 pb-4 pt-1 border-t border-slate-50">';
    $h .= '<div class="flex items-center justify-between gap-3 mt-2">';
    $h .= '<div class="text-xs text-slate-400">'.h((string)($o['customer_email'] ?? '')).'</div>';
    $h .= '<a href="/admin/company/'.$cid.'/txn/'.h($uid).'" class="shrink-0 text-xs font-bold text-brand-600 hover:underline" data-testid="cb-open-'.h($uid).'">Open transaction &rarr;</a>';
    $h .= '</div>';
    // Reason + dates (chargeback date & respond-by come from the gateway automatically)
    $h .= '<div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-3 text-sm">';
    $h .= '<div><div class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Reason</div><div class="font-semibold text-slate-700" data-testid="cb-reason-'.h($uid).'" title="'.h($rawReason).'">'.h($reasonLbl).($stageLbl !== '' ? ' <span class="text-[11px] font-normal text-slate-400">('.h($stageLbl).')</span>' : '').'</div></div>';
    $h .= '<div><div class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Transaction date</div><div class="text-slate-600">'.h(date('M j, Y H:i', strtotime((string)$o['created_at']))).'</div></div>';
    $h .= '<div><div class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Chargeback opened</div><div class="text-slate-600" data-testid="cb-opened-'.h($uid).'">'.($openedRaw !== '' && strtotime($openedRaw) ? h(date('M j, Y', strtotime($openedRaw))) : '<span class="text-slate-300">auto from gateway</span>').'</div></div>';
    $h .= '<div><div class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Respond by '.(dispute_deadline_is_gateway($o) ? '(gateway deadline)' : '(10 days)').'</div><div class="text-slate-600 font-semibold" data-testid="cb-respondby-'.h($uid).'">'.($ddl !== null ? h(date('M j, Y', $ddl)) : '<span class="text-slate-300 font-normal">&mdash;</span>').'</div></div>';
    $h .= '</div>';
    // Evidence: one-click Dispute Shield PDF
    $h .= '<div class="mt-3 flex items-center gap-3 text-xs">';
    $h .= '<span class="font-bold uppercase tracking-wide text-slate-400">Evidence</span>';
    $h .= '<a href="/admin/company/'.$cid.'/doc/'.h($uid).'/dispute" target="_blank" class="inline-flex items-center gap-1 font-semibold text-brand-600 hover:underline" data-testid="cb-shield-'.h($uid).'">&#128737;&#65039; Dispute Shield PDF</a>';
    $h .= '<a href="/admin/company/'.$cid.'/doc/'.h($uid).'/dispute?dl=1" class="text-slate-400 hover:text-brand-600" title="Download Dispute Shield">&#8681;</a>';
    $h .= '</div>';
    // What was actually sent to PayPal (Resolution Center), read back from PayPal.
    if ($pdr && $pev) {
        $h .= '<div class="mt-3 text-xs" data-testid="cb-sent-'.h($uid).'"><span class="font-bold uppercase tracking-wide text-slate-400">Sent to PayPal</span>'.cb_sent_files_html($cid, (string)$pdr['dispute_id'], $pev, false, 'cb-sent-'.$uid).'</div>';
    }
    // Management form: outcome + responded only
    $h .= '<form method="post" action="/admin/chargeback/'.h($uid).'/update" class="mt-4 pt-4 border-t border-slate-100 flex flex-wrap items-end gap-4" data-testid="cb-manage-form-'.h($uid).'">'.csrf_field();
    $h .= '<input type="hidden" name="back" value="'.h($back).'">';
    $h .= '<div><label class="block text-[11px] font-bold uppercase tracking-wide text-slate-400 mb-1">Outcome</label><select name="outcome" data-testid="cb-outcome-'.h($uid).'" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 outline-none">'
        . '<option value=""'.($outcome === '' ? ' selected' : '').'>Pending</option>'
        . '<option value="won"'.($outcome === 'won' ? ' selected' : '').'>Won</option>'
        . '<option value="lost"'.($outcome === 'lost' ? ' selected' : '').'>Lost</option>'
        . '<option value="refunded"'.($outcome === 'refunded' ? ' selected' : '').'>Refunded</option></select></div>';
    $h .= '<label class="inline-flex items-center gap-1.5 text-sm font-semibold text-slate-600 cursor-pointer pb-1.5"><input type="checkbox" name="responded" value="1"'.($responded ? ' checked' : '').' data-testid="cb-responded-'.h($uid).'" class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">Responded (stops the countdown)</label>';
    $h .= '<button class="ml-auto px-5 py-1.5 rounded-lg bg-brand-500 text-white font-semibold text-sm hover:bg-brand-600" data-testid="cb-save-'.h($uid).'">Save</button>';
    $h .= '</form>';
    if ($outcome !== '') {
        $h .= '<p class="mt-2 text-[11px] text-slate-400" data-testid="cb-alert-state-'.h($uid).'">&#128277; Closed - no more alerts or reminders for this chargeback.</p>';
    } elseif ($responded) {
        $h .= '<p class="mt-2 text-[11px] text-sky-700" data-testid="cb-alert-state-'.h($uid).'">&#128277; Alerts muted for this chargeback - the daily deadline reminder is off and gateway status updates are applied silently. You will only be alerted again if the processor <b>escalates</b> it or asks for <b>more information</b> with a new deadline (the countdown then restarts).</p>';
    } else {
        $h .= '<p class="mt-2 text-[11px] text-slate-400" data-testid="cb-alert-state-'.h($uid).'">&#128276; Alerts on - tick <b>Responded</b> and Save once you have replied to stop the reminders for this chargeback.</p>';
    }
    $h .= '</div></details>';
    return $h;
}

/* Shared CSS for the collapsible chargeback rows (marker hidden + chevron rotate). */
function chargeback_row_styles(): string {
    return '<style>.cb-row>summary{list-style:none}.cb-row>summary::-webkit-details-marker{display:none}'
        . '.cb-row .cb-chev{transition:transform .2s}.cb-row[open] .cb-chev{transform:rotate(180deg)}'
        . '.cb-row[open] .cb-open-label::after{content:" close"}.cb-row>summary:hover{background:#fff7f7}</style>';
}

/* Pager for the chargeback lists: per-page selector + prev/next. */
function chargeback_pager(string $base, int $page, int $pages, int $per, int $total): string {
    if ($total === 0) return '';
    $from = ($page - 1) * $per + 1; $to = min($total, $page * $per);
    $sep = (strpos($base, '?') !== false) ? '&' : '?';
    $p = '<div class="flex flex-wrap items-center justify-between gap-3 mt-5 text-sm" data-testid="cb-pager">';
    $p .= '<div class="text-slate-400">Showing <b class="text-slate-600">'.$from.'&ndash;'.$to.'</b> of <b class="text-slate-600">'.$total.'</b></div>';
    $p .= '<div class="flex items-center gap-3">';
    $p .= '<div class="flex items-center gap-1.5 text-slate-400">Per page'.'<select onchange="location.href=\''.h($base).$sep.'per=\'+this.value" data-testid="cb-perpage" class="rounded-lg border border-slate-200 px-2 py-1 text-sm bg-white outline-none cursor-pointer">';
    foreach ([10, 50, 100, 150] as $opt) $p .= '<option value="'.$opt.'"'.($per === $opt ? ' selected' : '').'>'.$opt.'</option>';
    $p .= '</select></div>';
    if ($pages > 1) {
        $prevDis = $page <= 1; $nextDis = $page >= $pages;
        $p .= '<div class="flex items-center gap-1">';
        $p .= $prevDis
            ? '<span class="px-3 py-1 rounded-lg text-slate-300">&larr; Prev</span>'
            : '<a href="'.h($base).$sep.'per='.$per.'&page='.($page - 1).'" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50" data-testid="cb-prev">&larr; Prev</a>';
        $p .= '<span class="px-2 text-slate-400">Page '.$page.' / '.$pages.'</span>';
        $p .= $nextDis
            ? '<span class="px-3 py-1 rounded-lg text-slate-300">Next &rarr;</span>'
            : '<a href="'.h($base).$sep.'per='.$per.'&page='.($page + 1).'" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50" data-testid="cb-next">Next &rarr;</a>';
        $p .= '</div>';
    }
    $p .= '</div></div>';
    return $p;
}

/* Resolve per-page + page from the query string (defaults: 10 per page, page 1). */
function chargeback_paging(int $total): array {
    $per = (int)($_GET['per'] ?? 10);
    if (!in_array($per, [10, 50, 100, 150], true)) $per = 10;
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, (int)($_GET['page'] ?? 1));
    if ($page > $pages) $page = $pages;
    return [$per, $page, $pages, ($page - 1) * $per];
}

/* Save manual chargeback tracking (responded flag + won/loss/refunded outcome).
 * Chargeback date & respond-by deadline come from PayPal automatically. */
function admin_chargeback_update(string $uid): void {
    csrf_check();
    $st = db()->prepare('SELECT company_id, dispute_responded_at FROM orders WHERE uid=?');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row) { flash_set('error', 'Chargeback not found.'); redirect('/admin/chargebacks'); }
    $cid = (int)$row['company_id'];
    $outcome = strtolower(trim((string)($_POST['outcome'] ?? '')));
    if (!in_array($outcome, ['', 'won', 'lost', 'refunded'], true)) $outcome = '';
    $responded = !empty($_POST['responded']);
    $curResp = trim((string)($row['dispute_responded_at'] ?? ''));
    $respAt = $responded ? ($curResp !== '' ? $curResp : gmdate('c')) : '';
    db()->prepare('UPDATE orders SET dispute_outcome=?, dispute_responded_at=? WHERE uid=?')
        ->execute([$outcome, $respAt, $uid]);
    flash_set('success', 'Chargeback updated.');
    $back = (string)($_POST['back'] ?? '');
    redirect($back !== '' ? $back : '/admin/company/'.$cid.'/chargebacks?view=respond');
}

/* Self-heal: fill a missing chargeback-opened date from the PayPal dispute webhook
 * we already logged (only when a company has exactly one dispute, so it's unambiguous).
 * Runs on the chargeback views so it works on production too, not just preview. */
function dispute_backfill_opened_dates(): void {
    try {
        $rows = db()->query("SELECT uid, company_id FROM orders WHERE status='disputed' AND COALESCE(dispute_opened_at,'')=''")->fetchAll();
        foreach ($rows as $o) {
            $cid = (int)$o['company_id'];
            $cnt = (int)db()->query("SELECT COUNT(*) FROM orders WHERE company_id=$cid AND status='disputed'")->fetchColumn();
            if ($cnt !== 1) continue;
            $q = db()->prepare("SELECT MIN(received_at) FROM webhook_log WHERE company_id=? AND event_type='CUSTOMER.DISPUTE.CREATED' AND status='ok'");
            $q->execute([$cid]);
            $opened = (string)($q->fetchColumn() ?: '');
            if ($opened !== '') db()->prepare("UPDATE orders SET dispute_opened_at=? WHERE uid=?")->execute([$opened, $o['uid']]);
        }
    } catch (\Throwable $e) { error_log('[farepay cb-backfill] '.$e->getMessage()); }
}

/* "Check PayPal now": read the PayPal dispute list of every company (or one) immediately. */
function admin_chargebacks_sync(): void {
    csrf_check();
    @set_time_limit(180);
    $only = (int)($_POST['cid'] ?? 0);
    $parts = []; $errs = [];
    foreach (pp_dispute_companies() as $c) {
        if ($only > 0 && (int)$c['id'] !== $only) continue;
        $r = pp_dispute_sync_company($c);
        pp_webhook_check($c);
        if (!empty($r['error'])) { $errs[] = $c['name'].': '.$r['error']; continue; }
        $parts[] = $c['name'].': '.((int)$r['applied'] > 0 ? (int)$r['applied'].' new/updated dispute'.((int)$r['applied'] === 1 ? '' : 's') : 'no new disputes');
    }
    if ($parts) flash_set('success', 'PayPal checked - '.implode(' · ', $parts).'.');
    if ($errs) flash_set('error', implode(' | ', $errs));
    $back = (string)($_POST['back'] ?? '');
    redirect(str_starts_with($back, '/admin') ? $back : '/admin/chargebacks');
}

/* Re-point this company's PayPal webhook at the live site and save its Webhook ID. */
function admin_paypal_webhook_fix(array $company): void {
    csrf_check();
    $r = pp_webhook_fix($company);
    flash_set($r['ok'] ? 'success' : 'error', ($r['ok'] ? '' : 'Webhook not fixed: ').$r['msg']);
    $back = (string)($_POST['back'] ?? '');
    redirect(str_starts_with($back, '/admin') ? $back : '/admin/company/'.(int)$company['id'].'/gateway/paypal');
}

/* Chargebacks / PayPal disputes for one company - its own company tab. */
function cb_company_view_switch(int $cid, string $active): string {
    $cls = fn(bool $on) => 'inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-bold transition-colors ' . ($on ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200' : 'text-slate-500 hover:text-slate-800');
    return '<div class="inline-flex flex-wrap gap-1 p-1 rounded-2xl bg-slate-100 mb-5" data-testid="company-cb-view-switch"><a href="/admin/company/'.$cid.'/chargebacks" class="'.$cls($active === 'review').'" data-testid="company-cb-view-review">&#128202; All cases &amp; documents &middot; 12 months</a><a href="/admin/company/'.$cid.'/chargebacks?view=respond" class="'.$cls($active === 'list').'" data-testid="company-cb-view-list">&#9888;&#65039; Respond &amp; alert settings</a></div>';
}

function admin_company_chargebacks(array $company): void {
    dispute_backfill_opened_dates();
    $cid = (int)$company['id'];
    // Default: every case of the last 12 months with the files sent to PayPal. ?view=respond = respond + alert settings.
    if (($_GET['view'] ?? '') !== 'respond' && !isset($_GET['ppd']) && !isset($_GET['setup'])) {
        layout_head($company['name'].' - Chargebacks'); admin_topbar();
        // Old links (#ppd-..., #cba-..., #cb-...) point at the respond view.
        echo '<script>if(/^#(ppd-|cba-|cb-|pp-unmatched)/.test(location.hash))location.replace("/admin/company/'.$cid.'/chargebacks?view=respond"+(/^#(ppd-|pp-unmatched)/.test(location.hash)?"&ppd=all":"")+location.hash);</script>';
        echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
        admin_company_header($company); company_tabs($company, 'chargebacks');
        echo '<div class="flex flex-wrap items-center justify-between gap-3">'.cb_company_view_switch($cid, 'review').'<form method="post" action="/admin/chargebacks/sync" class="mb-5">'.csrf_field().'<input type="hidden" name="cid" value="'.$cid.'"><input type="hidden" name="back" value="'.h($_SERVER['REQUEST_URI'] ?? '').'"><button class="text-xs font-bold text-white bg-slate-900 hover:bg-slate-700 rounded-full px-4 py-2.5 shadow-sm" data-testid="company-cbr-check-paypal">&#8635; Check PayPal now</button></form></div>';
        echo cb_review_html($cid, '/admin/company/'.$cid.'/chargebacks?view=review');
        echo '</main>'; layout_foot(); return;
    }
    $rows = db()->query("SELECT o.*, c.name AS company_name FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.company_id=$cid AND o.status='disputed' ORDER BY o.created_at DESC")->fetchAll();
    $total = 0.0; foreach ($rows as $o) { $total += (float)$o['amount'] * ((float)($o['fx_usd'] ?? 0) > 0 ? (float)$o['fx_usd'] : (currency_is_usd((string)$o['currency']) ? 1.0 : 0.0)); }
    layout_head($company['name'].' - Chargebacks'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8"><style>[id^=cba-],[id^=cb-]{scroll-margin-top:150px}</style>';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'chargebacks');
    echo cb_company_view_switch($cid, 'list');
    echo chargeback_alert_html($cid);

    $ext = db()->query("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN status<>'RESOLVED' THEN 1 ELSE 0 END),0) open_n, COALESCE(SUM(CASE WHEN status<>'RESOLVED' THEN amount ELSE 0 END),0) open_amt FROM paypal_disputes WHERE company_id=$cid AND COALESCE(order_uid,'')=''")->fetch();
    echo '<div class="grid grid-cols-1 sm:grid-cols-' . ((int)$ext['n'] > 0 ? '3' : '2') . ' gap-4 mb-6">';
    echo stat_card('Open chargebacks on ' . brand_name() . ' sales', (string)count($rows), count($rows) > 0 ? 'rose' : 'emerald');
    echo stat_card('Their disputed amount', money($total), count($rows) > 0 ? 'rose' : 'emerald');
    if ((int)$ext['n'] > 0) echo '<a href="#pp-unmatched-table" data-testid="cb-outside-farepay-card" class="block bg-white rounded-2xl border border-slate-100 shadow-sm p-5 hover:border-rose-200"><p class="text-xs font-semibold text-slate-400 uppercase">Cases on direct PayPal payments</p><p class="mt-1 text-2xl font-extrabold text-rose-600">' . (int)$ext['n'] . '</p><p class="text-[11px] text-slate-400">' . (int)$ext['open_n'] . ' open &middot; ' . h(money((float)$ext['open_amt'])) . ' &middot; not deducted from ' . brand_name() . ' revenue</p></a>';
    echo '</div>';

    echo pp_monitor_panel($cid);
    echo '<div data-testid="company-chargebacks">';
    echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-5 text-xs" data-testid="cb-explainer">'
        . '<div class="rounded-xl border border-rose-100 bg-rose-50/50 p-3"><b class="text-rose-700">1. Chargebacks on ' . brand_name() . ' sales</b> (this list)<br><span class="text-slate-600">The customer paid through your ' . brand_name() . ' payment page, then disputed it with PayPal or their card bank. These are taken off your ' . brand_name() . ' revenue in the month opened (unless you mark them <b>Won</b>).</span></div>'
        . '<div class="rounded-xl border border-slate-200 bg-white p-3"><b class="text-slate-700">2. Chargebacks on direct PayPal payments</b> (further down)<br><span class="text-slate-600">The customer paid the company directly in PayPal (PayPal invoice, button, another website), not through ' . brand_name() . '. Not taken off ' . brand_name() . ' revenue.</span></div>'
        . '<div class="md:col-span-2 text-slate-500">Both kinds - won, lost, refunded and under review, with every file you sent PayPal - are in <a class="font-bold text-brand-600 hover:underline" href="/admin/company/'.$cid.'/chargebacks">All cases &amp; documents</a>.</div></div>';
    echo '<h2 class="text-sm font-extrabold text-slate-800 mb-2" data-testid="cb-farepay-heading">Chargebacks on ' . brand_name() . ' sales <span class="text-slate-400 font-semibold">('.count($rows).')</span></h2>';
    if (!$rows) { echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-10 text-center text-slate-400 text-sm" data-testid="no-chargebacks">&#127881; No chargebacks for this company.</div>'; }
    else {
        [$per, $page, $pages, $off] = chargeback_paging(count($rows));
        echo chargeback_row_styles();
        echo '<div class="space-y-2" data-testid="chargeback-list">';
        foreach (array_slice($rows, $off, $per) as $o) echo chargeback_card_html($o, false);
        echo '</div>';
        echo chargeback_pager('/admin/company/'.$cid.'/chargebacks?view=respond', $page, $pages, $per, count($rows));
    }
    echo pp_unmatched_list_html($cid);
    echo cba_company_section($company);
    echo '</div></main>';
    layout_foot();
}

function stat_card(string $label, string $value, string $color): string {
    $c = ['emerald'=>'text-emerald-600','brand'=>'text-brand-600','amber'=>'text-amber-600','rose'=>'text-rose-600'][$color] ?? 'text-slate-700';
    return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5">
        <p class="text-xs font-semibold text-slate-400 uppercase">'.h($label).'</p>
        <p class="mt-1 text-xl sm:text-2xl font-extrabold break-words '.$c.'">'.h($value).'</p></div>';
}

function admin_company_header(array $company): void {
    $url = base_url().'/'.$company['slug'];
    $pst = ppst_state((int)$company['id']);
    echo '<div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 mb-4 min-w-0'.($pst !== '' ? ' rounded-2xl border px-4 py-3 '.ppst_tone($pst) : '').'" data-testid="company-header" data-ppst="'.h($pst ?: 'normal').'">';
    echo '<a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm shrink-0">&larr; Companies</a>';
    echo '<span class="text-slate-300 shrink-0">/</span>';
    echo '<h1 class="text-lg sm:text-xl font-extrabold text-slate-800 break-words">'.h($company['name']).'</h1>';
    echo ppst_badge((int)$company['id']);
    echo '<span class="text-[11px] font-bold px-2 py-0.5 rounded-full '.(niche_is_booking(company_niche($company)) ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600').'" data-testid="company-niche-badge">'.h(NICHES[company_niche($company)]).'</span>';
    echo '<a href="'.$url.'" target="_blank" data-testid="company-public-url" class="text-xs font-medium text-brand-600 bg-brand-50 px-2.5 py-1 rounded-xl hover:bg-brand-100 break-all max-w-full">'.h($url).' &#8599;</a>';
    echo '</div>';
}

/* ---------------- Company Inbox (IMAP reader) ---------------- */
function admin_company_inbox_disconnect(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    setting_set($cid, 'imap_host', '');
    setting_set($cid, 'imap_user', '');
    setting_set($cid, 'imap_pass', '');
    setting_set($cid, 'imap_port', '');
    flash_set('success', 'Logged out. The mailbox has been disconnected from '.$company['name'].'.');
    if (($_POST['return'] ?? '') === 'overview') { redirect('/admin/company/'.$cid); }
    redirect('/admin/company/'.$cid.'/inbox');
}

/* Connect/save a company mailbox from the standalone Overview mailbox card. */
function admin_company_mailbox_save(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $mb = company_imap_save_from_post($cid);
    if ($mb['status'] === 'error') {
        flash_set('error', 'Email NOT connected (credentials not saved): '.$mb['error']);
    } elseif ($mb['status'] === 'saved') {
        flash_set('success', 'Mailbox connected successfully.');
    } elseif ($mb['status'] === 'saved_unverified') {
        flash_set('success', 'Mailbox saved, but could not be verified from here right now ('.$mb['error'].'). It will work once the server can reach the mail host.');
    } else {
        flash_set('error', 'Enter the email URL, address and password to connect.');
    }
    redirect('/admin/company/'.$cid);
}

function admin_company_inbox(array $company): void {
    $cid = (int)$company['id'];
    layout_head($company['name'].' - Inbox'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'inbox');

    $imap = company_imap_settings($cid);
    if (!company_imap_configured($cid)) {
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-8 text-center" data-testid="inbox-not-configured">';
        echo '<h3 class="font-bold text-slate-800 mb-2">Mailbox not configured</h3>';
        echo '<p class="text-sm text-slate-500 mb-4">Add this company\'s email URL (IMAP host), email ID and password to read its emails here.</p>';
        echo '<a href="/admin/company/'.$cid.'" class="inline-block px-5 py-2.5 rounded-xl bg-brand-500 text-white font-semibold text-sm hover:bg-brand-600">Configure Mailbox</a>';
        echo '</div></main>'; layout_foot(); return;
    }

    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 25;

    echo '<div class="flex items-center justify-between gap-3 flex-wrap mb-4">';
    echo '<div class="min-w-0"><h3 class="font-bold text-slate-800">Inbox</h3><p class="text-xs text-slate-400 break-all" data-testid="inbox-mailbox">'.h($imap['user']).' &middot; '.h($imap['host'] ?: 'auto').'</p></div>';
    echo '<div class="flex items-center gap-2 flex-wrap">';
    auto_refresh_control('inbox-'.$cid, 30);
    $refreshQ = ($q !== '' ? ('?q='.urlencode($q).'&page='.$page) : ('?page='.$page)).'&fresh=1';
    echo '<a href="/admin/company/'.$cid.'/inbox'.$refreshQ.'" class="text-xs font-semibold px-3 py-1.5 rounded-full bg-brand-50 text-brand-600 hover:bg-brand-100" data-testid="inbox-refresh">&#8635; Refresh</a>';
    echo '<form method="post" action="/admin/company/'.$cid.'/inbox/disconnect" onsubmit="return confirm(\'Log out and disconnect this email from '.h(addslashes($company['name'])).'? You can reconnect any time.\')">'.csrf_field();
    echo '<button type="submit" data-testid="inbox-logout-btn" class="text-xs font-semibold px-3 py-1.5 rounded-full bg-rose-50 text-rose-600 hover:bg-rose-100">&#9211; Log out</button></form>';
    echo '</div>';
    echo '</div>';

    // Search bar
    echo '<form method="get" action="/admin/company/'.$cid.'/inbox" class="mb-4 flex items-center gap-2 flex-wrap">';
    echo '<div class="relative flex-1 min-w-[180px]"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">&#128269;</span>';
    echo '<input type="text" name="q" value="'.h($q).'" placeholder="Search sender, subject, text…" data-testid="inbox-search-input" class="w-full rounded-xl border border-slate-200 pl-9 pr-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<button type="submit" data-testid="inbox-search-btn" class="px-4 py-2.5 rounded-xl bg-brand-500 text-white text-sm font-semibold hover:bg-brand-600">Search</button>';
    if ($q !== '') { echo '<a href="/admin/company/'.$cid.'/inbox" data-testid="inbox-search-clear" class="px-3 py-2.5 rounded-xl bg-slate-100 text-slate-600 text-sm font-semibold hover:bg-slate-200">Clear</a>'; }
    echo '</form>';

    try {
        @session_write_close(); // read-only from here: never block the user's other tabs/clicks on IMAP
        // 20s cache per company/page/search: the page auto-refreshes, and several open tabs
        // would otherwise each log in to the mail server again and again.
        $cacheFile = inbox_cache_path($cid, $page, $q);
        $res = null;
        if (!isset($_GET['fresh']) && is_file($cacheFile) && time() - (int)filemtime($cacheFile) < 20) {
            $res = json_decode((string)file_get_contents($cacheFile), true) ?: null;
        }
        if ($res === null) {
            $client = imap_connect_for_company($cid, 12);
            $res = $client->listPage($page, $perPage, $q);
            $client->close();
            @file_put_contents($cacheFile, json_encode($res));
        }
    } catch (\Throwable $e) {
        echo '<div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3" data-testid="inbox-error">Could not open mailbox: '.h($e->getMessage()).'</div>';
        echo '</main>'; layout_foot(); return;
    }
    $messages = $res['items']; $total = $res['total']; $page = $res['page']; $pages = $res['pages'];

    // Bulk-action form wraps the whole list
    echo '<form method="post" action="/admin/company/'.$cid.'/inbox/action" id="inboxBulkForm">'.csrf_field();
    echo '<input type="hidden" name="q" value="'.h($q).'"><input type="hidden" name="page" value="'.$page.'">';

    // Toolbar: select-all + bulk buttons + count
    echo '<div class="flex items-center justify-between gap-3 mb-2 flex-wrap">';
    echo '<div class="flex items-center gap-2 flex-wrap">';
    echo '<label class="flex items-center gap-2 text-xs font-semibold text-slate-500 px-2"><input type="checkbox" id="inboxSelectAll" data-testid="inbox-select-all" class="h-4 w-4 rounded border-slate-300"> Select all</label>';
    echo '<button type="submit" name="action" value="mark_read" data-testid="inbox-mark-read-btn" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-slate-100 text-slate-700 hover:bg-slate-200">&#10003; Mark as read</button>';
    echo '<button type="submit" name="action" value="delete" data-testid="inbox-delete-btn" onclick="return confirm(\'Delete the selected email(s)? This cannot be undone.\')" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-100">&#128465; Delete</button>';
    echo '<span id="inboxSelCount" class="text-xs text-slate-400"></span>';
    echo '</div>';
    if ($total > 0) {
        $from = ($page - 1) * $perPage + 1;
        $to = min($total, $from + count($messages) - 1);
        echo '<div class="text-xs text-slate-500" data-testid="inbox-count">Showing '.$from.'&ndash;'.$to.' of '.$total.($q!==''?' result'.($total===1?'':'s'):'').'</div>';
    }
    echo '</div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="inbox-list">';
    if (!$messages) {
        echo '<p class="px-5 py-10 text-center text-slate-400 text-sm" data-testid="inbox-empty">'.($q!==''?'No emails match "'.h($q).'".':'This mailbox is empty.').'</p>';
    } else {
        echo '<table class="w-full text-sm pl-inbox"><tbody>';
        foreach ($messages as $m) {
            $unread = !$m['seen'];
            $rowCls = $unread ? 'bg-brand-50/40' : '';
            $wt = $unread ? 'font-bold text-slate-800' : 'font-medium text-slate-600';
            $from = $m['from_name'] !== '' ? $m['from_name'] : ($m['from_email'] ?: 'Unknown');
            $when = $m['date'] ? date('M j, H:i', $m['date']) : '';
            $url = '/admin/company/'.$cid.'/inbox/'.$m['seq'].($q!==''?'?q='.urlencode($q).'&page='.$page:'?page='.$page);
            echo '<tr class="border-t border-slate-50 hover:bg-slate-50 '.$rowCls.'" data-testid="inbox-row-'.$m['seq'].'">';
            echo '<td class="pl-5 pr-1 py-3 w-8"><input type="checkbox" name="uids[]" value="'.$m['uid'].'" data-testid="inbox-check-'.$m['uid'].'" class="inbox-check h-4 w-4 rounded border-slate-300" onclick="event.stopPropagation()"></td>';
            echo '<td class="px-1 py-3 w-2"><span class="inline-block h-2 w-2 rounded-full bg-brand-500 '.($unread?'':'opacity-0').'"></span></td>';
            echo '<td class="px-2 py-3 '.$wt.' max-w-[220px] break-words cursor-pointer" onclick="location.href=\''.$url.'\'">'.h($from).'</td>';
            echo '<td class="px-3 py-3 text-slate-600 cursor-pointer" onclick="location.href=\''.$url.'\'"><a href="'.$url.'" class="hover:underline '.($unread?'font-semibold text-slate-800':'').'" data-testid="inbox-subject-'.$m['seq'].'">'.h($m['subject']).'</a></td>';
            echo '<td class="px-5 py-3 text-right text-xs text-slate-400 whitespace-nowrap cursor-pointer" onclick="location.href=\''.$url.'\'">'.h($when).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
    echo '</form>';

    // Pagination
    if ($pages > 1) {
        $qs = function($p) use ($cid,$q){ return '/admin/company/'.$cid.'/inbox?'.($q!==''?'q='.urlencode($q).'&':'').'page='.$p; };
        echo '<div class="flex items-center justify-center gap-2 mt-4" data-testid="inbox-pagination">';
        if ($page > 1) { echo '<a href="'.$qs($page-1).'" data-testid="inbox-prev" class="px-3 py-1.5 rounded-lg bg-white border border-slate-200 text-sm font-semibold text-slate-600 hover:bg-slate-50">&larr; Prev</a>'; }
        echo '<span class="px-3 py-1.5 text-sm text-slate-500">Page '.$page.' of '.$pages.'</span>';
        if ($page < $pages) { echo '<a href="'.$qs($page+1).'" data-testid="inbox-next" class="px-3 py-1.5 rounded-lg bg-white border border-slate-200 text-sm font-semibold text-brand-600 hover:bg-brand-50">Next &rarr;</a>'; }
        echo '</div>';
    }

    // Select-all + selection count + gated auto-refresh (pauses while boxes are checked)
    echo '<script>(function(){
      var all=document.getElementById("inboxSelectAll");
      var boxes=function(){return Array.prototype.slice.call(document.querySelectorAll(".inbox-check"));};
      var cnt=document.getElementById("inboxSelCount");
      function upd(){var n=boxes().filter(function(b){return b.checked;}).length;cnt.textContent=n?(n+" selected"):"";if(all){all.checked=n>0&&n===boxes().length;}}
      if(all){all.addEventListener("change",function(){boxes().forEach(function(b){b.checked=all.checked;});upd();});}
      boxes().forEach(function(b){b.addEventListener("change",upd);});
      upd();
      setInterval(function(){if(document.visibilityState!=="hidden" && boxes().filter(function(b){return b.checked;}).length===0 && !(window.plBusy&&window.plBusy())){location.reload();}},60000);
    })();</script>';
    echo '<p class="text-center text-[11px] text-slate-300 mt-3" data-testid="inbox-autorefresh">&#8635; Auto-refreshing every 60s (paused while emails are selected)</p>';
    echo '</main>';
    layout_foot();
}

/* Inbox list cache (data/cache). Cleared whenever the mailbox is changed from the app. */
function inbox_cache_path(int $cid, int $page, string $q): string {
    $dir = DATA_DIR . '/cache';
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    return $dir . '/inbox-' . $cid . '-' . $page . '-' . md5($q) . '.json';
}
function inbox_cache_clear(int $cid): void {
    foreach (glob(DATA_DIR . '/cache/inbox-' . $cid . '-*.json') ?: [] as $f) { @unlink($f); }
}

function admin_company_inbox_action(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    inbox_cache_clear($cid);
    $action = (string)($_POST['action'] ?? '');
    $uids = array_map('intval', (array)($_POST['uids'] ?? []));
    $uids = array_values(array_filter($uids));
    $q = trim((string)($_POST['q'] ?? ''));
    $page = max(1, (int)($_POST['page'] ?? 1));
    $back = '/admin/company/'.$cid.'/inbox?'.($q!==''?'q='.urlencode($q).'&':'').'page='.$page;

    if (!$uids) { flash_set('error', 'Select at least one email first.'); redirect($back); }
    try {
        $client = imap_connect_for_company($cid, 12);
        if ($action === 'delete') {
            $client->deleteUids($uids);
            flash_set('success', count($uids).' email'.(count($uids)===1?'':'s').' deleted.');
        } elseif ($action === 'mark_read') {
            $client->markSeenUids($uids);
            flash_set('success', count($uids).' email'.(count($uids)===1?'':'s').' marked as read.');
        } else {
            flash_set('error', 'Unknown action.');
        }
        $client->close();
    } catch (\Throwable $e) {
        flash_set('error', 'Action failed: '.$e->getMessage());
    }
    redirect($back);
}

function admin_company_inbox_message(array $company, int $seq): void {
    $cid = (int)$company['id'];
    layout_head($company['name'].' - Message'); admin_topbar();
    echo '<main class="max-w-4xl mx-auto px-4 py-8">';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'inbox');
    $bq = trim((string)($_GET['q'] ?? '')); $bp = max(1,(int)($_GET['page'] ?? 1));
    $backUrl = '/admin/company/'.$cid.'/inbox?'.($bq!==''?'q='.urlencode($bq).'&':'').'page='.$bp;
    echo '<a href="'.$backUrl.'" class="inline-flex items-center text-sm text-slate-500 hover:text-slate-700 mb-4" data-testid="inbox-back">&larr; Back to Inbox</a>';

    if (!company_imap_configured($cid)) { echo '<p class="text-slate-400 text-sm">Mailbox not configured.</p></main>'; layout_foot(); return; }
    $imap = company_imap_settings($cid);
    try {
        @session_write_close();
        $client = imap_connect_for_company($cid, 12);
        $msg = $client->fetchMessage($seq);
        $client->close();
    } catch (\Throwable $e) {
        echo '<div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3" data-testid="inbox-msg-error">Could not open message: '.h($e->getMessage()).'</div></main>';
        layout_foot(); return;
    }

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="inbox-message">';
    echo render_inbox_message_html($msg, $cid, $seq);
    echo '</div></main>';
    layout_foot();
}

/* Shared renderer for a single email (header + attachments + body). Used by the
 * full inbox page and the All Emails preview pane. */
function render_inbox_message_html(array $msg, int $cid, int $seq): string {
    $h  = '<div class="px-6 py-5 border-b border-slate-100">';
    $h .= '<h2 class="text-lg font-bold text-slate-800 mb-2" data-testid="inbox-msg-subject">'.h((string)$msg['subject']).'</h2>';
    $h .= '<div class="text-sm text-slate-600"><span class="font-semibold">'.h((string)($msg['from_name'] ?: $msg['from_email'])).'</span>';
    if (($msg['from_email'] ?? '') !== '') $h .= ' <span class="text-slate-400">&lt;'.h((string)$msg['from_email']).'&gt;</span>';
    $h .= '</div>';
    if (($msg['to'] ?? '') !== '') $h .= '<div class="text-xs text-slate-400 mt-0.5">to '.h((string)$msg['to']).'</div>';
    if (!empty($msg['date'])) $h .= '<div class="text-xs text-slate-400 mt-0.5">'.h(date('D, M j, Y g:i A', (int)$msg['date'])).'</div>';
    if (!empty($msg['attachments'])) {
        $h .= '<div class="flex flex-wrap gap-2 mt-3" data-testid="inbox-msg-attachments">';
        foreach ($msg['attachments'] as $a) {
            $kb = $a['size'] >= 1024 ? number_format($a['size']/1024, 1).' KB' : $a['size'].' B';
            $url = '/admin/company/'.$cid.'/inbox/'.$seq.'/attachment/'.$a['index'];
            $h .= '<a href="'.$url.'" target="_blank" data-testid="inbox-attachment-'.$a['index'].'" class="inline-flex items-center gap-2 text-xs font-semibold px-3 py-2 rounded-lg bg-brand-50 text-brand-700 hover:bg-brand-100">&#128206; '.h((string)$a['name']).' <span class="text-slate-400 font-normal">'.$kb.'</span></a>';
        }
        $h .= '</div>';
    }
    $h .= '</div><div class="px-2 py-2">';
    if (!empty($msg['is_html'])) {
        $body = (string)$msg['content'];
        foreach ($msg['attachments'] ?? [] as $a) if (($a['cid'] ?? '') !== '') $body = str_ireplace('cid:'.$a['cid'], '/admin/company/'.$cid.'/inbox/'.$seq.'/attachment/'.$a['index'], $body); // inline images (logo) show in the preview
        $h .= '<iframe sandbox="allow-same-origin" class="w-full min-h-[420px] rounded-xl border border-slate-100 bg-white" srcdoc="'.h($body).'" data-testid="inbox-msg-body-html"></iframe>';
    } else {
        $h .= '<pre class="whitespace-pre-wrap break-words text-sm text-slate-700 font-sans px-4 py-3" data-testid="inbox-msg-body-text">'.h((string)$msg['content']).'</pre>';
    }
    $h .= '</div>';
    return $h;
}

/* Stream a single attachment from a message. */
function admin_inbox_attachment(array $company, int $seq, int $index): void {
    $cid = (int)$company['id'];
    if (!company_imap_configured($cid)) { http_response_code(404); echo 'Mailbox not configured.'; return; }
    try {
        @session_write_close();
        $client = imap_connect_for_company($cid, 12);
        $att = $client->fetchAttachment($seq, $index);
        $client->close();
    } catch (\Throwable $e) { http_response_code(502); echo 'Could not fetch attachment.'; return; }
    if ($att === null) { http_response_code(404); echo 'Attachment not found.'; return; }
    $name = preg_replace('/[\r\n"]/', '', (string)$att['name']) ?: 'attachment';
    header('Content-Type: ' . ($att['mime'] ?: 'application/octet-stream'));
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Content-Length: ' . strlen($att['bytes']));
    header('Cache-Control: private, no-store');
    echo $att['bytes'];
    exit;
}

/* All Emails: full single-message preview (loaded into the right-hand pane). */
function admin_emails_message_fragment(int $cid, int $seq): void {
    header('Content-Type: text/html; charset=utf-8');
    if (!company_imap_configured($cid)) { echo '<div class="p-6 text-sm text-slate-400">No mailbox connected.</div>'; return; }
    try {
        @session_write_close();
        $client = imap_connect_for_company($cid, 12);
        $msg = $client->fetchMessage($seq);
        $client->close();
    } catch (\Throwable $e) {
        echo '<div class="p-6 text-sm text-rose-600" data-testid="emails-msg-error">Could not open message: '.h($e->getMessage()).'</div>'; return;
    }
    echo '<div data-testid="emails-preview-message">'.render_inbox_message_html($msg, $cid, $seq).'</div>';
}

/* ---------------- Payment Links ---------------- */
/* Which tab (General / Specific) a link lives under. */
function link_tab_url(int $cid, string $kind): string {
    return '/admin/company/'.$cid.'/links'.($kind === 'specific' ? '/specific' : ($kind === 'sent' ? '/sent' : ''));
}
/* General / Specific / Sent-to-customers sub-tabs of Payment Links. */
function admin_link_subtabs(int $cid, string $active): void {
    $kc = ['general' => 0, 'specific' => 0, 'sent' => 0];
    link_send_sync_outside($cid);
    foreach (db()->query("SELECT COALESCE(link_kind,'general') k, COUNT(*) n FROM payment_links WHERE company_id=$cid AND COALESCE(expired_at,'')='' AND NOT EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1) GROUP BY 1")->fetchAll() as $r) {
        if ($r['k'] !== 'sent') $kc[$r['k'] === 'specific' ? 'specific' : 'general'] += (int)$r['n'];
    }
    $kc['sent'] = (int)db()->query("SELECT COUNT(*) FROM link_sends s WHERE s.company_id=$cid AND ".sql_send_unpaid('s'))->fetchColumn();
    $tabs = ['general' => 'General Payment Links', 'specific' => 'Specific Payment Links', 'sent' => '&#9993; Links Sent to Customers'];
    $hint = ['general' => 'The customer enters the amount on the checkout page.', 'specific' => 'Fixed-price links - the customer pays exactly the amount you set.', 'sent' => 'Only links still waiting for the customer (not opened, opened, declined, pending). Paid ones move to Portal Customers at once. Specific links you send yourself show up here as <b>Sent outside</b> once the customer tries to pay.'];
    echo '<div class="flex flex-wrap items-center gap-2 mb-5" data-testid="link-kind-tabs">';
    foreach ($tabs as $k => $label) {
        $cls = $k === $active ? 'bg-slate-900 text-white shadow-sm' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800';
        echo '<a href="'.h(link_tab_url($cid, $k)).'" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-bold transition-colors '.$cls.'" data-testid="link-kind-tab-'.$k.'">'.$label.' <span class="text-[11px] font-semibold opacity-70">('.$kc[$k].')</span></a>';
    }
    if ($active === 'specific') {
        $exp = (int)db()->query("SELECT COUNT(*) FROM payment_links WHERE company_id=$cid AND link_kind='specific' AND COALESCE(expired_at,'')<>''")->fetchColumn();
        $outN = (int)db()->query("SELECT COUNT(*) FROM link_sends s WHERE s.company_id=$cid AND s.outside=1 AND ".sql_send_unpaid('s'))->fetchColumn();
        $hint['specific'] = 'One-time fixed-price links - once paid, a link expires and is removed from here.'.($exp > 0 ? ' <span class="font-semibold text-emerald-600" data-testid="specific-expired-count">'.$exp.' paid &amp; expired</span> <a href="/admin/company/'.$cid.'/customers" class="underline">(see Customers)</a>' : '')
            .($outN > 0 ? ' <a href="'.h(link_tab_url($cid, 'sent')).'?f=outside" class="font-semibold text-indigo-600 underline" data-testid="specific-outside-count">'.$outN.' sent outside &amp; tried by the customer - now under Links Sent to Customers</a>' : '');
    }
    echo '<span class="text-xs text-slate-400 ml-1" data-testid="link-kind-hint">'.$hint[$active].'</span>';
    echo '</div>';
}
function link_tab_url_for(int $cid, int $lid): string {
    $st = db()->prepare("SELECT CASE WHEN EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1) THEN 'sent' ELSE COALESCE(link_kind,'general') END FROM payment_links WHERE id=? AND company_id=?");
    $st->execute([$lid, $cid]);
    return link_tab_url($cid, (string)($st->fetchColumn() ?: 'general'));
}

function admin_links_page(array $company, string $kind = 'general'): void {
    $cid = (int)$company['id'];
    $spec = $kind === 'specific';
    $ppOk = paypal_configured($cid);
    // Paid Specific links have expired and are no longer listed; ones sent outside and tried by the customer live under Links Sent to Customers.
    $lst = db()->prepare("SELECT * FROM payment_links WHERE company_id=? AND COALESCE(link_kind,'general')=? AND COALESCE(expired_at,'')='' AND NOT EXISTS (SELECT 1 FROM link_sends xs WHERE xs.link_id=payment_links.id AND xs.outside=1) ORDER BY created_at DESC");
    $lst->execute([$cid, $kind]);
    $links = $lst->fetchAll();
    $tabUrl = link_tab_url($cid, $kind);
    layout_head($company['name'].' - '.($spec ? 'Specific' : 'General').' Payment Links'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">';
    render_flashes();
    admin_company_header($company);
    company_tabs($company, 'links');
    admin_link_subtabs($cid, $kind);
    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">';
    // add form
    echo '<div class="lg:col-span-1"><div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 sticky top-20">';
    echo '<h3 class="font-bold text-slate-800 mb-4" data-testid="link-form-heading">Create '.($spec ? 'Specific' : 'General').' Payment Link</h3>';
    echo '<form method="post" action="/admin/company/'.$cid.'/links/add" class="space-y-3" data-testid="link-create-form">'.csrf_field();
    echo '<input type="hidden" name="link_kind" value="'.h($kind).'">';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">TITLE</label>
        <input name="title" required placeholder="'.h(['digital' => 'e.g. Microsoft Office Home 2024', 'ticket' => 'e.g. Flight NYC to LA', 'car' => 'e.g. SUV rental - 5 days'][company_niche($company)]).'" data-testid="link-title-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    if (niche_is_booking(company_niche($company))) {
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">DESCRIPTION <span class="text-slate-400 normal-case">(shown under the title on PayPal, the invoice &amp; receipt)</span></label>
            <textarea name="description" rows="2" maxlength="500" placeholder="'.(company_niche($company) === 'ticket' ? 'e.g. 2 adult tickets, NYC to LA, Dec 12' : 'e.g. SUV rental, 5 days, airport pick-up Dec 12').'" data-testid="link-description-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></textarea></div>';
        echo '<div class="rounded-xl bg-amber-50/70 border border-amber-100 px-3 py-2 text-xs text-slate-600" data-testid="link-niche-items-note">'.h(NICHES[company_niche($company)]).': PayPal, the invoice and the receipt show exactly this <b>title</b> with the <b>description</b> under it.</div>';
    } else {
        echo '<div class="rounded-xl bg-brand-50/60 border border-brand-100 px-3 py-2 text-xs text-slate-600">Invoice line items are generated automatically from this company\'s <a href="/admin/company/'.$cid.'" class="font-semibold text-brand-600 underline">Services</a> list (random items, count based on the amount).</div>';
    }
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">CURRENCY</label>'.str_replace('<select ', '<select onchange="plCurPick(this)" ', currency_select_html('currency', 'USD', 'link-currency-select', 'w-full rounded-xl border border-slate-200 px-3 py-2.5 bg-white focus:ring-2 focus:ring-brand-500 outline-none')).currency_hint_html('link-currency-hint')
        .($ppOk ? '<span class="hidden block mt-1 rounded-lg bg-sky-50 border border-sky-200 text-sky-800 text-[11px] px-2.5 py-1.5" id="linkCurPp" data-testid="link-currency-paypal-note"></span>' : '<span class="hidden block mt-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-700 text-[11px] px-2.5 py-1.5" id="linkCurNoPp" data-testid="link-currency-needs-paypal">&#9888; Set up PayPal for this company first - other currencies are paid through PayPal only.</span>').'</div>';
    echo currency_pick_js($ppOk ? paypal_held_currencies($cid) : null);
    if ($spec) echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">AMOUNT <span id="linkAmountCur" data-testid="link-amount-currency">(USD)</span></label>
        <input id="linkAmount" name="amount" type="number" step="0.01" min="0.5" placeholder="126.99" required data-testid="link-amount-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    else echo '<div class="rounded-xl bg-indigo-50 border border-indigo-100 px-3 py-2.5" data-testid="link-general-amount-note"><span class="block text-sm font-semibold text-indigo-700">Customer enters the amount</span><span class="block text-xs text-indigo-500/80">General links have no fixed price - the customer types the amount on the checkout page. For a fixed amount, use Specific Payment Links.</span></div>';
    // Optional access-code gate: protects the link from exposure / fake-card abuse.
    echo '<label class="flex items-start gap-2 cursor-pointer rounded-xl bg-slate-50 border border-slate-200 px-3 py-2.5">
        <input type="checkbox" name="passcode_on" value="1" id="passcodeChk" data-testid="link-passcode-toggle" class="mt-0.5 rounded" onchange="var w=document.getElementById(\'passcodeWrap\');var i=document.getElementById(\'passcodeInput\');w.classList.toggle(\'hidden\',!this.checked);i.disabled=!this.checked;i.required=this.checked;">
        <span><span class="block text-sm font-semibold text-slate-700">&#128274; Require an access code to open</span>
        <span class="block text-xs text-slate-400">Visitors must enter this code before the checkout appears. Great against exposed links & fraud testing.</span></span></label>';
    echo '<div id="passcodeWrap" class="hidden"><label class="block text-xs font-semibold text-slate-500 mb-1">ACCESS CODE</label>
        <input id="passcodeInput" name="passcode" value="36222" disabled maxlength="64" data-testid="link-passcode-input" placeholder="e.g. 36222" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 font-mono tracking-wide focus:ring-2 focus:ring-brand-500 outline-none">
        <span class="block text-[11px] text-slate-400 mt-1">Share this code only with the customer who should pay.</span></div>';
    // Payment method for this link - one option per CONFIGURED gateway, never combined.
    $cardGws = configured_card_gateway_accounts($cid);
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PAYMENT GATEWAY <span class="text-slate-400 font-normal">(this link uses only the account you pick)</span></label>';
    if (!$cardGws && !$ppOk) {
        echo '<div class="rounded-lg bg-amber-50 border border-amber-200 text-amber-700 text-[11px] px-2.5 py-2" data-testid="no-gateway-note">&#9888; No gateway is configured for this company\'s <b>'.h(strtoupper(company_mode($cid))).'</b> mode yet. <a href="/admin/company/'.$cid.'/gateway" class="font-semibold underline">Set up a gateway</a> first, then create links.</div>';
        echo '<input type="hidden" name="pay_method" value="all">';
    } else {
        echo '<select name="pay_method" data-testid="link-pay-method" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 bg-white focus:ring-2 focus:ring-brand-500 outline-none">';
        foreach ($cardGws as $k => $label) {
            echo '<option value="'.h($k).'" data-testid="pm-opt-'.h(str_replace(':', '-', $k)).'">'.h($label).'</option>';
        }
        if ($ppOk) {
            echo '<option value="paypal" data-testid="pm-opt-paypal">PayPal &ndash; Pay with Card</option>';
            echo '<option value="paypal_express" data-testid="pm-opt-paypal-express">PayPal &ndash; Pay with PayPal</option>';
        }
        echo '</select>';
        echo '<span class="block text-[11px] text-slate-400 mt-1">Each configured gateway account appears separately (e.g. two Authorize.Net merchants). The customer pays through exactly this account. Add more on the <a href="/admin/company/'.$cid.'/gateway/card" class="underline font-semibold">Card Payment API</a> page.</span>';
        if (!$ppOk) echo '<div class="mt-2 rounded-lg bg-slate-50 border border-slate-200 text-slate-500 text-[11px] px-2.5 py-2" data-testid="paypal-not-configured-note">PayPal options appear once PayPal is configured for <b>'.h(strtoupper(company_mode($cid))).'</b> mode.</div>';
    }
    echo '</div>';
    // Owner: a link can belong to a staff user -> payments through it are tagged with their prefix.
    $staffHere = db()->prepare('SELECT u.id, u.username, u.name FROM staff_users u JOIN staff_companies sc ON sc.staff_id=u.id WHERE sc.company_id=? AND u.enabled=1 ORDER BY u.username');
    $staffHere->execute([$cid]);
    $staffRows = $staffHere->fetchAll();
    $pmapAll = prefix_code_map();
    if ($staffRows) {
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">BELONGS TO STAFF USER <span class="text-slate-400 font-normal">(optional - sales through this link are tagged to their prefix)</span></label>';
        echo '<select name="staff_id" data-testid="link-staff-owner" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 bg-white focus:ring-2 focus:ring-brand-500 outline-none"><option value="0">&mdash; Company link (no user) &mdash;</option>';
        foreach ($staffRows as $su) { $spid = staff_prefix_ids((int)$su['id'])[0] ?? 0; echo '<option value="'.(int)$su['id'].'">'.h($su['username']).($su['name'] ? ' - '.h($su['name']) : '').(isset($pmapAll[$spid]) ? ' (prefix '.h($pmapAll[$spid]).')' : '').'</option>'; }
        echo '</select></div>';
    }
    echo '<button class="w-full rounded-xl bg-brand-500 text-white font-semibold py-2.5 hover:bg-brand-600" data-testid="link-create-submit">Create Link</button>';
    echo '</form></div></div>';
    // list
    $ownerMap = [];
    foreach (db()->query('SELECT id, username FROM staff_users')->fetchAll() as $su) $ownerMap[(int)$su['id']] = $su['username'];
    echo '<div class="lg:col-span-2 space-y-3" data-testid="link-list-'.h($kind).'">';
    if (!$links) echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400 text-sm" data-testid="link-list-empty">No '.($spec ? 'specific' : 'general').' payment links yet. Create one on the left.</div>';
    foreach ($links as $l) {
        $isOpen = (int)($l['open_amount'] ?? 0) === 1;
        $url = base_url().'/'.$company['slug'].'/'.$l['token'];
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 flex flex-col gap-3" data-testid="admin-link-'.(int)$l['id'].'">';
        echo '<div class="min-w-0">';
        echo '<div class="flex flex-wrap items-center gap-x-2 gap-y-1">';
        echo '<h4 class="font-bold text-slate-800 min-w-0 break-words mr-1">'.h($l['title']).'</h4>';
        echo $l['active'] ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold whitespace-nowrap">ACTIVE</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-400 font-bold whitespace-nowrap">OFF</span>';
        if ($isOpen) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 font-bold whitespace-nowrap">OPEN AMOUNT</span>';
        if (!currency_is_usd((string)$l['currency'])) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold whitespace-nowrap" data-testid="link-currency-badge-'.(int)$l['id'].'" title="Paid through PayPal only; counted in USD at PayPal\'s rate">'.h(strtoupper((string)$l['currency'])).'</span>';
        if ($spec) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-violet-100 text-violet-700 font-bold whitespace-nowrap" data-testid="link-onetime-'.(int)$l['id'].'" title="Expires and leaves this list once it is paid">ONE-TIME</span>';
        $lsid = (int)($l['staff_id'] ?? 0); $lpid = (int)($l['prefix_id'] ?? 0);
        if ($lsid > 0 || $lpid > 0) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-brand-50 text-brand-700 font-bold whitespace-nowrap inline-flex items-center gap-1" data-testid="link-owner-'.(int)$l['id'].'" title="Payments through this link are tagged to this prefix">&#128100; '.h($ownerMap[$lsid] ?? 'staff').(isset($pmapAll[$lpid]) ? ' &middot; '.h($pmapAll[$lpid]) : '').'</span>';
        $pm = (string)($l['pay_method'] ?? 'all');
        $pmBadges = [
            'nmi'=>['NMI','bg-violet-100 text-violet-700'],'stripe'=>['STRIPE','bg-indigo-100 text-indigo-700'],
            'authnet'=>['AUTHORIZE.NET','bg-blue-100 text-blue-700'],'quickbooks'=>['QUICKBOOKS','bg-green-100 text-green-700'],
            'custom'=>['CUSTOM','bg-slate-200 text-slate-700'],'paypal'=>['PAYPAL · CARD','bg-sky-100 text-sky-700'],
            'paypal_express'=>['PAYPAL','bg-sky-100 text-sky-700'],
        ];
        if (isset($pmBadges[$pm])) {
            $acctTxt = in_array($pm, GW_CARD_PROVIDERS, true) ? order_gateway_account_label(['gateway' => $pm, 'company_id' => $cid, 'gw_account_id' => (int)($l['gw_account_id'] ?? 0)]) : '';
            echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full '.$pmBadges[$pm][1].' font-bold max-w-full break-words" data-testid="link-badge-'.$pm.'" title="'.h(link_gateway_label($l)).'">'.$pmBadges[$pm][0].($acctTxt !== '' ? ' · '.h($acctTxt) : '').'</span>';
        }
        if ((int)($l['passcode_on'] ?? 0) === 1 && trim((string)($l['passcode'] ?? '')) !== '') echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold inline-flex items-center gap-1 whitespace-nowrap" data-testid="link-badge-passcode-'.$l['id'].'" title="Protected by an access code">&#128274; CODE</span>';
        echo '</div>';
        if (!empty($l['description'])) echo '<p class="text-xs text-slate-400 mt-0.5 break-words">'.h($l['description']).'</p>';
        echo $isOpen
            ? '<p class="text-indigo-600 font-extrabold">Customer enters amount'.(currency_is_usd((string)$l['currency']) ? '' : ' in '.h(strtoupper((string)$l['currency']))).'</p>'
            : '<p class="text-brand-600 font-extrabold">'.money((float)$l['amount'], $l['currency']).'</p>';
        echo '<div class="mt-1 flex items-center gap-2"><textarea readonly rows="1" data-autosize onclick="this.select()" class="text-xs text-slate-500 bg-slate-50 rounded-lg px-2 py-1 w-full max-w-md min-w-0 font-mono resize-none overflow-hidden break-all leading-snug align-middle" data-testid="link-url-'.(int)$l['id'].'">'.h($url).'</textarea>';
        echo '<button type="button" onclick="navigator.clipboard.writeText(\''.h($url).'\');this.textContent=\'Copied!\'" data-testid="link-copy-'.(int)$l['id'].'" class="text-xs font-semibold text-brand-600 whitespace-nowrap">Copy</button></div>';
        echo '</div>';
        echo '<div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-slate-100 pt-3" data-testid="link-actions-'.(int)$l['id'].'">';
        if ($l['active']) echo '<a href="'.h(link_tab_url($cid, 'sent')).'?link='.(int)$l['id'].'" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-2.5 py-1.5 text-xs font-bold text-white hover:bg-slate-700" data-testid="link-send-to-customer-'.(int)$l['id'].'">&#9993; Send to customer</a>';
        echo '<a href="'.$url.'" target="_blank" class="text-xs font-semibold text-slate-500 hover:text-brand-600">Open &#8599;</a>';
        echo '<form method="post" action="/admin/company/'.$cid.'/links/'.$l['id'].'/toggle">'.csrf_field().'<button class="text-xs font-semibold text-slate-500 hover:text-amber-600">'.($l['active']?'Disable':'Enable').'</button></form>';
        echo admin_link_gateway_edit($company, $l);
        echo admin_link_passcode_edit($company, $l, $tabUrl);
        echo '<form method="post" action="/admin/company/'.$cid.'/links/'.$l['id'].'/delete" onsubmit="return confirm(\'Delete this link?\')">'.csrf_field().'<button class="text-slate-300 hover:text-rose-500" title="Delete this link" aria-label="Delete this link" data-testid="link-delete-'.(int)$l['id'].'">&#128465;</button></form>';
        echo '</div>';
        echo '</div>';
    }
    echo '</div></div></main>';
    echo '<script>document.addEventListener("click",function(e){document.querySelectorAll("details[data-testid^=link-passcode-details-][open]").forEach(function(d){if(!d.contains(e.target))d.open=false;});});document.addEventListener("keydown",function(e){if(e.key==="Escape")document.querySelectorAll("details[data-testid^=link-passcode-details-][open]").forEach(function(d){d.open=false;});});</script>';
    echo services_ai_js();
    layout_foot();
}

/* Inline dropdown on each link row to switch its gateway without recreating it.
 * Lists each configured gateway (separate) + PayPal options when configured. */
function admin_link_gateway_edit(array $company, array $l): string {
    $cid = (int)$company['id'];
    $cur = link_method_key($l);
    $opts = currency_is_usd((string)($l['currency'] ?? 'USD')) ? configured_card_gateway_accounts($cid) : []; // non-USD links: PayPal only
    if (paypal_configured($cid)) { $opts['paypal'] = 'PayPal - Card'; $opts['paypal_express'] = 'PayPal - PayPal'; }
    if (!$opts) return '';
    // Ensure the current selection is always visible even if now unconfigured.
    if (!isset($opts[$cur])) $opts = [$cur => link_gateway_label($l).' (current)'] + $opts;
    $o = '<form method="post" action="/admin/company/'.$cid.'/links/'.$l['id'].'/gateway" data-testid="link-gateway-form-'.$l['id'].'">'.csrf_field();
    $o .= '<select name="pay_method" onchange="this.form.submit()" data-testid="link-gateway-select-'.$l['id'].'" class="max-w-[22rem] truncate text-xs font-semibold text-slate-600 rounded-lg border border-slate-200 bg-white px-2 py-1.5 outline-none focus:ring-2 focus:ring-brand-500 cursor-pointer" title="Change this link\'s gateway">';
    foreach ($opts as $k => $label) {
        $o .= '<option value="'.h($k).'"'.($k === $cur ? ' selected' : '').'>'.h($label).'</option>';
    }
    $o .= '</select></form>';
    return $o;
}

function admin_link_set_gateway(array $company, int $lid): void {
    csrf_check();
    $cid = (int)$company['id'];
    $pm = (string)($_POST['pay_method'] ?? '');
    $v = pay_method_validate($cid, $pm);
    if ($v === null) { flash_set('error', 'That gateway account is not configured for this company.'); redirect(link_tab_url_for($cid, $lid)); }
    [$valid, $acct] = $v;
    $lc = db()->prepare('SELECT currency FROM payment_links WHERE id=? AND company_id=?'); $lc->execute([$lid, $cid]);
    $lcur = (string)($lc->fetchColumn() ?: 'USD');
    if (!currency_is_usd($lcur) && !in_array($valid, ['paypal', 'paypal_express'], true)) { flash_set('error', 'This is a '.$lcur.' link - it can only be paid through PayPal.'); redirect(link_tab_url_for($cid, $lid)); }
    db()->prepare('UPDATE payment_links SET pay_method=?, gw_account_id=? WHERE id=? AND company_id=?')->execute([$valid, $acct, $lid, $cid]);
    flash_set('success', 'Link gateway changed to '.link_gateway_label(['pay_method' => $valid, 'gw_account_id' => $acct, 'company_id' => $cid]).'.');
    redirect(link_tab_url_for($cid, $lid));
}

function admin_link_passcode_edit(array $company, array $l, string $back = ''): string {
    $cid = (int)$company['id'];
    $on = (int)($l['passcode_on'] ?? 0) === 1 && trim((string)($l['passcode'] ?? '')) !== '';
    $code = h((string)($l['passcode'] ?? ''));
    $o  = '<details class="relative" data-testid="link-passcode-details-'.$l['id'].'">';
    $o .= '<summary class="list-none cursor-pointer inline-flex items-center gap-1 text-xs font-semibold '.($on?'text-amber-600':'text-slate-500').' hover:text-amber-600 select-none rounded-lg border '.($on?'border-amber-200 bg-amber-50':'border-slate-200 bg-white').' px-2 py-1" title="Access-code protection">&#128274; '.($on?'Code on':'Code').'</summary>';
    $o .= '<form method="post" action="/admin/company/'.$cid.'/links/'.$l['id'].'/passcode" class="absolute right-0 z-30 mt-2 w-64 max-w-[calc(100vw-2.5rem)] max-sm:fixed max-sm:inset-x-4 max-sm:w-auto max-sm:max-w-none rounded-xl border border-slate-200 bg-white shadow-xl p-3.5 space-y-3 text-left" data-testid="link-passcode-form-'.$l['id'].'">'.csrf_field();
    if ($back !== '') $o .= '<input type="hidden" name="back" value="'.h($back).'">';
    $o .= '<p class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Access code protection</p>';
    $o .= '<label class="flex items-center gap-2 text-xs font-semibold text-slate-700"><input type="checkbox" name="passcode_on" value="1" '.($on?'checked':'').' data-testid="link-passcode-row-toggle-'.$l['id'].'" class="rounded"> Require an access code</label>';
    $o .= '<input name="passcode" value="'.($code!==''?$code:'36222').'" maxlength="64" placeholder="e.g. 36222" data-testid="link-passcode-row-input-'.$l['id'].'" class="w-full rounded-lg border border-slate-200 px-2.5 py-2 text-sm font-mono tracking-widest outline-none focus:ring-2 focus:ring-brand-500">';
    $o .= '<button class="w-full rounded-lg bg-brand-500 text-white text-xs font-bold py-2 hover:bg-brand-600" data-testid="link-passcode-save-'.$l['id'].'">Save</button>';
    $o .= '</form></details>';
    return $o;
}

function admin_link_set_passcode(array $company, int $lid): void {
    csrf_check();
    $cid = (int)$company['id'];
    $back = (string)($_POST['back'] ?? '');
    if (!str_starts_with($back, '/admin/') || str_contains($back, "\n")) $back = '/admin/company/'.$cid.'/links';
    $on = isset($_POST['passcode_on']) ? 1 : 0;
    $code = trim((string)($_POST['passcode'] ?? ''));
    if ($on && $code === '') { flash_set('error','Enter an access code, or untick "Require an access code".'); redirect($back); }
    db()->prepare('UPDATE payment_links SET passcode_on=?, passcode=? WHERE id=? AND company_id=?')->execute([$on, ($on ? $code : null), $lid, $cid]);
    flash_set('success', $on ? 'Access code enabled for this link.' : 'Access code removed from this link.');
    redirect($back);
}

function admin_link_add(array $company): void {
    csrf_check();
    $title = trim((string)($_POST['title'] ?? ''));
    $kind = (string)($_POST['link_kind'] ?? '') === 'specific' ? 'specific' : 'general';
    $back = link_tab_url((int)$company['id'], $kind);
    // General links: the customer always enters the amount. Specific links: always a fixed price.
    $open = $kind === 'general' ? 1 : 0;
    $amount = (float)($_POST['amount'] ?? 0);
    if ($title === '') { flash_set('error','A title is required.'); redirect($back); }
    if (!$open && $amount <= 0) { flash_set('error', 'Enter a valid amount for this specific link.'); redirect($back); }
    if ($open) $amount = 0;
    $pmRaw = (string)($_POST['pay_method'] ?? 'all');
    $cid = (int)$company['id'];
    $pmv = pay_method_validate($cid, $pmRaw);
    if ($pmv === null) { flash_set('error', 'That gateway account is not configured for this company - pick one from the list.'); redirect($back); }
    [$payMethod, $gwAcct] = $pmv;
    $curRaw = strtoupper(trim((string)($_POST['currency'] ?? 'USD')));
    if (!currency_valid($curRaw)) { flash_set('error', 'Pick a currency from the list.'); redirect($back); }
    $cpm = currency_pay_method($cid, $curRaw, $payMethod, $gwAcct);
    if ($cpm === null) { flash_set('error', $curRaw.' links are paid through PayPal only - set up PayPal for this company first, or use USD.'); redirect($back); }
    [$payMethod, $gwAcct] = $cpm;
    if (!$open) $amount = round($amount, currency_decimals($curRaw));
    if (!$open && $amount <= 0) { flash_set('error', 'Enter a valid amount for this specific link.'); redirect($back); }
    $stmt = db()->prepare('INSERT INTO payment_links (company_id, token, title, description, amount, currency, active, open_amount, pay_method, gw_account_id, passcode_on, passcode, prefix_id, staff_id, created_at, link_kind) VALUES (?,?,?,?,?,?,1,?,?,?,?,?,?,?,?,?)');
    $pcOn = isset($_POST['passcode_on']) ? 1 : 0;
    $pc = trim((string)($_POST['passcode'] ?? ''));
    if ($pcOn && $pc === '') { $pcOn = 0; }
    // Optional owner: a staff user assigned to this company -> link carries their prefix.
    $ownerSid = (int)($_POST['staff_id'] ?? 0); $ownerPid = 0;
    if ($ownerSid > 0) {
        if (!staff_can_company($ownerSid, $cid)) { $ownerSid = 0; }
        else { $ownerPid = staff_primary_prefix_id($ownerSid); }
    }
    $stmt->execute([$company['id'], rand_token(6), $title, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500), $amount, $curRaw, $open, $payMethod, $gwAcct, $pcOn, ($pcOn ? $pc : null), ($ownerPid > 0 ? $ownerPid : null), ($ownerSid > 0 ? $ownerSid : null), gmdate('c'), $kind]);
    $pmMsg = $payMethod !== 'all' ? (link_gateway_label(['pay_method' => $payMethod, 'gw_account_id' => $gwAcct, 'company_id' => $cid]).' payment link created.') : ($open ? 'Open-amount payment link created.' : 'Payment link created.');
    if ($kind === 'specific') $pmMsg = 'Specific payment link created ('.money($amount, $curRaw).'). '.$pmMsg;
    elseif (!currency_is_usd($curRaw)) $pmMsg = 'General '.$curRaw.' link created - paid through '.link_gateway_label(['pay_method' => $payMethod, 'gw_account_id' => $gwAcct, 'company_id' => $cid]).'.'.($ownerSid > 0 ? ' Payments through it are tagged to prefix '.(prefix_code_map()[$ownerPid] ?? '').'.' : '');
    if ($ownerSid > 0) { $pm = prefix_code_map(); $pmMsg .= ' Payments through it are tagged to prefix '.($pm[$ownerPid] ?? '').'.'; }
    flash_set('success', $pmMsg);
    if (!currency_is_usd($curRaw)) flash_set('info', paypal_currency_setup_note($curRaw, paypal_held_currencies($cid)));
    redirect($back);
}
function admin_link_delete(array $company, int $lid): void {
    csrf_check();
    $back = link_tab_url_for((int)$company['id'], $lid);
    db()->prepare('DELETE FROM payment_links WHERE id=? AND company_id=?')->execute([$lid, $company['id']]);
    flash_set('success','Link deleted.'); redirect($back);
}
function admin_link_toggle(array $company, int $lid): void {
    csrf_check();
    db()->prepare('UPDATE payment_links SET active = 1 - active WHERE id=? AND company_id=?')->execute([$lid, $company['id']]);
    redirect(link_tab_url_for((int)$company['id'], $lid));
}

/* ---------------- Gateway settings (screenshot 2) ---------------- */

function toggle_switch(string $name, bool $on): string {
    $out = '<label class="relative inline-block w-12 h-7 cursor-pointer shrink-0">';
    $out .= '<input type="checkbox" name="'.$name.'" value="1" class="peer sr-only" '.($on?'checked':'').'>';
    $out .= '<span class="absolute inset-0 rounded-full bg-slate-300 peer-checked:bg-emerald-500 transition"></span>';
    $out .= '<span class="absolute left-1 top-1 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span></label>';
    return $out;
}

function cred_input(string $name, string $label, string $current, bool $secret): string {
    $ph = $secret && $current !== '' ? 'Saved: ' . mask_secret($current) . ' - leave blank to keep' : 'Enter '.strtolower($label);
    $val = $secret ? '' : h($current);
    $type = $secret ? 'password' : 'text';
    return '<div><label class="block text-xs font-semibold text-slate-500 mb-1">'.h($label).'</label>
        <input type="'.$type.'" name="'.h($name).'" value="'.$val.'" placeholder="'.h($ph).'" autocomplete="off"
        class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
}

function webhook_row(string $label, string $url, string $logUrl = '', string $testGw = '', int $cid = 0, int $acct = 0): string {
    $test = '';
    $tid = $testGw.($acct > 0 ? '-a'.$acct : '');
    if ($testGw !== '' && $cid > 0) {
        $test = '<button type="button" onclick="plWebhookTest(this,\''.h($testGw).'\','.$acct.')" data-testid="webhook-test-btn-'.h($tid).'" class="rounded-lg bg-slate-800 text-white px-2.5 py-1 font-semibold hover:bg-slate-700" title="Signs a sample '.h($label).' event with the key saved here and sends it to this URL - exactly like the gateway would">Send test event</button>';
    }
    return '<div class="flex items-center gap-2 flex-wrap"><span class="w-24 shrink-0 text-slate-500">'.h($label).'</span>
        <textarea readonly rows="1" data-autosize onclick="this.select()" class="flex-1 min-w-0 bg-white border border-slate-200 rounded-lg px-2 py-1 font-mono text-[11px] resize-none overflow-hidden break-all leading-snug align-middle" style="flex-basis:10rem">'.h($url).'</textarea>
        <button type="button" onclick="navigator.clipboard.writeText(\''.h($url).'\');this.textContent=\'Copied\'" class="text-brand-600 font-semibold">Copy</button>
        <a href="'.h($url).'" target="_blank" rel="noopener" class="text-slate-500 hover:text-brand-600 font-semibold" title="Open the endpoint status page">Check</a>'
        .($logUrl !== '' ? '<a href="'.h($logUrl).'" class="text-slate-500 hover:text-brand-600 font-semibold" data-testid="webhook-log-link" title="Every webhook received for this company">Log</a>' : '')
        .$test.'</div>'
        .($test !== '' ? '<div data-testid="webhook-test-result-'.h($tid).'" class="hidden mt-2 rounded-lg border px-3 py-2 text-[11px] leading-relaxed"></div>' : '');
}

/* "Send test event": build + sign a harmless sample notification with the key saved for the
 * current mode. The BROWSER then posts it to the public webhook URL (so the request really comes
 * from outside, through DNS/SSL/routing - exactly the path the gateway uses) and asks
 * /webhooks/test/check whether the log recorded it as Delivered. Keys never leave the server. */
function admin_webhook_test_sign(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $gw = (string)($body['gateway'] ?? '');
    $acct = (int)($body['acct'] ?? 0);
    if ($acct > 0 && !gw_account_get($cid, $acct)) json_out(['ok' => false, 'error' => 'Unknown gateway account.']);
    gw_account_use($acct);
    $mode = gw_mode($cid);
    $urlSuffix = $acct > 0 ? '/a' . $acct : '';
    $eid = 'farepay-test-' . bin2hex(random_bytes(6));
    if ($gw === 'authnet') {
        $key = trim((string)gws_get($cid, 'authnet_signature_key_' . $mode, ''));
        if ($key === '') json_out(['ok' => false, 'error' => 'No Authorize.Net Signature Key is saved for ' . $mode . ' mode. Create one in Authorize.Net (Account > API Credentials & Keys), paste it above and Save first.']);
        $payload = json_encode(['notificationId' => $eid, 'eventType' => 'net.authorize.payment.authcapture.created', 'eventDate' => gmdate('Y-m-d\TH:i:s\Z'), 'webhookId' => 'farepay-self-test',
            'payload' => ['responseCode' => 1, 'authCode' => 'TEST', 'avsResponse' => 'Y', 'authAmount' => 1.00, 'entityName' => 'transaction', 'id' => 'FAREPAY-TEST']]);
        $sig = 'sha512=' . strtoupper(hash_hmac('sha512', $payload, $key));
        json_out(['ok' => true, 'event_id' => $eid, 'mode' => $mode, 'url' => base_url() . '/webhook/authnet/' . $company['slug'] . $urlSuffix,
            'headers' => ['Content-Type' => 'application/json', 'X-ANET-Signature' => $sig], 'body' => $payload, 'gateway_label' => 'Authorize.Net']);
    }
    if ($gw === 'nmi') {
        $key = trim((string)gws_get($cid, 'nmi_webhook_key_' . $mode, ''));
        if ($key === '') json_out(['ok' => false, 'error' => 'No NMI Webhook Signing Key is saved for ' . $mode . ' mode. Add the webhook in NMI (Settings > Webhooks), paste its Signing Key above and Save first.']);
        $payload = json_encode(['event_id' => $eid, 'event_type' => 'transaction.sale.success', 'event_body' => ['merchant' => ['id' => 'farepay-self-test'], 'transaction_id' => 'FAREPAY-TEST', 'order_id' => 'farepay-test',
            'condition' => 'pendingsettlement', 'action' => ['action_type' => 'sale', 'amount' => '1.00', 'success' => '1', 'response_text' => '' . brand_name() . ' test event']]]);
        $nonce = bin2hex(random_bytes(8));
        $sig = 't=' . $nonce . ',s=' . hash_hmac('sha256', $nonce . '.' . $payload, $key);
        json_out(['ok' => true, 'event_id' => $eid, 'mode' => $mode, 'url' => base_url() . '/webhook/nmi/' . $company['slug'] . $urlSuffix,
            'headers' => ['Content-Type' => 'application/json', 'Webhook-Signature' => $sig], 'body' => $payload, 'gateway_label' => 'NMI']);
    }
    json_out(['ok' => false, 'error' => 'Test events are available for Authorize.Net and NMI.']);
}
function admin_webhook_test_check(array $company): void {
    $cid = (int)$company['id'];
    $eid = (string)($_GET['eid'] ?? '');
    $st = db()->prepare('SELECT gateway, event_type, status, note, received_at FROM webhook_log WHERE company_id=? AND event_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$cid, $eid]);
    $row = $st->fetch();
    json_out(['ok' => true, 'found' => (bool)$row, 'row' => $row ?: null]);
}

/* ================= Webhook Log (recent received events per company) ================= */
function admin_webhooks_page(array $company): void {
    $cid = (int)$company['id'];
    $st = db()->prepare('SELECT * FROM webhook_log WHERE company_id=? ORDER BY id DESC LIMIT 100');
    $st->execute([$cid]);
    $rows = $st->fetchAll();

    layout_head($company['name'].' - Webhook Log'); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8" data-testid="webhook-log-page">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'webhooks');

    echo '<div class="mb-4 flex flex-wrap items-start justify-between gap-3"><div><h2 class="text-lg font-extrabold text-slate-800 flex items-center gap-2">&#128225; Webhook Log</h2>
        <p class="text-sm text-slate-500">Every request that reached this company\'s webhook URLs - real gateway deliveries <b>and</b> anything else that knocked on the door.</p></div>';
    if ($rows) {
        echo '<form method="post" action="/admin/company/'.$cid.'/webhooks/clear" onsubmit="return confirm(\'Clear the webhook log for this company? Orders and payments are not affected.\')">'.csrf_field()
            .'<button class="rounded-xl border border-slate-200 bg-white text-slate-600 text-xs font-semibold px-3 py-2 hover:bg-slate-50" data-testid="webhook-log-clear-btn">Clear log</button></form>';
    }
    echo '</div>';
    echo '<div class="rounded-xl border border-slate-200 bg-white px-4 py-3 mb-5 text-xs text-slate-600 leading-relaxed" data-testid="webhook-log-legend">'
        .'<span class="font-semibold text-emerald-700">&#10003; Delivered</span> = signed by your gateway with the key saved here and applied. &nbsp;'
        .'<span class="font-semibold text-rose-700">&#9888; Invalid</span> = the request was <b>not</b> signed with your Signature / Signing Key (unsigned test calls, QA probes, bots or a key mismatch) and ' . brand_name() . ' <b>rejected it - which is the correct, safe behaviour</b>. A genuine Authorize.Net / NMI delivery always shows as Delivered; if one ever shows Invalid, re-paste the Signature Key from the gateway portal. &nbsp;'
        .'<span class="font-semibold text-amber-700">&#8635; Duplicate</span> = the gateway re-sent an event we already applied (ignored).</div>';

    // Quick counts
    $counts = ['ok'=>0,'invalid'=>0,'duplicate'=>0,'no_company'=>0,'error'=>0,'unmatched'=>0];
    foreach ($rows as $r) { $s=(string)$r['status']; if(isset($counts[$s])) $counts[$s]++; }
    echo '<div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-5">';
    echo webhook_stat('Delivered', (string)$counts['ok'], 'emerald');
    echo webhook_stat('Invalid signature', (string)$counts['invalid'], 'rose');
    echo webhook_stat('Duplicates', (string)$counts['duplicate'], 'amber');
    echo webhook_stat('Errors', (string)$counts['error'], $counts['error'] > 0 ? 'rose' : 'slate');
    echo webhook_stat('Unmatched', (string)($counts['no_company'] + $counts['unmatched']), 'slate');
    echo '</div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">';
    echo '<div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between"><h3 class="font-bold text-slate-800">Recent events</h3><span class="text-xs text-slate-400" data-testid="webhook-log-count">'.count($rows).' shown</span></div>';
    if (!$rows) {
        echo '<p class="px-5 py-10 text-center text-slate-400 text-sm" data-testid="webhook-log-empty">No webhooks received yet. Configure the webhook URL in your gateway dashboard and events will appear here automatically.</p>';
    } else {
        echo '<div class="overflow-x-auto"><table class="w-full text-sm pl-cards"><thead class="text-xs text-slate-400 uppercase bg-slate-50"><tr>
            <th class="text-left px-5 py-2.5">Received</th><th class="text-left px-3">Gateway</th><th class="text-left px-3">Event</th><th class="text-left px-3">Status</th><th class="text-left px-5">Notes</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $badge = webhook_status_badge((string)$r['status']);
            $ts = strtotime((string)$r['received_at']);
            echo '<tr class="border-t border-slate-50" data-testid="webhook-row">';
            echo '<td class="px-5 py-3 text-slate-500 whitespace-nowrap">'.h($ts ? date('M j, Y H:i', $ts) : (string)$r['received_at']).'</td>';
            echo '<td class="px-3">'.gateway_badge((string)$r['gateway']).'</td>';
            echo '<td class="px-3 text-slate-600 font-mono text-xs">'.h((string)($r['event_type'] ?: '-')).'</td>';
            echo '<td class="px-3">'.$badge.'</td>';
            echo '<td class="px-5 text-xs text-slate-500">'.h((string)($r['note'] ?: '')).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div></main>'; layout_foot();
}
function admin_webhooks_clear(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    db()->prepare('DELETE FROM webhook_log WHERE company_id=?')->execute([$cid]);
    flash_set('success', 'Webhook log cleared. New deliveries will appear here as they arrive.');
    redirect('/admin/company/'.$cid.'/webhooks');
}
function webhook_stat(string $label, string $value, string $color): string {
    $map = ['emerald'=>'text-emerald-600','rose'=>'text-rose-600','amber'=>'text-amber-600','slate'=>'text-slate-500'];
    $c = $map[$color] ?? 'text-slate-600';
    return '<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-4"><div class="text-2xl font-extrabold '.$c.'">'.h($value).'</div><div class="text-xs text-slate-400 font-semibold uppercase mt-0.5">'.h($label).'</div></div>';
}
function webhook_status_badge(string $status): string {
    $map = [
        'ok' => ['bg-emerald-100 text-emerald-700', '&#10003; Delivered'],
        'invalid' => ['bg-rose-100 text-rose-700', '&#9888; Invalid'],
        'duplicate' => ['bg-amber-100 text-amber-700', '&#8635; Duplicate'],
        'no_company' => ['bg-slate-100 text-slate-500', 'Unmatched'],
        'unmatched' => ['bg-amber-100 text-amber-700', '&#9888; Needs review'],
        'error' => ['bg-rose-100 text-rose-700', '&#10060; Error (retry expected)'],
        'unknown' => ['bg-slate-100 text-slate-500', 'Unknown'],
    ];
    [$cls,$txt] = $map[$status] ?? ['bg-slate-100 text-slate-500', h($status)];
    return '<span class="text-xs font-semibold px-2 py-0.5 rounded-full whitespace-nowrap '.$cls.'">'.$txt.'</span>';
}



/* Ajax quick toggle (optional) */
function admin_toggle(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $kind = $_POST['kind'] ?? '';
    if ($kind === 'card') setting_set($cid,'card_enabled', ($_POST['enabled'] ?? '0')==='1'?'1':'0');
    if ($kind === 'paypal') setting_set($cid,'paypal_enabled', ($_POST['enabled'] ?? '0')==='1'?'1':'0');
    json_out(['ok'=>true]);
}


/* ---------------- Global Mail / SMTP settings ---------------- */
function admin_settings_page(): void {
    $s = smtp_settings();
    $configured = smtp_configured();
    layout_head('Settings - Mail / SMTP'); admin_topbar();
    echo '<main class="max-w-5xl mx-auto px-4 py-8">';
    render_flashes();
    echo '<div class="flex items-center gap-3 mb-1"><a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm">&larr; Companies</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#9993;&#65039; SMTP / Mail Server</h1></div>';
    echo '<p class="text-sm text-slate-500 mb-5">Configure your outgoing mail server. When enabled, every transactional email (receipts, invoices, AI feedback) is sent through your SMTP account.</p>';

    echo '<div class="rounded-2xl border '.($configured?'border-emerald-200 bg-emerald-50':'border-amber-200 bg-amber-50').' p-4 mb-5 text-sm font-medium '.($configured?'text-emerald-700':'text-amber-700').'">'
        . ($configured ? '&#10003; Email sending is live and configured.' : '&#9888; Email sending is not active yet. Enable SMTP and fill in your server details below.') . '</div>';

    // Delivery stats bar
    $st = mail_stats();
    $statCards = [
        ['Status', $configured ? 'Live' : 'Off', $configured ? 'text-emerald-600' : 'text-slate-400'],
        ['Sent', (string)$st['sent'], 'text-slate-800'],
        ['Queued', (string)$st['queued'], 'text-brand-600'],
        ['Retrying', (string)$st['retrying'], 'text-amber-600'],
        ['Failed', (string)$st['failed'], 'text-rose-600'],
        ['Bounced', (string)$st['bounced'], 'text-slate-500'],
    ];
    echo '<div class="grid grid-cols-3 sm:grid-cols-6 gap-3 mb-5" data-testid="smtp-stats">';
    foreach ($statCards as $c) {
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-3 py-3 text-center">'
            . '<div class="text-lg font-extrabold '.$c[2].'">'.h($c[1]).'</div>'
            . '<div class="text-[11px] uppercase tracking-wide text-slate-400 font-semibold mt-0.5">'.h($c[0]).'</div></div>';
    }
    echo '</div>';

    echo '<form method="post" action="/admin/settings/save" class="grid grid-cols-1 lg:grid-cols-3 gap-5">'.csrf_field();

    /* ---- LEFT: server configuration ---- */
    echo '<div class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-5">';

    // header + enable toggle
    echo '<div class="flex items-center justify-between">';
    echo '<h2 class="font-bold text-slate-800 flex items-center gap-2">&#128225; Server Configuration</h2>';
    echo '<label class="inline-flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-600"><span>Enable SMTP</span>'
        . '<input type="checkbox" name="smtp_enabled" value="1" data-testid="smtp-enabled-toggle" class="h-5 w-9 appearance-none rounded-full bg-slate-300 checked:bg-emerald-500 relative transition-colors cursor-pointer before:content-[\'\'] before:absolute before:top-0.5 before:left-0.5 before:h-4 before:w-4 before:rounded-full before:bg-white before:transition-transform checked:before:translate-x-4" '.($s['enabled']?'checked':'').'></label>';
    echo '</div>';

    echo smtp_server_form_html($s);

    // retries + rate
    echo '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">';
    echo settings_input('smtp_max_retries','MAX RETRIES', (string)global_get('smtp_max_retries','3'), 'number', '3');
    echo settings_input('smtp_rate_per_min','RATE / MINUTE', (string)global_get('smtp_rate_per_min','60'), 'number', '60');
    echo '</div>';

    // sender identity
    echo '<div class="border-t border-slate-100 pt-4"><h3 class="font-bold text-slate-800 text-sm mb-3 flex items-center gap-2">&#128100; Sender Identity</h3>';
    echo '<div class="mb-4 max-w-sm" data-testid="brand-name-field">'.settings_input('brand_name','BRAND NAME (shown across the panel, emails and documents)', brand_name(), 'text', 'FARE PAY').'</div>';
    echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
    echo settings_input('smtp_from_email','FROM EMAIL', $s['from_email'], 'text', 'defaults to username');
    echo settings_input('smtp_from_name','FROM NAME', $s['from_name'] ?: '' . brand_name() . '', 'text', '' . brand_name() . '');
    echo settings_input('smtp_reply_to','REPLY-TO', $s['reply_to'], 'text', 'support@yourdomain.com');
    echo '</div>';
    // Admin copy of every customer + daily reports
    echo '<div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4" data-testid="admin-bcc-block">';
    echo '<div class="text-xs font-semibold text-slate-700 mb-1">&#128231; KEEP A COPY OF EVERYTHING</div>';
    echo '<p class="text-[11px] text-slate-500 mb-3 leading-relaxed">A permanent copy of <b>every customer</b> under each company &mdash; with the receipt, invoice, dispute shield, IP report, feedback &amp; signed authorization &mdash; is emailed here automatically, plus each company&rsquo;s <b>daily sales report</b>. This is your safety net if the database is ever lost.</p>';
    echo '<div>'.settings_input('admin_bcc_email','SEND COPIES TO', global_get('admin_bcc_email',''), 'text', 'Blank = the SMTP address').'</div>';
    echo '<input type="hidden" name="admin_bcc_signed" value="1">';
    echo '</div>';
    // Monthly statement (1st of each month)
    $lastYm = gmdate('Y-m', strtotime('first day of last month'));
    $stSent = (string)global_get('statement_sent_'.$lastYm, '') === '1';
    echo '<div class="mt-4 rounded-xl border border-brand-200 bg-brand-50/60 p-4" data-testid="statement-block">';
    echo '<div class="text-xs font-semibold text-slate-700 mb-1">&#128197; MONTHLY STATEMENT</div>';
    echo '<p class="text-[11px] text-slate-500 mb-3 leading-relaxed">On the <b>1st of every month</b> you get a one-page statement for the month that just ended: sales, chargebacks, refunds and <b>net revenue per company</b>, plus the overall total. '.($stSent ? '<span class="text-emerald-700 font-semibold">'.h(date('F Y', strtotime($lastYm.'-01'))).' statement sent.</span>' : '<span class="text-slate-400">'.h(date('F Y', strtotime($lastYm.'-01'))).' statement not sent yet.</span>').'</p>';
    echo '<div>'.settings_input('statement_email_to','STATEMENT RECIPIENTS', global_get('statement_email_to',''), 'text', 'Blank = same as copies above').'</div>';
    echo '<div class="mt-3 flex flex-wrap items-center gap-2">';
    echo '<a href="/admin/statement" target="_blank" data-testid="statement-preview-link" class="text-xs font-semibold px-3 py-2 rounded-lg border border-brand-200 bg-white text-brand-700 hover:bg-brand-50">&#128065; Preview last month</a>';
    echo '<button type="submit" name="do" value="statement" data-testid="statement-send-btn" class="text-xs font-semibold px-3 py-2 rounded-lg bg-brand-500 text-white hover:bg-brand-600">&#9993;&#65039; Email last month&rsquo;s statement now</button>';
    echo '</div></div>';
    echo '</div>';

    // actions
    echo '<div class="border-t border-slate-100 pt-4 flex flex-wrap items-center gap-3">';
    echo '<button type="submit" name="do" value="save" data-testid="smtp-save-btn" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">&#128190; Save Configuration</button>';
    echo '<div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">';
    echo '<input type="email" name="test_to" placeholder="test recipient email" value="'.h($s['user']).'" data-testid="smtp-test-to" class="rounded-xl border border-slate-200 px-3 py-2.5 text-sm basis-full sm:basis-auto flex-1 min-w-0 sm:flex-none sm:w-64 focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<button type="submit" name="do" value="test" data-testid="smtp-test-btn" class="px-4 py-2.5 rounded-xl border border-slate-300 text-slate-600 font-semibold text-sm whitespace-nowrap hover:bg-slate-50">&#9993;&#65039; Send Test Email</button>';
    echo '</div></div>';

    echo '</div>'; // left card

    /* ---- RIGHT: help panel ---- */
    echo '<div class="space-y-4">';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 text-sm">'
        . '<p class="font-bold text-slate-800 mb-2">&#128274; How it works</p>'
        . '<ul class="list-disc pl-5 space-y-1.5 text-slate-500 text-xs leading-relaxed">'
        . '<li>Pick a <b>preset</b> to auto-fill host, port &amp; encryption, then add your username &amp; password.</li>'
        . '<li>Click <b>Save Configuration</b> to store the settings.</li>'
        . '<li>Click <b>Send Test Email</b> to confirm delivery before going live.</li>'
        . '<li>The password is stored securely and never shown again - leave it blank to keep the current one.</li>'
        . '</ul></div>';

    // DNS records for inbox placement
    $dns = mail_dns_records(); $sdomain = mail_sending_domain();
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 text-xs" data-testid="smtp-dns">'
        . '<p class="font-bold text-slate-700 mb-1 text-sm">&#127760; DNS records for inbox placement</p>'
        . '<p class="text-slate-400 mb-3">Add these TXT records on <b>'.h($sdomain).'</b> so your emails land in the inbox, not spam.</p>';
    if (preg_match('/^(gmail|googlemail|zoho|zohomail|outlook|hotmail|live|yahoo|icloud|aol)\./i', $sdomain)) $dns = [];
    if (!$dns) echo '<p class="text-slate-500" data-testid="smtp-dns-public">You send from a free <b>@'.h($sdomain).'</b> address: its DNS is run by the provider, so there is nothing to add. For the best inbox placement, send from your own domain.</p>';
    foreach ($dns as $k=>$v) {
        echo '<div class="mb-2"><div class="font-semibold text-slate-500">'.$k.'</div>'
            . '<code class="block mt-0.5 bg-slate-50 border border-slate-200 rounded-lg px-2 py-1.5 text-[11px] text-slate-700 break-all">'.h($v).'</code></div>';
    }
    echo '</div>';

    // Background queue worker (cron)
    $cronUrl = base_url().'/cron?token='.mail_cron_token();
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 text-xs" data-testid="smtp-cron">'
        . '<p class="font-bold text-slate-700 mb-1 text-sm">&#9881;&#65039; Background queue worker</p>'
        . '<p class="text-slate-400 mb-2">Call this URL every minute (crontab) to drain the mail queue. Without cron, the queue still drains incrementally on each admin page load.</p>'
        . '<code class="block bg-slate-50 border border-slate-200 rounded-lg px-2 py-1.5 text-[11px] text-slate-700 break-all">'.h($cronUrl).'</code>'
        . '<code class="block mt-2 bg-slate-900 text-slate-100 rounded-lg px-2 py-1.5 text-[11px] break-all">* * * * * curl -s "'.h($cronUrl).'" &gt;/dev/null</code></div>';

    // REST API
    $restBase = base_url().'/rest/mail/send';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5 text-xs" data-testid="smtp-rest">'
        . '<p class="font-bold text-slate-700 mb-1 text-sm">&#128225; REST API</p>'
        . '<p class="text-slate-400 mb-2">Send mail from other apps using a Bearer token.</p>'
        . '<div class="font-semibold text-slate-500">API token</div>'
        . '<code class="block mt-0.5 mb-2 bg-slate-50 border border-slate-200 rounded-lg px-2 py-1.5 text-[11px] text-slate-700 break-all">'.h(mail_rest_token()).'</code>'
        . '<div class="font-semibold text-slate-500">Endpoint</div>'
        . '<code class="block mt-0.5 bg-slate-50 border border-slate-200 rounded-lg px-2 py-1.5 text-[11px] text-slate-700 break-all">POST '.h($restBase).'<br>Authorization: Bearer &lt;token&gt;<br>{ "to":"", "subject":"", "html":"" }</code></div>';
    echo '</div>';

    echo '</form>';

    // Change admin password (logged in)
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-6 max-w-2xl" data-testid="change-password-card">';
    echo '<h3 class="font-bold text-slate-800 text-sm mb-1 flex items-center gap-2">&#128273; Change Admin Password</h3>';
    echo '<p class="text-xs text-slate-500 mb-4">Update your password instantly while signed in &mdash; no email needed. A confirmation is sent to the SMTP email.</p>';
    echo '<form method="post" action="/admin/password" class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end" data-testid="change-password-form">'.csrf_field();
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">CURRENT PASSWORD</label><input type="password" name="current_password" required autocomplete="current-password" data-testid="cp-current" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">NEW PASSWORD</label><input type="password" name="new_password" required minlength="6" autocomplete="new-password" data-testid="cp-new" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">CONFIRM NEW</label><input type="password" name="confirm_password" required minlength="6" autocomplete="new-password" data-testid="cp-confirm" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div class="sm:col-span-3"><button data-testid="cp-submit" class="rounded-xl bg-brand-500 text-white font-semibold px-6 py-2.5 hover:bg-brand-600">Update Password</button></div>';
    echo '</form></div>';

    echo push_devices_panel_html();

    echo '</main>';

    layout_foot();
}

/* Settings > Alert devices: every phone/computer registered for sale & chargeback alerts,
 * with the result of the last push to each, a "send test to all" button and remove links.
 * This is how you SEE whether your phone is actually registered and receiving. */
function push_devices_panel_html(): string {
    $subs = push_subs_get();
    $rep = json_decode((string)global_get('push_last_report', ''), true) ?: null;
    $o = '<div id="alert-devices" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-6 max-w-3xl" data-testid="alert-devices-card">';
    $o .= '<div class="flex flex-wrap items-start justify-between gap-3 mb-3"><div><h3 class="font-bold text-slate-800 text-sm mb-1 flex items-center gap-2">&#128276; Phone &amp; Desktop Alerts <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full '.($subs ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-600').'" data-testid="alert-devices-count">'.count($subs).' device'.(count($subs) === 1 ? '' : 's').'</span></h3>';
    $o .= '<p class="text-xs text-slate-500">Every device that tapped <b>&#128276; Enable alerts</b> gets a push for each PAID TRANSACTION and CHARGEBACK - even when the site is closed. Each phone must be enabled <b>on that phone</b> once.</p></div>';
    $o .= '<form method="post" action="/admin/push/test-all">'.csrf_field().'<button data-testid="alert-devices-test-btn" class="text-xs font-semibold px-3 py-2 rounded-lg bg-brand-500 text-white hover:bg-brand-600">&#128276; Send test to all devices</button></form></div>';
    if (!$subs) {
        $o .= '<div class="rounded-xl border border-dashed border-slate-200 p-4 text-sm text-slate-500" data-testid="alert-devices-empty">No device is registered yet. On your phone open this site, log in and tap <b>&#128276; Enable alerts</b> in the top bar, then allow notifications.</div>';
    } else {
        $o .= '<div class="divide-y divide-slate-100 rounded-xl border border-slate-100 overflow-hidden" data-testid="alert-devices-list">';
        foreach ($subs as $i => $s) {
            $code = isset($s['last_code']) && $s['last_code'] !== null ? (int)$s['last_code'] : null;
            $ok = $code !== null && $code >= 200 && $code < 300;
            $dead = !empty($s['dead']);
            $badge = $code === null ? '<span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-500">registered, no alert sent yet</span>'
                : ($ok ? '<span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700">&#10003; last alert delivered</span>'
                : '<span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-rose-50 text-rose-600">&#10007; '.h(push_code_meaning($code)).'</span>');
            $o .= '<div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" data-testid="alert-device-row-'.$i.'">';
            $o .= '<div class="min-w-0"><div class="text-sm font-semibold text-slate-800">'.h(push_device_label($s)).($dead ? ' <span class="text-rose-600 text-xs font-bold">needs re-enable</span>' : '').'</div>';
            $o .= '<div class="text-[11px] text-slate-400">Enabled '.h(date('M j, Y', strtotime((string)($s['added_at'] ?? 'now')))).' &middot; last seen '.h(date('M j, H:i', strtotime((string)($s['seen_at'] ?? $s['added_at'] ?? 'now')))).($code !== null ? ' &middot; last alert '.h(date('M j, H:i', strtotime((string)$s['last_at']))) : '').'</div>';
            $o .= '<div class="mt-1">'.$badge.'</div></div>';
            $o .= '<form method="post" action="/admin/push/remove" onsubmit="return confirm(\'Remove this device from alerts?\')">'.csrf_field().'<input type="hidden" name="endpoint" value="'.h((string)$s['endpoint']).'"><button data-testid="alert-device-remove-'.$i.'" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-slate-100 text-slate-600 hover:bg-rose-50 hover:text-rose-600">Remove</button></form>';
            $o .= '</div>';
        }
        $o .= '</div>';
    }
    if ($rep) {
        $o .= '<div class="mt-3 text-[11px] text-slate-500" data-testid="alert-last-report">Last push: <b>'.h((string)($rep['title'] ?? '')).'</b> at '.h(date('M j, H:i', strtotime((string)$rep['at']))).' UTC &middot; '.(int)($rep['sent'] ?? 0).' delivered, '.((int)($rep['failed'] ?? 0) + (int)($rep['pruned'] ?? 0)).' failed.</div>';
    }
    $o .= '<details class="mt-4 text-xs text-slate-500"><summary class="cursor-pointer font-semibold text-slate-600">Phone not getting alerts? Checklist</summary><ul class="list-disc pl-5 mt-2 space-y-1 leading-relaxed">'
        . '<li><b>iPhone / iPad:</b> Safari cannot show web alerts from a normal tab. Tap Share &rarr; <b>Add to Home Screen</b>, open ' . brand_name() . ' from the home-screen icon, then tap <b>Enable alerts</b> there (iOS 16.4+).</li>'
        . '<li><b>Android:</b> open the site in Chrome, tap <b>Enable alerts</b> and choose Allow. Then phone Settings &rarr; Apps &rarr; Chrome &rarr; Notifications must be on, and Chrome must not be battery-restricted.</li>'
        . '<li>If a device shows <b>needs re-enable</b>, just open the site on that device once - it re-registers automatically.</li>'
        . '<li>Use <b>Send test to all devices</b> above: the result per device tells you exactly where delivery stops.</li>'
        . '</ul></details>';
    $o .= '</div>';
    return $o;
}

function settings_input(string $name, string $label, string $val, string $type, string $ph=''): string {
    return '<div><label class="block text-xs font-semibold text-slate-500 mb-1">'.h($label).'</label>
        <input id="'.h($name).'" type="'.$type.'" name="'.h($name).'" value="'.h($val).'" placeholder="'.h($ph).'" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
}

/* Browser preview of the monthly statement (?ym=YYYY-MM, default: last month) with a month picker + send button. */
function admin_statement_preview(): void {
    $ym = (string)($_GET['ym'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = gmdate('Y-m', strtotime('first day of last month'));
    $st = monthly_statement_stats($ym);
    $sent = (string)global_get('statement_sent_'.$ym, '') === '1';
    $opts = '';
    for ($i = 0; $i < 12; $i++) { $m = gmdate('Y-m', strtotime("first day of -$i month")); $opts .= '<option value="'.$m.'"'.($m === $ym ? ' selected' : '').'>'.h(date('F Y', strtotime($m.'-01'))).'</option>'; }
    layout_head('Monthly statement - '.date('F Y', strtotime($ym.'-01'))); admin_topbar();
    echo '<main class="max-w-3xl mx-auto px-4 py-8" data-testid="statement-page">'; render_flashes();
    echo '<div class="flex flex-wrap items-center justify-between gap-3 mb-4"><div><a href="/admin/settings" class="text-sm text-slate-400 hover:text-slate-600">&larr; Settings</a><h1 class="text-xl font-extrabold text-slate-800">Monthly statement</h1><p class="text-xs text-slate-500">Exactly what lands in your inbox on the 1st of each month. Recipients: <b>'.h(implode(', ', statement_recipients()) ?: 'none configured').'</b></p></div>';
    echo '<div class="flex items-center gap-2 flex-wrap">';
    echo '<form method="get" action="/admin/statement" class="flex items-center gap-2"><select name="ym" onchange="this.form.submit()" data-testid="statement-month-select" class="rounded-xl border border-slate-200 px-3 py-2 text-sm bg-white">'.$opts.'</select></form>';
    echo '<form method="post" action="/admin/statement/send">'.csrf_field().'<input type="hidden" name="ym" value="'.h($ym).'"><button data-testid="statement-send-now" class="rounded-xl bg-brand-500 text-white text-sm font-semibold px-4 py-2 hover:bg-brand-600">&#9993;&#65039; Email this statement'.($sent ? ' again' : '').'</button></form>';
    echo '</div></div>';
    if ($sent) echo '<div class="mb-3 text-xs text-emerald-700 font-semibold" data-testid="statement-sent-note">&#10003; This month&rsquo;s statement has already been emailed.</div>';
    echo '<div data-testid="statement-preview" class="overflow-x-auto">'.monthly_statement_html($st).'</div>';
    echo '</main>'; layout_foot();
}

function admin_statement_send(): void {
    csrf_check();
    $ym = (string)($_POST['ym'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = null;
    $r = monthly_statement_send($ym, true);
    if ($r['ok']) flash_set('success', date('F Y', strtotime($r['month'].'-01')).' statement emailed to '.implode(', ', $r['recipients']).'.');
    else flash_set('error', 'Statement not sent: '.$r['error']);
    redirect('/admin/statement?ym='.($r['month'] ?? ''));
}

function admin_settings_save(): void {
    csrf_check();
    $srvErr = smtp_server_save($_POST);
    if ($srvErr !== '') { flash_set('error', $srvErr); redirect('/admin/settings'); }
    global_set('smtp_from_email', trim((string)($_POST['smtp_from_email'] ?? '')));
    $oldBrand = brand_name();
    $newBrand = isset($_POST['brand_name']) ? mb_substr(trim(preg_replace('/[<>"\'&]/', '', (string)$_POST['brand_name'])), 0, 60) : $oldBrand;
    global_set('brand_name', $newBrand);
    $fromName = trim((string)($_POST['smtp_from_name'] ?? ''));
    global_set('smtp_from_name', $fromName === '' || $fromName === $oldBrand ? ($newBrand !== '' ? $newBrand : 'FARE PAY') : $fromName); // sender name follows the brand unless set on its own
    global_set('smtp_reply_to', trim((string)($_POST['smtp_reply_to'] ?? '')));
    global_set('admin_bcc_signed', !empty($_POST['admin_bcc_signed']) ? '1' : '0');
    global_set('admin_bcc_email', trim((string)($_POST['admin_bcc_email'] ?? '')));
    global_set('statement_email_to', trim((string)($_POST['statement_email_to'] ?? '')));
    global_set('smtp_enabled', !empty($_POST['smtp_enabled']) ? '1' : '0');
    global_set('smtp_max_retries', (string)max(1, min(10, (int)($_POST['smtp_max_retries'] ?? 3))));
    global_set('smtp_rate_per_min', (string)max(1, min(1000, (int)($_POST['smtp_rate_per_min'] ?? 60))));
    $do = (string)($_POST['do'] ?? 'save');
    if ($do === 'test') {
        $to = trim((string)($_POST['test_to'] ?? '')) ?: trim((string)($_POST['smtp_user'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Enter a valid test recipient email address.');
        } elseif (!smtp_enabled()) {
            flash_set('error', 'Enable SMTP first, then send a test email.');
        } else {
            $host = h(global_get('smtp_host', 'smtp.gmail.com'));
            $port = h(global_get('smtp_port', '587'));
            $enc  = ['ssl' => 'SSL', 'tls' => 'TLS (STARTTLS)', 'none' => 'None'][global_get('smtp_secure', 'tls')] ?? 'TLS';
            $fromEmail = trim((string)(global_get('smtp_from_email') ?: global_get('smtp_user')));
            $sentAt = gmdate('Y-m-d H:i:s') . ' UTC';
            $serverLink = 'https://' . rawurlencode($host);
            $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;padding:28px 30px;color:#0f172a;line-height:1.6">'
                . '<h2 style="font-size:22px;font-weight:800;margin:0 0 14px">SMTP test successful &#9989;</h2>'
                . '<p style="margin:0 0 6px;color:#334155">Your <a href="'.$serverLink.':'.$port.'" style="color:#2563eb;font-weight:700;text-decoration:underline">'.$host.':'.$port.'</a> mail server delivered this test message to '
                . '<a href="mailto:'.h($to).'" style="color:#2563eb;font-weight:700;text-decoration:underline">'.h($to).'</a>.</p>'
                . '<ul style="margin:14px 0 18px;padding-left:20px;color:#334155">'
                . '<li style="margin:4px 0">Encryption: <b>'.$enc.'</b></li>'
                . '<li style="margin:4px 0">From: <a href="mailto:'.h($fromEmail).'" style="color:#2563eb;font-weight:700;text-decoration:underline">'.h($fromEmail).'</a></li>'
                . '<li style="margin:4px 0">Sent at: <b>'.$sentAt.'</b></li>'
                . '</ul>'
                . '<p style="margin:0;color:#94a3b8;font-size:13px">You can now switch SMTP <i>Enabled</i> ON and all transactional emails will flow through this server.</p>'
                . '</div>';
            $res = mailer_send($to, 'Admin', 'SMTP test successful', $html);
            if ($res['ok']) flash_set('success', 'Configuration saved. Test email sent to '.$to.' via '.($res['via'] ?? '').'.');
            else flash_set('error', 'Configuration saved, but the test email failed: '.$res['error']);
        }
    } elseif ($do === 'statement') {
        $r = monthly_statement_send(null, true);
        if ($r['ok']) flash_set('success', 'Configuration saved. '.date('F Y', strtotime($r['month'].'-01')).' statement emailed to '.implode(', ', $r['recipients']).'.');
        else flash_set('error', 'Configuration saved, but the statement could not be sent: '.$r['error']);
    } else {
        flash_set('success', 'Mail configuration saved.');
    }
    redirect('/admin/settings');
}

/* ---------------- Backup & Restore (portable database) ---------------- */
function backup_magic(): string { return 'FAREPAYBAKv1'; }
function backup_magic_ok(string $m): bool { return in_array($m, [backup_magic(), 'PAY' . 'LINKBAKv1'], true); } // older backups still restore

/* A backup bundles the SQLite database + the encryption key (needed to read the
 * stored gateway secrets) into a single gzip file. Pure PHP + zlib only, so it
 * restores on any host without extra extensions. */
/* Consistent single-file SQLite snapshot (checkpoints WAL) written to a temp path; '' on failure. */
function sqlite_snapshot_file(): string {
    $snap = tempnam(sys_get_temp_dir(), 'plbak_');
    @unlink($snap);
    try {
        db()->exec("VACUUM INTO '" . str_replace("'", "''", $snap) . "'");
        if (is_file($snap) && filesize($snap) > 0) return $snap;
    } catch (\Throwable $e) {}
    $dbPath = DATA_DIR . '/paylink.sqlite';
    if (is_file($dbPath) && @copy($dbPath, $snap)) return $snap;
    return '';
}

/* Stream a ZIP built from ['name/in/zip' => ['file' => path] | ['data' => string]]. */
function zip_send(array $entries, string $fname, array $cleanup = []): void {
    if (!class_exists('ZipArchive')) {
        foreach ($cleanup as $f) @unlink($f);
        flash_set('error', 'ZIP is not available on this server (php-zip extension missing).'); redirect('/admin/backup');
    }
    $zipPath = tempnam(sys_get_temp_dir(), 'plzip_') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        foreach ($cleanup as $f) @unlink($f);
        flash_set('error', 'Could not create the ZIP archive.'); redirect('/admin/backup');
    }
    foreach ($entries as $name => $src) {
        if (isset($src['file'])) $zip->addFile($src['file'], $name);
        else $zip->addFromString($name, (string)($src['data'] ?? ''));
    }
    $zip->close();
    foreach ($cleanup as $f) @unlink($f);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($zipPath));
    header('Cache-Control: no-store');
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

/* "Download backup": a ZIP with the live database, its encryption key and a
 * restore-ready .plbak - everything needed to extract and work with the data. */
function admin_backup_download(): void {
    if (db_is_mysql()) { flash_set('info', 'On MySQL, use "Download Database (.sql)" for a phpMyAdmin backup.'); redirect('/admin/backup'); }
    $keyPath = DATA_DIR . '/secret.key';
    app_key(); // ensure the key file exists

    $snap = sqlite_snapshot_file();
    $dbBytes = $snap !== '' ? (string)@file_get_contents($snap) : '';
    if ($dbBytes === '') { @unlink($snap); flash_set('error', 'Could not read the database to back up.'); redirect('/admin/backup'); }
    $keyBytes = is_file($keyPath) ? (string)file_get_contents($keyPath) : '';

    $stamp = gmdate('Ymd-His');
    $bslug = brand_file_slug();
    $payload = json_encode([
        'magic'   => backup_magic(),
        'created' => gmdate('c'),
        'host'    => parse_url(base_url(), PHP_URL_HOST) ?: '',
        'db'      => base64_encode($dbBytes),
        'key'     => base64_encode($keyBytes),
    ]);
    $readme = "" . brand_name() . " backup - created " . gmdate('Y-m-d H:i:s') . " UTC\n\n"
        . "paylink.sqlite            Live database (all companies, customers, orders, links, settings)\n"
        . "secret.key                Encryption key for stored gateway / SMTP secrets - keep it private\n"
        . "$bslug-backup-$stamp.plbak  Restore file: Admin -> Backup -> Restore (this ZIP can be uploaded directly too)\n\n"
        . "To move to another server: copy paylink.sqlite and secret.key into the project's data/ folder.\n";
    zip_send([
        'paylink.sqlite' => ['file' => $snap],
        'secret.key' => ['data' => $keyBytes],
        "$bslug-backup-$stamp.plbak" => ['data' => gzencode((string)$payload, 9)],
        'README.txt' => ['data' => $readme],
    ], "$bslug-backup-$stamp.zip", [$snap]);
}

/* Build the same backup ZIP as admin_backup_download(), but write it to a temp
 * file and return its path (for emailing). Returns ['ok','path','name','error']. */
function build_backup_zip_file(): array {
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'php-zip extension missing'];
    $keyPath = DATA_DIR . '/secret.key';
    app_key();
    $snap = sqlite_snapshot_file();
    if ($snap === '') return ['ok' => false, 'error' => 'could not read the database'];
    $dbBytes = (string)@file_get_contents($snap);
    $keyBytes = is_file($keyPath) ? (string)file_get_contents($keyPath) : '';
    $stamp = gmdate('Ymd-His');
    $bslug = brand_file_slug();
    $payload = json_encode([
        'magic'   => backup_magic(),
        'created' => gmdate('c'),
        'host'    => parse_url(base_url(), PHP_URL_HOST) ?: '',
        'db'      => base64_encode($dbBytes),
        'key'     => base64_encode($keyBytes),
    ]);
    $readme = "" . brand_name() . " backup - created " . gmdate('Y-m-d H:i:s') . " UTC\n\n"
        . "paylink.sqlite            Live database (all companies, customers, orders, links, settings)\n"
        . "secret.key                Encryption key for stored gateway / SMTP secrets - keep it private\n"
        . "$bslug-backup-$stamp.plbak  Restore file: Admin -> Backup -> Restore (this ZIP can be uploaded directly too)\n";
    $zipPath = tempnam(sys_get_temp_dir(), 'plbkz_') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($snap);
        return ['ok' => false, 'error' => 'could not create the backup archive'];
    }
    $zip->addFile($snap, 'paylink.sqlite');
    $zip->addFromString('secret.key', $keyBytes);
    $zip->addFromString("$bslug-backup-$stamp.plbak", gzencode((string)$payload, 9));
    $zip->addFromString('README.txt', $readme);
    $zip->close();
    @unlink($snap);
    return ['ok' => true, 'path' => $zipPath, 'name' => "$bslug-backup-$stamp.zip"];
}

/* Who receives the automatic backup email: the "backup_email_to" setting
 * (comma-separated) if set, else the SMTP mailbox. Returns a list of valid emails. */
function backup_email_recipients(): array {
    $raw = trim((string)global_get('backup_email_to', ''));
    if ($raw === '') $raw = admin_copy_email();
    $out = [];
    foreach (preg_split('/[,;\s]+/', $raw) as $e) {
        $e = trim($e);
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $out[] = $e;
    }
    return array_values(array_unique($out));
}

/* Build a fresh backup and email it to the configured recipients. Used by the
 * scheduled cron. Returns ['ok','sent','errors']. */
function scheduled_backup_email(): array {
    if (db_is_mysql()) {
        // On MySQL, the SQLite .plbak path does not apply; skip silently.
        return ['ok' => false, 'errors' => ['MySQL engine: use the phpMyAdmin .sql export instead'], 'sent' => []];
    }
    if (!smtp_configured()) return ['ok' => false, 'errors' => ['SMTP is not configured'], 'sent' => []];
    $recips = backup_email_recipients();
    if (!$recips) return ['ok' => false, 'errors' => ['no valid recipient email'], 'sent' => []];
    $b = build_backup_zip_file();
    if (!$b['ok']) return ['ok' => false, 'errors' => [$b['error'] ?? 'backup build failed'], 'sent' => []];

    $counts = [];
    foreach (['companies' => 'Companies', 'orders' => 'Orders', 'payment_links' => 'Payment links', 'prefixes' => 'Prefixes'] as $t => $lab) {
        try { $counts[$lab] = (int)db()->query("SELECT COUNT(*) FROM $t")->fetchColumn(); }
        catch (\Throwable $e) { $counts[$lab] = 0; }
    }
    $rows = '';
    foreach ($counts as $lab => $n) $rows .= '<tr><td style="padding:2px 12px 2px 0;color:#475569">' . h($lab) . '</td><td style="font-weight:700;color:#0f172a">' . h((string)$n) . '</td></tr>';
    $when = gmdate('Y-m-d H:i') . ' UTC';
    $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#0f172a">'
        . brand_email_head() . '<h2 style="margin:0 0 8px">' . brand_name() . ' database backup</h2>'
        . '<p style="color:#475569;margin:0 0 12px">Attached is your full ' . brand_name() . ' database backup (' . h($b['name']) . '), generated ' . h($when) . '.</p>'
        . '<table style="border-collapse:collapse;margin:8px 0 14px">' . $rows . '</table>'
        . '<p style="color:#64748b;font-size:12px;line-height:1.6">To restore: open <b>Admin &rarr; Backup &rarr; Restore</b> and upload this ZIP (or the .plbak inside it). '
        . 'It contains the complete database and the encryption key needed to read your saved gateway/SMTP secrets. Keep this email private.</p></div>';

    $sent = []; $errors = [];
    foreach ($recips as $to) {
        $r = mailer_send($to, '' . brand_name() . ' Admin', '' . brand_name() . ' database backup - ' . gmdate('Y-m-d'), $html, [['path' => $b['path'], 'name' => $b['name']]]);
        if (!empty($r['ok'])) $sent[] = $to; else $errors[] = $to . ': ' . ($r['error'] ?? 'send failed');
    }
    @unlink($b['path']);
    return ['ok' => count($errors) === 0 && count($sent) > 0, 'sent' => $sent, 'errors' => $errors];
}

/* One-click FULL PROJECT download: the entire codebase + the live database +
 * encryption key, zipped. Re-upload anywhere to restore the site with all data. */
function admin_project_download(): void {
    $b = build_project_zip_file();
    if (!$b['ok']) { flash_set('error', $b['error']); redirect('/admin/backup'); }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $b['name'] . '"');
    header('Content-Length: ' . filesize($b['path']));
    header('Cache-Control: no-store');
    readfile($b['path']);
    @unlink($b['path']);
    exit;
}

/* Build the full-project ZIP (site + live SQLite data) into a temp file. Returns ['ok','path','name','error']. */
function build_project_zip_file(): array {
    $root = APP_ROOT;
    $stamp = gmdate('Ymd-His');
    $fname = brand_file_slug() . '-project-' . $stamp . '.zip';
    // Skip VCS/tooling folders and anything that is not part of the FARE PAY site itself.
    $skipDirs = ['.git', '.emergent', '.screenshots', '.pytest_cache', '.ruff_cache', 'node_modules', 'tests', 'test_reports', 'backend', 'frontend', 'memory', 'database', 'download', 'tmp', 'plan'];
    $skipFiles = ['.gitignore', 'error_log', 'cust.png', 'dash.png', 'inbox.png', 'txn.png', 'txns.png', 'test_result.md', 'design_guidelines.json', 'yarn.lock'];

    // The phpMyAdmin-ready MySQL dump is no longer bundled (it doubled the archive): Admin -> Backup -> "Download Database (.sql)".
    $sqlReadme = "" . brand_name() . " - database folder\n"
        . "=========================\n\n"
        . "The site runs on the bundled SQLite database (data/paylink.sqlite) out of the box - nothing to import.\n\n"
        . "Optional: run on MySQL / MariaDB (phpMyAdmin hosts)\n"
        . "----------------------------------------------------\n"
        . "1. In the admin panel open Backup -> \"Download Database (.sql)\" to get a complete MySQL dump of your live data.\n"
        . "2. cPanel -> MySQL Databases: create a database and a user, add the user to the database (ALL PRIVILEGES).\n"
        . "3. cPanel -> phpMyAdmin: select the new database, Import tab, choose the .sql file, press Go.\n"
        . "4. Copy db.config.php.example to data/db.config.php and fill in host, database name, user, password.\n"
        . "5. Keep data/secret.key next to it - it decrypts the saved gateway / SMTP secrets.\n"
        . "6. Open /admin - the Backup page now shows MySQL / MariaDB.\n\n"
        . "Background jobs (cPanel -> Cron Jobs)\n"
        . "------------------------------------\n"
        . "" . brand_name() . " runs its housekeeping on every page view, but on a quiet host add the ONE cron shown on\n"
        . "/admin/settings (Background queue worker) so the mail queue, PayPal reconciliation and the\n"
        . "chargeback-notice inbox scan (Authorize.Net / NMI e-mail chargebacks) run even when nobody is logged in:\n"
        . "   * * * * *  curl -s \"https://YOUR-DOMAIN/cron?token=YOUR_TOKEN\" >/dev/null 2>&1\n";
    $cfgExample = "<?php\n// Rename to data/db.config.php to run " . brand_name() . " on MySQL / MariaDB (cPanel).\nreturn [\n    'driver' => 'mysql',\n    'host'   => 'localhost',\n    'port'   => '3306',\n    'name'   => 'YOUR_DATABASE_NAME',\n    'user'   => 'YOUR_DATABASE_USER',\n    'pass'   => 'YOUR_DATABASE_PASSWORD',\n];\n";
    // On SQLite, ship a consistent snapshot (includes the very last sale) instead of the live file.
    $snap = db_is_mysql() ? '' : sqlite_snapshot_file();
    // PDFs are not shipped: flag the direct-payment document sets so the new install rebuilds them by itself (same numbers).
    if ($snap !== '') { try { (new PDO('sqlite:' . $snap))->exec('UPDATE pp_direct SET docs_stale=1 WHERE docs_at IS NOT NULL'); } catch (\Throwable $e) { error_log('[project zip] ' . $e->getMessage()); } }
    $liveDb = realpath(DATA_DIR . '/paylink.sqlite') ?: (DATA_DIR . '/paylink.sqlite');

    if (class_exists('ZipArchive')) {
        $zipPath = tempnam(sys_get_temp_dir(), 'plproj_') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            if ($snap !== '') @unlink($snap);
            return ['ok' => false, 'error' => 'Could not create the project archive.'];
        }
        // Deterministic recursive walk via scandir (RecursiveDirectoryIterator can
        // skip freshly-written files on overlay filesystems).
        $walk = function (string $dir, string $rel) use (&$walk, $zip, $skipDirs, $skipFiles, $snap, $liveDb) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $abs = $dir . '/' . $entry;
                $r = ($rel === '') ? $entry : ($rel . '/' . $entry);
                if ($rel === '' && in_array($entry, $skipDirs, true)) continue;
                if ($rel === '' && in_array($entry, $skipFiles, true)) continue;
                if (preg_match('/-(source|project|backup|database)-.*\.zip$/', $r)) continue;
                if (str_ends_with($r, '.sqlite-wal') || str_ends_with($r, '.sqlite-shm') || str_ends_with($r, '.pre-restore') || str_ends_with($r, '.restoring')) continue;
                if ($r === 'data/mysql-data.sql' || strncmp($r, 'data/.fresh-db', 14) === 0) continue;
                if (preg_match('#^scripts/qa_[a-z_]+\.php$#', $r)) continue; // QA-only helpers
                // Skip generated PDF cache (invoices/receipts) - NOT database; the app
                // re-renders any missing PDF on demand from order data with the same number.
                if ($r === 'data/docs' || strncmp($r, 'data/docs/', 10) === 0) continue;
                // Runtime-only: inbox list cache, PDF font cache + "schema is current" markers (the new host re-checks once).
                if ($r === 'data/cache' || strncmp($r, 'data/cache/', 11) === 0 || preg_match('#^data/\.schema-v.*\.ok$#', $r)) continue;
                // Dompdf's own font cache (fonts it extracted from documents) is regenerated on demand.
                if (strncmp($r, 'vendor/dompdf/dompdf/lib/fonts/', 31) === 0 && (preg_match('/_(normal|bold|italic|bold_italic)_[0-9a-f]{32}\.(ttf|ufm|ufm\.json)$/', $r) || str_ends_with($r, '.ufm.json') || str_ends_with($r, '.afm.json') || str_ends_with($r, '/installed-fonts.json'))) continue;
                if (is_dir($abs)) { $zip->addEmptyDir($r); $walk($abs, $r); }
                elseif (is_file($abs)) {
                    if ($snap !== '' && realpath($abs) === $liveDb) { $zip->addFile($snap, $r); }
                    else { $zip->addFile($abs, $r); }
                }
            }
        };
        $zip->addFromString('data/.fresh-db', '');
        $walk($root, '');
        $zip->addEmptyDir('database');
        $zip->addFromString('database/README-IMPORT.txt', $sqlReadme);
        $zip->addFromString('database/db.config.php.example', $cfgExample);
        $zip->close();
        if ($snap !== '') @unlink($snap);
        return ['ok' => true, 'path' => $zipPath, 'name' => $fname, 'error' => ''];
    }
    if ($snap !== '') @unlink($snap);

    // Fallback: use the system `zip` CLI when the PHP zip extension is absent.
    if (function_exists('exec')) {
        @mkdir(APP_ROOT . '/database', 0755, true);
        @file_put_contents(APP_ROOT . '/database/README-IMPORT.txt', $sqlReadme);
        @file_put_contents(APP_ROOT . '/database/db.config.php.example', $cfgExample);
        $skipDirs = array_values(array_diff($skipDirs, ['database']));
        $zipPath = tempnam(sys_get_temp_dir(), 'plproj_') . '.zip';
        @unlink($zipPath);
        $ex = implode(' ', array_map(fn($d) => '-x "' . $d . '/*"', $skipDirs)) . ' ' . implode(' ', array_map(fn($f) => '-x "' . $f . '"', $skipFiles)) . ' -x "*farepay-source*.zip" -x "*farepay-project*.zip" -x "*farepay-backup*.zip" -x "*-project-*.zip" -x "*-backup-*.zip" -x "*-database-*.zip" -x "assets/farepay-*.zip" -x "download/*" -x "*.sqlite-wal" -x "*.sqlite-shm" -x "data/docs/*" -x "data/cache/*" -x "data/.schema-v*.ok" -x "vendor/dompdf/dompdf/lib/fonts/*_normal_*" -x "vendor/dompdf/dompdf/lib/fonts/*_bold_*" -x "vendor/dompdf/dompdf/lib/fonts/*_italic_*" -x "vendor/dompdf/dompdf/lib/fonts/*.ufm.json" -x "vendor/dompdf/dompdf/lib/fonts/*.afm.json" -x "vendor/dompdf/dompdf/lib/fonts/installed-fonts.json"';
        $cmd = 'cd ' . escapeshellarg($root) . ' && zip -r -q ' . escapeshellarg($zipPath) . ' . ' . $ex . ' 2>/dev/null';
        @exec($cmd, $o, $rc);
        if ($rc === 0 && is_file($zipPath) && filesize($zipPath) > 0) return ['ok' => true, 'path' => $zipPath, 'name' => $fname, 'error' => ''];
        @unlink($zipPath);
    }
    return ['ok' => false, 'error' => 'ZIP is not available on this server. Use "Download backup" (.plbak) for your data, and keep a copy of the project files separately.'];
}

/* Download the whole database as a phpMyAdmin-ready MySQL .sql file (schema +
 * all data). Works whether the app is on SQLite or MySQL - use it to migrate
 * existing customers into a MySQL host, or as a portable backup. */
function admin_sql_export(): void {
    $sql = export_sql_dump();
    $stamp = gmdate('Ymd-His');
    // Only the .sql inside: phpMyAdmin can import this ZIP directly (single-file archives only).
    zip_send([
        brand_file_slug() . "-database-$stamp.sql" => ['data' => $sql],
    ], brand_file_slug() . "-database-$stamp.zip");
}


function admin_backup_restore(): void {
    csrf_check();
    if (empty($_FILES['backup']) || ($_FILES['backup']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash_set('error', 'Please choose a valid backup file (.zip or .plbak) to restore.'); redirect('/admin/backup');
    }
    $raw  = (string)file_get_contents($_FILES['backup']['tmp_name']);
    $data = null;
    // A backup ZIP (from "Download backup"): use the .plbak inside, or paylink.sqlite + secret.key.
    if (strncmp($raw, "PK\x03\x04", 4) === 0 && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($_FILES['backup']['tmp_name']) === true) {
            $plbak = ''; $sqlite = ''; $key = '';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $n = (string)$zip->getNameIndex($i); $base = basename($n);
                if ($plbak === '' && str_ends_with($base, '.plbak')) $plbak = (string)$zip->getFromIndex($i);
                elseif ($base === 'paylink.sqlite') $sqlite = (string)$zip->getFromIndex($i);
                elseif ($base === 'secret.key') $key = (string)$zip->getFromIndex($i);
            }
            $zip->close();
            if ($plbak !== '') { $raw = $plbak; }
            elseif ($sqlite !== '') { $data = ['magic' => backup_magic(), 'db' => base64_encode($sqlite), 'key' => base64_encode($key)]; }
            else { flash_set('error', 'This ZIP does not contain a ' . brand_name() . ' backup (no .plbak or paylink.sqlite inside).'); redirect('/admin/backup'); }
        }
    }
    if ($data === null) {
        $json = @gzdecode($raw);
        if ($json === false) $json = $raw; // tolerate an already-decompressed file
        $data = json_decode((string)$json, true);
    }
    if (!is_array($data) || !backup_magic_ok((string)($data['magic'] ?? ''))) {
        flash_set('error', 'This file is not a ' . brand_name() . ' backup (wrong format).'); redirect('/admin/backup');
    }
    $dbBytes  = base64_decode((string)($data['db'] ?? ''), true);
    $keyBytes = base64_decode((string)($data['key'] ?? ''), true);
    if ($dbBytes === false || strncmp($dbBytes, "SQLite format 3\0", 16) !== 0) {
        flash_set('error', 'The backup is corrupt or incomplete (invalid database).'); redirect('/admin/backup');
    }

    $dbPath  = DATA_DIR . '/paylink.sqlite';
    $keyPath = DATA_DIR . '/secret.key';
    // Keep a safety copy of the current data before overwriting.
    if (is_file($dbPath))  @copy($dbPath,  $dbPath  . '.pre-restore');
    if (is_file($keyPath)) @copy($keyPath, $keyPath . '.pre-restore');

    // Write the restored database atomically (temp file + rename) so concurrent
    // requests never read a half-written file, then clear any stale WAL side-files.
    $tmpDb = $dbPath . '.restoring';
    if (@file_put_contents($tmpDb, $dbBytes) === false) {
        flash_set('error', 'Restore failed: the data folder is not writable.'); redirect('/admin/backup');
    }
    @unlink($dbPath . '-wal');
    @unlink($dbPath . '-shm');
    if (!@rename($tmpDb, $dbPath)) {
        @unlink($tmpDb);
        flash_set('error', 'Restore failed: could not replace the database file.'); redirect('/admin/backup');
    }
    if ($keyBytes !== false && strlen($keyBytes) === 32) {
        @file_put_contents($keyPath, $keyBytes);
        @chmod($keyPath, 0600);
    }
    db_schema_markers_clear(); // restored file may predate the current schema: re-run migrations next load
    flash_set('success', 'Backup restored. All companies, customers, orders and prefixes are back.');
    redirect('/admin/backup');
}

function admin_backup_page(): void {
    $dbPath = DATA_DIR . '/paylink.sqlite';
    $dbSize = is_file($dbPath) ? filesize($dbPath) : 0;
    // Live counts for reassurance.
    $counts = [];
    foreach (['companies'=>'Companies','orders'=>'Orders / payments','payment_links'=>'Payment links','prefixes'=>'Prefixes'] as $tbl=>$lab) {
        try { $counts[$lab] = (int)db()->query('SELECT COUNT(*) FROM '.$tbl)->fetchColumn(); }
        catch (\Throwable $e) { $counts[$lab] = 0; }
    }
    layout_head('Backup & Restore'); admin_topbar();
    echo '<main class="max-w-4xl mx-auto px-4 py-8">'; render_flashes();
    echo '<div class="flex items-center gap-3 mb-1"><a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm">&larr; Companies</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#128190; Backup &amp; Restore</h1></div>';
    echo '<p class="text-sm text-slate-500 mb-5">Your entire database lives inside this app. Download a backup regularly &mdash; then if your domain expires or you move to a new server, just upload this project and <b>Restore</b> the backup to get every company, customer, order and prefix back.</p>';

    // data snapshot
    echo '<div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6" data-testid="backup-counts">';
    foreach ($counts as $lab=>$n) {
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-3 py-3 text-center">'
            . '<div class="text-lg font-extrabold text-slate-800">'.h((string)$n).'</div>'
            . '<div class="text-[11px] uppercase tracking-wide text-slate-400 font-semibold mt-0.5">'.h($lab).'</div></div>';
    }
    echo '</div>';

    // Current database engine indicator.
    $isMy = db_is_mysql();
    echo '<div class="mb-5 text-xs font-semibold inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full '.($isMy?'bg-sky-50 text-sky-700':'bg-slate-100 text-slate-600').'" data-testid="backup-db-engine"><span class="h-1.5 w-1.5 rounded-full '.($isMy?'bg-sky-500':'bg-slate-400').'"></span>Database engine: '.($isMy?'MySQL / MariaDB':'SQLite (built-in file)').'</div>';

    // Full project download (with live data) - the true "never lose anything" button.
    echo '<div class="bg-white rounded-2xl border-2 border-brand-100 shadow-sm p-6 mb-5" data-testid="project-download-card">';
    echo '<h2 class="font-bold text-slate-800 flex items-center gap-2 mb-1">&#128230; Download Full Project (with live data)</h2>';
    echo '<p class="text-xs text-slate-500 mb-4">One click gives you a compact ZIP of the <b>entire website + all current customers</b> (code, database with the very last sale, encryption key). Generated PDFs and caches are left out - the app re-creates them on demand. It also contains a <b><code>database/</code> folder</b> with a MySQL config template and import instructions; the phpMyAdmin-ready <code>.sql</code> dump is the separate download below.</p>';
    echo '<a href="/admin/backup/project" data-testid="project-download-btn" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">&#8681; Download full project (.zip)</a>';
    echo '</div>';

    // Database as MySQL .sql (phpMyAdmin) + migration guide.
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mb-5" data-testid="sql-export-card">';
    echo '<h2 class="font-bold text-slate-800 flex items-center gap-2 mb-1">&#128451;&#65039; Download Database (.sql) &mdash; for phpMyAdmin</h2>';
    echo '<p class="text-xs text-slate-500 mb-4">A ZIP containing only a MySQL-ready <code>.sql</code> file (schema + all data, tested against MySQL/MariaDB strict mode). In <b>phpMyAdmin</b> pick your database &rarr; Import &rarr; choose this ZIP (or the extracted .sql) &rarr; Go. Use this to move your data onto a MySQL database on Namecheap / GoDaddy / BigRock.</p>';
    echo '<a href="/admin/backup/sql" data-testid="sql-export-btn" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-slate-800 text-white font-semibold hover:bg-slate-700">&#8681; Download database (.sql in .zip)</a>';
    echo '<div class="mt-4 rounded-xl bg-sky-50 border border-sky-200 p-4 text-xs text-sky-800 leading-relaxed">';
    echo '<div class="font-bold mb-1">Switch this app to your MySQL database (optional):</div>';
    echo '<ol class="list-decimal pl-5 space-y-1">'
        . '<li>In cPanel create a MySQL database + user (note the DB name, user, password, host).</li>'
        . '<li>Open <b>phpMyAdmin</b>, select that database, go to <b>Import</b> and upload the <code>.sql</code> file above.</li>'
        . '<li>In the project, create a file <code>data/db.config.php</code> with:<br><code>&lt;?php return [\'driver\'=&gt;\'mysql\',\'host\'=&gt;\'localhost\',\'name\'=&gt;\'YOUR_DB\',\'user\'=&gt;\'YOUR_USER\',\'pass\'=&gt;\'YOUR_PASS\'];</code></li>'
        . '<li>Reload <code>/admin</code> &mdash; the app now reads &amp; writes your MySQL database (this page will show <b>MySQL / MariaDB</b>).</li>'
        . '</ol>';
    echo '<div class="mt-2 text-[11px] text-sky-700">The same encryption key is required to read saved gateway secrets, so keep <code>data/secret.key</code> (included in the Full Project ZIP).</div>';
    echo '</div>';
    echo '</div>';


    echo '<div class="grid grid-cols-1 lg:grid-cols-2 gap-5">';

    // Download card
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6">';
    echo '<h2 class="font-bold text-slate-800 flex items-center gap-2 mb-1">&#11015;&#65039; Download backup</h2>';
    echo '<p class="text-xs text-slate-500 mb-4">A ZIP with your database file, its encryption key and a restore file. Extract it to work with the data directly, or upload it back here to restore (current size: <b>'.h(size_human($dbSize)).'</b>).</p>';
    echo '<a href="/admin/backup/download" data-testid="backup-download-btn" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-emerald-500 to-emerald-600 text-white font-semibold shadow-lg shadow-emerald-200 hover:opacity-95">&#128190; Download backup (.zip)</a>';
    echo '<p class="text-[11px] text-slate-400 mt-3">Tip: download a fresh backup after adding companies or receiving new payments.</p>';
    echo '</div>';

    // Restore card
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6">';
    echo '<h2 class="font-bold text-slate-800 flex items-center gap-2 mb-1">&#11014;&#65039; Restore from backup</h2>';
    echo '<p class="text-xs text-slate-500 mb-4">Upload a backup <b>.zip</b> (or <b>.plbak</b>) file to replace the current data. This overwrites everything with the backup&rsquo;s contents.</p>';
    echo '<form method="post" action="/admin/backup/restore" enctype="multipart/form-data" onsubmit="return confirm(\'Restore this backup? It will overwrite all current data.\');" data-testid="backup-restore-form">'.csrf_field();
    echo '<input type="file" name="backup" accept=".zip,.plbak" required data-testid="backup-file-input" class="block w-full text-sm text-slate-600 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-sm file:font-semibold file:bg-brand-50 file:text-brand-600 hover:file:bg-brand-100 mb-4">';
    echo '<button data-testid="backup-restore-btn" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-slate-800 text-white font-semibold hover:bg-slate-700">&#128260; Restore now</button>';
    echo '</form>';
    echo '<p class="text-[11px] text-amber-600 mt-3">A safety copy of the current data is kept as <code>*.pre-restore</code> before overwriting.</p>';
    echo '</div>';

    echo '</div>'; // grid

    // Moving domains guide
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-5 text-sm text-slate-600" data-testid="backup-guide">';
    echo '<h3 class="font-bold text-slate-800 text-sm mb-2">&#127760; Moving to a new domain / server</h3>';
    echo '<ol class="list-decimal pl-5 space-y-1.5 text-xs leading-relaxed">'
        . '<li>On the old site, click <b>Download backup now</b> and keep the file safe.</li>'
        . '<li>Upload this project folder to the new domain and open <code>/admin</code>.</li>'
        . '<li>Log in, come to this page, and <b>Restore</b> the backup file &mdash; done, all data is back.</li>'
        . '</ol>';
    echo '</div>';

    // Compact database
    $mailStats = mail_stats();
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-6" data-testid="compact-section">';
    echo '<h2 class="text-lg font-extrabold text-slate-800 flex items-center gap-2">&#129529; Compact Database</h2>';
    echo '<p class="text-sm text-slate-500 mt-1 mb-4">Reclaim space in one click: clears the stored HTML body of already-sent emails (the mail record is kept), removes sent-mail logs older than 12 months, and compacts the database file. Safe to run anytime &mdash; no customer, order or document data is removed.</p>';
    echo '<div class="flex items-center gap-4 flex-wrap">';
    echo '<form method="post" action="/admin/backup/compact" onsubmit="return confirm(\'Compact the database now? This clears old sent-email bodies and reclaims space. No orders or documents are affected.\');">'.csrf_field();
    echo '<button data-testid="compact-db-btn" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">&#129529; Compact database now</button>';
    echo '</form>';
    echo '<span class="text-xs text-slate-400">Sent mail on record: <b class="text-slate-600">'.(int)$mailStats['sent'].'</b></span>';
    echo '</div></div>';

    echo '</main>'; layout_foot();
}

/* One-click DB compaction: trim delivered-email bodies, purge old sent logs, VACUUM. */
function admin_backup_compact(): void {
    csrf_check();
    try {
        $cleared = (int)db()->exec("UPDATE mail_queue SET body_html='' WHERE status='sent' AND body_html IS NOT NULL AND body_html <> ''");
        $purged = mail_queue_purge_old(365);
        if (!db_is_mysql()) { try { db()->exec('VACUUM'); } catch (\Throwable $e) {} }
        flash_set('success', 'Database compacted - cleared '.$cleared.' sent-email bodies, purged '.$purged.' old mail log(s), and reclaimed space.');
    } catch (\Throwable $e) {
        flash_set('error', 'Could not compact the database: '.$e->getMessage());
    }
    redirect('/admin/backup');
}


/* ---------------- AI Provider / API Keys ---------------- */
function admin_apikeys_page(): void {
    $emKey = ai_emergent_key();
    $oaKey = ai_openai_key();
    $geKey = ai_gemini_key();
    $provider = ai_provider();
    $mask = function(string $k): string { return trim($k) === '' ? '' : (substr($k, 0, 6) . str_repeat('*', max(4, min(20, strlen($k) - 10))) . substr($k, -4)); };
    $hasEm = trim($emKey) !== ''; $hasOa = trim($oaKey) !== ''; $hasGe = trim($geKey) !== '';
    layout_head('API Keys & Settings'); admin_topbar();
    echo '<main class="max-w-3xl mx-auto px-4 py-8">'; render_flashes();
    echo '<div class="flex items-center gap-3 mb-1"><a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm">&larr; Companies</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#128273; API Keys &amp; Settings</h1></div>';
    echo '<p class="text-sm text-slate-500 mb-5">The AI key powers customer-feedback writing and AI logo generation. Choose which key to use: the <b>Emergent Universal Key</b>, your own <b>OpenAI (ChatGPT) key</b>, or your own <b>Google Gemini key</b>. Save any of them and switch anytime - all AI features work with whichever is active. <b>Save a second key as a backup:</b> if the active key is blocked or out of balance, the next saved key is used automatically, so logos, terms and feedback keep working.</p>';

    echo '<form method="post" action="/admin/apikeys/save">'.csrf_field();
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-6">';

    // Provider chooser
    echo '<div><div class="text-xs font-semibold text-slate-500 mb-2">ACTIVE AI PROVIDER</div><div class="grid grid-cols-1 sm:grid-cols-3 gap-3">';
    foreach ([
        'emergent' => ['Emergent Universal Key', 'Claude + Gemini, auto-detect', $hasEm],
        'openai'   => ['OpenAI (ChatGPT) Key', 'Your own OpenAI account key', $hasOa],
        'gemini'   => ['Google Gemini Key', 'Your own Google AI Studio key', $hasGe],
    ] as $val => $info) {
        $active = $provider === $val;
        echo '<label class="h-full flex items-start gap-3 rounded-xl border-2 '.($active?'border-brand-500 bg-brand-50/40':'border-slate-200').' px-4 py-3 cursor-pointer" data-testid="ai-provider-'.$val.'">';
        echo '<input type="radio" name="ai_provider" value="'.$val.'" '.($active?'checked':'').' class="mt-1 shrink-0">';
        echo '<span class="flex flex-col h-full min-w-0">';
        echo '<span class="font-bold text-slate-800 text-sm">'.h($info[0]).'</span>';
        echo '<span class="text-xs text-slate-500 mt-1">'.h($info[1]).'</span>';
        echo '<span class="pt-3" style="margin-top:auto"><span class="inline-block text-[11px] font-semibold px-2 py-0.5 rounded-full whitespace-nowrap '.($info[2]?'bg-emerald-100 text-emerald-700':'bg-amber-100 text-amber-700').'">'.($info[2]?'&#10003; Key saved':'&#9888; No key yet').'</span></span>';
        echo '</span></label>';
    }
    echo '</div></div>';

    // Key entry (divided sub-section within the same card; only the active provider's field shows)
    echo '<div class="border-t border-slate-100 pt-5 space-y-4">';

    // Emergent key field
    echo '<div id="keyfield-emergent" data-keyfield="emergent">';
    echo '<label class="block text-xs font-semibold text-slate-500 mb-1">EMERGENT UNIVERSAL KEY <span class="text-slate-400 normal-case">(leave blank to keep current)</span></label>';
    if ($hasEm) echo '<div class="mb-1 text-xs text-slate-500">Current: <code class="text-slate-700">'.h($mask($emKey)).'</code></div>';
    echo '<input type="password" name="emergent_llm_key" value="" placeholder="'.($hasEm?'Saved (blank = keep)':'sk-emergent-...').'" autocomplete="new-password" data-testid="apikey-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '</div>';

    // OpenAI key field
    echo '<div id="keyfield-openai" data-keyfield="openai">';
    echo '<label class="block text-xs font-semibold text-slate-500 mb-1">OPENAI (CHATGPT) API KEY <span class="text-slate-400 normal-case">(leave blank to keep current)</span></label>';
    if ($hasOa) echo '<div class="mb-1 text-xs text-slate-500">Current: <code class="text-slate-700">'.h($mask($oaKey)).'</code></div>';
    echo '<input type="password" name="openai_api_key" value="" placeholder="'.($hasOa?'Saved (blank = keep)':'sk-...').'" autocomplete="new-password" data-testid="openai-key-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<p class="text-[11px] text-slate-400 mt-1">Get a key at platform.openai.com/api-keys. It stays on the server, encrypted, and is never shown to customers.</p>';
    echo '</div>';

    // Google Gemini key field
    echo '<div id="keyfield-gemini" data-keyfield="gemini">';
    echo '<label class="block text-xs font-semibold text-slate-500 mb-1">GOOGLE GEMINI API KEY <span class="text-slate-400 normal-case">(leave blank to keep current)</span></label>';
    if ($hasGe) echo '<div class="mb-1 text-xs text-slate-500">Current: <code class="text-slate-700">'.h($mask($geKey)).'</code></div>';
    echo '<input type="password" name="gemini_api_key" value="" placeholder="'.($hasGe?'Saved (blank = keep)':'AIza...').'" autocomplete="new-password" data-testid="gemini-key-input" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<p class="text-[11px] text-slate-400 mt-1">Get a key at aistudio.google.com/apikey. It stays on the server, encrypted, and is never shown to customers.</p>';
    echo '</div>';

    echo '<div class="flex items-center gap-3 pt-1">';
    echo '<button data-testid="apikey-save-btn" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">Save Settings</button>';
    echo '</div>';
    echo '</div>';
    echo '</div></form>';

    // Show only the key field for the selected provider.
    echo '<script>(function(){'
        . 'function sync(){var p=document.querySelector("input[name=ai_provider]:checked");p=p?p.value:"emergent";'
        . 'document.querySelectorAll("[data-keyfield]").forEach(function(el){el.style.display=(el.getAttribute("data-keyfield")===p)?"":"none";});}'
        . 'document.querySelectorAll("input[name=ai_provider]").forEach(function(r){r.addEventListener("change",sync);});'
        . 'sync();})();</script>';

    echo '<form method="post" action="/admin/apikeys/test" class="mt-4"><div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 flex flex-wrap items-center gap-3">'.csrf_field();
    echo '<button data-testid="apikey-test-btn" class="px-4 py-2.5 rounded-xl border border-slate-300 text-slate-600 font-semibold text-sm whitespace-nowrap hover:bg-slate-50">&#9889; Test all saved keys</button>';
    echo '<span class="text-xs text-slate-400">Checks every saved key and shows which ones work - a key that fails is skipped automatically.</span>';
    echo '</div></form>';
    echo '</main>'; layout_foot();
}

function ai_provider_label(string $p): string {
    switch ($p) {
        case 'openai': return 'OpenAI (ChatGPT) key';
        case 'gemini': return 'Google Gemini key';
        default:       return 'Emergent Universal Key';
    }
}

function admin_apikeys_save(): void {
    csrf_check();
    $provider = in_array(($_POST['ai_provider'] ?? ''), ['openai', 'gemini'], true) ? $_POST['ai_provider'] : 'emergent';
    global_set('ai_provider', $provider);
    $em = trim((string)($_POST['emergent_llm_key'] ?? ''));
    if ($em !== '') global_set('emergent_llm_key', $em);
    $oa = trim((string)($_POST['openai_api_key'] ?? ''));
    if ($oa !== '') global_set('openai_api_key', $oa);
    $ge = trim((string)($_POST['gemini_api_key'] ?? ''));
    if ($ge !== '') global_set('gemini_api_key', $ge);
    $label = ai_provider_label($provider);
    if (ai_active_key() === '') flash_set('error', 'Saved provider "'.$label.'", but no key is set for it yet. Paste that key and save.');
    else flash_set('success', 'Settings saved. Active provider: '.$label.'.');
    redirect('/admin/apikeys');
}

/* Tests every saved key separately, so you see exactly which ones work and why the others do not. */
function admin_apikeys_test(): void {
    csrf_check(); @set_time_limit(180);
    $chain = ai_provider_chain();
    if (!$chain) { flash_set('error', 'No AI key is saved yet. Paste one and save first.'); redirect('/admin/apikeys'); }
    $ok = []; $bad = [];
    foreach ($chain as $p) {
        ai_last_error(''); ai_last_code(-1);
        $msgs = [['role' => 'system', 'content' => 'You are a health check. Reply with exactly two words.'], ['role' => 'user', 'content' => 'Reply with the two words: KEY OK']];
        $out = trim(ai_text_with($p, $msgs, 'Reply with the two words: KEY OK', 'You are a health check. Reply with exactly two words.', 0.0, 45));
        if ($out !== '') $ok[] = ai_provider_label($p);
        else $bad[] = ai_provider_label($p) . ': ' . (ai_last_error() !== '' ? ai_last_error() : 'no answer');
    }
    if ($ok) flash_set('success', 'Working: ' . implode(', ', $ok) . '. AI features (logos, terms, services, feedback) will work' . ($bad ? ' - a key that fails is skipped automatically' : '') . '.');
    if ($bad) flash_set('error', 'Not working: ' . rtrim(implode(' | ', $bad), '. ') . '.' . (!$ok ? ' Save a working OpenAI or Gemini key on this page to keep AI running.' : ''));
    redirect('/admin/apikeys');
}


/* ---------------- Document (invoice / receipt) PDF download ---------------- */
function admin_doc_download(array $company, string $uid, string $type): void {
    $type = in_array($type, ['invoice','receipt','feedback','feedback_letter','dispute','supplier','txninfo','fulfillment'], true) ? $type : 'receipt';
    $path = ''; $docNo = '';
    if (in_array($type, ['feedback','feedback_letter','dispute','supplier','txninfo','fulfillment'], true)) {
        $os = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=? LIMIT 1');
        $os->execute([$uid, $company['id']]);
        $order = $os->fetch();
        if (!$order) { http_response_code(404); echo 'Order not found'; return; }
        $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?');
        $ls->execute([(int)$order['link_id']]);
        $link = $ls->fetch() ?: ['title' => 'Payment', 'currency' => $order['currency']];
        if ($type === 'dispute') $fb = dispute_document($company, $order, $link);
        elseif (in_array($type, ['supplier', 'txninfo', 'fulfillment'], true)) $fb = paypal_review_document($company, $order, $link, $type);
        elseif ($type === 'feedback_letter') $fb = feedback_letter_document($company, $order, $link);
        else $fb = feedback_document($company, $order, $link);
        if (!$fb) { http_response_code(404); echo 'No document for this order'; return; }
        $path = $fb['path']; $docNo = $fb['no'];
    } else {
        $os = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=? LIMIT 1');
        $os->execute([$uid, $company['id']]);
        $order = $os->fetch();
        if (!$order) { http_response_code(404); echo 'Order not found'; return; }
        $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?');
        $ls->execute([(int)$order['link_id']]);
        $link = $ls->fetch() ?: ['title' => 'Payment', 'description' => '', 'currency' => $order['currency']];

        $stmt = db()->prepare('SELECT * FROM documents WHERE order_uid=? AND company_id=? AND type=? LIMIT 1');
        $stmt->execute([$uid, $company['id'], $type]);
        $doc = $stmt->fetch();
        if (!$doc) {
            // No document row yet -> generate invoice + receipt for this order.
            $d = generate_documents($company, $order, $link);
            $path = ($type === 'invoice') ? $d['invoice_pdf'] : $d['receipt_pdf'];
            $docNo = ($type === 'invoice') ? $d['invoice_no'] : $d['receipt_no'];
        } else {
            $path = (string)$doc['pdf_path']; $docNo = (string)$doc['doc_number'];
            if ($path === '' || !is_file($path)) {
                // Stored paths are host-specific: look for the same file in this host's docs folder,
                // otherwise re-render in place with the same number.
                $path = docs_dir().'/'.($path !== '' ? basename($path) : $uid.'-'.$type.'.pdf');
                if (!is_file($path)) {
                    $items = !empty($order['items_json']) ? (json_decode((string)$order['items_json'], true) ?: []) : order_line_items($company, $link, (float)$order['amount']);
                    $html = ($type === 'invoice')
                        ? invoice_html($company, $order, $link, $docNo, $items)
                        : receipt_html($company, $order, $link, $docNo, $items, true);
                    render_pdf_to_file($html, $path);
                }
                db()->prepare('UPDATE documents SET pdf_path=? WHERE order_uid=? AND company_id=? AND type=?')
                    ->execute([$path, $uid, $company['id'], $type]);
            }
        }
        if ($path === '' || !is_file($path)) { http_response_code(500); echo 'Could not generate document'; return; }
    }
    header('Content-Type: application/pdf');
    $dispo = !empty($_GET['dl']) ? 'attachment' : 'inline';
    header('Content-Disposition: '.$dispo.'; filename="'.$docNo.'.pdf"');
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
}

/* Bundle ALL of one customer's documents (receipt + invoice + dispute shield +
 * feedback/IP report for every paid order) into ONE email to the admin/SMTP
 * mailbox, labelled with the company name. */
function admin_customer_send_docs(array $company, string $email): void {
    csrf_check();
    $cid = (int)$company['id'];
    $email = trim($email);
    $st = db()->prepare("SELECT * FROM orders WHERE company_id=? AND customer_email=? AND status='paid' ORDER BY created_at ASC");
    $st->execute([$cid, $email]);
    $orders = $st->fetchAll();
    $back = '/admin/company/'.$cid.'/customer/'.rawurlencode($email);
    if (!$orders) { flash_set('error', 'No paid payments found for this customer.'); redirect($back); }

    $custName = '';
    $atts = [];
    foreach ($orders as $o) {
        $uid = (string)$o['uid'];
        if ($custName === '') $custName = (string)($o['customer_name'] ?? '');
        $ls = db()->prepare('SELECT * FROM payment_links WHERE id=?');
        $ls->execute([(int)$o['link_id']]);
        $link = $ls->fetch() ?: ['title'=>'Payment','description'=>'','currency'=>$o['currency']];
        // Make sure invoice + receipt exist (records copies).
        if (empty($o['invoice_no'])) {
            $d = generate_documents($company, $o, $link);
            db()->prepare('UPDATE orders SET invoice_no=?, invoice_pdf=?, receipt_pdf=? WHERE uid=?')
                ->execute([$d['invoice_no'], $d['invoice_pdf'], $d['receipt_pdf'], $uid]);
            $o['invoice_no']=$d['invoice_no']; $o['invoice_pdf']=$d['invoice_pdf']; $o['receipt_pdf']=$d['receipt_pdf'];
        }
        $tag = substr($uid, 0, 6);
        if (!empty($o['receipt_pdf']) && is_file((string)$o['receipt_pdf'])) $atts[] = ['path'=>$o['receipt_pdf'], 'name'=>'Receipt-'.$tag.'.pdf'];
        if (!empty($o['invoice_pdf']) && is_file((string)$o['invoice_pdf'])) $atts[] = ['path'=>$o['invoice_pdf'], 'name'=>'Invoice-'.$tag.'.pdf'];
        if ($disp = dispute_document($company, $o, $link)) $atts[] = ['path'=>$disp['path'], 'name'=>'DisputeShield-'.$tag.'.pdf'];
        if ($fb = feedback_document($company, $o, $link)) $atts[] = ['path'=>$fb['path'], 'name'=>'IP-Report-'.$tag.'.pdf'];
        if ($fbl = feedback_letter_document($company, $o, $link)) $atts[] = ['path'=>$fbl['path'], 'name'=>'Feedback-'.$tag.'.pdf'];
    }

    // Every copy: the company's own email + the SMTP/admin mailbox (and the "send copies to" address).
    $recips = [];
    $coEmail = trim((string)($company['email'] ?? ''));
    if ($coEmail !== '' && filter_var($coEmail, FILTER_VALIDATE_EMAIL)) $recips[strtolower($coEmail)] = [$coEmail, (string)$company['name']];
    foreach (admin_notify_recipients() as $a) { if (!isset($recips[strtolower($a)])) $recips[strtolower($a)] = [$a, '' . brand_name() . ' Admin']; }
    if (!$recips) { flash_set('error', 'No company email or SMTP/admin email configured. Add the company email or set Email Settings.'); redirect($back); }
    if (!$atts) { flash_set('error', 'No documents available for this customer yet.'); redirect($back); }

    $who = ($custName !== '' ? $custName : $email);
    $total = 0.0; foreach ($orders as $o) $total += (float)$o['amount'];

    $body = brand_email($company, brand_email_rows($company, ['Customer' => h($who), 'Email' => h($email), 'Paid payments' => (string)count($orders), 'Total paid' => h(money($total, (string)($orders[0]['currency'] ?? 'USD'))), 'Documents attached' => (string)count($atts)])
        . '<p style="margin:14px 0 0;font-size:12.5px;color:#64748b">Receipts, invoices, dispute-shield and IP/feedback reports for every paid payment are attached as PDF.</p>',
        ['kicker' => 'Document bundle', 'title' => $who, 'hero' => h(money($total, (string)($orders[0]['currency'] ?? 'USD'))), 'heroLabel' => 'Total across ' . count($orders) . ' payment(s)']);
    foreach ($recips as [$to, $toName]) {
        mailer_enqueue($to, $toName, 'All documents - '.$company['name'].' - '.$who.' ('.count($orders).' payments)', $body, $atts);
    }
    mail_queue_drain_incremental();
    // Mark each order as delivered so the Delivery Log indicator lights up.
    $now = gmdate('c');
    $upd = db()->prepare('UPDATE orders SET docs_emailed=1, docs_emailed_at=? WHERE uid=?');
    foreach ($orders as $o) $upd->execute([$now, (string)$o['uid']]);
    flash_set('success', 'Queued '.count($atts).' PDF documents for '.$who.' to '.implode(' and ', array_map(fn($r) => $r[0], $recips)).'.');
    redirect($back);
}


/* ================= Gateway OVERVIEW (enable toggles + mode + edit links) ================= */
function admin_gateway_page(array $company): void {
    $cid = (int)$company['id']; $mode = company_mode($cid); $live = $mode === 'live';
    layout_head($company['name'].' - Gateways'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'gateway');
    echo '<div class="mb-4"><h2 class="text-lg font-extrabold text-slate-800 flex items-center gap-2">&#128179; API / Payment Gateway</h2>
        <p class="text-sm text-slate-500">Enable a gateway and set Test/Live mode. Click Edit to configure this company\'s API credentials & webhooks.</p></div>';

    // Configured-gateway status row: each configured gateway shown in green.
    $statusList = [];
    foreach (configured_card_gateway_accounts($cid) as $k => $label) $statusList[] = $label;
    if (paypal_configured($cid)) $statusList[] = 'PayPal';
    echo '<div class="mb-5 rounded-2xl border border-slate-200 bg-white p-4" data-testid="gateway-status-row">';
    echo '<p class="text-xs font-bold text-slate-500 uppercase tracking-wide mb-2">Configured gateway accounts <span class="normal-case font-medium text-slate-400">(each card account has its own Sandbox/Live switch)</span></p>';
    echo '<div class="flex flex-wrap gap-2">';
    if ($statusList) {
        foreach ($statusList as $label) {
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i','-',$label));
            echo '<span class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-full px-3 py-1.5" data-testid="gw-green-'.$slug.'">&#10003; '.h($label).'</span>';
        }
    } else {
        echo '<span class="text-xs text-slate-400 font-medium" data-testid="gw-none">No gateway account configured yet.</span>';
    }
    echo '</div></div>';

    echo '<form method="post" action="/admin/company/'.$cid.'/gateway/save" class="space-y-5">'.csrf_field();
    // mode banner
    echo '<div class="rounded-2xl border '.($live?'border-emerald-300 bg-emerald-50':'border-amber-300 bg-amber-50').' p-4 flex flex-wrap items-center justify-between gap-3">';
    echo '<div class="flex items-center gap-3 min-w-0 flex-1 basis-60"><span class="shrink-0 text-xs font-extrabold px-2.5 py-1 rounded-full '.($live?'bg-emerald-600 text-white':'bg-amber-500 text-white').'">'.($live?'LIVE MODE':'TEST MODE').'</span>';
    echo '<div><p class="font-semibold text-slate-800 text-sm">Company default mode <span class="font-normal text-slate-500">(PayPal)</span></p><p class="text-xs text-slate-500">'.($live?'PayPal processes real payments.':'PayPal runs in sandbox - use test credentials.').' Card gateway accounts each have their <b>own</b> Sandbox/Live switch on the Card Payment API page.</p></div></div>';
    echo '<label class="inline-flex items-center gap-2 cursor-pointer text-sm font-semibold"><span class="'.(!$live?'text-slate-800':'text-slate-400').'">Test</span>';
    echo '<span class="relative inline-block w-11 h-6"><input type="checkbox" name="gw_mode_live" value="1" class="peer sr-only" '.($live?'checked':'').'><span class="absolute inset-0 rounded-full bg-slate-300 peer-checked:bg-emerald-500 transition"></span><span class="absolute left-0.5 top-0.5 h-5 w-5 rounded-full bg-white transition peer-checked:translate-x-5"></span></span>';
    echo '<span class="'.($live?'text-emerald-600':'text-slate-400').'">Live</span></label></div>';

    echo '<div class="grid grid-cols-1 lg:grid-cols-2 gap-5">';
    // Card card
    $cardOk = card_configured($cid); $prov = strtoupper(card_provider($cid));
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5">';
    echo '<div class="flex items-start justify-between"><div class="flex items-center gap-3"><span class="h-11 w-11 rounded-xl bg-brand-50 text-brand-600 grid place-items-center text-xl">&#128179;</span>';
    $gwSummary = []; foreach (GW_CARD_PROVIDERS as $pv) { $n = count(array_filter(gw_accounts($cid, $pv), fn($a) => card_gateway_ready_acct($cid, $pv, (int)$a['id']))); if ($n > 0) $gwSummary[] = gw_provider_names()[$pv].($n > 1 ? ' ×'.$n : ''); }
    echo '<div><h3 class="font-bold text-slate-800">Card Payments</h3><p class="text-xs text-slate-500">'.($gwSummary ? 'Accounts: <b>'.h(implode(', ', $gwSummary)).'</b>' : 'No card account yet').'</p>'.($cardOk?'<span class="text-xs font-bold text-emerald-600">&#10003; Configured</span>':'<span class="text-xs font-bold text-slate-400">Not configured</span>').'</div></div>';
    echo toggle_switch('card_enabled', card_enabled($cid)).'</div>';
    echo '<a href="/admin/company/'.$cid.'/gateway/card" class="mt-4 block text-center text-sm font-semibold text-brand-600 bg-brand-50 rounded-xl py-2.5 hover:bg-brand-100">Manage Card Accounts &rarr;</a></div>';
    // PayPal card
    $ppOk = paypal_configured($cid);
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5">';
    echo '<div class="flex items-start justify-between"><div class="flex items-center gap-3"><span class="h-11 w-11 rounded-xl bg-sky-50 text-sky-600 grid place-items-center text-xl font-extrabold">P</span>';
    echo '<div><h3 class="font-bold text-slate-800">PayPal</h3><p class="text-xs text-slate-500">PayPal Orders API</p>'.($ppOk?'<span class="text-xs font-bold text-emerald-600">&#10003; Configured</span>':'<span class="text-xs font-bold text-slate-400">Not configured</span>').'</div></div>';
    echo toggle_switch('paypal_enabled', paypal_enabled($cid)).'</div>';
    echo '<a href="/admin/company/'.$cid.'/gateway/paypal" class="mt-4 block text-center text-sm font-semibold text-sky-600 bg-sky-50 rounded-xl py-2.5 hover:bg-sky-100">Edit PayPal Credentials &rarr;</a></div>';
    echo '</div>';
    // Test connection (current mode) - pings each configured gateway with saved keys.
    $mCur = company_mode($cid);
    $tests = [];
    foreach (GW_CARD_PROVIDERS as $pv) {
        foreach (gw_accounts($cid, $pv) as $a) {
            if (!card_gateway_ready_acct($cid, $pv, (int)$a['id'])) continue;
            $tests[] = ['gw'=>'card', 'card_provider'=>$pv, 'acct'=>(int)$a['id'], 'mode'=>$a['mode'], 'label'=>gw_account_title($cid, $pv, (int)$a['id']).' ('.$a['mode'].')'];
        }
    }
    if (paypal_configured($cid)) $tests[] = ['gw'=>'paypal', 'acct'=>0, 'mode'=>$mCur, 'label'=>'PayPal'];
    echo '<div class="rounded-2xl border border-slate-200 bg-white p-4" data-testid="test-connection-section">';
    echo '<div class="flex items-center justify-between gap-3 flex-wrap"><div><p class="font-semibold text-slate-800 text-sm flex items-center gap-2">&#128268; Test Connection</p><p class="text-xs text-slate-500">Ping every configured gateway account with the keys of <b>its own</b> mode (PayPal: '.h(strtoupper($mCur)).') and show a live status. Run this before sharing a payment link.</p></div>';
    if ($tests) echo '<button type="button" data-testid="test-conn-run-btn" onclick="plTestConn(this)" class="shrink-0 rounded-xl bg-slate-800 text-white text-sm font-semibold px-4 py-2.5 hover:bg-slate-700">Test connection</button>';
    else echo '<span class="text-xs text-slate-400 font-medium" data-testid="test-conn-none">Configure a gateway first.</span>';
    echo '</div><div id="test-conn-results" class="mt-3 hidden space-y-2"></div></div>';
    // Go-live readiness check
    echo '<div class="rounded-2xl border border-slate-200 bg-white p-4" data-testid="golive-section">';
    echo '<div class="flex items-center justify-between gap-3 flex-wrap"><div><p class="font-semibold text-slate-800 text-sm flex items-center gap-2">&#128640; Go-Live Readiness Check</p><p class="text-xs text-slate-500">Confirm your <b>live</b> keys work (and Advanced Card Payments) before switching this company to Live.</p></div>';
    echo '<button type="button" data-testid="golive-run-btn" onclick="plGoLive(this)" class="shrink-0 rounded-xl bg-slate-800 text-white text-sm font-semibold px-4 py-2.5 hover:bg-slate-700">Run readiness check</button></div>';
    echo '<div id="golive-results" class="mt-3 hidden space-y-2"></div></div>';
    echo '<div class="flex justify-end"><button class="px-6 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">Save</button></div>';
    echo '</form>';
    echo '<script>
    async function plGoLiveReq(activate){
      var r=await fetch("/admin/company/'.$cid.'/golive",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify({activate:!!activate})});
      return await r.json();
    }
    async function plGoLive(btn){
      var box=document.getElementById("golive-results"); box.classList.remove("hidden");
      var ot=btn.innerHTML; btn.disabled=true; btn.innerHTML="Checking\u2026";
      box.innerHTML="<div class=\"text-sm text-slate-400\">Validating live credentials with the gateways\u2026</div>";
      try{ plGoLiveRender(await plGoLiveReq(false)); }
      catch(e){ box.innerHTML="<div class=\"text-sm text-rose-600\">Could not run the check. Please try again.</div>"; }
      btn.disabled=false; btn.innerHTML=ot;
    }
    function plGoLiveRender(d){
      var box=document.getElementById("golive-results");
      var icon={pass:"\u2705",fail:"\u274C",warn:"\u26A0\uFE0F"};
      var color={pass:"text-emerald-700 bg-emerald-50 border-emerald-200",fail:"text-rose-700 bg-rose-50 border-rose-200",warn:"text-amber-700 bg-amber-50 border-amber-200"};
      var html="";
      (d.checks||[]).forEach(function(c){
        html+="<div class=\"rounded-lg border px-3 py-2 text-xs "+(color[c.status]||"")+"\" data-testid=\"golive-item\"><div class=\"font-semibold\">"+(icon[c.status]||"")+" "+c.label+"</div>"+(c.detail?"<div class=\"opacity-80 mt-0.5\">"+c.detail+"</div>":"")+"</div>";
      });
      var banner;
      if(d.activated){
        banner="<div class=\"rounded-xl border border-emerald-400 bg-emerald-100 text-emerald-800 text-sm font-bold px-3 py-2.5\" data-testid=\"golive-banner-live\">\uD83C\uDF89 This company is now LIVE. Reloading\u2026</div>";
        box.innerHTML=banner+html; setTimeout(function(){location.reload();},1200); return;
      }
      if(d.ok && d.mode==="live"){
        banner="<div class=\"rounded-xl border border-emerald-300 bg-emerald-100 text-emerald-800 text-sm font-bold px-3 py-2.5\" data-testid=\"golive-banner-ok\">\u2705 All critical checks passed \u2014 this company is LIVE and fully set up.</div>";
      } else if(d.ok){
        banner="<div class=\"rounded-xl border border-emerald-300 bg-emerald-100 text-emerald-800 text-sm font-bold px-3 py-2.5 flex items-center justify-between gap-3\" data-testid=\"golive-banner-ok\"><span>\u2705 All critical checks passed \u2014 you\u2019re ready to go live.</span><button type=\"button\" data-testid=\"golive-activate-btn\" onclick=\"plActivateLive(this)\" class=\"shrink-0 rounded-lg bg-emerald-600 text-white px-3 py-1.5 text-xs font-bold hover:bg-emerald-700\">Switch to Live now</button></div>";
      } else {
        banner="<div class=\"rounded-xl border border-rose-300 bg-rose-100 text-rose-800 text-sm font-bold px-3 py-2.5\" data-testid=\"golive-banner-fail\">\u274C Not ready \u2014 fix the "+d.failed+" item(s) marked \u274C before switching to Live.</div>";
      }
      box.innerHTML=banner+html;
    }
    async function plActivateLive(btn){
      if(!confirm("Switch this company AND every card gateway account to LIVE now? Real payments will be processed.")) return;
      btn.disabled=true; btn.innerHTML="Switching\u2026";
      try{ var d=await plGoLiveReq(true); if(d.activated){ plGoLiveRender(d); } else { plGoLiveRender(d); } }
      catch(e){ btn.disabled=false; btn.innerHTML="Switch to Live now"; alert("Could not switch to live. Please try again."); }
    }
    </script>';
    echo '<script>
    var PL_TESTS='.json_encode($tests).', PL_TEST_MODE='.json_encode($mCur).', PL_TEST_CID='.$cid.';
    async function plTestOne(t){
      var r=await fetch("/admin/company/"+PL_TEST_CID+"/gateway/validate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify({gw:t.gw,card_provider:t.card_provider||"",acct:t.acct||0,mode:t.mode||PL_TEST_MODE})});
      return await r.json();
    }
    async function plTestConn(btn){
      var box=document.getElementById("test-conn-results"); box.classList.remove("hidden"); box.innerHTML="";
      var ot=btn.innerHTML; btn.disabled=true; btn.innerHTML="Testing\u2026";
      for(var i=0;i<PL_TESTS.length;i++){
        var t=PL_TESTS[i];
        var row=document.createElement("div");
        row.className="rounded-lg border px-3 py-2 text-xs text-slate-500 border-slate-200 bg-slate-50";
        row.setAttribute("data-testid","test-conn-item");
        row.innerHTML="\u23F3 Testing "+t.label+"\u2026";
        box.appendChild(row);
        try{
          var d=await plTestOne(t);
          var ok=!!d.ok;
          row.className="rounded-lg border px-3 py-2 text-xs "+(ok?"text-emerald-700 bg-emerald-50 border-emerald-200":"text-rose-700 bg-rose-50 border-rose-200");
          row.innerHTML="<span class=\"font-semibold\">"+(ok?"\u2705":"\u274C")+" "+t.label+"</span> \u2014 "+((d.message||(ok?"Connected successfully":"Could not connect")));
        }catch(e){
          row.className="rounded-lg border px-3 py-2 text-xs text-rose-700 bg-rose-50 border-rose-200";
          row.innerHTML="<span class=\"font-semibold\">\u274C "+t.label+"</span> \u2014 Test failed. Please try again.";
        }
      }
      btn.disabled=false; btn.innerHTML=ot;
    }
    </script>';
    echo '</main>'; layout_foot();
}
/* ================= Go-Live readiness check (AJAX JSON) ================= */
function admin_golive_check(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    header('Content-Type: application/json');
    $checks = [];
    $cardOn = card_enabled($cid); $ppOn = paypal_enabled($cid);

    $checks[] = ['label'=>'At least one payment gateway is enabled',
        'status'=> ($cardOn || $ppOn) ? 'pass' : 'fail',
        'detail'=> ($cardOn || $ppOn) ? 'Card and/or PayPal is turned on.' : 'Enable Card and/or PayPal above before going live.'];

    if ($cardOn) {
        $accts = gw_accounts_all($cid);
        if (!$accts) $checks[] = ['label'=>'A card gateway account exists','status'=>'fail','detail'=>'Add a card gateway account on the Card Payment API page.'];
        foreach ($accts as $a) {
            $prov = (string)$a['provider']; $aid = (int)$a['id'];
            $t = gw_account_title($cid, $prov, $aid);
            gw_with_account($aid, function () use ($cid, $prov, $t, &$checks) {
                if ($prov === 'nmi') {
                    $has = trim((string)gws_get($cid,'nmi_security_key_live','')) !== '';
                    if (!$has) $checks[] = ['label'=>$t.': live Security Key present','status'=>'fail','detail'=>'Add the LIVE NMI Security Key for this account.'];
                    else { $r = nmi_validate($cid,'live',[]); $checks[] = ['label'=>$t.': live Security Key is valid','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'Authenticated with NMI (live).':('NMI: '.($r['message']??'validation failed'))]; }
                    $wk = trim((string)gws_get($cid,'nmi_webhook_key_live','')) !== '';
                    $checks[] = ['label'=>$t.': live Webhook Signing Key saved','status'=>$wk?'pass':'warn','detail'=>$wk?'Sale confirmations and refunds/voids made in NMI sync to ' . brand_name() . '.':'Add this account\'s webhook URL in NMI > Settings > Webhooks and paste its Signing Key.'];
                } elseif ($prov === 'stripe') {
                    $r = stripe_validate($cid,'live',[]);
                    $checks[] = ['label'=>$t.': live keys are valid','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'Authenticated with Stripe (live).':('Stripe: '.($r['message']??'add the LIVE pk_live_/sk_live_ keys'))];
                    $whs = trim((string)gws_get($cid,'stripe_whsec_live','')) !== '';
                    $checks[] = ['label'=>$t.': live webhook signing secret set','status'=>$whs?'pass':'warn','detail'=>$whs?'Refunds and async confirmations will sync.':'Add the LIVE endpoint whsec so refunds/3DS confirmations sync automatically.'];
                } elseif ($prov === 'quickbooks') {
                    $r = qb_validate($cid,'live',[]);
                    $checks[] = ['label'=>$t.': QuickBooks (live) connected & authorized','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'Production QuickBooks Payments connection is active.':('QuickBooks: '.($r['message']??'connect the Production account'))];
                } elseif ($prov === 'custom') {
                    $r = custom_validate($cid,'live',[]);
                    $checks[] = ['label'=>$t.': live endpoint set','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'HTTPS endpoint configured. Run a small live test charge to confirm.':('Custom: '.($r['message']??'add a valid HTTPS endpoint'))];
                } else {
                    $has = trim((string)gws_get($cid,'authnet_login_id_live','')) !== '' && trim((string)gws_get($cid,'authnet_transaction_key_live','')) !== '';
                    if (!$has) $checks[] = ['label'=>$t.': live keys present','status'=>'fail','detail'=>'Add the LIVE API Login ID + Transaction Key for this account.'];
                    else { $r = authnet_validate($cid,'live',[]); $checks[] = ['label'=>$t.': live keys are valid','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'Authenticated with Authorize.Net (live).':('Authorize.Net: '.($r['message']??'validation failed'))]; }
                    $sig = trim((string)gws_get($cid,'authnet_signature_key_live','')) !== '';
                    $checks[] = ['label'=>$t.': live Signature Key saved (webhooks)','status'=>$sig?'pass':'warn','detail'=>$sig?'Refunds/voids/fraud-review results made in Authorize.Net sync to ' . brand_name() . '.':'Create a Signature Key in Authorize.Net, paste it on this account, then add its webhook URL in Authorize.Net > Webhook Notifications.'];
                }
            });
        }
        $devices = count(push_subs_get());
        $checks[] = ['label'=>'Phone / desktop alerts registered for sales & chargebacks','status'=>$devices>0?'pass':'warn','detail'=>$devices>0?($devices.' device(s) will be alerted on every paid transaction and chargeback.'):'No device has tapped "Enable alerts" yet (top bar bell) - you would not be alerted on your phone.'];
        $imapOk = company_imap_configured($cid);
        $checks[] = ['label'=>'Chargeback mail watcher (company inbox connected)','status'=>$imapOk?'pass':'warn','detail'=>$imapOk?'Authorize.Net/NMI send chargebacks by EMAIL (no webhook). The watcher scans this company\'s inbox every 10 minutes and flags + alerts automatically.':'Connect the company mailbox (Inbox tab) so chargeback notices from Authorize.Net/NMI are detected and alerted automatically; otherwise mark chargebacks manually on the transaction.'];
    }

    if ($ppOn) {
        $has = trim((string)setting_get($cid,'paypal_client_id_live','')) !== '' && trim((string)setting_get($cid,'paypal_secret_live','')) !== '';
        if (!$has) $checks[] = ['label'=>'PayPal live keys present','status'=>'fail','detail'=>'Add your LIVE Client ID + Secret on the PayPal credentials page.'];
        else { $r = paypal_validate($cid,'live',[]); $checks[] = ['label'=>'PayPal live keys are valid','status'=>$r['ok']?'pass':'fail','detail'=>$r['ok']?'Obtained a live PayPal access token.':('PayPal: '.($r['message']??'validation failed'))]; }
        $checks[] = ['label'=>'Optional: PayPal inline card form (Advanced Card Payments)','status'=>'warn','detail'=>'Not required - card payments succeed either way. If "Advanced Credit & Debit Card Payments" is ON in your PayPal account, customers type the card on your page with billing auto-filled; if OFF, checkout automatically uses PayPal\'s built-in card button instead. (Can\'t be auto-detected, so just confirm in PayPal.)'];
        $isLive = company_mode($cid) === 'live';
        $wh = ['state' => 'error', 'msg' => ''];
        if ($isLive) { try { $wh = pp_webhook_check($company); } catch (Throwable $e) { $wh['msg'] = $e->getMessage(); } }
        $whOk = ($wh['state'] ?? '') === 'ok'; $whMsg = strip_tags((string)($wh['msg'] ?? ''));
        $checks[] = ['label'=>'Live PayPal webhook (refunds, disputes and late confirmations sync automatically)','status'=>$whOk?'pass':'warn',
            'detail'=>$whOk ? $whMsg.'.' : ('Not needed for a payment to succeed. '.(!$isLive ? 'Switch this company to Live, then run this check again.' : $whMsg.(pp_on_primary_host() && !pp_is_preview_host(pp_request_host()) ? ' - press "Fix webhook" on the PayPal page.' : ' (this check ran on a copy of the site - run it on the live domain).')))];
    }

    $smtpOk = trim((string)setting_get(0,'smtp_host','')) !== '' && trim((string)setting_get(0,'smtp_user','')) !== '';
    $checks[] = ['label'=>'SMTP email configured','status'=>$smtpOk?'pass':'warn','detail'=>$smtpOk?'Receipts & invoices will be emailed.':'Set SMTP under Settings so receipts/invoices are emailed (optional but recommended).'];

    $failed = array_values(array_filter($checks, fn($c)=>$c['status']==='fail'));
    $ok = empty($failed);
    // One-click activation: flip to Live only when every critical check passes.
    $activated = false;
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($ok && !empty($body['activate'])) {
        $ppBefore = paypal_cfg($cid);
        setting_set($cid, 'gw_mode', 'live');
        foreach (gw_accounts_all($cid) as $a) gw_with_account((int)$a['id'], fn() => gws_set($cid, 'gw_mode', 'live')); // every card account goes live too
        $activated = true;
        $ppAfter = paypal_cfg($cid);
        if (paypal_configured($cid) && $ppBefore['client_id'] !== $ppAfter['client_id']) paypal_connect_fresh($company);
    }
    json_out(['ok'=>$ok, 'checks'=>$checks, 'failed'=>count($failed), 'activated'=>$activated, 'mode'=>company_mode($cid)]);
}

function admin_gateway_save(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    $ppBefore = paypal_cfg($cid);
    setting_set($cid, 'gw_mode', isset($_POST['gw_mode_live']) ? 'live' : 'test');
    setting_set($cid, 'card_enabled', isset($_POST['card_enabled']) ? '1' : '0');
    setting_set($cid, 'paypal_enabled', isset($_POST['paypal_enabled']) ? '1' : '0');
    $ppAfter = paypal_cfg($cid);
    $extra = paypal_configured($cid) && $ppBefore['client_id'] !== $ppAfter['client_id'] ? ' ' . paypal_connect_fresh($company) : '';
    flash_set('success', 'Gateway settings saved.' . $extra);
    redirect('/admin/company/'.$cid.'/gateway');
}

/* ================= Credential field helpers ================= */
function cred_row(int $cid, string $key, string $label, bool $secret): string {
    $saved = (string)gws_get($cid, $key, ''); // honours the gateway account being rendered
    if ($secret) {
        $ph = $saved !== '' ? 'Saved '.mask_secret($saved).' (blank = keep)' : 'Enter '.strtolower($label);
        return '<div class="mb-3"><label class="block text-xs font-semibold text-slate-500 mb-1">'.h($label).'</label>
            <input type="password" name="'.h($key).'" value="" placeholder="'.h($ph).'" autocomplete="off" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    }
    return '<div class="mb-3"><label class="block text-xs font-semibold text-slate-500 mb-1">'.h($label).'</label>
        <input type="text" name="'.h($key).'" value="'.h($saved).'" placeholder="'.h('Enter '.strtolower($label)).'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
}
function cred_column(string $title, bool $active, string $inner, string $gw, string $mode): string {
    $o = '<div class="rounded-xl border-2 '.($active?'border-emerald-400 bg-emerald-50':'border-slate-200 bg-slate-50').' p-4">';
    $o .= '<div class="flex items-center justify-between mb-3"><span class="font-bold text-slate-700 text-sm">'.h($title).'</span>'.($active?'<span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-emerald-500 text-white">ACTIVE</span>':'').'</div>';
    $o .= $inner;
    $o .= '<button type="button" onclick="plValidate(\''.$gw.'\',\''.$mode.'\',this)" class="w-full mt-1 rounded-lg border border-slate-300 bg-white text-slate-600 text-sm font-semibold py-1.5 hover:bg-slate-100">Validate '.h($mode).' credentials</button><div class="pl-vr text-xs mt-1"></div></div>';
    return $o;
}
/* Terms & Conditions editor + AI generator for a specific gateway (card|paypal).
 * For card, $provider scopes the terms + billing name to ONE card provider (authnet, nmi, …)
 * so Authorize.Net and NMI can each bill under their own company name. */
function gateway_terms_block(int $cid, string $gateway, string $provider = '', int $acct = 0): string {
    $isCard = $gateway !== 'paypal';
    $key = $isCard ? ('terms_conditions_card' . ($provider !== '' ? '_' . $provider : '')) : 'terms_conditions_paypal';
    $gw = $isCard ? ('card' . ($provider !== '' ? '_' . $provider : '') . ($acct > 0 ? '_a' . $acct : '')) : 'paypal';
    $merchant = $isCard ? card_business_name($cid, $provider, $acct) : trim((string)setting_get($cid, 'paypal_business_name', ''));
    $cur = trim((string)setting_get($cid, gws_key($acct, $key), ''));
    $provNames = ['authnet' => 'Authorize.Net', 'nmi' => 'NMI', 'stripe' => 'Stripe', 'quickbooks' => 'QuickBooks', 'custom' => 'Custom gateway'];
    $label = $isCard ? ($provider !== '' ? ($provNames[$provider] ?? ucfirst($provider)) : 'Card') : 'PayPal';
    $note = $merchant !== ''
        ? 'AI will draft terms under your '.$label.' billing name: <span class="font-semibold text-slate-500" data-testid="terms-merchant-'.$gw.'">'.h($merchant).'</span>. Customers who pay via '.$label.' will tick these.'
        : 'Type the '.$label.' Company / Billing Name above, then click Generate - the terms are drafted under that exact billing name (no need to Save first).';
    $o = '<div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 mt-1" data-testid="gateway-terms-'.$gw.'">';
    $o .= '<div class="flex items-center justify-between gap-2 flex-wrap mb-1"><label class="block text-xs font-semibold text-slate-600 min-w-0">'.strtoupper($label).' TERMS &amp; CONDITIONS <span class="text-slate-400 font-normal normal-case">(customers who pay via '.$label.' agree to these; blank = built-in default)</span></label>';
    $o .= '<div class="flex items-center gap-3 flex-wrap">';
    if ($gateway === 'paypal') {
        $cardTerms = company_terms_text($cid, 'card');
        $o .= '<button type="button" data-testid="copy-card-terms-btn" data-card-terms="'.h($cardTerms).'" onclick="plCopyCardTerms(this)" class="text-xs font-semibold text-slate-500 hover:text-slate-700 whitespace-nowrap">&#128203; Copy from Card terms</button>';
    }
    $o .= '<button type="button" data-testid="generate-terms-btn-'.$gw.'" onclick="plGenTerms(\''.$gw.'\',this)" class="text-xs font-semibold text-brand-600 hover:text-brand-700 whitespace-nowrap">&#10024; Generate with AI</button></div></div>';
    $o .= '<textarea name="'.$key.'" id="termsField_'.$gw.'" data-testid="terms-field-'.$gw.'" rows="7" placeholder="'.(niche_is_booking(niche_of_cid($cid)) ? 'Leave blank to use the built-in '.h(strtolower(NICHES[niche_of_cid($cid)])).' terms, or click Generate with AI.' : 'Leave blank to use the strong default digital-services terms, or click Generate with AI.').'" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs leading-relaxed focus:ring-2 focus:ring-brand-500 outline-none">'.h($cur).'</textarea>';
    $o .= '<p id="termsHint_'.$gw.'" class="text-[11px] text-slate-400 mt-1">'.$note.'</p>';
    $o .= '</div>';
    return $o;
}
function gateway_terms_js(int $cid): string {
    return '<script>function plCopyCardTerms(btn){var fld=document.getElementById("termsField_paypal"),hint=document.getElementById("termsHint_paypal");var t=btn.getAttribute("data-card-terms")||"";if(fld.value.trim()!==""&&!confirm("Replace the current PayPal terms with your Card terms?"))return;fld.value=t;if(hint)hint.textContent="Copied your Card terms. Review the billing name, edit if needed, then Save.";var ot=btn.innerHTML;btn.innerHTML="\\u2713 Copied";setTimeout(function(){btn.innerHTML=ot;},1500);}
async function plGenTerms(gw,btn){var fld=document.getElementById("termsField_"+gw),hint=document.getElementById("termsHint_"+gw);var prov=gw.indexOf("card_")===0?gw.slice(5).replace(/_a\d+$/,""):"";var nameEl=document.querySelector("[data-terms-name=\""+gw+"\"]")||(prov?document.querySelector("input[name=card_business_name_"+prov+"]"):(gw==="paypal"?document.querySelector("input[name=paypal_business_name]"):null));var typed=nameEl?nameEl.value.trim():"";if(prov&&typed===""){if(hint)hint.textContent="Type the Merchant / Company Name for this gateway above first - the terms are drafted under that exact name.";nameEl&&nameEl.focus();return;}btn.disabled=true;var ot=btn.textContent;btn.textContent="Generating\\u2026";if(hint)hint.textContent="Drafting terms with AI under "+(typed||"your billing name")+" (this can take ~15s)\\u2026";try{var r=await fetch("/admin/terms/generate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify({company_id:'.$cid.',gateway:gw,provider:prov,merchant_name:typed})});var d=await r.json();if(d.ok){fld.value=d.terms;if(hint)hint.textContent="Draft ready under \\""+(d.merchant||typed)+"\\" - review, edit if needed, then Save.";}else{if(hint)hint.textContent=d.error||"Could not generate terms.";}}catch(e){if(hint)hint.textContent="Generation failed.";}btn.disabled=false;btn.textContent=ot;}</script>';
}
function gateway_validate_js(int $cid): string {
    return '<script>function plValidate(gw,mode,btn){var box=btn.nextElementSibling;box.textContent="Validating...";box.className="pl-vr text-xs mt-1 text-slate-400";
      var creds={gw:gw,mode:mode};var form=btn.closest("form");
      if(form){form.querySelectorAll("input[name],select[name]").forEach(function(el){if(el.type==="radio"||el.type==="checkbox"){if(el.checked)creds[el.name]=el.value;}else if(el.value!==""){creds[el.name]=el.value;}});}
      fetch("/admin/company/'.$cid.'/gateway/validate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify(creds)})
      .then(function(r){return r.json();}).then(function(d){box.textContent=(d.ok?"\u2713 ":"\u2717 ")+d.message; box.className="pl-vr text-xs mt-1 "+(d.ok?"text-emerald-600 font-semibold":"text-rose-600 font-semibold");})
      .catch(function(){box.textContent="Validation failed"; box.className="pl-vr text-xs mt-1 text-rose-600";});}</script>';
}

/* Start the Intuit OAuth2 flow for a company + mode. Requires Client ID/Secret saved. */
function admin_quickbooks_connect(array $company): void {
    $cid = (int)$company['id'];
    $mode = (($_GET['mode'] ?? 'test') === 'live') ? 'live' : 'test';
    $acct = (int)($_GET['acct'] ?? 0);
    if ($acct > 0 && !gw_account_get($cid, $acct)) { flash_set('error', 'Unknown QuickBooks account.'); redirect('/admin/company/'.$cid.'/gateway/card'); }
    gw_account_use($acct);
    if (qb_client_id($cid, $mode) === '' || qb_client_secret($cid, $mode) === '') {
        flash_set('error', 'Enter and Save your QuickBooks Client ID and Client Secret for '.$mode.' mode first.');
        redirect('/admin/company/'.$cid.'/gateway/card'.($acct > 0 ? '?acct='.$acct : ''));
    }
    $state = bin2hex(random_bytes(16));
    $_SESSION['qb_oauth'] = ['state' => $state, 'cid' => $cid, 'mode' => $mode, 'acct' => $acct, 'ts' => time()];
    redirect(qb_authorize_url($cid, $mode, $state));
}

/* Intuit OAuth2 redirect target: verify state, exchange code, store tokens+realm. */
function admin_quickbooks_callback(): void {
    $s = $_SESSION['qb_oauth'] ?? null;
    $state = (string)($_GET['state'] ?? '');
    if (!$s || !hash_equals((string)($s['state'] ?? ''), $state) || (time() - (int)($s['ts'] ?? 0)) > 900) {
        flash_set('error', 'QuickBooks connection expired or invalid. Please try again.');
        redirect('/admin');
    }
    $cid = (int)$s['cid']; $mode = $s['mode'] === 'live' ? 'live' : 'test';
    $acct = (int)($s['acct'] ?? 0);
    gw_account_use($acct); // tokens are stored on the account that started the connection
    unset($_SESSION['qb_oauth']);
    $company = company_by_id($cid);
    $back = '/admin/company/'.$cid.'/gateway/card'.($acct > 0 ? '?acct='.$acct : '');
    if (isset($_GET['error'])) { flash_set('error', 'QuickBooks authorization was denied.'); redirect($back); }
    $code = (string)($_GET['code'] ?? '');
    $realm = (string)($_GET['realmId'] ?? '');
    if ($code === '') { flash_set('error', 'QuickBooks did not return an authorization code.'); redirect($back); }
    [$st, $tok] = qb_exchange_code($cid, $mode, $code);
    if ($st >= 200 && $st < 300 && !empty($tok['access_token'])) {
        qb_store_tokens($cid, $mode, $tok, $realm);
        flash_set('success', 'QuickBooks connected for '.$mode.' mode.'.($realm !== '' ? ' Company realm '.$realm.'.' : ''));
    } else {
        flash_set('error', 'Could not connect to QuickBooks: '.($tok['error_description'] ?? $tok['error'] ?? ('HTTP '.$st)));
    }
    redirect($back);
}

/* QuickBooks "Connect / Reconnect" control shown inside each mode column. */
function qb_connect_block(int $cid, string $mode, int $acct = 0): string {
    $connected = qb_connected($cid, $mode);
    $realm = trim((string)gws_get($cid, 'qb_realm_id_' . $mode, ''));
    $status = $connected
        ? '<span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-600" data-testid="qb-status-'.$mode.($acct > 0 ? '-a'.$acct : '').'">&#10003; Connected'.($realm !== '' ? ' (Realm '.h($realm).')' : '').'</span>'
        : '<span class="inline-flex items-center gap-1 text-[11px] font-bold text-slate-400" data-testid="qb-status-'.$mode.($acct > 0 ? '-a'.$acct : '').'">Not connected</span>';
    $label = $connected ? 'Reconnect QuickBooks' : 'Connect to QuickBooks';
    $o  = '<div class="mt-1 rounded-xl bg-white border border-slate-200 p-3">';
    $o .= '<div class="flex items-center justify-between gap-2 mb-2"><span class="text-xs font-semibold text-slate-500">Connection</span>'.$status.'</div>';
    $o .= '<a href="/admin/company/'.$cid.'/quickbooks/connect?mode='.$mode.($acct > 0 ? '&acct='.$acct : '').'" data-testid="qb-connect-'.$mode.($acct > 0 ? '-a'.$acct : '').'" class="block text-center rounded-lg bg-[#2ca01c] text-white text-xs font-bold px-3 py-2 hover:opacity-90">'.$label.'</a>';
    $o .= '<p class="text-[11px] text-slate-400 mt-1">Save your Client ID &amp; Secret first, then connect. Redirect URI to register in Intuit: <code>'.h(qb_redirect_uri()).'</code></p>';
    $o .= '</div>';
    return $o;
}

function card_cred_columns(int $cid, string $pv, bool $live, int $acct = 0): string {
    if ($pv === 'authnet') {
        $sb = cred_row($cid,'authnet_login_id_test','API Login ID',false).cred_row($cid,'authnet_transaction_key_test','Transaction Key',true).cred_row($cid,'authnet_signature_key_test','Signature Key (webhooks)',true);
        $lv = cred_row($cid,'authnet_login_id_live','API Login ID',false).cred_row($cid,'authnet_transaction_key_live','Transaction Key',true).cred_row($cid,'authnet_signature_key_live','Signature Key (webhooks)',true);
    } elseif ($pv === 'nmi') {
        $sb = cred_row($cid,'nmi_security_key_test','Security Key',true).cred_row($cid,'nmi_username_test','Username (optional)',false).cred_row($cid,'nmi_password_test','Password (optional)',true).cred_row($cid,'nmi_webhook_key_test','Webhook Signing Key (NMI > Settings > Webhooks)',true);
        $lv = cred_row($cid,'nmi_security_key_live','Security Key',true).cred_row($cid,'nmi_username_live','Username (optional)',false).cred_row($cid,'nmi_password_live','Password (optional)',true).cred_row($cid,'nmi_webhook_key_live','Webhook Signing Key (NMI > Settings > Webhooks)',true);
    } elseif ($pv === 'stripe') {
        $sb = cred_row($cid,'stripe_pk_test','Publishable Key (pk_test_…)',false).cred_row($cid,'stripe_sk_test','Secret Key (sk_test_…)',true).cred_row($cid,'stripe_whsec_test','Webhook Signing Secret (whsec_…)',true);
        $lv = cred_row($cid,'stripe_pk_live','Publishable Key (pk_live_…)',false).cred_row($cid,'stripe_sk_live','Secret Key (sk_live_…)',true).cred_row($cid,'stripe_whsec_live','Webhook Signing Secret (whsec_…)',true);
    } elseif ($pv === 'quickbooks') {
        $sb = cred_row($cid,'qb_client_id_test','Client ID (Development)',false).cred_row($cid,'qb_client_secret_test','Client Secret (Development)',true).qb_connect_block($cid,'test',$acct);
        $lv = cred_row($cid,'qb_client_id_live','Client ID (Production)',false).cred_row($cid,'qb_client_secret_live','Client Secret (Production)',true).qb_connect_block($cid,'live',$acct);
    } else { // custom
        $sb = cred_row($cid,'custom_endpoint_test','Charge Endpoint URL (HTTPS)',false).cred_row($cid,'custom_secret_test','Bearer Secret / API Key',true).cred_row($cid,'custom_success_key_test','Success JSON field (default: status)',false).cred_row($cid,'custom_success_value_test','Success value (default: approved)',false);
        $lv = cred_row($cid,'custom_endpoint_live','Charge Endpoint URL (HTTPS)',false).cred_row($cid,'custom_secret_live','Bearer Secret / API Key',true).cred_row($cid,'custom_success_key_live','Success JSON field (default: status)',false).cred_row($cid,'custom_success_value_live','Success value (default: approved)',false);
    }
    $o = '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'.cred_column('Sandbox credentials', !$live, $sb, 'card', 'test').cred_column('Live / Production credentials', $live, $lv, 'card', 'live').'</div>';
    if ($pv === 'custom') $o .= '<p class="text-[11px] text-slate-400 mt-2">We POST JSON {amount,currency,reference,card{number,expiry,cvv},customer,billing} with an <code>Idempotency-Key</code> header. Reply 2xx with <code>{"status":"approved","transaction_id":"…"}</code> to approve. A <code>/refund</code> sub-path handles refunds.</p>';
    return $o;
}
/* Webhook URL block for one provider account (per-account URL for extra accounts). */
function card_webhook_block(array $company, string $pv, int $acct = 0): string {
    $cid = (int)$company['id'];
    $suffix = $acct > 0 ? '/a'.$acct : '';
    $o = '<div class="rounded-xl bg-slate-50 border border-slate-200 p-3 text-xs space-y-2 mt-4"><p class="font-semibold text-slate-600">Webhook URL <span class="font-normal text-slate-400">(paste into '.($acct > 0 ? 'this merchant\'s ' : 'the ').'gateway portal):</span></p>';
    if ($pv === 'authnet') $o .= webhook_row('Authorize.Net', base_url().'/webhook/authnet/'.$company['slug'].$suffix, '/admin/company/'.$cid.'/webhooks', 'authnet', $cid, $acct).'<p class="text-[11px] text-slate-400 mt-1">Authorize.Net will not save a webhook until a <b>Signature Key</b> exists in your Authorize.Net account (Account &rarr; Account and API Settings &rarr; API Credentials &amp; Keys). Create it there first, paste it in the Signature Key field above, then add the webhook (Account and API Settings &rarr; Webhook Notifications) with the Payment events. Click <b>Check</b> to see if this endpoint is ready.</p>';
    elseif ($pv === 'nmi') $o .= webhook_row('NMI', base_url().'/webhook/nmi/'.$company['slug'].$suffix, '/admin/company/'.$cid.'/webhooks', 'nmi', $cid, $acct).'<p class="text-[11px] text-slate-400 mt-1">In NMI &rarr; Settings &rarr; <b>Webhooks</b>: add this URL, tick the Transaction events (sale, refund, void, credit), then copy the <b>Signing Key</b> NMI shows into the field above. Chargebacks arrive by email and are picked up by the Chargeback mail watcher. Click <b>Check</b> to see if this endpoint is ready.</p>';
    elseif ($pv === 'stripe') $o .= webhook_row('Stripe', base_url().'/webhook/stripe/'.$company['slug'].$suffix).'<p class="text-[11px] text-slate-400 mt-1">Subscribe to payment_intent.succeeded, payment_intent.payment_failed and charge.refunded, then paste the endpoint\'s whsec above.</p>';
    elseif ($pv === 'quickbooks') $o .= '<p class="text-slate-400">QuickBooks uses OAuth - no webhook needed. Connect above for each mode.</p>';
    else $o .= '<p class="text-slate-400">Custom gateway is confirmed synchronously from your endpoint\'s reply - no webhook required.</p>';
    return $o.'</div>';
}
/* ================= Card detail page: every provider, every account ================= */
function admin_gateway_card_page(array $company): void {
    $cid = (int)$company['id'];
    $names = gw_provider_names();
    $default = gw_default_account($cid);
    $selAcct = (int)($_GET['acct'] ?? 0);
    $selRow = gw_account_get($cid, $selAcct);
    $selProv = $selRow ? (string)$selRow['provider'] : (string)($_GET['prov'] ?? '');
    if (!in_array($selProv, GW_CARD_PROVIDERS, true)) $selProv = $default ? (string)$default['provider'] : 'authnet';
    $openNew = (string)($_GET['new'] ?? '') === '1';
    $allAccounts = []; foreach (GW_CARD_PROVIDERS as $pv) $allAccounts[$pv] = gw_accounts($cid, $pv);

    layout_head($company['name'].' - Card Payment API'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'gateway');
    echo '<div class="mb-5 flex items-start justify-between gap-3 flex-wrap"><div><h2 class="text-lg font-extrabold text-slate-800 flex items-center gap-2">&#128179; Card Payment API</h2>
        <p class="text-sm text-slate-500">Every card gateway account has its <b>own</b> keys, Sandbox/Live switch, billing name, terms and webhook URL. Add as many as you need (two Authorize.Net merchants, Stripe and NMI side by side, …) - each one is picked separately when you create a payment link.</p></div>';
    echo '<a href="/admin/company/'.$cid.'/gateway" class="text-sm font-semibold text-slate-500 hover:text-slate-700">&larr; Gateways</a></div>';

    // Provider tiles
    echo '<div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-6" data-testid="card-provider-tiles">';
    foreach (GW_CARD_PROVIDERS as $pv) {
        $accts = $allAccounts[$pv];
        $ready = count(array_filter($accts, fn($a) => card_gateway_ready_acct($cid, $pv, (int)$a['id'])));
        $isDefault = $default && $default['provider'] === $pv;
        echo '<button type="button" data-prov-tile="'.$pv.'" data-testid="card-prov-'.$pv.'" onclick="plProv(\''.$pv.'\')" class="text-left rounded-2xl border-2 p-4 transition hover:border-brand-300 '.($pv === $selProv ? 'border-brand-500 bg-brand-50/40' : 'border-slate-200 bg-white').'">';
        echo '<div class="flex items-center justify-between gap-2"><span class="font-bold text-slate-800 text-sm">'.h($names[$pv]).'</span>'.($isDefault ? '<span class="text-[9px] font-extrabold px-1.5 py-0.5 rounded-full bg-brand-600 text-white" title="Used by “Any gateway” links">DEFAULT</span>' : '').'</div>';
        if (!$accts) echo '<p class="text-[11px] text-slate-400 mt-1" data-testid="prov-count-'.$pv.'">No account yet</p>';
        else echo '<p class="text-[11px] mt-1 '.($ready > 0 ? 'text-emerald-600 font-semibold' : 'text-amber-600 font-semibold').'" data-testid="prov-count-'.$pv.'">'.$ready.' of '.count($accts).' account'.(count($accts) === 1 ? '' : 's').' ready</p>';
        echo '</button>';
    }
    echo '</div>';

    foreach (GW_CARD_PROVIDERS as $pv) {
        $accts = $allAccounts[$pv];
        // Which account of this provider opens first.
        $cur = 'new';
        if ($accts) {
            $cur = (string)$accts[0]['id'];
            if ($default && $default['provider'] === $pv) $cur = (string)$default['id'];
            if ($selRow && (string)$selRow['provider'] === $pv) $cur = (string)$selAcct;
        }
        if ($openNew && $pv === $selProv) $cur = 'new';
        echo '<section data-prov="'.$pv.'" data-testid="prov-section-'.$pv.'" class="'.($pv === $selProv ? '' : 'hidden ').'space-y-4">';
        // Header: account selector + add button
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 flex items-center justify-between gap-3 flex-wrap">';
        echo '<div class="flex items-center gap-3 flex-wrap min-w-0"><h3 class="font-bold text-slate-800">'.h($names[$pv]).' accounts</h3>';
        if ($accts) {
            echo '<select data-testid="acct-select-'.$pv.'" onchange="plAcct(\''.$pv.'\',this.value)" class="rounded-xl border border-slate-200 px-3 py-2 text-sm bg-white outline-none focus:ring-2 focus:ring-brand-500 max-w-full">';
            foreach ($accts as $a) {
                $aid = (int)$a['id'];
                $isD = $default && (int)$default['id'] === $aid;
                $rdy = card_gateway_ready_acct($cid, $pv, $aid);
                echo '<option value="'.$aid.'"'.((string)$aid === $cur ? ' selected' : '').' data-testid="acct-opt-'.$aid.'">'.h(gw_account_title($cid, $pv, $aid, false)).' · '.($a['mode'] === 'live' ? 'LIVE' : 'SANDBOX').($rdy ? ' ✓' : ' – keys incomplete').($isD ? ' · default' : '').'</option>';
            }
            echo '<option value="new"'.($cur === 'new' ? ' selected' : '').'>+ Add another '.h($names[$pv]).' account…</option></select>';
        }
        echo '</div>';
        echo '<button type="button" data-testid="acct-add-btn-'.$pv.'" onclick="plAcct(\''.$pv.'\',\'new\')" class="rounded-xl bg-slate-800 text-white text-sm font-semibold px-4 py-2 hover:bg-slate-700">+ Add '.h($names[$pv]).'</button>';
        echo '</div>';

        // One block per account
        foreach ($accts as $a) {
            $aid = (int)$a['id'];
            gw_account_use($aid);
            $aLive = $a['mode'] === 'live';
            $rdy = card_gateway_ready($cid, $pv);
            $isD = $default && (int)$default['id'] === $aid;
            $nLinks = gw_account_link_count($cid, $aid); $nOrders = gw_account_order_count($cid, $aid);
            echo '<div data-acct-of="'.$pv.'" data-acct="'.$aid.'" data-testid="acct-block-'.$aid.'" class="'.((string)$aid === $cur ? '' : 'hidden ').'bg-white rounded-2xl border border-slate-100 shadow-sm p-5">';
            echo '<form method="post" action="/admin/company/'.$cid.'/gateway/card/account/'.$aid.'/save" class="space-y-4">'.csrf_field().'<input type="hidden" name="card_provider" value="'.$pv.'"><input type="hidden" name="acct" value="'.$aid.'">';
            // title row
            echo '<div class="flex flex-wrap items-center justify-between gap-3">';
            echo '<div class="min-w-0"><p class="font-bold text-slate-800" data-testid="acct-title-'.$aid.'">'.h(gw_account_title($cid, $pv, $aid)).'</p>';
            echo '<p class="text-[11px] text-slate-400">Links using it: <b data-testid="acct-links-'.$aid.'">'.$nLinks.'</b> · payments taken: <b data-testid="acct-orders-'.$aid.'">'.$nOrders.'</b>'.($isD ? ' · <span class="text-brand-600 font-bold">default for “Any gateway” links</span>' : '').'</p></div>';
            echo '<div class="flex items-center gap-3 flex-wrap">';
            echo $rdy ? '<span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-emerald-500 text-white" data-testid="acct-ready-'.$aid.'">READY</span>' : '<span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-amber-500 text-white" data-testid="acct-ready-'.$aid.'">KEYS INCOMPLETE</span>';
            echo '<label class="inline-flex items-center gap-2 cursor-pointer text-xs font-semibold" title="Which keys this account charges with"><span class="'.(!$aLive ? 'text-amber-600' : 'text-slate-400').'">Sandbox</span>';
            echo '<span class="relative inline-block w-11 h-6"><input type="checkbox" name="gw_mode_live" value="1" data-testid="acct-mode-'.$aid.'" class="peer sr-only" '.($aLive ? 'checked' : '').' onchange="plModeHint(this)"><span class="absolute inset-0 rounded-full bg-amber-400 peer-checked:bg-emerald-500 transition"></span><span class="absolute left-0.5 top-0.5 h-5 w-5 rounded-full bg-white transition peer-checked:translate-x-5"></span></span>';
            echo '<span class="'.($aLive ? 'text-emerald-600' : 'text-slate-400').'">Live</span></label>';
            echo '</div></div>';
            echo '<p class="hidden text-[11px] font-semibold text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-1.5" data-mode-hint>Mode changed - click <b>Save account</b> to apply.</p>';
            // identity
            echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
            echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">COMPANY / BILLING NAME <span class="text-slate-400 font-normal">(on statements, receipts &amp; terms)</span></label><input type="text" name="acct_label" value="'.h($a['label']).'" data-terms-name="card_'.$pv.'_a'.$aid.'" data-testid="acct-label-'.$aid.'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-brand-500"></div>';
            echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">MERCHANT / PROCESSOR NAME <span class="text-slate-400 font-normal">(e.g. PaySafe, Maverick - shown in the link dropdown)</span></label><input type="text" name="acct_merchant" value="'.h($a['merchant']).'" data-testid="acct-merchant-'.$aid.'" placeholder="Who issued this account" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-brand-500"></div>';
            echo '</div>';
            echo card_cred_columns($cid, $pv, $aLive, $aid);
            $fr = fee_estimate_rates($cid, $aid);
            echo '<div class="rounded-xl border border-slate-100 bg-slate-50/60 px-4 py-3 flex flex-wrap items-center gap-3" data-testid="acct-fee-est-'.$aid.'"><div class="min-w-0 flex-1"><p class="text-xs font-semibold text-slate-600">PROCESSING FEE ESTIMATE</p><p class="text-[11px] text-slate-400">'.h(gw_provider_names()[$pv] ?? $pv).' does not report its fee per transaction, so Finance and the customer lists deduct this standard rate.</p></div>';
            echo '<label class="flex items-center gap-1 text-sm"><input type="number" step="0.01" min="0" max="20" name="fee_est_pct" value="'.h(rtrim(rtrim(number_format($fr['pct'], 2, '.', ''), '0'), '.')).'" data-testid="acct-fee-pct-'.$aid.'" class="w-20 rounded-lg border border-slate-200 px-2 py-1.5 text-sm text-right"><span class="text-slate-500">%</span></label><span class="text-slate-400">+</span>';
            echo '<label class="flex items-center gap-1 text-sm"><span class="text-slate-500">$</span><input type="number" step="0.01" min="0" max="10" name="fee_est_fixed" value="'.h(number_format($fr['fixed'], 2, '.', '')).'" data-testid="acct-fee-fixed-'.$aid.'" class="w-20 rounded-lg border border-slate-200 px-2 py-1.5 text-sm text-right"><span class="text-slate-500 text-xs">per txn</span></label></div>';
            echo gateway_terms_block($cid, 'card', $pv, $aid);
            echo card_webhook_block($company, $pv, $aid);
            echo '<div class="flex items-center justify-end gap-3 flex-wrap pt-1"><button data-testid="acct-save-btn-'.$aid.'" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white font-semibold shadow-lg shadow-indigo-200 hover:opacity-95">Save account</button></div>';
            echo '</form>';
            // secondary actions
            echo '<div class="mt-4 pt-4 border-t border-slate-100 flex items-center justify-between gap-3 flex-wrap">';
            if (!$isD) echo '<form method="post" action="/admin/company/'.$cid.'/gateway/card/account/'.$aid.'/default">'.csrf_field().'<button data-testid="acct-default-btn-'.$aid.'" class="text-xs font-semibold text-brand-600 hover:text-brand-700">&#9733; Make default for “Any gateway” links</button></form>';
            else echo '<span class="text-xs text-slate-400">&#9733; This is the default account</span>';
            echo '<form method="post" action="/admin/company/'.$cid.'/gateway/card/account/'.$aid.'/delete" onsubmit="return confirm(\'Remove '.h(addslashes(gw_account_title($cid, $pv, $aid))).'?\n\nIts keys and terms are deleted permanently. Past payments keep the merchant name on their records, but they can no longer be refunded from here.'.($nLinks > 0 ? '\n\nNOTE: '.$nLinks.' payment link(s) still use this account - they must be switched first.' : '').'\')">'.csrf_field();
            echo '<button data-testid="acct-delete-btn-'.$aid.'" class="text-xs font-semibold text-rose-600 hover:text-rose-700">&#128465; Remove this account</button></form>';
            echo '</div>';
            echo '</div>';
        }
        gw_account_use(0);

        // Create form
        echo '<div data-acct-of="'.$pv.'" data-acct="new" data-testid="acct-new-'.$pv.'" class="'.($cur === 'new' ? '' : 'hidden ').'bg-white rounded-2xl border-2 border-dashed border-brand-200 p-5">';
        echo '<form method="post" action="/admin/company/'.$cid.'/gateway/card/account" class="space-y-3">'.csrf_field().'<input type="hidden" name="provider" value="'.$pv.'">';
        echo '<p class="font-bold text-slate-800">'.($accts ? 'Add another ' : 'Add your first ').h($names[$pv]).' account</p>';
        echo '<p class="text-xs text-slate-500">Give it a billing name and the merchant/processor it came from (e.g. <b>PaySafe</b> or <b>Maverick</b>). Next you enter its keys, pick Sandbox or Live and save - it then appears in the payment-link dropdown as <b>'.h($names[$pv]).' — '.h($company['name']).' · Merchant</b>.</p>';
        echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-3">';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">COMPANY / BILLING NAME</label><input type="text" name="label" value="'.h($company['name']).'" data-testid="acct-new-label-'.$pv.'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-brand-500"></div>';
        echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">MERCHANT / PROCESSOR NAME</label><input type="text" name="merchant" value="" placeholder="e.g. Maverick" data-testid="acct-new-merchant-'.$pv.'" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-brand-500"></div>';
        echo '</div>';
        echo '<div class="flex justify-end"><button data-testid="acct-new-submit-'.$pv.'" class="px-5 py-2.5 rounded-xl bg-slate-800 text-white font-semibold hover:bg-slate-700">Create account &amp; enter keys</button></div>';
        echo '</form></div>';
        echo '</section>';
    }

    echo '<div class="mt-8">'.txn_logs_table($cid, ['authnet','nmi','stripe','quickbooks','custom'], 'Card').'</div>';
    echo gateway_terms_js($cid).gateway_validate_js($cid);
    echo '<script>
    function plProv(pv){
      document.querySelectorAll("[data-prov]").forEach(function(s){ s.classList.toggle("hidden", s.getAttribute("data-prov")!==pv); });
      document.querySelectorAll("[data-prov-tile]").forEach(function(t){ var on=t.getAttribute("data-prov-tile")===pv; t.classList.toggle("border-brand-500",on); t.classList.toggle("bg-brand-50/40",on); t.classList.toggle("border-slate-200",!on); t.classList.toggle("bg-white",!on); });
      try{ history.replaceState(null,"","?prov="+pv); }catch(e){}
    }
    function plAcct(pv,id){
      document.querySelectorAll("[data-acct-of=\""+pv+"\"]").forEach(function(b){ b.classList.toggle("hidden", b.getAttribute("data-acct")!==String(id)); });
      var sel=document.querySelector("[data-testid=\"acct-select-"+pv+"\"]"); if(sel && sel.value!==String(id)) sel.value=String(id);
    }
    function plModeHint(cb){ var h=cb.closest("form").querySelector("[data-mode-hint]"); if(h) h.classList.remove("hidden"); }
    </script>';
    echo '</main>'; layout_foot();
}

function admin_gateway_account_create(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    $pv = (string)($_POST['provider'] ?? '');
    if (!in_array($pv, GW_CARD_PROVIDERS, true)) { flash_set('error', 'Unknown gateway type.'); redirect('/admin/company/'.$cid.'/gateway/card'); }
    $label = trim((string)($_POST['label'] ?? '')); if ($label === '') $label = (string)$company['name'];
    $merchant = trim((string)($_POST['merchant'] ?? ''));
    $aid = gw_account_create($cid, $pv, $label, $merchant);
    gw_account_use($aid);
    gws_set($cid, 'gw_mode', 'test'); // new accounts start in sandbox until switched
    flash_set('success', gw_provider_names()[$pv].' account "'.gw_account_title($cid, $pv, $aid, false).'" created - enter its keys below, validate them, pick Sandbox or Live, then Save account. It appears in the link dropdown as soon as its keys are complete.');
    redirect('/admin/company/'.$cid.'/gateway/card?acct='.$aid);
}
function admin_gateway_account_save(array $company, int $aid): void {
    csrf_check(); $cid = (int)$company['id'];
    $row = gw_account_get($cid, $aid);
    if (!$row) { flash_set('error', 'Gateway account not found.'); redirect('/admin/company/'.$cid.'/gateway/card'); }
    $pv = (string)$row['provider'];
    gw_account_use($aid);
    $label = trim((string)($_POST['acct_label'] ?? '')); if ($label === '') $label = (string)$company['name'];
    gw_account_update($cid, $aid, $label, trim((string)($_POST['acct_merchant'] ?? '')));
    $prevMode = gw_mode($cid);
    gws_set($cid, 'gw_mode', isset($_POST['gw_mode_live']) ? 'live' : 'test');
    if (isset($_POST['fee_est_pct']) && is_numeric($_POST['fee_est_pct'])) gws_set($cid, 'fee_est_pct', (string)max(0, min(20, (float)$_POST['fee_est_pct'])));
    if (isset($_POST['fee_est_fixed']) && is_numeric($_POST['fee_est_fixed'])) gws_set($cid, 'fee_est_fixed', (string)max(0, min(10, (float)$_POST['fee_est_fixed'])));
    if (isset($_POST['terms_conditions_card_'.$pv])) gws_set($cid, 'terms_conditions_card_'.$pv, trim((string)$_POST['terms_conditions_card_'.$pv]));
    $ck = card_cred_keys($pv);
    foreach ($ck['plain'] as $k) { if (isset($_POST[$k])) gws_set($cid, $k, trim((string)$_POST[$k])); }
    foreach ($ck['secret'] as $k) { if (isset($_POST[$k]) && trim((string)$_POST[$k]) !== '') gws_set($cid, $k, trim((string)$_POST[$k])); }
    $newMode = gw_mode($cid);
    $ready = card_gateway_ready($cid, $pv);
    flash_set('success', gw_account_title($cid, $pv, $aid).' saved'.($prevMode !== $newMode ? ' - now in '.strtoupper($newMode).' mode' : '').'. '.($ready ? 'Keys are complete for '.strtoupper($newMode).' mode: this account is selectable when creating links.' : 'Keys for '.strtoupper($newMode).' mode are still incomplete - it will appear in the link dropdown once they are saved.'));
    redirect('/admin/company/'.$cid.'/gateway/card?acct='.$aid);
}
function admin_gateway_account_default(array $company, int $aid): void {
    csrf_check(); $cid = (int)$company['id'];
    $row = gw_account_get($cid, $aid);
    if (!$row) { flash_set('error', 'Gateway account not found.'); redirect('/admin/company/'.$cid.'/gateway/card'); }
    gw_set_default($cid, $aid);
    flash_set('success', gw_account_title($cid, (string)$row['provider'], $aid).' is now the default account for “Any gateway” links.');
    redirect('/admin/company/'.$cid.'/gateway/card?acct='.$aid);
}
function admin_gateway_account_delete(array $company, int $aid): void {
    csrf_check(); $cid = (int)$company['id'];
    $row = gw_account_get($cid, $aid);
    if (!$row) { flash_set('error', 'Gateway account not found.'); redirect('/admin/company/'.$cid.'/gateway/card'); }
    $n = gw_account_link_count($cid, $aid);
    if ($n > 0) { flash_set('error', $n.' payment link'.($n === 1 ? ' still uses' : 's still use').' this account. Switch those links to another gateway account (Links page, gateway dropdown) or delete them before removing it.'); redirect('/admin/company/'.$cid.'/gateway/card?acct='.$aid); }
    $title = gw_account_title($cid, (string)$row['provider'], $aid);
    gw_account_delete($cid, $aid);
    flash_set('success', $title.' removed - its keys and terms are deleted. Past payments keep the merchant name on their records.');
    redirect('/admin/company/'.$cid.'/gateway/card?prov='.$row['provider']);
}
/* Remove the company's PayPal account: credentials, webhook IDs, business name and terms. */
function admin_gateway_paypal_remove(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    $n = (int)db()->query("SELECT COUNT(*) FROM payment_links WHERE company_id=$cid AND pay_method IN ('paypal','paypal_express')")->fetchColumn();
    if ($n > 0) { flash_set('error', $n.' payment link'.($n === 1 ? ' is' : 's are').' set to PayPal. Switch them to another gateway (Links page) or delete them before removing PayPal.'); redirect('/admin/company/'.$cid.'/gateway/paypal'); }
    paypal_account_remove($cid);
    flash_set('success', 'PayPal account removed - its keys, webhook IDs, business name and terms are deleted. Past PayPal payments keep their records.');
    redirect('/admin/company/'.$cid.'/gateway');
}

/* ================= PayPal detail page (screenshot 1) ================= */
function admin_gateway_paypal_page(array $company): void {
    $cid = (int)$company['id']; $mode = company_mode($cid); $live = $mode === 'live';
    layout_head($company['name'].' - PayPal API'); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'gateway');
    echo '<a href="/admin/company/'.$cid.'/gateway" class="text-xs font-semibold text-slate-400 hover:text-slate-600">&larr; API / Payment Gateway overview</a>';
    echo '<div class="flex items-center gap-2 mt-2 mb-1"><h2 class="text-lg font-extrabold text-slate-800"><span class="text-sky-600">PayPal</span> API</h2>';
    echo paypal_enabled($cid) ? '<span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700">active</span>' : '<span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-slate-100 text-slate-400">off</span>';
    echo '</div><p class="text-sm text-slate-500 mb-4">Configured for <b>'.strtoupper($mode).'</b> mode. PayPal payments are processed via the PayPal Orders API.</p>';

    echo '<form method="post" action="/admin/company/'.$cid.'/gateway/paypal/save" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-5">'.csrf_field();
    echo cred_row($cid, 'paypal_business_name', 'PayPal Business Account Name (used in billing notes)', false);
    echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
    $sb = cred_row($cid,'paypal_client_id_test','Client ID (sandbox)',false).cred_row($cid,'paypal_secret_test','Client Secret (sandbox)',true);
    $lv = cred_row($cid,'paypal_client_id_live','Client ID (live)',false).cred_row($cid,'paypal_secret_live','Client Secret (live)',true);
    echo cred_column('Sandbox credentials', !$live, $sb, 'paypal', 'test');
    echo cred_column('Live credentials', $live, $lv, 'paypal', 'live');
    echo '</div>';
    echo cred_row($cid, 'paypal_webhook_id_'.$mode, 'Webhook ID ('.$mode.')', false);
    echo '<div class="rounded-xl bg-slate-50 border border-slate-200 p-3 text-xs"><p class="font-semibold text-slate-600 mb-2">Webhook URL</p>'.webhook_row('PayPal', pp_webhook_expected_url($company)).'</div>';
    echo '<div class="flex justify-end"><button class="px-6 py-2.5 rounded-xl bg-gradient-to-r from-sky-500 to-sky-700 text-white font-semibold shadow-lg hover:opacity-95">Save PayPal API Settings</button></div>';
    echo gateway_terms_block($cid, 'paypal');
    echo '</form>';
    $ppHas = false; foreach (['paypal_client_id_test','paypal_client_id_live','paypal_secret_test','paypal_secret_live','paypal_business_name'] as $k) { if (trim((string)setting_get($cid, $k, '')) !== '') { $ppHas = true; break; } }
    if ($ppHas) {
        echo '<div class="mt-6 rounded-2xl border border-rose-200 bg-rose-50/50 p-4 flex items-center justify-between gap-3 flex-wrap" data-testid="paypal-remove-box">';
        echo '<div><p class="text-sm font-bold text-rose-700">Remove this PayPal account</p><p class="text-xs text-rose-600/80">Deletes the Client IDs, secrets, webhook IDs, business name and PayPal terms for this company. Past PayPal payments keep their records (refunds from here will no longer be possible).</p></div>';
        echo '<form method="post" action="/admin/company/'.$cid.'/gateway/paypal/remove" onsubmit="return confirm(\'Remove the PayPal account for '.h(addslashes($company['name'])).'? Its keys are deleted permanently.\')">'.csrf_field().'<button data-testid="paypal-remove-btn" class="rounded-xl border border-rose-300 bg-white text-rose-600 text-sm font-semibold px-4 py-2 hover:bg-rose-100">&#128465; Remove PayPal account</button></form></div>';
    }
    if (paypal_configured($cid)) {
        $wh = pp_webhook_state($cid);
        echo '<div class="mt-6 rounded-2xl border border-slate-200 bg-white p-4" data-testid="paypal-cb-alerts-box"><p class="text-sm font-bold text-slate-700 mb-1">Chargeback alerts</p>';
        echo '<p class="text-xs text-slate-500 mb-3">' . brand_name() . ' reads this PayPal account\'s disputes every 10 minutes and also listens to the webhook, so every chargeback is flagged and alerted (phone + email to you and the company). <b>Fix webhook</b> points this PayPal app\'s webhook to <code>'.h(pp_webhook_expected_url($company)).'</code> with all events and saves its ID.</p>';
        echo pp_monitor_panel($cid);
        echo '<form method="post" action="/admin/company/'.$cid.'/gateway/paypal/webhook-fix">'.csrf_field().'<input type="hidden" name="back" value="/admin/company/'.$cid.'/gateway/paypal"><button class="rounded-xl border border-sky-300 bg-sky-50 text-sky-700 text-sm font-semibold px-4 py-2 hover:bg-sky-100" data-testid="paypal-webhook-fix-btn">'.(($wh['state'] ?? '') === 'ok' ? 'Re-apply webhook set-up' : 'Fix webhook').'</button></form></div>';
    }
    echo txn_logs_table($cid, ['paypal'], 'PayPal');
    echo gateway_terms_js($cid);
    echo gateway_validate_js($cid);
    echo '</main>'; layout_foot();
}
function admin_gateway_paypal_save(array $company): void {
    csrf_check(); $cid = (int)$company['id']; $mode = company_mode($cid);
    $before = paypal_cfg($cid);
    setting_set($cid, 'paypal_business_name', trim((string)($_POST['paypal_business_name'] ?? '')));
    if (isset($_POST['terms_conditions_paypal'])) setting_set($cid, 'terms_conditions_paypal', trim((string)$_POST['terms_conditions_paypal']));
    foreach (['paypal_client_id_test','paypal_client_id_live','paypal_webhook_id_'.$mode] as $k) {
        if (isset($_POST[$k])) setting_set($cid, $k, trim((string)$_POST[$k]));
    }
    foreach (['paypal_secret_test','paypal_secret_live'] as $k) {
        if (isset($_POST[$k]) && trim((string)$_POST[$k]) !== '') setting_set($cid, $k, trim((string)$_POST[$k]));
    }
    $after = paypal_cfg($cid);
    $msg = 'PayPal API settings saved.';
    if (paypal_configured($cid) && ($before['client_id'] !== $after['client_id'] || $before['secret'] !== $after['secret'])) $msg .= ' ' . paypal_connect_fresh($company);
    flash_set('success', $msg);
    redirect('/admin/company/'.$cid.'/gateway/paypal');
}

/* A PayPal account was just connected (or swapped): forget everything read from the previous account,
 * import this account's history from scratch and point its webhook here, so its payments, refunds,
 * disputes and balance show in Finance / Chargebacks even before the first FARE PAY sale. */
function paypal_connect_fresh(array $company): string {
    $cid = (int)$company['id'];
    finance_cache_clear($cid);
    finance_fill_background(); // read PayPal's last 12 months right away, so its history shows without picking a range
    if (company_imap_configured($cid)) ppbank_kick($cid);
    foreach (['ppd_baseline_done', 'ppd_sync_cursor', 'ppd_sync_error', 'ppd_webhook_check', 'paypal_merchant_id'] as $k) setting_set($cid, $k, '');
    setting_set($cid, 'ppd_sync_last', '0'); // the next background run imports its disputes (quietly, 6 months back)
    if (!pp_on_primary_host()) return 'Its payments, refunds and balance show in Finance now; disputes and the webhook are connected automatically by the live site.';
    $wh = pp_webhook_fix($company);
    return $wh['ok'] ? 'Connected: payments, refunds, disputes and balance now show in Finance and Chargebacks, and PayPal will notify ' . brand_name() . ' of every change.'
        : 'Payments, refunds and balance show in Finance now. Webhook not set yet: ' . $wh['msg'] . ' (use "Fix webhook").';
}

function admin_gateway_validate(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    if (!is_array($body)) $body = [];
    $gw = (string)($body['gw'] ?? ''); $mode = ($body['mode'] ?? 'test') === 'live' ? 'live' : 'test';
    if ($gw === 'paypal') json_out(paypal_validate($cid, $mode, $body));
    $acct = (int)($body['acct'] ?? 0);
    if ($acct <= 0 || !gw_account_get($cid, $acct)) json_out(['ok' => false, 'message' => 'Unknown gateway account - save the account first.']);
    gw_account_use($acct);
    // Card: prefer the provider currently selected in the form, else the saved one.
    $allowed = ['authnet','nmi','stripe','quickbooks','custom'];
    $prov = in_array(($body['card_provider'] ?? ''), $allowed, true) ? (string)$body['card_provider'] : card_provider($cid);
    switch ($prov) {
        case 'nmi':        json_out(nmi_validate($cid, $mode, $body));
        case 'stripe':     json_out(stripe_validate($cid, $mode, $body));
        case 'quickbooks': json_out(qb_validate($cid, $mode, $body));
        case 'custom':     json_out(custom_validate($cid, $mode, $body));
        default:           json_out(authnet_validate($cid, $mode, $body));
    }
}

/* ================= Recent transaction logs table ================= */
function txn_logs_table(int $cid, array $gateways, string $label): string {
    $in = "'" . implode("','", $gateways) . "'";
    $status = (string)($_GET['log_status'] ?? '');
    $valid = ['paid','failed','pending','refunded'];
    $where = "o.company_id=$cid AND o.gateway IN ($in) AND ".sql_visible_orders('o');
    $params = [];
    if (in_array($status, $valid, true)) { $where .= ' AND o.status=?'; $params[] = $status; }

    // Page size (default 10) + current page, both from the query string.
    $allowedPer = [10, 25, 50, 100, 150];
    $per = (int)($_GET['log_per'] ?? 10);
    if (!in_array($per, $allowedPer, true)) { $per = 10; }
    $page = max(1, (int)($_GET['log_page'] ?? 1));

    $cst = db()->prepare("SELECT COUNT(*) FROM orders o WHERE $where");
    $cst->execute($params);
    $total = (int)$cst->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    if ($page > $pages) { $page = $pages; }
    $offset = ($page - 1) * $per;

    $st = db()->prepare("SELECT o.* FROM orders o WHERE $where ORDER BY o.created_at DESC LIMIT $per OFFSET $offset");
    $st->execute($params);
    $rows = $st->fetchAll();

    // Status + page-size filters in one auto-submitting GET form. Changing either
    // resets to page 1 (no log_page field is submitted). Works on Card + PayPal pages.
    $ctl = 'rounded-lg border border-slate-200 px-2 py-1 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500';
    $opts = ['' => 'All statuses', 'paid' => 'Paid', 'failed' => 'Failed', 'pending' => 'Pending', 'refunded' => 'Refunded'];
    $sel = '<form method="get" class="flex flex-wrap items-center gap-2" data-testid="gateway-log-filter-form">';
    $sel .= '<label class="text-[11px] font-semibold text-slate-400 uppercase">Status</label><select name="log_status" data-testid="gateway-log-status" onchange="this.form.submit()" class="'.$ctl.'">';
    foreach ($opts as $v => $lbl) { $sel .= '<option value="'.h($v).'"'.($status===$v?' selected':'').'>'.h($lbl).'</option>'; }
    $sel .= '</select>';
    $sel .= '<label class="text-[11px] font-semibold text-slate-400 uppercase">Show</label><select name="log_per" data-testid="gateway-log-per" onchange="this.form.submit()" class="'.$ctl.'">';
    foreach ($allowedPer as $pp) { $sel .= '<option value="'.$pp.'"'.($per===$pp?' selected':'').'>'.$pp.'</option>'; }
    $sel .= '</select></form>';

    $o = '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mt-6"><div class="px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2"><h3 class="font-bold text-slate-800 text-sm">Recent Transaction Logs <span class="text-slate-400 font-normal">- '.h($label).' payments</span></h3><div class="flex items-center gap-3">'.$sel.'<span class="text-xs text-slate-400" data-testid="gateway-log-count">'.$total.' total</span></div></div>';
    if (!$rows) {
        $none = in_array($status, $valid, true)
            ? 'No '.strtolower($label).' transactions with status "'.h(ucfirst($status)).'".'
            : 'No '.strtolower($label).' transactions logged yet - they will appear here automatically as orders are processed.';
        return $o.'<p class="px-5 py-8 text-center text-slate-400 text-sm" data-testid="gateway-log-empty">'.$none.'</p></div>';
    }
    $o .= '<div class="overflow-x-auto"><table class="w-full text-xs pl-cards"><thead class="text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-5 py-2">Date</th><th class="text-left px-3">Gateway</th><th class="text-left px-3">Transaction</th><th class="text-left px-3">Customer</th><th class="text-right px-3">Amount</th><th class="text-left px-5">Status</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $sc = ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700','refunded'=>'bg-slate-200 text-slate-600'][$r['status']] ?? 'bg-slate-100 text-slate-500';
        $o .= '<tr class="border-t border-slate-50" data-testid="gateway-log-row"><td class="px-5 py-2.5 text-slate-500 whitespace-nowrap">'.h(date('M j, Y H:i', strtotime((string)$r['created_at']))).'</td><td class="px-3 uppercase font-semibold text-slate-500">'.h($r['gateway']).'</td><td class="px-3 font-mono text-slate-400">'.h($r['txn_id']?:'-').'</td><td class="px-3 text-slate-600">'.h($r['customer_email']?:'-').'</td><td class="px-3 text-right font-semibold">'.money((float)$r['amount'],$r['currency']).'</td><td class="px-5">'.order_badge_html($r).'</td></tr>';
    }
    $o .= '</tbody></table></div>';

    // Pagination bar: "showing X-Y of Z", windowed page numbers, Prev / Next.
    $qs = function (int $p) use ($status, $per) {
        $a = [];
        if ($status !== '') { $a['log_status'] = $status; }
        $a['log_per'] = $per;
        $a['log_page'] = $p;
        return '?' . http_build_query($a);
    };
    $from = $offset + 1;
    $to = min($offset + $per, $total);
    $o .= '<div class="px-5 py-3 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-xs" data-testid="gateway-log-pagination">';
    $o .= '<span class="text-slate-400" data-testid="gateway-log-range">Showing '.$from.'-'.$to.' of '.$total.'</span>';
    $o .= '<div class="flex items-center gap-1">';
    $o .= $page > 1
        ? '<a href="'.h($qs($page - 1)).'" data-testid="gateway-log-prev" class="px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 font-semibold text-slate-600">&larr; Prev</a>'
        : '<span class="px-3 py-1.5 rounded-lg border border-slate-100 text-slate-300">&larr; Prev</span>';
    $start = max(1, $page - 2); $end = min($pages, $page + 2);
    if ($start > 1) { $o .= '<a href="'.h($qs(1)).'" class="px-2.5 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600">1</a>'; if ($start > 2) { $o .= '<span class="px-1 text-slate-300">...</span>'; } }
    for ($i = $start; $i <= $end; $i++) {
        $o .= $i === $page
            ? '<span class="px-2.5 py-1.5 rounded-lg bg-brand-600 text-white font-bold" data-testid="gateway-log-page-current">'.$i.'</span>'
            : '<a href="'.h($qs($i)).'" data-testid="gateway-log-page-'.$i.'" class="px-2.5 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600">'.$i.'</a>';
    }
    if ($end < $pages) { if ($end < $pages - 1) { $o .= '<span class="px-1 text-slate-300">...</span>'; } $o .= '<a href="'.h($qs($pages)).'" class="px-2.5 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600">'.$pages.'</a>'; }
    $o .= $page < $pages
        ? '<a href="'.h($qs($page + 1)).'" data-testid="gateway-log-next" class="px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 font-semibold text-slate-600">Next &rarr;</a>'
        : '<span class="px-3 py-1.5 rounded-lg border border-slate-100 text-slate-300">Next &rarr;</span>';
    $o .= '</div></div>';
    return $o.'</div>';
}

/* ================= CUSTOMERS log ================= */
/* ---------------- Prefixes (GLOBAL customer tags, shared across companies) ---------------- */
function all_prefixes(): array {
    return db()->query('SELECT * FROM prefixes WHERE company_id=0 AND COALESCE(deleted,0)=0 ORDER BY code')->fetchAll();
}
/* id => code map for ALL prefixes INCLUDING archived/deleted ones (for display of already-assigned tags). */
function prefix_code_map(): array {
    $map = [];
    foreach (db()->query('SELECT id,code FROM prefixes WHERE company_id=0')->fetchAll() as $p) $map[(int)$p['id']] = $p['code'];
    return $map;
}
/* ---- Shared transaction-status filter (used by per-company & All Customers) ---- */
/* Maps a status filter token to a WHERE fragment (literals only, no bound params).
   Returns null for an empty/unknown token so callers can apply their own default. */
function status_filter_clause(string $status, string $p = 'o'): ?string {
    switch (strtolower(trim($status))) {
        case 'paid':       return "$p.status='paid'";
        case 'paid_retry': return sql_paid_on_retry($p);
        case 'pending':    return "($p.status='pending' AND NOT ".pl_hold_sql($p).")";
        case 'hold':       return "($p.status='pending' AND ".pl_hold_sql($p).")";
        case 'released':   return "($p.hold_released_at IS NOT NULL AND $p.status IN ('paid','refunded','partially_refunded','disputed'))";
        case 'failed':     return "$p.status='failed'";
        case 'chargeback': return "$p.status='disputed'";
        case 'refunded':   return "$p.status IN ('refunded','partially_refunded')";
        default:           return null;
    }
}
/* The status options offered in both filter dropdowns (value => label). */
function status_filter_options(): array {
    return ['paid'=>'Paid','paid_retry'=>'Paid after retries','pending'=>'Pending','hold'=>'On hold','released'=>'Hold released','failed'=>'Failed','chargeback'=>'Chargeback','refunded'=>'Refunded'];
}

function customers_filter(array $company): array {
    $cid = (int)$company['id'];
    $from = trim((string)($_GET['from'] ?? '')); $to = trim((string)($_GET['to'] ?? ''));
    $name = trim((string)($_GET['name'] ?? '')); $email = trim((string)($_GET['email'] ?? ''));
    $phone = trim((string)($_GET['phone'] ?? ''));
    $prefix = (string)($_GET['prefix'] ?? '');
    $gateway = (string)($_GET['gateway'] ?? '');
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    $last4 = substr(preg_replace('/\D+/', '', (string)($_GET['last4'] ?? '')), -4);
    $via = in_array($_GET['via'] ?? '', ['portal', 'outside'], true) ? (string)$_GET['via'] : '';
    $where = ['o.company_id = ?', sql_visible_orders('o')]; $params = [$cid];
    // How the link reached the customer: emailed from the portal (private link) or shared outside it.
    if ($via !== '') $where[] = 'o.link_id IN (SELECT id FROM payment_links WHERE COALESCE(link_kind,\'general\')' . ($via === 'portal' ? '=' : '<>') . '\'sent\')';
    // Status: a specific filter overrides the default "completed only" view so the
    // admin can also pull up failed / pending / on-hold / chargeback transactions.
    $statusClause = status_filter_clause($status, 'o');
    if ($statusClause !== null) { $where[] = $statusClause; }
    else { $where[] = "o.status IN ('paid','disputed','refunded','partially_refunded')"; }
    if ($from !== '') { $where[] = 'date(o.created_at) >= date(?)'; $params[] = $from; }
    if ($to !== '')   { $where[] = 'date(o.created_at) <= date(?)'; $params[] = $to; }
    if ($name !== '') { $where[] = 'o.customer_name LIKE ?'; $params[] = '%'.$name.'%'; }
    if ($email !== ''){ $where[] = 'o.customer_email LIKE ?'; $params[] = '%'.$email.'%'; }
    if ($phone !== '') { $pd = preg_replace('/\D+/', '', $phone); if ($pd !== '') { $where[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(o.customer_phone, ' ', ''), '(', ''), ')', ''), '-', ''), '+', ''), '.', ''), '\t', '') LIKE ?"; $params[] = '%'.$pd.'%'; } }
    if (($gc = gateway_filter_clause($gateway, 'o')) !== null) { $where[] = $gc[0]; foreach ($gc[1] as $gp) $params[] = $gp; }
    if ($last4 !== '') { $where[] = 'o.card_last4 = ?'; $params[] = $last4; }
    if ($prefix === 'none') { $where[] = 'COALESCE(o.prefix_id, cp.prefix_id) IS NULL'; }
    elseif ($prefix !== '' && $prefix !== 'all') { $where[] = 'CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) = ?'; $params[] = (int)$prefix; }
    $sql = ' FROM orders o LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE '.implode(' AND ', $where);
    return ['sql' => $sql, 'params' => $params, 'filters' => compact('from','to','name','email','phone','prefix','gateway','last4','status','via')];
}
function admin_prefixes_page(): void {
    $prefixes = all_prefixes();
    layout_head('Prefixes'); admin_topbar();
    echo '<main class="max-w-3xl mx-auto px-4 py-8">'; render_flashes();
    echo '<a href="/admin" class="text-xs font-semibold text-slate-400 hover:text-slate-600">&larr; All Companies</a>';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-3">';
    echo '<h3 class="font-bold text-slate-800 text-lg mb-1">Prefixes</h3><p class="text-sm text-slate-500 mb-5">Common tags (e.g. AK, GK, PK) shared across <b>all companies</b>. Assign them to customers inside each company&rsquo;s Customers tab for grouping, filtering and exports.</p>';
    echo '<form method="post" action="/admin/prefixes/add" class="flex flex-col sm:flex-row gap-2 mb-6">'.csrf_field();
    echo '<input name="code" required maxlength="10" placeholder="Code e.g. AK" data-testid="prefix-code-input" class="w-32 rounded-lg border border-slate-200 px-3 py-2 text-sm uppercase focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<input name="label" maxlength="60" placeholder="Label (optional) e.g. Agent Kate" data-testid="prefix-label-input" class="flex-1 min-w-0 rounded-lg border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<button data-testid="prefix-add-btn" class="shrink-0 rounded-lg bg-brand-500 text-white text-sm font-semibold px-5 py-2 hover:bg-brand-600">Add Prefix</button></form>';
    if (!$prefixes) echo '<p class="text-sm text-slate-400">No prefixes yet.</p>';
    else {
        echo '<table class="w-full text-sm"><thead class="text-xs text-slate-400 uppercase bg-slate-50"><tr><th class="text-left px-4 py-2">Code</th><th class="text-left px-4">Label</th><th class="px-4"></th></tr></thead><tbody>';
        foreach ($prefixes as $p) {
            echo '<tr class="border-t border-slate-50"><td class="px-4 py-2.5"><span class="inline-block rounded-md bg-brand-50 text-brand-700 font-bold px-2 py-0.5">'.h($p['code']).'</span></td><td class="px-4 text-slate-600">'.h($p['label']?:'-').'</td>';
            echo '<td class="px-4 text-right"><form method="post" action="/admin/prefixes/'.$p['id'].'/delete" onsubmit="return confirm(\'Remove prefix '.h(addslashes($p['code'])).' from the list? Customers already tagged with it will KEEP the tag; it just won&apos;t be available for new assignments.\')">'.csrf_field().'<button class="text-xs font-semibold text-rose-600 hover:underline">Delete</button></form></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div></main>'; layout_foot();
}
function admin_prefix_add(): void {
    csrf_check();
    $code = strtoupper(trim((string)($_POST['code'] ?? ''))); $label = trim((string)($_POST['label'] ?? ''));
    if ($code !== '') {
        // If a previously-archived prefix has the same code, reactivate it (preserves existing customer assignments).
        $ex = db()->prepare('SELECT id FROM prefixes WHERE company_id=0 AND code=?');
        $ex->execute([$code]);
        $row = $ex->fetch();
        if ($row) {
            db()->prepare('UPDATE prefixes SET deleted=0, label=? WHERE id=?')->execute([$label, (int)$row['id']]);
            flash_set('success','Prefix "'.$code.'" added.');
        } else {
            try { db()->prepare('INSERT INTO prefixes (company_id,code,label,deleted,created_at) VALUES (0,?,?,0,?)')->execute([$code,$label,gmdate('c')]); flash_set('success','Prefix "'.$code.'" added.'); }
            catch (\Throwable $e) { flash_set('error','That prefix code already exists.'); }
        }
    }
    redirect('/admin/prefixes');
}
function admin_prefix_delete(int $pid): void {
    csrf_check();
    // Soft-delete: remove from the Prefixes list & future assignment options, but KEEP it on customers already tagged with it.
    db()->prepare('UPDATE prefixes SET deleted=1 WHERE id=? AND company_id=0')->execute([$pid]);
    flash_set('success','Prefix removed from the list. Customers already tagged with it keep the tag.'); redirect('/admin/prefixes');
}
function admin_customer_prefix_assign(array $company): void {
    csrf_check(); $cid = (int)$company['id'];
    $email = trim((string)($_POST['email'] ?? '')); $pid = (int)($_POST['prefix_id'] ?? 0);
    if ($email !== '') {
        if ($pid > 0) {
            $sql = db_is_mysql()
                ? 'INSERT INTO customer_prefixes (company_id,customer_email,prefix_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE prefix_id=VALUES(prefix_id)'
                : 'INSERT INTO customer_prefixes (company_id,customer_email,prefix_id) VALUES (?,?,?) ON CONFLICT(company_id,customer_email) DO UPDATE SET prefix_id=excluded.prefix_id';
            db()->prepare($sql)->execute([$cid,$email,$pid]);
            db()->prepare('UPDATE orders SET prefix_id=? WHERE company_id=? AND customer_email=?')->execute([$pid,$cid,$email]);
        }
        else {
            db()->prepare('DELETE FROM customer_prefixes WHERE company_id=? AND customer_email=?')->execute([$cid,$email]);
            db()->prepare('UPDATE orders SET prefix_id=NULL WHERE company_id=? AND customer_email=?')->execute([$cid,$email]);
        }
        flash_set('success','Prefix updated for '.$email.'.');
    }
    redirect(safe_back((string)($_POST['back'] ?? ''), '/admin/company/'.$cid.'/customers'));
}
/* Local redirect target only (never another site). */
function safe_back(string $back, string $fallback): string {
    return preg_match('#^/(?!/)#', $back) && !str_contains($back, '\\') ? $back : $fallback;
}
/* All Customers: tag ONE sale with a prefix (or none). "None" also drops the customer-wide tag so it can't come back. */
function admin_order_prefix_assign(): void {
    csrf_check();
    $st = db()->prepare('SELECT uid, company_id, customer_email FROM orders WHERE uid=?'); $st->execute([(string)($_POST['uid'] ?? '')]);
    $o = $st->fetch();
    $pid = (int)($_POST['prefix_id'] ?? 0);
    if ($o) {
        if ($pid > 0 && !isset(prefix_code_map()[$pid])) $pid = 0;
        db()->prepare('UPDATE orders SET prefix_id=? WHERE uid=?')->execute([$pid > 0 ? $pid : null, $o['uid']]);
        if ($pid <= 0) db()->prepare('DELETE FROM customer_prefixes WHERE company_id=? AND customer_email=?')->execute([(int)$o['company_id'], (string)$o['customer_email']]);
        flash_set('success', $pid > 0 ? 'Sale tagged '.prefix_code_map()[$pid].'.' : 'Prefix removed from this sale.');
    }
    redirect(safe_back((string)($_POST['back'] ?? ''), '/admin/customers'));
}
function admin_status_update(array $company, string $uid): void {
    csrf_check(); $cid = (int)$company['id'];
    $new = strtolower(trim((string)($_POST['status'] ?? '')));
    $back = (string)($_POST['back'] ?? ('/admin/company/'.$cid.'/customers'));
    if (!in_array($new, ['paid','disputed','refunded'], true)) { flash_set('error','Invalid status.'); redirect($back); }
    $st = db()->prepare('SELECT * FROM orders WHERE uid=? AND company_id=?'); $st->execute([$uid, $cid]);
    $o = $st->fetch();
    if (!$o) { flash_set('error','Transaction not found.'); redirect($back); }
    $was = (string)$o['status'];
    if ($new === 'disputed') {
        // Gateway-agnostic manual chargeback flag (works for NMI / Authorize.net / custom /
        // any gateway that doesn't push a dispute webhook). Stamps the open date + alerts.
        $now = gmdate('c');
        $gw = strtoupper((string)($o['gateway'] ?? 'gateway'));
        db()->prepare('UPDATE orders SET status="disputed", dispute_opened_at=COALESCE(NULLIF(dispute_opened_at,\'\'),?), dispute_reason=COALESCE(NULLIF(dispute_reason,\'\'),?), error_message=COALESCE(NULLIF(error_message,\'\'),?) WHERE uid=? AND company_id=?')
            ->execute([$now, 'chargeback', 'Chargeback flagged manually from the admin panel ('.$gw.').', $uid, $cid]);
        if ($was !== 'disputed') {
            try { push_notify_chargeback($company, $o, 'chargeback', money((float)$o['amount'], (string)$o['currency'])); } catch (\Throwable $e) { error_log('[farepay manual-cb-push] '.$e->getMessage()); }
            chargeback_email_alert($company, $o, 'opened', ['reason' => 'chargeback (marked manually)']);
        }
        flash_set('success','Marked as chargeback. Tracked in the Chargebacks manager with a 10-day response countdown.');
    } elseif ($new === 'paid') {
        db()->prepare('UPDATE orders SET status="paid", dispute_outcome=\'\', dispute_responded_at=\'\' WHERE uid=? AND company_id=?')->execute([$uid, $cid]);
        specific_link_expire_for_order($uid);
        flash_set('success','Status set to Paid.');
    } elseif ($new === 'refunded') {
        // Manual refund mark = fully refunded: stamp the refund date (hits this month's revenue) + full amount.
        db()->prepare('UPDATE orders SET status="refunded", refunded_at=COALESCE(NULLIF(refunded_at,\'\'),?), refunded_amount=? WHERE uid=? AND company_id=?')
            ->execute([gmdate('c'), number_format((float)$o['amount'], 2, '.', ''), $uid, $cid]);
        flash_set('success','Status set to Refunded - '.money((float)$o['amount'], (string)$o['currency']).' is deducted from this month\'s revenue.');
    } else {
        db()->prepare('UPDATE orders SET status=? WHERE uid=? AND company_id=?')->execute([$new, $uid, $cid]);
        flash_set('success','Status set to '.ucfirst($new).'.');
    }
    redirect($back);
}
function status_badge_class(string $s): string {
    return ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700','refunded'=>'bg-slate-200 text-slate-600','partially_refunded'=>'bg-amber-100 text-amber-800','disputed'=>'bg-orange-100 text-orange-700'][$s] ?? 'bg-slate-100 text-slate-500';
}
function status_label(string $s): string {
    return ['partially_refunded'=>'Partially refunded'][$s] ?? ucfirst(str_replace('_',' ',$s));
}
function gateway_label(string $g): string {
    return ['paypal'=>'PayPal','authnet'=>'Authorize.Net','nmi'=>'NMI','card'=>'Card'][$g] ?? gateway_display_name($g);
}
function gateway_badge(string $g, ?array $o = null): string {
    if ($g === '') return '<span class="text-xs text-slate-300">-</span>';
    $cls = ['paypal'=>'bg-sky-100 text-sky-700','authnet'=>'bg-indigo-100 text-indigo-700','nmi'=>'bg-teal-100 text-teal-700'][$g] ?? 'bg-slate-100 text-slate-600';
    $acct = $o ? order_gateway_merchant_short($o) : '';
    return '<span class="inline-block text-xs font-bold px-2 py-0.5 rounded-full '.$cls.'">'.h(gateway_label($g)).($acct !== '' ? ' <span class="font-semibold opacity-80">· '.h($acct).'</span>' : '').'</span>';
}

/* Inline status <select> that auto-submits (Paid / Disputed / Refunded). */
/* Index of completed payments keyed by company|link|email|amount, so we can tell at
   a glance whether a FAILED/PENDING attempt was actually paid on another try. Built
   once per request (one query) and cached. */
/* Chargeback acknowledgement (dismiss the alert once seen). Stored in global settings
   so it travels with the DB. The red row + Chargeback status always remain. */
function chargeback_acked(): array {
    $j = (string)global_get('chargeback_acked', '');
    $a = $j !== '' ? json_decode($j, true) : [];
    return is_array($a) ? $a : [];
}
function chargeback_ack(string $uid): void {
    $a = chargeback_acked();
    if (!in_array($uid, $a, true)) { $a[] = $uid; }
    global_set('chargeback_acked', json_encode(array_slice($a, -500)));
}

/* Red chargeback/dispute alert banner. Global (cid null) or per-company. Only shows
   chargebacks that have NOT been opened/acknowledged yet - opening one clears it. */
function chargeback_alert_html(?int $cid = null): string {
    $sql = 'SELECT o.uid, o.company_id, o.amount, o.currency, o.customer_email, o.error_message, c.name company_name
            FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.status="disputed"';
    if ($cid !== null) { $sql .= ' AND o.company_id='.(int)$cid; }
    $sql .= ' ORDER BY o.created_at DESC';
    $acked = chargeback_acked();
    $rows = array_values(array_filter(db()->query($sql)->fetchAll(), fn($r) => !in_array($r['uid'], $acked, true)));
    if (!$rows) { return ''; }
    $n = count($rows);
    $o = '<div class="rounded-2xl border-2 border-rose-300 bg-rose-50 p-4 mb-6" data-testid="chargeback-alert">';
    $o .= '<div class="flex items-start gap-3"><div class="text-2xl">&#9888;</div><div class="flex-1">';
    $o .= '<h3 class="font-bold text-rose-800 text-sm">'.$n.' new chargeback'.($n===1?'':'s').' / PayPal dispute'.($n===1?'':'s').' need'.($n===1?'s':'').' attention</h3>';
    $o .= '<p class="text-xs text-rose-600 mt-0.5">A customer opened a dispute with PayPal. Click one to open it (the alert clears once opened). The transaction stays flagged in red with a <b>Chargeback</b> status until you change it.</p>';
    $o .= '<div class="mt-2 space-y-1">';
    foreach (array_slice($rows, 0, 6) as $r) {
        $who = trim((string)($r['customer_email'] ?? '')) ?: 'Customer';
        $o .= '<a href="/admin/chargeback/open/'.h($r['uid']).'" class="block text-xs bg-white rounded-lg border border-rose-200 px-3 py-1.5 hover:bg-rose-100" data-testid="chargeback-row-'.h($r['uid']).'"><b class="text-rose-700">'.money((float)$r['amount'], (string)$r['currency']).'</b> &middot; '.h((string)$r['company_name']).' &middot; '.h($who).' <span class="text-rose-400">&rarr; open</span></a>';
    }
    if ($n > 6) { $o .= '<p class="text-xs text-rose-500">+ '.($n - 6).' more</p>'; }
    $o .= '</div></div></div></div>';
    return $o;
}

/* A held payment PayPal decided to reverse (money went back to the customer, never released to us). */
function order_is_reversed(array $o): bool {
    return (string)($o['status'] ?? '') === 'refunded' && stripos((string)($o['error_message'] ?? ''), 'Reversed by PayPal') === 0;
}
/* Single source of truth for an order's status pill (handles the hold case first). */
function order_badge_html(array $o): string {
    if (order_is_on_hold($o)) {
        return '<span class="inline-flex items-center gap-1 text-xs font-semibold px-2 py-0.5 rounded-full bg-orange-100 text-orange-800 border border-orange-300" data-testid="status-on-hold-'.h($o['uid'] ?? '').'" title="PayPal has placed this payment under review (security hold). It has NOT failed - PayPal usually clears it within 24 hours, after which it shows as Paid. Please do NOT ask the customer to pay again.">&#128274; On hold &middot; PayPal review</span>';
    }
    $s = (string)($o['status'] ?? '');
    if ($s === 'disputed') {
        return '<span class="inline-flex items-center gap-1 text-xs font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-700 border border-rose-300" data-testid="status-chargeback-'.h($o['uid'] ?? '').'" title="'.h((string)($o['error_message'] ?? 'A PayPal dispute/chargeback was opened for this payment.')).'">&#9888; Chargeback</span>';
    }
    $sc = ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700','refunded'=>'bg-slate-200 text-slate-600'][$s] ?? 'bg-slate-100 text-slate-500';
    if (order_is_reversed($o)) return '<span class="inline-flex items-center gap-1 text-xs font-semibold px-2 py-0.5 rounded-full bg-slate-200 text-slate-700 border border-slate-300" data-testid="status-reversed-'.h($o['uid'] ?? '').'" title="'.h((string)($o['error_message'] ?? '')).'">&#8630; Reversed <span class="font-normal text-slate-500">&middot; by PayPal</span></span>';
    $auto = in_array($s, ['refunded','partially_refunded'], true) ? cba_auto_refunded((string)($o['uid'] ?? '')) : '';
    $badge = $auto !== ''
        ? '<span class="text-xs font-semibold px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700" title="Auto-refunded by '.h($auto).' after a chargeback alert" data-testid="status-auto-refunded-'.h($o['uid'] ?? '').'">Auto-refunded</span>'
        : '<span class="text-xs font-semibold px-2 py-0.5 rounded-full '.$sc.'">'.h(ucfirst($s)).'</span>';
    $chip = order_status_chips($o);
    if ($chip !== '') {
        return '<span class="inline-flex flex-col items-start gap-1 align-top">'.$badge.$chip.'</span>';
    }
    return $badge;
}

function status_selector(int $cid, array $o, string $back): string {
    $st = (string)$o['status'];
    if (!in_array($st, ['paid','disputed','refunded'], true)) {
        return order_badge_html($o);
    }
    $ring = ['paid'=>'ring-emerald-200 text-emerald-700 bg-emerald-50','disputed'=>'ring-orange-200 text-orange-700 bg-orange-50','refunded'=>'ring-slate-300 text-slate-600 bg-slate-100'][$st];
    $out = '<form method="post" action="/admin/company/'.$cid.'/status/'.h($o['uid']).'" class="inline">'.csrf_field();
    $out .= '<input type="hidden" name="back" value="'.h($back).'">';
    $out .= '<select name="status" data-testid="status-select-'.h($o['uid']).'" onchange="this.form.submit()" class="text-xs font-bold rounded-full px-2.5 py-1 ring-1 '.$ring.' outline-none cursor-pointer">';
    foreach (['paid'=>'Paid','disputed'=>'Chargeback','refunded'=>'Refunded'] as $v=>$lbl) {
        $out .= '<option value="'.$v.'"'.($st===$v?' selected':'').'>'.$lbl.'</option>';
    }
    $out .= '</select></form>';
    $chip = order_status_chips($o);
    if (order_is_reversed($o)) $chip = '<span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 border border-slate-300 whitespace-nowrap" data-testid="status-reversed-'.h($o['uid']).'" title="'.h((string)($o['error_message'] ?? '')).'">&#8630; Reversed by PayPal</span>';
    if ($chip !== '') $out = '<span class="inline-flex flex-col items-start gap-1 align-top">'.$out.$chip.'</span>';
    return $out;
}
/* Elegant refund control: a "Full refund / Partial refund" dropdown; the amount
   field only appears when "Partial refund" is selected. One clean submit button. */
function refund_control(string $act, string $uidH, float $rem, string $remFmt, string $gwl, string $cur): string {
    $curH = h($cur); $gwlH = h($gwl); $remMoney = money($rem, $cur);
    $onsub = "var p=this.mode.value==='partial';var a=this.amount.value;".
             "if(p){if(!(parseFloat(a)>0)){alert('Enter an amount to refund');this.amount.focus();return false;}".
             "return confirm('Partial refund of \$'+a+' ".$curH." on ".$gwlH."? Sent live, cannot be undone.');}".
             "return confirm('Full refund of ".$remMoney." on ".$gwlH."? Sent live, cannot be undone.');";
    $onchg = "var p=this.value==='partial';var f=this.closest('form');".
             "f.querySelector('.pl-amt').classList.toggle('hidden',!p);".
             "f.querySelector('.pl-full').value=p?'0':'1';if(p){f.amount.focus();}";
    $out  = '<form method="post" action="'.$act.'" onsubmit="'.h($onsub).'" class="inline-flex flex-wrap items-center gap-1.5 justify-end" data-testid="refund-form-'.$uidH.'">'.csrf_field();
    $out .= '<input type="hidden" name="full" value="1" class="pl-full">';
    $out .= '<div class="pl-amt hidden flex items-center rounded-lg border border-slate-200 overflow-hidden focus-within:ring-2 focus-within:ring-rose-300"><span class="pl-2 text-slate-400 text-xs">$</span>';
    $out .= '<input type="number" step="0.01" min="0.01" max="'.$remFmt.'" name="amount" placeholder="'.$remFmt.'" data-testid="refund-amount-'.$uidH.'" class="w-16 px-1.5 py-1 text-xs outline-none"></div>';
    $out .= '<select name="mode" onchange="'.h($onchg).'" data-testid="refund-mode-'.$uidH.'" class="text-xs font-semibold rounded-lg border border-rose-200 text-rose-600 bg-rose-50 px-2 py-1 outline-none cursor-pointer focus:ring-2 focus:ring-rose-300">';
    $out .= '<option value="full">Full refund</option><option value="partial">Partial refund</option></select>';
    $out .= '<button type="submit" data-testid="refund-submit-'.$uidH.'" class="text-xs font-semibold px-3 py-1 rounded-lg bg-rose-500 text-white hover:bg-rose-600">Refund</button>';
    $out .= '</form>';
    return $out;
}

/* Inline prefix <select> that auto-submits, assigns to the customer email. */
/* $orderUid set = tag only that one sale (All Customers); otherwise the whole customer. */
function prefix_selector(int $cid, string $email, ?int $current, array $prefixes, string $back, string $orderUid = ''): string {
    if ($email === '' && $orderUid === '') return '<span class="text-xs text-slate-300">-</span>';
    $out = '<form method="post" action="'.($orderUid !== '' ? '/admin/customers/order-prefix' : '/admin/company/'.$cid.'/customer-prefix').'" class="inline">'.csrf_field();
    $out .= ($orderUid !== '' ? '<input type="hidden" name="uid" value="'.h($orderUid).'">' : '<input type="hidden" name="email" value="'.h($email).'">').'<input type="hidden" name="back" value="'.h($back).'">';
    $out .= '<select name="prefix_id" data-testid="prefix-select" onchange="this.form.submit()" class="text-xs rounded-lg border border-slate-200 px-2 py-1 bg-white outline-none cursor-pointer focus:ring-2 focus:ring-brand-500">';
    $out .= '<option value="0"'.(!$current?' selected':'').'>&mdash; none &mdash;</option>';
    $ids = [];
    foreach ($prefixes as $p) {
        $ids[] = (int)$p['id'];
        $out .= '<option value="'.(int)$p['id'].'"'.(($current===(int)$p['id'])?' selected':'').'>'.h($p['code']).($p['label']?' - '.h($p['label']):'').'</option>';
    }
    // If the customer is tagged with an archived (deleted) prefix, still show it as the selected option.
    if ($current && !in_array((int)$current, $ids, true)) {
        $map = prefix_code_map();
        if (isset($map[(int)$current])) {
            $out .= '<option value="'.(int)$current.'" selected>'.h($map[(int)$current]).' (archived)</option>';
        }
    }
    $out .= '</select></form>';
    return $out;
}
/* Shared transaction-table renderer (used by the per-company Customers tab and
 * the dashboard "customers under prefix" view). Rows must include o.* fields,
 * prefix_id, and company_name. */
function card_display(array $o): string {
    $pan = card_masked_pan($o);
    if ($pan !== '') {
        $brand = strtoupper(trim((string)($o['card_brand'] ?? '')));
        $exp = trim((string)($o['card_exp'] ?? ''));
        return '<span class="font-mono text-slate-700">'.($brand !== '' ? h($brand).' ' : '').h($pan).($exp !== '' ? ' <span class="text-slate-400">Exp '.h(card_exp_display($exp)).'</span>' : '').'</span>';
    }
    if ((string)($o['gateway'] ?? '') === 'paypal') return '<span class="text-sky-600 font-semibold">PayPal account</span>';
    return '<span class="text-slate-300">-</span>';
}

/* Read pagination params (page + per-page) from the query string. Default 10/page. */
function pager_params(int $default = 10): array {
    $allowed = [10, 50, 100, 200, 300];
    $per = (int)($_GET['per'] ?? $default);
    if (!in_array($per, $allowed, true)) $per = $default;
    $page = max(1, (int)($_GET['page'] ?? 1));
    return [$per, $page, $allowed];
}

/* Elegant pagination bar: page-size selector (10/50/100/200/300) + Prev/Next + numbers.
   Preserves existing query params ($extra). */
function pager_bar(int $total, int $page, int $per, array $allowed, string $path, array $extra, string $testid): string {
    $pages = max(1, (int)ceil($total / $per));
    if ($page > $pages) $page = $pages;
    $mk = function(array $ov) use ($path, $extra) {
        $q = array_merge($extra, $ov);
        $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
        return h($path.'?'.http_build_query($q));
    };
    $from = $total === 0 ? 0 : (($page - 1) * $per + 1);
    $to = min($total, $page * $per);
    $o  = '<div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 border-t border-slate-100" data-testid="'.$testid.'">';
    $o .= '<div class="flex items-center gap-2 text-xs text-slate-500"><span class="font-semibold uppercase tracking-wide text-[11px] text-slate-400">Show</span>';
    $o .= '<select onchange="location.href=this.value" data-testid="'.$testid.'-per" class="rounded-lg border border-slate-200 px-2 py-1 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500 cursor-pointer">';
    foreach ($allowed as $a) $o .= '<option value="'.$mk(['per'=>$a,'page'=>1]).'"'.($a===$per?' selected':'').'>'.$a.' per page</option>';
    $o .= '</select><span class="whitespace-nowrap">'.$from.'&ndash;'.$to.' of '.$total.'</span></div>';
    $o .= '<div class="flex items-center gap-1 flex-wrap">';
    $o .= $page <= 1
        ? '<span class="px-3 py-1.5 rounded-lg text-xs text-slate-300 select-none">&larr; Prev</span>'
        : '<a href="'.$mk(['per'=>$per,'page'=>$page-1]).'" data-testid="'.$testid.'-prev" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200">&larr; Prev</a>';
    $start = max(1, $page - 2); $end = min($pages, $start + 4); $start = max(1, $end - 4);
    for ($p = $start; $p <= $end; $p++) {
        $o .= $p === $page
            ? '<span class="px-3 py-1.5 rounded-lg text-xs font-bold bg-brand-500 text-white" data-testid="'.$testid.'-page-'.$p.'">'.$p.'</span>'
            : '<a href="'.$mk(['per'=>$per,'page'=>$p]).'" data-testid="'.$testid.'-page-'.$p.'" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:bg-slate-100">'.$p.'</a>';
    }
    $o .= $page >= $pages
        ? '<span class="px-3 py-1.5 rounded-lg text-xs text-slate-300 select-none">Next &rarr;</span>'
        : '<a href="'.$mk(['per'=>$per,'page'=>$page+1]).'" data-testid="'.$testid.'-next" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200">Next &rarr;</a>';
    $o .= '</div></div>';
    return $o;
}

/* One tidy row per transaction - six fixed columns that always fit the page (no sideways
 * scrolling): date · customer (+ company) · amount · status · source & tag · actions. */
function render_txn_table(array $rows, array $prefixes, bool $showCompany, string $back, bool $readonly = false, bool $fullPhone = false): void {
    if (!$rows) { echo '<p class="px-5 py-10 text-center text-slate-400 text-sm">No transactions match.</p>'; return; }
    $pmap = prefix_code_map();
    $ico = ['user' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
            'open' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17 17 7"/><path d="M8 7h9v9"/></svg>',
            'down' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>',
            'tag'  => '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.5"/></svg>'];
    echo '<div class="pl-txn-wrap"><table class="w-full text-sm pl-stack pl-txn" data-testid="txn-table">';
    echo '<colgroup><col class="pl-c-date"><col class="pl-c-cust"><col class="pl-c-amt"><col class="pl-c-status"><col class="pl-c-src"><col class="pl-c-act' . ($readonly ? ' pl-c-act-ro' : '') . '"></colgroup>';
    echo '<thead class="text-[11px] text-slate-400 uppercase tracking-wide bg-slate-50/80"><tr>';
    echo '<th class="text-left pl-5 pr-2 py-2.5">Date</th><th class="text-left px-2">Customer' . ($showCompany ? ' <span class="normal-case font-medium text-slate-300">&amp; company</span>' : '') . '</th><th class="text-right px-2">Amount</th><th class="text-left px-2">Status</th><th class="text-left px-2">Source <span class="normal-case font-medium text-slate-300">&amp; tag</span></th><th class="px-2"></th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $o) {
        $cid = (int)$o['company_id']; $email = (string)$o['customer_email']; $uidH = h($o['uid']); $ts = strtotime((string)$o['created_at']);
        echo '<tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors" data-testid="txn-row-' . $uidH . '">';
        echo '<td class="pl-5 pr-2 py-2.5 whitespace-nowrap align-middle pl-dt"><div class="pl-date"><span class="d">' . h(date('j', $ts)) . '</span><span class="m">' . h(date('M', $ts)) . '</span></div><div class="t">' . h(date('Y', $ts)) . ' &middot; ' . h(date('H:i', $ts)) . '</div></td>';
        echo '<td class="px-2 py-2.5 align-middle min-w-0 pl-cust"><div class="min-w-0"><div class="flex items-center gap-2 min-w-0"><span class="font-semibold text-slate-800 break-words" title="' . h($o['customer_name'] ?: 'Customer') . '">' . h($o['customer_name'] ?: 'Customer') . '</span>'
            . order_link_source_badge($o, 'txn-link-source-' . $o['uid'])
            . ($showCompany ? '<span class="pl-co break-words" title="' . h($o['company_name'] ?? '') . '">' . h($o['company_name'] ?? '') . '</span>' : '')
            . (!$readonly && (int)($o['prefix_id'] ?? 0) > 0 && isset($pmap[(int)$o['prefix_id']]) ? '<span class="shrink-0 rounded-md bg-brand-50 text-brand-700 ring-1 ring-brand-200 font-extrabold text-[10px] px-1.5 py-0.5" data-testid="txn-prefix-badge-' . $uidH . '" title="Sale tagged to this prefix' . (isset(prefix_owner_map()[(int)$o['prefix_id']]) ? ' (user ' . h(prefix_owner_map()[(int)$o['prefix_id']]) . ')' : '') . '">' . h($pmap[(int)$o['prefix_id']]) . '</span>' : '') . '</div>'
            . '<div class="text-[11px] text-slate-400 break-words" title="' . h($email) . '">' . h($email ?: '-') . '</div>'
            . ($readonly ? '<div class="text-[11px] text-slate-400" data-testid="staff-phone-' . $uidH . '">&#128222; ' . h($fullPhone ? ((string)($o['customer_phone'] ?? '') ?: '-') : mask_phone($o['customer_phone'] ?? '')) . '</div>' : '')
            . '</div></td>';
        echo '<td class="px-2 py-2.5 text-right align-middle pl-amt tabular-nums">' . amount_cell_html($o) . '</td>';
        if ($readonly) {
            $st = (string)$o['status'];
            echo '<td class="px-2 py-2.5 align-middle pl-status"><span class="inline-flex flex-col items-start gap-1"><span class="text-xs font-semibold px-2 py-0.5 rounded-full ' . status_badge_class($st) . '" data-testid="staff-status-' . $uidH . '">' . h($st === 'paid' ? 'Approved' : ($st === 'failed' ? 'Declined' : ucfirst($st))) . '</span>' . order_status_chips($o)
                . ($st === 'failed' && ($why = decline_short($o)) !== '' ? '<span class="text-[11px] font-semibold text-rose-700 leading-snug whitespace-normal" data-testid="staff-decline-reason-' . $uidH . '">' . h($why) . '</span>' : '') . '</span></td>';
        } else {
            echo '<td class="px-2 py-2.5 align-middle pl-status">' . status_selector($cid, $o, $back) . '</td>';
        }
        $pid = $o['prefix_id'] !== null ? (int)$o['prefix_id'] : 0;
        if ($readonly) {
            $pcode = ($pid && isset($pmap[$pid])) ? $pmap[$pid] : '';
            $tag = $pcode !== '' ? '<div class="mt-1"><span class="inline-flex items-center gap-1 rounded-md bg-brand-50 text-brand-700 font-bold text-[11px] px-1.5 py-0.5">' . $ico['tag'] . h($pcode) . '</span></div>' : '';
        } else {
            $tag = $email !== '' ? '<div class="pl-tagwrap mt-1" title="Prefix tag for this customer">' . $ico['tag'] . prefix_selector($cid, $email, $pid ?: null, $prefixes, $back) . '</div>' : '';
        }
        echo '<td class="px-2 py-2.5 align-middle pl-src">' . gateway_badge((string)$o['gateway'], $o) . $tag . '</td>';
        $signedBadge = trim((string)($o['feedback_signature'] ?? '')) !== ''
            ? ' <span class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 align-middle" data-testid="consent-badge-' . $uidH . '" title="Customer signed the payment authorization">&#128737; Signed</span>'
            : '';
        $deliveryBadge = '';
        if (!$readonly && (int)($o['docs_emailed'] ?? 0) === 1) {
            $emAt = trim((string)($o['docs_emailed_at'] ?? ''));
            $emTxt = $emAt !== '' ? date('M j, Y H:i', strtotime($emAt)) : '';
            $deliveryBadge = ' <span class="inline-flex items-center gap-0.5 text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-sky-100 text-sky-700 align-middle" data-testid="docs-emailed-' . $uidH . '" title="Documents emailed' . ($emTxt !== '' ? ' on ' . h($emTxt) : '') . '">&#9993; Emailed' . ($emTxt !== '' ? ' &middot; ' . h($emTxt) : '') . '</span>';
        }
        $tds = trim((string)($o['threeds_status'] ?? ''));
        $tdsBadge = $tds !== ''
            ? ' <span class="inline-flex items-center gap-0.5 text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 align-middle" data-testid="threeds-badge-' . $uidH . '" title="' . h($tds) . '">&#128737; 3DS</span>'
            : '';
        echo '<td class="px-2 py-2.5 text-right align-middle whitespace-nowrap txn-toggle-cell txn-ml-auto"><span class="pl-act">';
        if (!$readonly) {
            echo '<a href="/admin/company/' . $cid . '/customer/' . rawurlencode($email) . '" class="pl-ib" data-testid="txn-customer-' . $uidH . '" title="Customer page - all documents">' . $ico['user'] . '</a>';
            echo '<a href="/admin/company/' . $cid . '/txn/' . $uidH . '" class="pl-ib" data-testid="txn-details-' . $uidH . '" title="Transaction details">' . $ico['open'] . '</a>';
        }
        echo '<button type="button" onclick="plToggleTxn(this)" data-testid="txn-toggle-' . $uidH . '" class="pl-ib txn-chevron" aria-expanded="false" title="Show payment details">' . $ico['down'] . '</button></span></td>';
        echo '</tr>';
        $staffExtra = $readonly ? staff_feedback_block($o) : '';
        $failed = (string)$o['status'] === 'failed';
        $cardHtml = card_display($o);
        if ($failed && (str_contains($cardHtml, 'PayPal account') || trim(strip_tags($cardHtml)) === '-')) $cardHtml = ''; // a declined card payment: the box below names the card
        echo '<tr class="txn-detail-row" data-testid="txn-detail-' . $uidH . '"><td colspan="6" class="px-5 py-2.5"><div class="flex flex-wrap items-center gap-2 text-sm" data-testid="txn-card-' . $uidH . '">' . $cardHtml . $signedBadge . $tdsBadge . $deliveryBadge . '</div>' . ($failed ? last_decline_box($o, $readonly) : '') . $staffExtra . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<script>if(!window.plToggleTxn){window.plToggleTxn=function(btn){var tr=btn.closest("tr");var det=tr.nextElementSibling;var open=(det&&det.classList.contains("txn-detail-row"))?det.classList.toggle("open"):false;tr.classList.toggle("expanded",!!open);btn.setAttribute("aria-expanded",open?"true":"false");btn.title=open?"Hide payment details":"Show payment details";};}</script>';
}

/* What a STAFF user may see about a transaction besides the status: the customer's
 * feedback and the signed authorization (signature + terms accepted). Never the
 * invoice / receipt / IP report / Dispute Shield - those stay admin-only. */
function staff_feedback_block(array $o): string {
    $fb = trim((string)($o['feedback_text'] ?? ''));
    $sig = trim((string)($o['feedback_signature'] ?? ''));
    $meta = json_decode((string)($o['feedback_meta'] ?? ''), true) ?: [];
    $ver = trim((string)($meta['terms_version'] ?? ''));
    $tat = trim((string)($meta['terms_accepted_at'] ?? ''));
    if ($fb === '' && $sig === '' && $ver === '' && $tat === '') return '';
    $out = '<div class="mt-2 pt-2 border-t border-dashed border-slate-200 text-xs" data-testid="staff-feedback-'.h($o['uid']).'">';
    if ($fb !== '') {
        $rating = '';
        if (preg_match('/^\[(\d)\/5\]/', $fb, $m)) { $rating = str_repeat('&#9733;', (int)$m[1]).str_repeat('&#9734;', 5-(int)$m[1]); $fb = trim(preg_replace('/^\[\d\/5\]\s*/', '', $fb)); }
        $out .= '<div class="mb-2"><span class="font-bold text-slate-600">&#128172; Feedback </span><span class="text-amber-500">'.$rating.'</span><p class="text-slate-500 mt-0.5 leading-relaxed">'.h(mb_strimwidth($fb, 0, 400, '...')).'</p></div>';
    }
    if ($sig !== '') {
        $out .= '<div><span class="text-slate-400 text-[11px]">Signed by customer,</span><br>'.signature_html($sig, company_sig_spec((int)($o['company_id'] ?? 0)), 26, true).'</div>';
    }
    if ($ver !== '' || $tat !== '') {
        $out .= '<div class="mt-1 text-[11px] text-slate-400">&#128737; Agreed to the terms &amp; conditions'.($ver !== '' ? ' &middot; version <span class="font-semibold text-slate-500">'.h($ver).'</span>' : '').($tat !== '' ? ' &middot; '.h(date('M j, Y H:i', strtotime($tat))) : '').'</div>';
    }
    return $out.'</div>';
}

function admin_dashboard_export(): void {
    $name = trim((string)($_GET['name'] ?? ''));
    $prefix = (string)($_GET['prefix'] ?? '');
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $where = [sql_visible_orders('o')]; $params = [];
    if ($name !== '')   { $where[] = 'c.name = ?'; $params[] = $name; }
    if ($from !== '')   { $where[] = 'date(o.created_at) >= date(?)'; $params[] = $from; }
    if ($to !== '')     { $where[] = 'date(o.created_at) <= date(?)'; $params[] = $to; }
    if ($prefix === 'none') { $where[] = 'COALESCE(o.prefix_id, cp.prefix_id) IS NULL'; }
    elseif ($prefix !== '' && $prefix !== 'all') { $where[] = 'CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) = ?'; $params[] = (int)$prefix; }
    $sql = 'SELECT o.*, c.name company_name, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id
        FROM orders o
        JOIN companies c ON c.id=o.company_id
        LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email'
        .($where ? ' WHERE '.implode(' AND ', $where) : '').' ORDER BY o.created_at DESC';
    $st = db()->prepare($sql); $st->execute($params); $rows = $st->fetchAll();
    $pmap = prefix_code_map();
    if (function_exists('header_remove')) { header_remove('Content-Encoding'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Content-Disposition: attachment; filename="'.brand_file_slug().'-transactions-'.date('Ymd_His').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date','Company','Customer','Email','Phone','Prefix','Amount','Currency','Status','Source','Card Last4','Transaction ID','Invoice No.']);
    foreach ($rows as $o) {
        fputcsv($out, [
            date('Y-m-d H:i', strtotime($o['created_at'])),
            $o['company_name'], $o['customer_name'], $o['customer_email'], $o['customer_phone'],
            $pmap[(int)$o['prefix_id']] ?? '',
            number_format((float)$o['amount'], 2, '.', ''), $o['currency'],
            order_status_export_label($o), gateway_label((string)$o['gateway']),
            (trim((string)($o['card_last4'] ?? '')) !== '' ? $o['card_last4'] : ((string)$o['gateway']==='paypal' ? 'PayPal' : '')),
            $o['txn_id'], $o['invoice_no'],
        ]);
    }
    fclose($out); exit;
}

/* -------- All customers across every company -------- */
function admin_customers_ping(): void {
    // Polled every 10s by every open admin tab: release the session lock at once so it
    // can never hold up the user's next click, and never do background work here.
    @session_write_close();
    $seen = (int)global_get('ac_last_seen_id', '0');
    // Only paid orders count as new sales (failed / pending attempts are ignored).
    $new = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status='paid' AND id > " . $seen)->fetchColumn();
    $row = db()->query("SELECT o.id, o.uid, o.company_id, o.customer_name, o.customer_email, o.amount, o.currency, o.gateway, o.card_brand, o.card_last4,
            c.name AS cn, pl.title AS link_title
        FROM orders o JOIN companies c ON c.id=o.company_id LEFT JOIN payment_links pl ON pl.id=o.link_id
        WHERE o.status='paid' AND o.id > " . $seen . ' ORDER BY o.id DESC LIMIT 1')->fetch();
    $latest = $row ? (($row['customer_name'] ?: 'A customer') . ' - ' . money((float)$row['amount'], (string)$row['currency']) . ' (' . $row['cn'] . ')') : '';
    $details = null;
    if ($row) {
        $card = trim((string)($row['card_brand'] ?? ''));
        if (($row['card_last4'] ?? '') !== '' && $row['card_last4'] !== null) $card = trim($card . ' •••• ' . $row['card_last4']);
        $details = [
            'customer' => (string)($row['customer_name'] ?: 'A customer'),
            'email'    => (string)($row['customer_email'] ?? ''),
            'amount'   => money((float)$row['amount'], (string)$row['currency']),
            'company'  => (string)$row['cn'],
            'gateway'  => gateway_label((string)$row['gateway']),
            'card'     => $card,
            'link'     => (string)($row['link_title'] ?? ''),
            'url'      => '/admin/company/' . (int)$row['company_id'] . '/txn/' . (string)$row['uid'],
        ];
    }
    header('Content-Type: application/json');
    echo json_encode(['new' => $new, 'latest' => $latest, 'latest_id' => $row ? (int)$row['id'] : 0, 'details' => $details]);
    exit;
}

/* Reads the individual All-Customers filter fields from the request and returns
 * the field=>trimmed-value pairs that are actually filled in. */
function all_customers_filters(): array {
    $map = ['name'=>'name','phone'=>'phone','email'=>'email','card'=>'card','company'=>'company','status'=>'status','gateway'=>'gateway','from'=>'from','to'=>'to'];
    $out = [];
    foreach ($map as $k => $_) { $v = trim((string)($_GET[$k] ?? '')); if ($v !== '') $out[$k] = $v; }
    return $out;
}

/* Builds the WHERE clause (AND across each filled filter) + params. */
function all_customers_where(array $filters, array &$params): string {
    $cols = [
        'name' => 'o.customer_name',
        'phone' => 'o.customer_phone',
        'email' => 'o.customer_email',
        'card' => 'o.card_last4',
        'company' => 'c.name',
    ];
    $where = [sql_visible_orders('o')];
    foreach ($filters as $k => $v) {
        if ($k === 'status') {
            $clause = status_filter_clause((string)$v, 'o');
            if ($clause !== null) $where[] = $clause;
        } elseif ($k === 'gateway') {
            $gc = gateway_filter_clause_global((string)$v, 'o');
            if ($gc !== null) { $where[] = $gc[0]; foreach ($gc[1] as $gp) $params[] = $gp; }
        } elseif ($k === 'company' && ctype_digit((string)$v)) {
            $where[] = 'o.company_id = ?'; $params[] = (int)$v; // numeric id accepted as well as the name
        } elseif ($k === 'from') {
            $where[] = 'date(o.created_at) >= date(?)'; $params[] = $v;
        } elseif ($k === 'to') {
            $where[] = 'date(o.created_at) <= date(?)'; $params[] = $v;
        } elseif ($k === 'phone') {
            // Match on digits only, ignoring formatting like +1 (855) 559-9001.
            $digits = preg_replace('/\D+/', '', $v);
            if ($digits === '') continue;
            $where[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(".$cols['phone'].", ' ', ''), '(', ''), ')', ''), '-', ''), '+', ''), '.', ''), '\t', '') LIKE ?";
            $params[] = '%'.$digits.'%';
        } elseif (isset($cols[$k])) {
            $where[] = $cols[$k].' LIKE ?';
            $params[] = '%'.$v.'%';
        }
    }
    return ' WHERE '.implode(' AND ', $where);
}

function admin_all_customers_export(): void {
    $filters = all_customers_filters();
    $sql = 'SELECT o.*, c.name AS company_name FROM orders o JOIN companies c ON c.id=o.company_id';
    $params = [];
    $sql .= all_customers_where($filters, $params);
    $sql .= ' ORDER BY o.created_at DESC';
    $st = db()->prepare($sql); $st->execute($params); $rows = $st->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="all-customers-'.gmdate('Ymd-His').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Company','Customer Name','Email','Phone','Home Address','Amount','Processing Fee','Net Received','Currency','Status','Gateway','Gateway Account','Card Brand','Card Last4','Transaction ID','Invoice No','Order UID','Date (UTC)']);
    foreach ($rows as $o) {
        $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
        $phone = trim((string)($o['customer_phone'] ?? '')) ?: trim((string)($b['phone'] ?? ''));
        $home = trim(trim(($b['address1'] ?? '').' '.($b['address2'] ?? '')).', '.trim(($b['city'] ?? '').' '.($b['state'] ?? '').' '.($b['zip'] ?? '').' '.($b['country'] ?? '')), ', ');
        fputcsv($out, [
            $o['company_name'], $o['customer_name'] ?: '', $o['customer_email'] ?: '', $phone, $home,
            number_format((float)$o['amount'], 2, '.', ''), ($fi = order_fee_info($o))['reported'] ? number_format((float)$fi['fee'], 2, '.', '') : '', $fi['reported'] ? number_format((float)$fi['net'], 2, '.', '') : '',
            $o['currency'], order_status_export_label($o),
            strtoupper((string)$o['gateway']), order_gateway_merchant_short($o) !== '' ? gateway_display_name((string)$o['gateway']).' · '.order_gateway_merchant_short($o) : gateway_display_name((string)$o['gateway']), strtoupper((string)($o['card_brand'] ?? '')), $o['card_last4'] ?? '',
            $o['txn_id'] ?: '', $o['invoice_no'] ?: '', $o['uid'], $o['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

/* Unified "All Emails" hub — every company's mailbox in one place. Lists all
 * companies with their connected-mailbox status; click a company to open its
 * full Inbox (/admin/company/{id}/inbox). Fast: no live IMAP connection here. */
function admin_all_emails_page(): void {
    $allCompanies = db()->query('SELECT id, name, slug, enabled FROM companies ORDER BY name')->fetchAll();
    $connected = 0;
    foreach ($allCompanies as $c) { if (company_imap_configured((int)$c['id'])) $connected++; }
    $emTotal = count($allCompanies);
    $emAllowed = [10, 25, 50, 100];
    $emPer = (int)($_GET['per'] ?? 10);
    if (!in_array($emPer, $emAllowed, true)) $emPer = 10;
    $emPages = max(1, (int)ceil($emTotal / $emPer));
    $emPage = max(1, (int)($_GET['page'] ?? 1));
    if ($emPage > $emPages) $emPage = $emPages;
    $emOff = ($emPage - 1) * $emPer;
    $companies = array_slice($allCompanies, $emOff, $emPer);

    layout_head('All Emails'); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8">'; render_flashes();
    echo '<div class="flex flex-wrap items-center gap-3 mb-1"><a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm">&larr; Companies</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#128231; All Emails</h1><span class="text-xs text-slate-400" data-testid="all-emails-count">('.$connected.' of '.$emTotal.' connected)</span></div>';
    echo '<p class="text-sm text-slate-500 mb-6">Every company\'s mailbox in one place. Click a connected company to expand its inbox; click again to collapse.</p>';

    if (!$allCompanies) {
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-10 text-center text-slate-400" data-testid="all-emails-empty">No companies yet. <a href="/admin" class="text-brand-600 font-semibold underline">Add a company</a> to connect its mailbox.</div>';
        echo '</main>'; layout_foot(); return;
    }

    echo '<div class="max-w-5xl space-y-3" data-testid="all-emails-list">';
    foreach ($companies as $c) {
        $cid = (int)$c['id'];
        $isOn = company_imap_configured($cid);
        $imap = $isOn ? company_imap_settings($cid) : [];
        $initial = strtoupper(mb_substr(trim((string)$c['name']) ?: '?', 0, 1));
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="all-emails-card-'.$cid.'">';
        // Clickable header (toggles the inbox panel).
        $hdrAttrs = $isOn ? ' role="button" tabindex="0" data-testid="all-emails-toggle-'.$cid.'" onclick="plToggleInbox('.$cid.')" class="w-full flex items-center gap-3 p-4 cursor-pointer hover:bg-slate-50 transition-colors select-none"'
                          : ' class="w-full flex items-center gap-3 p-4"';
        echo '<div'.$hdrAttrs.'>';
        echo '<span class="h-11 w-11 shrink-0 rounded-full bg-gradient-to-br from-brand-500 to-indigo-700 text-white grid place-items-center font-extrabold text-lg shadow-md">'.h($initial).'</span>';
        echo '<div class="min-w-0 flex-1"><div class="font-bold text-slate-800 break-words">'.h((string)$c['name']).'</div>';
        if ($isOn) {
            echo '<div class="text-[11px] text-emerald-600 font-semibold flex items-center gap-1"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Mailbox connected &middot; <span class="text-slate-400 font-normal">'.h((string)($imap['user'] ?? '')).'</span></div>';
        } else {
            echo '<div class="text-[11px] text-slate-400 font-semibold flex items-center gap-1"><span class="h-1.5 w-1.5 rounded-full bg-slate-300"></span>Not connected</div>';
        }
        echo '</div>';
        if ($isOn) {
            echo '<span id="emails-chevron-'.$cid.'" class="text-slate-400 text-sm transition-transform duration-200" style="transform:rotate(0deg)">&#9660;</span>';
        } else {
            echo '<a href="/admin/company/'.$cid.'" data-testid="all-emails-connect-'.$cid.'" class="shrink-0 text-xs font-semibold px-3 py-1.5 rounded-full border border-slate-200 text-slate-600 hover:bg-slate-50">Connect</a>';
        }
        echo '</div>';
        // Collapsible inbox panel (lazy-loaded on first open).
        if ($isOn) {
            echo '<div id="emails-panel-'.$cid.'" data-testid="all-emails-panel-'.$cid.'" data-loaded="0" style="display:none" class="border-t border-slate-100">';
            echo '<div class="p-6 text-center text-slate-400 text-sm">Loading inbox&hellip;</div>';
            echo '</div>';
        }
        echo '</div>';
    }
    echo '</div>';
    echo '<div class="max-w-5xl bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden mt-3">'.pager_bar($emTotal, $emPage, $emPer, $emAllowed, '/admin/emails', $_GET, 'all-emails-pager').'</div>';

    echo '<script>
      function plToggleInbox(cid){
        var p=document.getElementById("emails-panel-"+cid);
        var ch=document.getElementById("emails-chevron-"+cid);
        if(!p)return;
        var open=p.style.display!=="none";
        if(open){ p.style.display="none"; if(ch)ch.style.transform="rotate(0deg)"; return; }
        p.style.display="block"; if(ch)ch.style.transform="rotate(180deg)";
        if(p.getAttribute("data-loaded")==="0"){
          p.setAttribute("data-loaded","1");
          fetch("/admin/emails/inbox/"+cid,{headers:{"X-Requested-With":"fetch"}})
            .then(function(r){return r.text();})
            .then(function(html){ p.innerHTML=html; })
            .catch(function(){ p.innerHTML="<div class=\'p-6 text-center text-rose-600 text-sm\'>Could not load inbox.</div>"; p.setAttribute("data-loaded","0"); });
        }
      }
      // Load a single message into the company\'s right-hand preview pane.
      function plLoadMsg(cid, seq, el){
        var pane=document.getElementById("emails-preview-"+cid);
        if(!pane)return;
        var list=document.getElementById("emails-list-"+cid);
        if(list){ list.querySelectorAll("[data-msgrow]").forEach(function(r){ r.classList.remove("bg-brand-50"); }); }
        if(el){ el.classList.add("bg-brand-50"); }
        pane.innerHTML="<div class=\'p-6 text-center text-slate-400 text-sm\'>Loading email&hellip;</div>";
        fetch("/admin/emails/message/"+cid+"/"+seq,{headers:{"X-Requested-With":"fetch"}})
          .then(function(r){return r.text();})
          .then(function(html){ pane.innerHTML=html; })
          .catch(function(){ pane.innerHTML="<div class=\'p-6 text-center text-rose-600 text-sm\'>Could not load email.</div>"; });
      }
    </script>';
    echo '</main>'; layout_foot();
}

/* Lazy-loaded inbox for the All Emails accordion: message list (left) + preview (right). */
function admin_emails_inbox_fragment(int $cid): void {
    header('Content-Type: text/html; charset=utf-8');
    $company = company_by_id($cid);
    if (!$company) { echo '<div class="p-6 text-sm text-rose-600">Company not found.</div>'; return; }
    if (!company_imap_configured($cid)) { echo '<div class="p-6 text-sm text-slate-400">No mailbox connected.</div>'; return; }
    try {
        @session_write_close();
        $client = imap_connect_for_company($cid, 12);
        $res = $client->listPage(1, 25, '');
        $client->close();
    } catch (\Throwable $e) {
        echo '<div class="p-6 text-sm text-rose-600" data-testid="emails-frag-error-'.$cid.'">Could not open mailbox: '.h($e->getMessage()).'</div>'; return;
    }
    $msgs = $res['items'] ?? [];
    echo '<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 divide-y md:divide-y-0 md:divide-x divide-slate-100" data-testid="emails-frag-'.$cid.'">';
    // Left: message list
    echo '<div id="emails-list-'.$cid.'" class="lg:col-span-2 max-h-[520px] overflow-y-auto">';
    if (!$msgs) {
        echo '<div class="p-6 text-sm text-slate-400" data-testid="emails-frag-empty-'.$cid.'">This mailbox is empty.</div>';
    } else {
        foreach ($msgs as $m) {
            $unread = empty($m['seen']);
            $from = ($m['from_name'] ?? '') !== '' ? $m['from_name'] : (($m['from_email'] ?? '') ?: 'Unknown');
            $when = !empty($m['date']) ? date('M j, H:i', (int)$m['date']) : '';
            echo '<div data-msgrow onclick="plLoadMsg('.$cid.','.(int)$m['seq'].',this)" data-testid="emails-msg-'.$cid.'-'.(int)$m['seq'].'" class="px-4 py-3 border-b border-slate-50 hover:bg-slate-50 cursor-pointer '.($unread?'bg-brand-50/30':'').'">';
            echo '<div class="flex items-center gap-2">';
            echo '<span class="inline-block h-2 w-2 rounded-full bg-brand-500 shrink-0 '.($unread?'':'opacity-0').'"></span>';
            echo '<span class="text-sm '.($unread?'font-bold text-slate-800':'font-medium text-slate-600').' break-words flex-1">'.h((string)$from).'</span>';
            echo '<span class="text-[11px] text-slate-400 whitespace-nowrap">'.h($when).'</span>';
            echo '</div>';
            echo '<div class="text-xs text-slate-500 break-words mt-0.5 pl-4">'.h((string)($m['subject'] ?? '')).'</div>';
            echo '</div>';
        }
    }
    echo '<a href="/admin/company/'.$cid.'/inbox" data-testid="emails-frag-openfull-'.$cid.'" class="block text-center text-xs font-semibold text-brand-600 hover:bg-brand-50 py-3 border-t border-slate-100">Open full inbox &rarr;</a>';
    echo '</div>';
    // Right: preview pane
    echo '<div id="emails-preview-'.$cid.'" class="lg:col-span-3 bg-slate-50/40 min-h-[300px]">';
    echo '<div class="p-10 text-center text-slate-400 text-sm">&#128231; Select an email on the left to read it here.</div>';
    echo '</div>';
    echo '</div>';
}


function admin_all_customers_page(): void {
    // Opening this page clears the "new sales" notification.
    global_set('ac_last_seen_id', (string)(int)db()->query('SELECT COALESCE(MAX(id),0) FROM orders')->fetchColumn());
    $filters = all_customers_filters();
    $params = [];
    $whereSql = all_customers_where($filters, $params);
    $acTotal = (int)(function() use ($whereSql, $params) {
        $cs = db()->prepare('SELECT COUNT(*) FROM orders o JOIN companies c ON c.id=o.company_id'.$whereSql);
        $cs->execute($params); return $cs->fetchColumn();
    })();
    $acAllowed = [10, 50, 150, 200];
    $acPer = (int)($_GET['per'] ?? 10);
    if (!in_array($acPer, $acAllowed, true)) $acPer = 10;
    $acPage = max(1, (int)($_GET['page'] ?? 1));
    $acPages = max(1, (int)ceil($acTotal / $acPer));
    if ($acPage > $acPages) $acPage = $acPages;
    $acOff = ($acPage - 1) * $acPer;
    $sql = 'SELECT o.*, c.name AS company_name, c.slug AS company_slug, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id FROM orders o JOIN companies c ON c.id=o.company_id LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email'
        . $whereSql . ' ORDER BY o.created_at DESC LIMIT ' . $acPer . ' OFFSET ' . $acOff;
    $st = db()->prepare($sql); $st->execute($params); $rows = $st->fetchAll();
    $acPrefixes = all_prefixes();
    $total = (int)db()->query('SELECT COUNT(*) FROM orders o WHERE ' . sql_visible_orders('o'))->fetchColumn(); // one row per purchase, like the list

    layout_head('All Customers'); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8">'; render_flashes();
    echo '<div class="flex flex-wrap items-center gap-3 mb-1"><a href="/admin" class="text-slate-400 hover:text-slate-600 text-sm">&larr; Companies</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800 flex items-center gap-2">&#128101; All Customers</h1><span class="text-xs text-slate-400">('.$total.' total)</span></div>';
    echo '<p class="text-sm text-slate-500 mb-4">Every customer across all companies. Search any field below &mdash; each box works on its own. Click a row for full details, documents and feedback.</p>';

    // Individual filter boxes. Each field is independent; leave blank to ignore.
    $fields = [
        'name' => ['Name', 'Customer name'],
        'phone' => ['Phone', 'Phone number'],
        'email' => ['Email', 'Email address'],
        'card' => ['Card last 4', 'e.g. 4242'],
        'company' => ['Company', 'Company name'],
    ];
    $exportQs = http_build_query($filters);
    $allCompanies = db()->query('SELECT name FROM companies ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);
    echo '<form method="get" action="/admin/customers" class="mb-4 bg-white rounded-2xl border border-slate-100 shadow-sm p-4" data-testid="all-customers-filters">';
    echo '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">';
    foreach ($fields as $k => $f) {
        $val = (string)($filters[$k] ?? '');
        echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">'.h($f[0]).'</label>';
        if ($k === 'company') {
            echo '<select name="company" data-testid="all-customers-filter-company" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 outline-none">';
            echo '<option value="">All companies</option>';
            foreach ($allCompanies as $cn) {
                $sel = (strcasecmp((string)$cn, $val) === 0) ? ' selected' : '';
                echo '<option value="'.h((string)$cn).'"'.$sel.'>'.h((string)$cn).'</option>';
            }
            echo '</select>';
        } else {
            echo '<input name="'.$k.'" value="'.h($val).'" data-testid="all-customers-filter-'.$k.'" placeholder="'.h($f[1]).'" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none">';
        }
        echo '</div>';
    }
    // Status + date-range filters.
    $stVal = (string)($filters['status'] ?? '');
    echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">Status</label>';
    echo '<select name="status" data-testid="all-customers-filter-status" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<option value="">All statuses</option>';
    foreach (status_filter_options() as $sv=>$sl) echo '<option value="'.$sv.'"'.($stVal===$sv?' selected':'').'>'.$sl.'</option>';
    echo '</select></div>';
    $gwVal = (string)($filters['gateway'] ?? '');
    echo '<div><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">Payment gateway</label>';
    echo '<select name="gateway" data-testid="all-customers-filter-gateway" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 outline-none">';
    echo '<option value="">All gateways</option>';
    foreach (gateway_filter_options_global() as $gv=>$gl) echo '<option value="'.h($gv).'"'.($gwVal===$gv?' selected':'').' data-testid="ac-gw-opt-'.h(preg_replace('/[^a-z0-9]+/i', '-', $gv)).'">'.h($gl).'</option>';
    echo '</select></div>';
    echo '<div class="grid grid-cols-2 gap-2 sm:col-span-2 min-w-0"><div class="min-w-0"><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">From date</label><input type="date" name="from" value="'.h((string)($filters['from'] ?? '')).'" data-testid="all-customers-filter-from" class="w-full rounded-xl border border-slate-200 px-2 py-2.5 text-[13px] focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div class="min-w-0"><label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-400 mb-1">To date</label><input type="date" name="to" value="'.h((string)($filters['to'] ?? '')).'" data-testid="all-customers-filter-to" class="w-full rounded-xl border border-slate-200 px-2 py-2.5 text-[13px] focus:ring-2 focus:ring-brand-500 outline-none"></div></div>';
    echo '</div>';
    echo '<div class="mt-3">'.date_range_presets_html('all-customers').'</div>';
    echo '<div class="flex flex-wrap gap-2 items-center mt-3">';
    echo '<button type="submit" data-pl-search data-testid="all-customers-search-btn" class="rounded-xl bg-slate-800 text-white text-sm font-semibold px-5 py-2.5 hover:bg-slate-700">Search</button>';
    if ($filters) echo '<a href="/admin/customers" data-testid="all-customers-clear-btn" class="rounded-xl bg-slate-100 text-slate-600 text-sm font-semibold px-4 py-2.5 hover:bg-slate-200">Clear all</a>';
    echo '<a href="/admin/customers/export'.($exportQs!==''?'?'.h($exportQs):'').'" data-testid="all-customers-export" class="ml-auto rounded-xl bg-emerald-600 text-white text-sm font-bold px-4 py-2.5 hover:bg-emerald-700 shadow-sm">&#8681; Download CSV</a>';
    echo '</div></form>';

    echo '<div id="ac-live" data-live-region data-testid="all-customers-results">';
    // Precise "not found" feedback when filters are set but nothing matched.
    if (!$rows && $filters) {
        $labels = ['name'=>'Name','phone'=>'Phone','email'=>'Email','card'=>'Card','company'=>'Company'];
        $cols = ['name'=>'o.customer_name','phone'=>'o.customer_phone','email'=>'o.customer_email','card'=>'o.card_last4','company'=>'c.name'];
        $missing = [];
        foreach ($filters as $k => $v) {
            if (in_array($k, ['status','gateway','from','to'], true)) continue;
            if ($k === 'company') {
                $chk = db()->prepare('SELECT COUNT(*) FROM companies WHERE name LIKE ?');
                $chk->execute(['%'.$v.'%']);
            } elseif ($k === 'phone') {
                $digits = preg_replace('/\D+/', '', $v);
                $chk = db()->prepare("SELECT COUNT(*) FROM orders o WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(o.customer_phone, ' ', ''), '(', ''), ')', ''), '-', ''), '+', ''), '.', ''), '\t', '') LIKE ?");
                $chk->execute(['%'.$digits.'%']);
            } else {
                $chk = db()->prepare('SELECT COUNT(*) FROM orders o JOIN companies c ON c.id=o.company_id WHERE '.$cols[$k].' LIKE ?');
                $chk->execute(['%'.$v.'%']);
            }
            if ((int)$chk->fetchColumn() === 0) {
                if ($k === 'card') $missing[] = 'No card ending in <b>'.h($v).'</b> found';
                elseif ($k === 'company') $missing[] = 'Company <b>'.h($v).'</b> not found';
                elseif ($k === 'phone') $missing[] = 'No phone matching <b>'.h($v).'</b> found';
                else $missing[] = $labels[$k].' <b>'.h($v).'</b> not found';
            }
        }
        if ($missing) {
            echo '<div class="mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm px-4 py-3" data-testid="all-customers-not-found">&#9888; '.implode(' &middot; ', $missing).'.</div>';
        } else {
            echo '<div class="mb-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-700 text-sm px-4 py-3" data-testid="all-customers-not-found">&#9888; No customer matches all of these filters together. Try removing one of the boxes.</div>';
        }
    }

    // Totals for everything the current filters match (not just this page).
    $tot = (function() use ($whereSql, $params) {
        $q = db()->prepare('SELECT SUM(CASE WHEN '.sql_sale('o').' THEN 1 ELSE 0 END) n, COALESCE(SUM(CASE WHEN '.sql_sale('o').' THEN '.sql_amt('o').' ELSE 0 END),0) gross,
            COALESCE(SUM(CASE WHEN '.sql_sale('o').' THEN '.sql_fee('o').' ELSE 0 END),0) fees,
            COALESCE(SUM(CASE WHEN '.sql_sale('o').' THEN '.sql_amt('o').' - '.sql_fee('o').' ELSE 0 END),0) net,
            SUM(CASE WHEN '.sql_sale('o').' AND o.net_amount IS NULL THEN 1 ELSE 0 END) n_unrep,
            COALESCE(SUM(CASE WHEN '.sql_sale('o').' AND o.net_amount IS NULL THEN '.sql_amt('o').' ELSE 0 END),0) gross_unrep,
            '.sql_refund_sum('o').' refunds, '.sql_cb_sum('o').' chargebacks
            FROM orders o JOIN companies c ON c.id=o.company_id'.$whereSql);
        $q->execute($params); return $q->fetch();
    })();
    if ((int)$tot['n'] > 0) {
        echo '<div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4" data-testid="all-customers-totals">';
        $tile = function (string $label, string $value, string $sub, string $tid, string $cls = 'text-slate-800') {
            return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm px-4 py-3"><p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">'.$label.'</p><p class="text-lg sm:text-xl font-extrabold '.$cls.' leading-tight" data-testid="'.$tid.'">'.$value.'</p><p class="text-[11px] text-slate-400 mt-0.5">'.$sub.'</p></div>';
        };
        echo $tile('Charged', h(money((float)$tot['gross'])), (int)$tot['n'].' payment'.((int)$tot['n']===1?'':'s').((string)($filters['gateway'] ?? '') !== '' ? ' · '.h(gateway_filter_options_global()[$filters['gateway']] ?? '') : ''), 'ac-total-charged');
        echo $tile('Processing fees', '&minus; '.h(money((float)$tot['fees'])), (int)$tot['n_unrep'] > 0 ? (int)$tot['n_unrep'].' card payment'.((int)$tot['n_unrep']===1?'':'s').' at the standard '.h(fee_estimate_label(['pct' => FEE_EST_PCT_DEFAULT, 'fixed' => FEE_EST_FIXED_DEFAULT])).' rate (est.)' : 'as reported by the gateways', 'ac-total-fees', 'text-rose-600');
        echo $tile('Net received', h(money((float)$tot['net'])), 'after gateway fees'.((int)$tot['n_unrep'] > 0 ? ' (reported or estimated)' : ''), 'ac-total-net', 'text-emerald-700');
        echo $tile('Refunds &amp; chargebacks', '&minus; '.h(money((float)$tot['refunds'] + (float)$tot['chargebacks'])), h(money((float)$tot['refunds'])).' refunded · '.h(money((float)$tot['chargebacks'])).' disputed', 'ac-total-deductions', 'text-amber-600');
        echo '</div>';
    }
    echo pr_totals_strip();
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-x-auto" data-testid="all-customers-table">';
    echo '<table class="w-full text-sm min-w-[720px] pl-cards"><thead><tr class="text-left text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-100">'
        . '<th class="px-4 py-3">Customer</th><th class="px-4 py-3">Company</th><th class="px-4 py-3">Gateway</th><th class="px-4 py-3">Amount</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Date</th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No customers found.</td></tr>';
    }
    foreach ($rows as $r) {
        $uidr = h($r['uid']);
        $badge = $r['status']==='paid' ? 'bg-emerald-100 text-emerald-700' : ($r['status']==='failed' ? 'bg-rose-100 text-rose-700' : ($r['status']==='refunded' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'));
        echo '<tr class="border-b '.($r['status']==='disputed' ? 'bg-rose-50 hover:bg-rose-100' : 'border-slate-50 hover:bg-slate-50').' cursor-pointer" onclick="plToggleCust(\''.$uidr.'\')" data-testid="all-customers-row">';
        echo '<td class="px-4 py-3 pl-full"><div class="flex items-center gap-2 min-w-0"><span id="cust-chev-'.$uidr.'" class="text-slate-300 text-xs transition-transform shrink-0" style="transform:rotate(0deg)">&#9654;</span><div class="min-w-0"><div class="font-semibold text-slate-800">'.h($r['customer_name'] ?: 'Customer').(' '.order_link_source_badge($r, 'all-customers-link-source-'.$r['uid'])).'</div><div class="text-xs text-slate-400 break-all">'.h($r['customer_email'] ?: '-').' &middot; '.h($r['customer_phone'] ?: '-').'</div></div></div></td>';
        $isSale = in_array((string)$r['status'], ['paid','disputed','refunded','partially_refunded'], true);
        echo '<td class="px-4 py-3 text-slate-600"><div class="font-semibold text-slate-700" data-testid="ac-company-'.$uidr.'">'.h($r['company_name']).'</div>'
            .($isSale ? '<div class="mt-1" onclick="event.stopPropagation()" data-testid="ac-prefix-'.$uidr.'" title="Prefix (staff user) this sale belongs to">'.prefix_selector((int)$r['company_id'], (string)$r['customer_email'], (int)($r['prefix_id'] ?? 0) ?: null, $acPrefixes, $_SERVER['REQUEST_URI'] ?? '/admin/customers', (string)$r['uid']).'</div>' : '').'</td>';
        echo '<td class="px-4 py-3" data-testid="ac-gateway-'.$uidr.'">'.gateway_badge((string)$r['gateway'], $r).'</td>';
        echo '<td class="px-4 py-3 pl-amt text-right sm:text-left">'.amount_cell_html($r).'</td>';
        echo '<td class="px-4 py-3">'.order_badge_html($r).'</td>';
        echo '<td class="px-4 py-3 text-slate-500 text-xs">'.h(date('M j, Y g:i A', strtotime((string)$r['created_at']))).'</td></tr>';
        // Inline expandable detail panel (lazy-loaded, no navigation to the company).
        echo '<tr id="cust-panel-'.$uidr.'" data-loaded="0" class="cust-panel" data-testid="all-customers-panel-'.$uidr.'"><td colspan="6" class="p-0 bg-slate-50/60"><div class="px-2 sm:px-4 py-5">';
        echo '<div class="p-6 text-center text-slate-400 text-sm">Loading details&hellip;</div>';
        echo '</div></td></tr>';
    }
    echo '</tbody></table>';
    echo pager_bar($acTotal, $acPage, $acPer, $acAllowed, '/admin/customers', $_GET, 'all-customers-pager');
    echo '</div></div>';
    echo '<p class="text-xs text-slate-400 mt-3 flex items-center gap-1.5" data-testid="all-customers-autorefresh"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span>Live &mdash; the list updates every 10 seconds without reloading the page, and pauses while you type, pick dates or have a row open</p>';
    echo '<script>
      var plCustOpen=null;
      function plToggleCust(uid){
        var row=document.getElementById("cust-panel-"+uid), ch=document.getElementById("cust-chev-"+uid);
        if(!row)return;
        var inner=row.querySelector("div");
        var open=row.classList.contains("open");
        if(open){ row.classList.remove("open"); if(ch)ch.style.transform="rotate(0deg)"; plCustOpen=null; return; }
        row.classList.add("open"); if(ch)ch.style.transform="rotate(90deg)"; plCustOpen=uid;
        if(row.getAttribute("data-loaded")==="0"){
          row.setAttribute("data-loaded","1");
          fetch("/admin/customers/detail/"+encodeURIComponent(uid),{headers:{"X-Requested-With":"fetch"}})
            .then(function(r){return r.text();})
            .then(function(html){ inner.innerHTML=html; })
            .catch(function(){ inner.innerHTML="<div class=\'p-6 text-center text-rose-600 text-sm\'>Could not load details.</div>"; row.setAttribute("data-loaded","0"); });
        }
      }
      setInterval(function(){ if(window.plRefresh) window.plRefresh(); }, 10000);
    </script>';
    echo '</main>'; layout_foot();
}

function admin_customer_detail_page(string $uid, bool $fragment = false): void {
    $st = db()->prepare('SELECT o.*, c.name AS company_name, c.id AS cid FROM orders o JOIN companies c ON c.id=o.company_id WHERE o.uid=?');
    $st->execute([$uid]); $o = $st->fetch();
    if (!$o) {
        if ($fragment) { echo '<div class="p-6 text-sm text-rose-600">Customer/order not found.</div>'; return; }
        flash_set('error','Customer/order not found.'); redirect('/admin/customers');
    }
    $cid = (int)$o['cid'];
    $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
    $phone = trim((string)($o['customer_phone'] ?? '')) ?: trim((string)($b['phone'] ?? ''));
    $home = trim(trim(($b['address1'] ?? '').' '.($b['address2'] ?? '')).', '.trim(($b['city'] ?? '').' '.($b['state'] ?? '').' '.($b['zip'] ?? '').' '.($b['country'] ?? '')), ', ');
    $ds = db()->prepare('SELECT type, doc_number FROM documents WHERE order_uid=? AND company_id=? ORDER BY id'); $ds->execute([$uid,$cid]);
    $docs = $ds->fetchAll();
    $meta = json_decode((string)($o['feedback_meta'] ?? ''), true) ?: [];
    $review = trim((string)($o['feedback_text'] ?? ''));
    $rating = 0;
    if (preg_match('/^\[(\d)\/5\]\s*(.*)$/s', $review, $m)) { $rating = (int)$m[1]; $review = trim($m[2]); }

    if (!$fragment) {
        layout_head('Customer - '.($o['customer_name'] ?: 'Customer')); admin_topbar();
        echo '<main class="max-w-4xl mx-auto px-4 py-8">'; render_flashes();
        echo '<div class="flex flex-wrap items-center gap-2 mb-4"><a href="/admin/customers" class="text-slate-400 hover:text-slate-600 text-sm">&larr; All Customers</a><span class="text-slate-300">/</span><h1 class="text-xl font-extrabold text-slate-800">'.h($o['customer_name'] ?: 'Customer').'</h1></div>';
    }

    $badge = $o['status']==='paid' ? 'bg-emerald-100 text-emerald-700' : ($o['status']==='failed' ? 'bg-rose-100 text-rose-700' : ($o['status']==='refunded' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'));
    $rows = [
        'Company' => (string)$o['company_name'],
        'Customer name' => (string)($o['customer_name'] ?: '-'),
        'Email address' => (string)($o['customer_email'] ?: '-'),
        'Phone number' => $phone !== '' ? $phone : '-',
        'Home address' => $home !== '' ? $home : '-',
        'Amount' => money((float)$o['amount'],$o['currency']),
        'Gateway' => strtoupper((string)$o['gateway']),
        'Card' => (card_full_label($o) === 'PayPal account' && ($dcard = decline_info($o)['card']) !== '' ? $dcard.' (card via PayPal)' : card_full_label($o)) ?: '-',
        'Transaction ID' => (string)($o['txn_id'] ?: '-'),
        'Invoice No.' => (string)($o['invoice_no'] ?: '-'),
        'Date' => date('F j, Y g:i A', strtotime((string)$o['created_at'])).' UTC',
    ];
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mb-5" data-testid="customer-detail-card">';
    echo '<div class="flex items-center justify-between mb-3 gap-2 flex-wrap"><span class="text-xs font-semibold px-2.5 py-1 rounded-full '.$badge.'">'.ucfirst((string)$o['status']).'</span>'.order_status_chips($o).'</div>';
    echo last_decline_box($o);
    echo retry_attempts_block($o);
    echo payment_gateway_log_html($o);
    echo hold_released_block($o);
    echo fee_breakdown_block($o);
    echo '<table class="w-full text-sm">';
    foreach ($rows as $k=>$v) echo '<tr><td class="py-2 pr-4 text-slate-500 align-top whitespace-nowrap">'.h($k).'</td><td class="py-2 text-right font-semibold text-slate-800 break-words">'.h($v).'</td></tr>';
    if ($o['status']==='failed' && ($dsh = decline_short($o)) !== '') echo '<tr><td class="py-2 pr-4 text-slate-500">Decline reason</td><td class="py-2 text-right font-semibold text-rose-600" data-testid="decline-reason-cell">'.h($dsh).'</td></tr>';
    echo '</table></div>';

    // Feedback
    if ($rating > 0 || $review !== '') {
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mb-5" data-testid="customer-feedback">';
        echo '<h2 class="font-bold text-slate-800 mb-2">&#11088; Feedback</h2>';
        if ($rating>0) echo '<div class="text-amber-500 mb-1">'.str_repeat('&#9733;',$rating).str_repeat('&#9734;',max(0,5-$rating)).' <span class="text-slate-400 text-xs">('.$rating.'/5)</span></div>';
        if ($review!=='') echo '<p class="text-sm text-slate-600">'.nl2br(h($review)).'</p>';
        echo '</div>';
    }

    // Signed authorization / consent ("I understand" confirmation + electronic signature)
    $sig = trim((string)($o['feedback_signature'] ?? ''));
    if ($sig !== '' || !empty($meta['terms_accepted'])) {
        $ver = trim((string)($meta['terms_version'] ?? ''));
        $tat = trim((string)($meta['terms_accepted_at'] ?? ''));
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mb-5" data-testid="customer-consent">';
        echo '<h2 class="font-bold text-slate-800 mb-3">&#128737;&#65039; Signed Authorization &amp; Consent</h2>';
        echo '<div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm px-4 py-3 mb-4" data-testid="consent-confirmed">&#10003; Customer ticked <b>&ldquo;I understand&rdquo;</b> and electronically authorized this payment.</div>';
        if ($sig !== '') {
            echo '<div class="mb-3"><div class="text-[11px] uppercase tracking-wide text-slate-400 mb-1">Adopted signature</div>'
                . '<div data-testid="consent-signature">'.signature_html($sig, company_sig_spec((int)($o['company_id'] ?? 0)), 36, true).'</div></div>';
        }
        echo '<table class="w-full text-sm">';
        if ($ver !== '') echo '<tr><td class="py-1.5 pr-4 text-slate-500">Terms version</td><td class="py-1.5 text-right font-semibold text-slate-800">'.h($ver).'</td></tr>';
        if ($tat !== '') echo '<tr><td class="py-1.5 pr-4 text-slate-500">Accepted at</td><td class="py-1.5 text-right font-semibold text-slate-800">'.h(date('F j, Y g:i A', strtotime($tat))).' UTC</td></tr>';
        echo '</table></div>';
    }

    // Device, location & IP captured at the moment of signing
    if ($meta) {
        $g = $meta['geo'] ?? [];
        $loc = trim(implode(', ', array_filter([(string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')])), ', ');
        $coords = (isset($g['lat'], $g['lon'])) ? ($g['lat'].', '.$g['lon']) : '';
        $flags = [];
        if (!empty($g['mobile']))  $flags[] = 'Mobile network';
        if (!empty($g['proxy']))   $flags[] = 'Proxy / VPN';
        if (!empty($g['hosting'])) $flags[] = 'Datacenter / Hosting';
        $ctxRows = [
            'IP address' => (string)($meta['ip'] ?? ''),
            'Captured at' => (string)($meta['time'] ?? ''),
            'Device' => (string)($meta['device'] ?? ''),
            'Operating system' => (string)($meta['os'] ?? ''),
            'Browser' => (string)($meta['browser'] ?? ''),
            'Location' => $loc,
            'Postal / ZIP' => (string)($g['zip'] ?? ''),
            'Coordinates' => $coords,
            'Timezone' => (string)($g['timezone'] ?? ''),
            'ISP' => (string)($g['isp'] ?? ''),
            'Organisation' => (string)($g['org'] ?? ''),
            'Network (AS)' => (string)($g['as'] ?? ''),
            'Signals' => implode(', ', $flags),
        ];
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mb-5" data-testid="customer-ip-context">';
        echo '<h2 class="font-bold text-slate-800 mb-3">&#128421;&#65039; Device, Location &amp; IP</h2>';
        echo '<table class="w-full text-sm">';
        $any = false;
        foreach ($ctxRows as $k=>$v) {
            if (trim((string)$v) === '') continue; $any = true;
            $tid = $k === 'IP address' ? ' data-testid="ip-address-value"' : '';
            echo '<tr><td class="py-1.5 pr-4 text-slate-500 align-top whitespace-nowrap">'.h($k).'</td><td class="py-1.5 text-right font-semibold text-slate-800 break-words"'.$tid.'>'.h((string)$v).'</td></tr>';
        }
        if (!$any) echo '<tr><td class="py-2 text-slate-400 text-sm">No device/location captured (local or private IP).</td></tr>';
        echo '</table>';
        $ua = trim((string)($meta['user_agent'] ?? ''));
        if ($ua !== '') echo '<p class="text-[11px] text-slate-400 mt-3 break-words"><span class="font-semibold">User agent:</span> '.h($ua).'</p>';
        echo '</div>';
    }

    // Documents — always offer the FULL set for a paid order (generated on-demand),
    // not just the receipt/invoice rows stored in the documents table.
    $fbTxt = trim((string)($o['feedback_text'] ?? ''));
    $hasFb = $fbTxt !== '' || !empty($meta) || trim((string)($o['feedback_signature'] ?? '')) !== '';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6" data-testid="customer-documents">';
    echo '<h2 class="font-bold text-slate-800 mb-3">&#128196; Documents</h2>';
    if ($o['status'] !== 'paid') {
        echo '<p class="text-sm text-slate-400" data-testid="customer-no-docs">No documents generated &mdash; these are created after a successful payment.</p>';
    } else {
        $docBtns = [
            ['receipt', 'Receipt PDF', 'brand'],
            ['invoice', 'Invoice PDF', 'brand'],
        ];
        if ($hasFb) {
            if ($fbTxt !== '') $docBtns[] = ['feedback_letter', 'Feedback Letter (Customer)', 'amber'];
            $docBtns[] = ['feedback', 'IP Report', 'amber'];
        }
        // Dispute shield is chargeback evidence — always available for a paid order.
        $docBtns[] = ['dispute', 'Dispute Shield', 'rose'];
        $colors = [
            'brand' => 'bg-brand-50 text-brand-600 hover:bg-brand-100',
            'amber' => 'bg-amber-50 text-amber-700 hover:bg-amber-100',
            'rose' => 'bg-rose-50 text-rose-700 hover:bg-rose-100',
            'sky' => 'bg-sky-50 text-sky-700 hover:bg-sky-100',
        ];
        $icons = ['dispute'=>'&#128737;&#65039; ', 'feedback'=>'&#128421;&#65039; ', 'feedback_letter'=>'&#9997;&#65039; ', 'receipt'=>'&#8681; ', 'invoice'=>'&#8681; ', 'supplier'=>'&#127970; ', 'txninfo'=>'&#128203; ', 'fulfillment'=>'&#9989; '];
        $docLink = function (string $type, string $lab, string $col) use ($cid, $uid, $colors, $icons): string {
            $ic = $icons[$type] ?? '&#8681; ';
            return '<span class="inline-flex items-stretch rounded-xl overflow-hidden '.$colors[$col].'"><a href="/admin/company/'.$cid.'/doc/'.h($uid).'/'.$type.'" target="_blank" data-testid="customer-doc-'.$type.'" class="inline-flex items-center gap-2 text-sm font-semibold pl-4 pr-3 py-2" title="Preview">'.$ic.h($lab).'</a><a href="/admin/company/'.$cid.'/doc/'.h($uid).'/'.$type.'?dl=1" data-testid="customer-doc-'.$type.'-dl" class="inline-flex items-center px-2.5 border-l border-white/60 text-base" title="Download PDF">&#8681;</a></span>';
        };
        echo '<div class="flex flex-wrap gap-2">';
        foreach ($docBtns as $btn) { [$type, $lab, $col] = $btn; echo $docLink($type, $lab, $col); }
        echo '</div>';
        $rvLabel = review_pack_label($o); $rvTypes = review_pack_types($o); $isPp = $o['gateway'] === 'paypal';
        echo '<div class="mt-4 rounded-xl border border-sky-100 bg-sky-50/40 p-3" data-testid="paypal-review-pack">';
        echo '<p class="text-xs font-bold text-sky-800 mb-0.5" data-testid="review-pack-label">'.h($rvLabel).' pack</p><p class="text-[11px] text-slate-500 mb-2">'.($isPp ? 'Ready-made answers for PayPal\'s three usual requests while a payment is under review - each bundles the invoice/receipt numbers, Dispute Shield terms acceptance, signed feedback and IP evidence. Preview or download, then upload to PayPal.' : 'Ready-made proof of fulfillment for '.h(gateway_display_name((string)$o['gateway'])).'\'s review of this card payment - delivery record, signed customer confirmation and IP / device evidence. Preview or download, then send it to the processor.').'</p>';
        echo '<div class="flex flex-wrap gap-2">'; foreach ($rvTypes as $rt) echo $docLink($rt, review_pack_titles()[$rt], 'sky'); echo '</div>';
        echo '<p class="text-[10px] text-slate-400 mt-2" data-testid="review-pack-style">Layout: <b>'.h(review_design_families()[company_review_family($cid)]['name']).'</b> - this company\'s own design for its review documents.</p></div>';
        if (!$hasFb) echo '<p class="text-xs text-slate-400 mt-3">Feedback letter &amp; IP report appear once the customer signs the confirmation.</p>';
    }
    if ($ls = link_send_for_order($o)) echo ls_customer_history_html(company_by_id($cid) ?: ['id' => $cid, 'slug' => '', 'name' => $o['company_name']], [$ls]);
    echo '</div>';
    if (!$fragment) { echo '</main>'; layout_foot(); }
}


function admin_customers_export(array $company): void {
    $cid = (int)$company['id'];
    $f = customers_filter($company);
    $stmt = db()->prepare('SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id'.$f['sql'].' ORDER BY o.created_at DESC');
    $stmt->execute($f['params']);
    $rows = $stmt->fetchAll();
    $pmap = prefix_code_map();
    if (function_exists('header_remove')) { header_remove('Content-Encoding'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Content-Disposition: attachment; filename="'.slugify($company['name']).'-transactions-'.date('Ymd_His').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date','Customer','Email','Phone','Prefix','Amount','Currency','Status','Gateway','Card Last4','Transaction ID','Invoice No.']);
    foreach ($rows as $o) {
        fputcsv($out, [
            date('Y-m-d H:i', strtotime($o['created_at'])),
            $o['customer_name'], $o['customer_email'], $o['customer_phone'],
            $pmap[(int)$o['prefix_id']] ?? '',
            number_format((float)$o['amount'], 2, '.', ''), $o['currency'],
            order_status_export_label($o), strtoupper((string)$o['gateway']),
            (trim((string)($o['card_last4'] ?? '')) !== '' ? $o['card_last4'] : ((string)$o['gateway']==='paypal' ? 'PayPal' : '')),
            $o['txn_id'], $o['invoice_no'],
        ]);
    }
    fclose($out); exit;
}

function admin_company_send_report(array $company): void {
    csrf_check();
    $cid = (int)$company['id'];
    $day = gmdate('Y-m-d'); // today so far (manual send is for testing/on-demand)
    $res = send_company_daily_report($cid, $day, true);
    if (!empty($res['ok']) && ($res['error'] ?? '') === '') {
        $to = implode(', ', $res['recipients'] ?? []);
        flash_set('success', 'Daily sales report queued for '.$company['name'].' to '.$to.'.');
    } else {
        flash_set('error', 'Could not send report: '.h((string)($res['error'] ?? 'no recipient configured')).'. Add a company email or set the SMTP mailbox.');
    }
    redirect('/admin/company/'.$cid.'/customers');
}


function admin_customers_page(array $company): void {
    $cid = (int)$company['id'];
    $revenue = (float)db()->query("SELECT ".sql_net()." FROM orders WHERE company_id=$cid")->fetchColumn();
    $total = (int)db()->query("SELECT COUNT(*) FROM orders o WHERE o.company_id=$cid AND ".sql_visible_orders('o'))->fetchColumn(); // folded retry attempts are not separate transactions
    $paid = (int)db()->query("SELECT COUNT(*) FROM orders WHERE company_id=$cid AND status IN ('paid','disputed')")->fetchColumn();
    $refunded = (int)db()->query("SELECT COUNT(*) FROM orders WHERE company_id=$cid AND status='refunded'")->fetchColumn();
    $okN = (int)db()->query("SELECT COUNT(*) FROM orders WHERE company_id=$cid AND status IN ('paid','disputed','refunded','partially_refunded')")->fetchColumn();
    $failedN = (int)db()->query("SELECT COUNT(*) FROM orders o WHERE o.company_id=$cid AND o.status='failed' AND ".sql_visible_orders('o'))->fetchColumn();
    $rate = ($okN + $failedN) > 0 ? round($okN / ($okN + $failedN) * 100) : 0; // same definition as the Finance tab: successful vs declined

    $prefixes = all_prefixes();
    $f = customers_filter($company);
    $flt = $f['filters'];
    $stmt = db()->prepare('SELECT o.*, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id'.$f['sql'].' ORDER BY o.created_at DESC');
    $stmt->execute($f['params']);
    $rows = $stmt->fetchAll();
    [$per, $page, $allowed] = pager_params(10);
    $totalRows = count($rows);
    $rows = array_slice($rows, ($page - 1) * $per, $per);
    $back = h($_SERVER['REQUEST_URI'] ?? ('/admin/company/'.$cid.'/customers'));
    $backRaw = $_SERVER['REQUEST_URI'] ?? ('/admin/company/'.$cid.'/customers');
    $qs = parse_url($backRaw, PHP_URL_QUERY);
    $exportUrl = '/admin/company/'.$cid.'/customers/export'.($qs ? '?'.$qs : '');

    layout_head($company['name'].' - Customers'); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'customers');
    echo '<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">';
    echo stat_card('Total Revenue (net)', money($revenue), $revenue < 0 ? 'rose' : 'emerald');
    echo stat_card('Total Transactions', (string)$total, 'brand');
    echo stat_card('Approval Rate', $rate.'%', 'brand');
    echo stat_card('Refunded', (string)$refunded, 'amber');
    echo '</div>';

    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden">';
    // Header row with title + actions
    echo '<div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">';
    echo '<div><h3 class="font-bold text-slate-800">Customers &amp; Transactions</h3><p class="text-xs text-slate-400">'.$totalRows.' matching transaction(s) &middot; set status &amp; prefix per row</p></div>';
    echo '<div class="flex flex-wrap items-center gap-2">';
    auto_refresh_control('customers-'.$cid);
    echo '<form method="post" action="/admin/company/'.$cid.'/customers/report" class="inline">'.csrf_field().'<button type="submit" data-testid="send-report-btn" class="text-xs font-bold text-white bg-brand-600 hover:bg-brand-700 rounded-lg px-3 py-2 shadow-sm">&#9993;&#65039; Email Daily Report</button></form>';
    echo '<a href="/admin/prefixes" data-testid="manage-prefixes-btn" class="text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg px-3 py-2">&#127991;&#65039; Manage Prefixes</a>';
    echo '<a href="'.h($exportUrl).'" data-testid="export-csv-btn" class="text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-lg px-3 py-2 shadow-sm">&#8681; Download CSV</a>';
    echo '</div></div>';

    // Filter bar
    echo '<form method="get" class="px-5 py-3 bg-slate-50/70 border-b border-slate-100 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 items-end" data-testid="customers-filter-form">';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">From</label><input type="date" name="from" value="'.h($flt['from']).'" data-testid="filter-from" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">To</label><input type="date" name="to" value="'.h($flt['to']).'" data-testid="filter-to" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Customer name</label><input type="text" name="name" value="'.h($flt['name']).'" placeholder="Any" data-testid="filter-name" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Email</label><input type="text" name="email" value="'.h($flt['email']).'" placeholder="Any" data-testid="filter-email" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Phone</label><input type="text" name="phone" value="'.h($flt['phone'] ?? '').'" placeholder="Any number" data-testid="filter-phone" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Card last 4</label><input type="text" name="last4" value="'.h($flt['last4'] ?? '').'" maxlength="4" inputmode="numeric" placeholder="1234" data-testid="filter-last4" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs outline-none focus:ring-2 focus:ring-brand-500"></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Source</label><select name="gateway" data-testid="filter-gateway" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500">';
    echo '<option value="">All</option>';
    foreach (gateway_filter_options($cid) as $gv=>$gl) echo '<option value="'.h($gv).'"'.(($flt['gateway']??'')===$gv?' selected':'').' data-testid="filter-gateway-opt-'.h(preg_replace('/[^a-z0-9]+/i', '-', $gv)).'">'.h($gl).'</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Status</label><select name="status" data-testid="filter-status" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500">';
    echo '<option value="">Completed (default)</option>';
    foreach (status_filter_options() as $sv=>$sl) echo '<option value="'.$sv.'"'.(($flt['status']??'')===$sv?' selected':'').'>'.$sl.'</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Prefix</label><select name="prefix" data-testid="filter-prefix" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500">';
    echo '<option value="">All</option><option value="none"'.($flt['prefix']==='none'?' selected':'').'>No prefix</option>';
    foreach ($prefixes as $p) echo '<option value="'.(int)$p['id'].'"'.($flt['prefix']===(string)$p['id']?' selected':'').'>'.h($p['code']).'</option>';
    echo '</select></div>';
    echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Link sent</label><select name="via" data-testid="filter-via" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs bg-white outline-none focus:ring-2 focus:ring-brand-500"><option value="">All</option><option value="portal"'.($flt['via']==='portal'?' selected':'').'>&#9993; Sent from portal</option><option value="outside"'.($flt['via']==='outside'?' selected':'').'>&#8599; Link sent outside</option></select></div>';
    echo '<div class="flex gap-2"><button data-pl-search data-testid="filter-apply-btn" class="flex-1 rounded-lg bg-brand-500 text-white text-xs font-bold px-3 py-2 hover:bg-brand-600">Apply</button><a href="/admin/company/'.$cid.'/customers" class="rounded-lg border border-slate-200 text-slate-500 text-xs font-semibold px-3 py-2 hover:bg-slate-100">Clear</a></div>';
    echo '<div style="grid-column:1/-1">'.date_range_presets_html('customers').'</div>';
    echo '</form>';

    foreach ($rows as &$r) { $r['company_name'] = $company['name']; } unset($r);
    echo '<div id="cust-live" data-live-region data-testid="customers-results">';
    render_txn_table($rows, $prefixes, true, $backRaw);
    echo pager_bar($totalRows, $page, $per, $allowed, '/admin/company/'.$cid.'/customers', $_GET, 'customers-pager');
    echo '</div>';
    echo '</div></main>'; layout_foot();
}

function admin_customer_detail(array $company, string $email): void {
    $cid = (int)$company['id'];
    $stmt = db()->prepare("SELECT o.* FROM orders o WHERE o.company_id=? AND o.customer_email=? AND ".sql_visible_orders('o')." ORDER BY o.created_at DESC");
    $stmt->execute([$cid, $email]);
    $orders = $stmt->fetchAll();
    if (!$orders) { http_response_code(404); echo 'Customer not found'; return; }
    $latest = $orders[0];
    $b = json_decode((string)($latest['billing_json'] ?? ''), true) ?: [];
    $addr = trim(($b['address1'] ?? '').' '.($b['address2'] ?? '').', '.($b['city'] ?? '').' '.($b['state'] ?? '').' '.($b['zip'] ?? '').' '.($b['country'] ?? ''), ' ,');

    layout_head('Customer - '.($latest['customer_name']?:$email)); admin_topbar();
    echo '<main class="max-w-6xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'customers');
    echo '<a href="/admin/company/'.$cid.'/customers" class="text-xs font-semibold text-slate-400 hover:text-slate-600">&larr; All customers</a>';
    echo '<form method="post" action="/admin/company/'.$cid.'/customer/'.rawurlencode($email).'/senddocs" class="mt-3" data-testid="send-all-docs-form">'.csrf_field();
    echo '<button type="submit" data-testid="send-all-docs-btn" class="inline-flex items-center gap-2 rounded-xl bg-slate-800 text-white text-sm font-semibold px-4 py-2.5 hover:bg-slate-700">&#128228; Email all documents</button>';
    $docTo = array_values(array_unique(array_filter(array_merge([filter_var(trim((string)($company['email'] ?? '')), FILTER_VALIDATE_EMAIL) ? trim((string)$company['email']) : ''], admin_notify_recipients()))));
    echo '<span class="block mt-2 text-xs text-slate-400" data-testid="send-all-docs-recipients">Emails every receipt, invoice, dispute shield &amp; IP report for this customer as PDF attachments to '.($docTo ? '<b>'.implode('</b> and <b>', array_map('h', $docTo)).'</b>' : 'no address yet - add the company email').' (company email + SMTP inbox).</span>';
    echo '</form>';

    echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mt-3">';
    // profile
    echo '<div class="lg:col-span-1"><div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5">';
    echo '<div class="flex items-center gap-3 mb-4"><span class="h-12 w-12 rounded-full bg-brand-50 text-brand-600 grid place-items-center font-extrabold text-lg">'.h(strtoupper(substr($latest['customer_name']?:$email,0,1))).'</span><div><h3 class="font-bold text-slate-800">'.h($latest['customer_name']?:'Customer').'</h3><p class="text-xs text-slate-400">'.h($email).'</p></div></div>';
    echo '<dl class="text-sm space-y-2">';
    foreach ([['Phone',$latest['customer_phone']],['Age',$b['age']??''],['Address',$addr]] as $row) {
        echo '<div class="flex justify-between gap-3"><dt class="text-slate-400">'.h($row[0]).'</dt><dd class="text-slate-700 font-medium text-right">'.h($row[1]?:'-').'</dd></div>';
    }
    echo '</dl></div></div>';
    // transactions
    echo '<div class="lg:col-span-2"><div class="bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden"><div class="px-5 py-3 border-b border-slate-100"><h3 class="font-bold text-slate-800 text-sm">Transactions</h3><p class="text-xs text-slate-400">Invoices, receipts & feedback details</p></div>';
    echo '<div class="overflow-x-auto"><table class="w-full text-sm pl-cust-txn"><tbody>';
    foreach ($orders as $o) {
        $sc = ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700','refunded'=>'bg-slate-200 text-slate-600'][$o['status']] ?? 'bg-slate-100 text-slate-500';
        echo '<tr class="border-t border-slate-50"><td class="px-5 py-3"><div class="font-semibold">'.money((float)$o['amount'],$o['currency']).'</div><div class="text-xs text-slate-400">'.h(date('M j, Y H:i',strtotime($o['created_at']))).' &middot; '.strtoupper(h($o['gateway'])).' &middot; '.card_display($o).'</div></td>';
        echo '<td class="px-3">'.status_selector($cid, $o, $_SERVER['REQUEST_URI'] ?? ('/admin/company/'.$cid.'/customer/'.rawurlencode($email))).'</td>';
        // Documents
        $hasFb = trim((string)($o['feedback_text'] ?? '')) !== '' || trim((string)($o['feedback_meta'] ?? '')) !== '';
        echo '<td class="px-3 text-xs whitespace-nowrap">';
        if (!empty($o['invoice_no'])) {
            echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/invoice" target="_blank" class="text-brand-600 font-semibold hover:underline">Invoice</a>';
            echo ' <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/invoice?dl=1" class="text-slate-400 hover:text-brand-600" title="Download invoice">&#8681;</a>';
            echo ' &middot; <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/receipt" target="_blank" class="text-brand-600 font-semibold hover:underline">Receipt</a>';
            echo ' <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/receipt?dl=1" class="text-slate-400 hover:text-brand-600" title="Download receipt">&#8681;</a>';
        } elseif (!$hasFb) { echo '<span class="text-slate-300">No documents</span>'; }
        if ($hasFb) {
            echo (!empty($o['invoice_no']) ? ' &middot; ' : '');
            echo '<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback_letter" target="_blank" class="text-amber-600 font-semibold hover:underline">Feedback (Customer)</a>';
            echo ' <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback_letter?dl=1" class="text-slate-400 hover:text-amber-600" title="Download customer feedback letter">&#8681;</a>';
            echo ' &middot; <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback" target="_blank" class="text-amber-600 font-semibold hover:underline">Feedback (IP)</a>';
            echo ' <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/feedback?dl=1" class="text-slate-400 hover:text-amber-600" title="Download feedback IP report">&#8681;</a>';
            echo ' &middot; <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/dispute" target="_blank" class="text-rose-600 font-semibold hover:underline" title="Chargeback evidence: T&C + signature + IP log">&#128737;&#65039; Dispute Shield</a>';
            echo ' <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/dispute?dl=1" class="text-slate-400 hover:text-rose-600" title="Download dispute evidence PDF">&#8681;</a>';
        }
        if (in_array($o['status'], ['paid','disputed','refunded','partially_refunded'], true)) {
            $rvIcons = ['supplier' => '&#127970; ', 'txninfo' => '&#128203; ', 'fulfillment' => '&#9989; ']; $rvShort = ['supplier' => 'Proof of Supplier', 'txninfo' => 'Transaction Info', 'fulfillment' => 'Proof of Fulfillment'];
            echo '<div class="mt-1 text-xs" data-testid="review-pack-'.h($o['uid']).'"><span class="text-[10px] font-bold uppercase tracking-wide text-sky-700 mr-1" data-testid="review-label-'.h($o['uid']).'">'.h(review_pack_label($o)).'</span>';
            $first = true;
            foreach (review_pack_types($o) as $rt) {
                echo ($first ? '' : ' &middot; ').'<a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/'.$rt.'" target="_blank" data-testid="review-'.$rt.'-'.h($o['uid']).'" class="text-sky-700 font-semibold hover:underline" title="'.h(review_pack_titles()[$rt]).'">'.$rvIcons[$rt].$rvShort[$rt].'</a> <a href="/admin/company/'.$cid.'/doc/'.h($o['uid']).'/'.$rt.'?dl=1" data-testid="review-'.$rt.'-dl-'.h($o['uid']).'" class="text-slate-400 hover:text-sky-700" title="Download">&#8681;</a>';
                $first = false;
            }
            echo '</div>';
        }
        if ((int)($o['docs_emailed'] ?? 0) === 1) {
            $emAt = trim((string)($o['docs_emailed_at'] ?? ''));
            $emTxt = $emAt !== '' ? date('M j, Y H:i', strtotime($emAt)) : '';
            echo '<div class="mt-1 text-[11px] text-emerald-600 font-semibold" data-testid="docs-emailed-at-'.h($o['uid']).'" title="Documents emailed to company/admin">&#9993; Documents emailed'.($emTxt!==''?' &middot; '.h($emTxt):'').'</div>';
        }
        echo '</td>';
        echo '<td class="px-3 text-right"><a href="/admin/company/'.$cid.'/txn/'.h($o['uid']).'" class="text-xs font-semibold text-brand-600">Details</a></td>';
        echo '<td class="px-5 text-right">';
        $rem = round((float)$o['amount'] - (float)($o['refunded_amount'] ?? 0), 2);
        if (in_array($o['status'], ['paid','partially_refunded'], true) && $rem > 0.005) {
            $gwl = ['paypal'=>'PayPal','nmi'=>'NMI','authnet'=>'Authorize.Net'][$o['gateway']] ?? strtoupper((string)$o['gateway']);
            $act = '/admin/company/'.$cid.'/refund/'.h($o['uid']);
            $uidH = h($o['uid']); $remFmt = number_format($rem,2,'.','');
            echo refund_control($act, $uidH, $rem, $remFmt, $gwl, $o['currency']);
            if ((float)($o['refunded_amount'] ?? 0) > 0) echo '<div class="text-[10px] text-amber-600 mt-1" data-testid="refunded-note-'.$uidH.'">Partially refunded '.money((float)$o['refunded_amount'],$o['currency']).' &middot; '.money($rem,$o['currency']).' left</div>';
        } elseif ($o['status']==='refunded') {
            echo '<span class="text-xs font-semibold text-slate-500" data-testid="refunded-label-'.h($o['uid']).'">&#8635; Refunded'.((float)($o['refunded_amount']??0)>0?' '.money((float)$o['refunded_amount'],$o['currency']):'').'</span>';
        }
        echo '</td></tr>';
        // Feedback + captured device/location/IP
        $fb = trim((string)($o['feedback_text'] ?? ''));
        $meta = json_decode((string)($o['feedback_meta'] ?? ''), true) ?: [];
        if ($fb !== '' || $meta) {
            echo '<tr class="border-t border-slate-50 bg-slate-50/60"><td colspan="5" class="px-5 py-3">';
            echo feedback_meta_block($fb, $meta, (string)($o['feedback_signature'] ?? ''), (int)($o['company_id'] ?? 0));
            echo '</td></tr>';
        }
    }
    echo '</tbody></table></div></div>';
    $ls = db()->prepare('SELECT * FROM link_sends WHERE company_id=? AND COALESCE(outside,0)<2 AND (LOWER(customer_email)=LOWER(?) OR link_id IN (SELECT link_id FROM orders WHERE company_id=? AND customer_email=?)) ORDER BY id DESC');
    $ls->execute([$cid, $email, $cid, $email]);
    echo ls_customer_history_html($company, $ls->fetchAll());
    echo '</div></div></main>'; layout_foot();
}

/* Renders a customer feedback snippet + the captured device/location/IP context. */
function feedback_meta_block(string $fb, array $meta, string $sig = '', int $cid = 0): string {
    $o = '<div class="text-xs">';
    if ($fb !== '') {
        $rating = '';
        if (preg_match('/^\[(\d)\/5\]/', $fb, $m)) { $rating = str_repeat('&#9733;', (int)$m[1]).str_repeat('&#9734;', 5-(int)$m[1]); $fb = trim(preg_replace('/^\[\d\/5\]\s*/', '', $fb)); }
        $snippet = mb_strimwidth($fb, 0, 260, '...');
        $o .= '<div class="mb-2"><span class="font-bold text-slate-600">&#128172; Feedback </span><span class="text-amber-500">'.$rating.'</span><p class="text-slate-500 mt-0.5 leading-relaxed">'.h($snippet).'</p></div>';
    }
    if ($sig !== '') {
        $o .= '<div class="mb-2 pb-2 border-b border-dashed border-slate-200"><span class="text-slate-400 text-[11px]">Signed by customer,</span><br><span data-testid="feedback-signature">'.signature_html($sig, company_sig_spec($cid), 32, true).'</span>';
        $ver = trim((string)($meta['terms_version'] ?? ''));
        $tat = trim((string)($meta['terms_accepted_at'] ?? ''));
        if ($ver !== '' || $tat !== '') {
            $o .= '<div class="mt-1 text-[11px] text-slate-400" data-testid="terms-version">&#128737; Authorization signed &middot; '
                .($ver !== '' ? 'Terms version <span class="font-semibold text-slate-500">'.h($ver).'</span>' : '')
                .($tat !== '' ? ' &middot; '.h(date('M j, Y H:i', strtotime($tat))) : '').'</div>';
        }
        $o .= '</div>';
    }
    if ($meta) {
        $g = $meta['geo'] ?? [];
        $loc = trim(implode(', ', array_filter([(string)($g['city'] ?? ''), (string)($g['regionName'] ?? ''), (string)($g['country'] ?? '')])), ', ');
        $chips = [];
        $add = function($label, $val) use (&$chips) { $val = trim((string)$val); if ($val !== '') $chips[] = '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-white border border-slate-200 text-slate-600"><span class="text-slate-400">'.h($label).':</span> '.h($val).'</span>'; };
        $add('IP', $meta['ip'] ?? '');
        $add('Device', $meta['device'] ?? '');
        $add('OS', $meta['os'] ?? '');
        $add('Browser', $meta['browser'] ?? '');
        $add('Location', $loc);
        $add('Timezone', $g['timezone'] ?? '');
        $add('ISP', $g['isp'] ?? '');
        if (!empty($g['proxy'])) $chips[] = '<span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 font-semibold">Proxy/VPN</span>';
        if (!empty($g['hosting'])) $chips[] = '<span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 font-semibold">Datacenter</span>';
        if ($chips) $o .= '<div class="flex flex-wrap gap-1.5">'.implode('', $chips).'</div>';
    }
    return $o.'</div>';
}

/* Timeline for a payment PayPal held and then released. */
function hold_released_block(array $o): string {
    if (!order_hold_released($o)) return '';
    $from = strtotime((string)($o['created_at'] ?? '')) ?: time(); $rel = strtotime((string)$o['hold_released_at']) ?: time();
    $dur = hold_duration_label($from, $rel);
    $h = '<div class="mt-4 rounded-xl border border-teal-200 bg-teal-50/60 px-4 py-3" data-testid="hold-released-block">';
    $h .= '<p class="text-xs font-bold text-teal-800 mb-2">&#128275; Hold released &middot; PayPal held this payment for about '.h($dur).'</p><ol class="space-y-1 text-xs">';
    $h .= '<li class="flex items-start gap-2"><span class="text-slate-400 w-4 shrink-0">1.</span><span class="text-slate-500 whitespace-nowrap">'.h(date('M j, H:i', $from)).'</span><span class="px-1.5 py-0.5 rounded-full font-semibold bg-orange-100 text-orange-800">On hold</span><span class="text-slate-600">Customer paid '.h(money((float)$o['amount'], (string)$o['currency'])).' - PayPal put it under security review, money not yet available</span></li>';
    $h .= '<li class="flex items-start gap-2"><span class="text-slate-400 w-4 shrink-0">2.</span><span class="text-slate-500 whitespace-nowrap">'.h(date('M j, H:i', $rel)).'</span><span class="px-1.5 py-0.5 rounded-full font-semibold bg-emerald-100 text-emerald-700">Released</span><span class="text-slate-600">PayPal released the payment to the PayPal balance'.(!empty($o['net_amount']) ? ' - net '.h(money((float)$o['net_amount'], (string)$o['currency'])).' after fees' : '').(!empty($o['txn_id']) ? ' &middot; txn '.h((string)$o['txn_id']) : '').'</span></li>';
    return $h.'</ol></div>';
}
/* Every attempt of this purchase, oldest first - the rows folded into this one plus the row itself. */
/* "GEEK · user geek" for the admin transaction page. */
function admin_order_prefix_label(array $o): string {
    $pid = (int)($o['prefix_id'] ?? 0);
    if ($pid <= 0) { $cp = db()->prepare('SELECT prefix_id FROM customer_prefixes WHERE company_id=? AND customer_email=?'); $cp->execute([(int)$o['company_id'], (string)$o['customer_email']]); $pid = (int)($cp->fetchColumn() ?: 0); }
    $code = prefix_code_map()[$pid] ?? '';
    if ($code === '') return '';
    $who = prefix_owner_map()[$pid] ?? '';
    return $code.($who !== '' ? ' · user '.$who : '');
}
/* "Last decline:" banner for a failed order - exact reason + who declined it. */
function last_decline_box(array $o, bool $staff = false): string {
    if ((string)($o['status'] ?? '') !== 'failed') return '';
    $d = decline_info($o);
    $amber = $d['source'] === 'account';
    $nt = decline_customer_notice($d, ['name' => (string)(company_by_id((int)$o['company_id'])['name'] ?? '')], $o);
    $card = trim(implode(' &middot; ', array_filter([h($d['card']), in_array($d['card_type'], ['credit', 'debit', 'prepaid'], true) ? h(ucfirst($d['card_type'])) : '', $d['issuer'] !== '' ? 'Bank: <b>'.h($d['issuer']).'</b>' : ''])));
    return '<div class="mt-4 rounded-lg border '.($amber ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-rose-50 border-rose-200 text-rose-800').' text-sm px-3 py-2" data-testid="last-decline-box"><b>Last decline ('.h(decline_badge_label($d['source'])).'):</b> '.h(rtrim($d['reason'], '. ')).($d['code'] !== '' && !str_contains($d['reason'], $d['code']) ? ' <span class="opacity-70">&middot; code '.h($d['code']).'</span>' : '').'. No charge was made.'
        .($card !== '' ? '<div class="mt-1 text-xs" data-testid="last-decline-card">&#128179; '.$card.'</div>' : '<div class="mt-1 text-xs opacity-80" data-testid="last-decline-card">&#128179; Card details not returned by the gateway for this decline.</div>')
        .((in_array($d['kind'], ['processor', 'paypal_risk', 'masked'], true) && ($rsf = decline_risk_signals($o)['flags'])) ? '<div class="mt-1 text-xs font-semibold" data-testid="last-decline-risk">&#9888; '.($d['kind'] === 'masked' ? 'Also check' : 'Most likely why').': '.h($rsf[0]['text']).(count($rsf) > 1 ? ' (+'.(count($rsf) - 1).' more below)' : '').'</div>' : '')
        .'<div class="mt-1 text-xs"><b>Customer was told:</b> '.h(trim($nt['why'].($nt['exact'] !== '' ? ' Reason given by the bank: '.$nt['exact'].'.' : ''))).' <b>Steps:</b> '.h(implode(' ', array_map(fn($i, $t) => ($i + 1).') '.$t, array_keys($nt['steps']), $nt['steps']))).'</div>'
        .(($lp = decline_later_paid($o)) ? '<div class="mt-1 text-xs font-semibold text-emerald-700" data-testid="last-decline-later-paid">&#10003; This customer paid successfully afterwards ('.h(date('M j, Y H:i', strtotime((string)$lp['created_at']))).', '.($staff ? h((string)$lp['uid']) : '<a class="underline" href="/admin/company/'.(int)$o['company_id'].'/txn/'.h((string)$lp['uid']).'">'.h((string)$lp['uid']).'</a>').') - the retry went through once the bank approved it.</div>' : '')
        .'</div>';
}
function retry_attempts_block(array $o): string {
    $att = order_retry_attempts($o);
    if (!$att) return '';
    $ok = retry_row_resolved($o);
    [$n, $f, $p] = order_attempt_counts($o, $att);
    $rows = $att; $rows[] = $o;
    usort($rows, fn($a, $b) => strcmp((string)$a['created_at'], (string)$b['created_at']) ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0)));
    $tone = $ok ? 'border-emerald-200 bg-emerald-50/60' : 'border-slate-200 bg-slate-50';
    $h = '<div class="mt-4 rounded-xl border '.$tone.' px-4 py-3" data-testid="retry-attempts-block">';
    $h .= '<p class="text-xs font-bold '.($ok ? 'text-emerald-800' : 'text-slate-700').' mb-2">&#8635; '.$n.' attempts for this purchase &middot; '.h(attempt_counts_text($f, $p, ' · ')).($ok ? ' &middot; this payment went through' : ' &middot; none completed yet').'</p><ol class="space-y-1 text-xs">';
    $i = 1;
    foreach ($rows as $a) {
        $st = (string)$a['status']; $cur = (string)$a['uid'] === (string)$o['uid'];
        if ($st === 'failed') { $pill = 'bg-rose-100 text-rose-700'; $lab = 'Failed'; }
        elseif ($st === 'pending' && order_is_on_hold($a)) { $pill = 'bg-orange-100 text-orange-800'; $lab = 'On hold'; }
        elseif ($st === 'pending') { $pill = 'bg-amber-100 text-amber-700'; $lab = 'Pending'; }
        elseif ($st === 'disputed') { $pill = 'bg-rose-100 text-rose-700'; $lab = 'Chargeback'; }
        elseif (in_array($st, ['refunded', 'partially_refunded'], true)) { $pill = 'bg-slate-200 text-slate-700'; $lab = 'Refunded'; }
        else { $pill = 'bg-emerald-100 text-emerald-700'; $lab = order_hold_released($a) ? 'Paid · hold released' : 'Paid'; }
        $why = $st === 'failed' ? (decline_short($a) ?: trim((string)($a['error_message'] ?? ''))) : trim((string)($a['error_message'] ?? ''));
        $h .= '<li class="flex items-start gap-2" data-testid="retry-attempt-'.h((string)$a['uid']).'"><span class="text-slate-400 w-4 shrink-0">'.$i++.'.</span><span class="text-slate-500 whitespace-nowrap">'.h(date('M j, H:i', strtotime((string)$a['created_at']))).'</span><span class="px-1.5 py-0.5 rounded-full font-semibold '.$pill.'">'.$lab.'</span><span class="text-slate-600">'.h(money((float)$a['amount'], (string)($a['currency'] ?? $o['currency']))).' via '.h(gateway_display_name((string)$a['gateway'])).($why !== '' && $st !== 'paid' ? ' - '.h(mb_strlen($why) > 140 ? rtrim(mb_substr($why, 0, (int)(mb_strrpos(mb_substr($why, 0, 140), ' ') ?: 140))).'…' : $why) : '').'</span>'.($cur ? '<span class="text-[10px] font-bold uppercase tracking-wide text-slate-400">this row</span>' : '<a href="/admin/company/'.(int)$a['company_id'].'/txn/'.h((string)$a['uid']).'" class="text-[10px] font-semibold text-brand-600 hover:underline">open</a>').'</li>';
    }
    return $h.'</ol></div>';
}
function admin_txn_detail(array $company, string $uid): void {
    $cid = (int)$company['id'];
    $stmt = db()->prepare('SELECT * FROM orders WHERE company_id=? AND uid=?');
    $stmt->execute([$cid, $uid]);
    $o = $stmt->fetch();
    if (!$o) { http_response_code(404); echo 'Transaction not found'; return; }
    $b = json_decode((string)($o['billing_json'] ?? ''), true) ?: [];
    $items = json_decode((string)($o['items_json'] ?? ''), true) ?: [];
    layout_head('Transaction '.$uid); admin_topbar();
    echo '<main class="max-w-4xl mx-auto px-4 py-8">'; render_flashes();
    admin_company_header($company); company_tabs($company, 'customers');
    echo '<a href="/admin/company/'.$cid.'/customers" class="text-xs font-semibold text-slate-400 hover:text-slate-600">&larr; Customers</a>';
    $sc = ['paid'=>'bg-emerald-100 text-emerald-700','failed'=>'bg-rose-100 text-rose-700','pending'=>'bg-amber-100 text-amber-700','refunded'=>'bg-slate-200 text-slate-600'][$o['status']] ?? 'bg-slate-100 text-slate-500';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-3">';
    echo '<div class="flex items-start sm:items-center justify-between gap-3 flex-wrap mb-4"><div class="min-w-0"><p class="text-2xl font-extrabold text-slate-800">'.money((float)$o['amount'],$o['currency']).'</p><p class="text-xs text-slate-400 break-all">'.h($uid).'</p></div><div class="text-left sm:text-right"><div class="text-[11px] text-slate-400 uppercase font-semibold mb-1">Status</div>'.status_selector($cid, $o, $_SERVER['REQUEST_URI'] ?? ('/admin/company/'.$cid.'/txn/'.$uid)).'</div></div>';
    echo '<div class="grid grid-cols-2 gap-4 text-sm">';
    $cardTxt = card_full_label($o);
    if ($cardTxt === 'PayPal account' && ($dcard = decline_info($o)['card']) !== '') $cardTxt = $dcard.' (card via PayPal)';
    foreach ([['Customer',$o['customer_name']],['Email',$o['customer_email']],['Phone',$o['customer_phone']],['Age',$b['age']??''],['Gateway',strtoupper($o['gateway']).(($ga = order_gateway_account_label($o)) !== '' ? ' - '.$ga : '')],['Card',$cardTxt],['Transaction ID',$o['txn_id']],['Date',date('M j, Y H:i',strtotime($o['created_at']))],['Invoice No.',$o['invoice_no']],['Refund Txn',$o['refund_txn']],['Prefix', admin_order_prefix_label($o)]] as $r) {
        echo '<div class="min-w-0'.(in_array($r[0], ['Email', 'Prefix', 'Transaction ID'], true) ? ' col-span-2 sm:col-span-1' : '').'"><dt class="text-slate-400 text-xs uppercase">'.h($r[0]).'</dt><dd class="text-slate-700 font-medium break-words">'.h($r[1]?:'-').'</dd></div>';
    }
    echo '</div>';
    $orderTotal = round((float)$o['amount'], 2);
    $refundedAmt = round((float)($o['refunded_amount'] ?? 0), 2);
    $remaining = round($orderTotal - $refundedAmt, 2);
    echo last_decline_box($o);
    echo retry_attempts_block($o);
    echo payment_gateway_log_html($o);
    echo hold_released_block($o);
    echo fee_breakdown_block($o);
    if ($refundedAmt > 0) {
        echo '<div class="mt-4 rounded-lg bg-slate-50 border border-slate-200 text-slate-600 text-xs px-3 py-2 flex items-center gap-2" data-testid="refunded-summary">&#8635; Refunded '.money($refundedAmt, $o['currency']).' of '.money($orderTotal, $o['currency']).($remaining > 0.005 ? ' &middot; '.money($remaining, $o['currency']).' remaining' : ' &middot; fully refunded').'.</div>';
    }
    if ($items) { echo '<div class="mt-4 border-t border-slate-100 pt-3"><p class="text-xs font-semibold text-slate-400 uppercase mb-2">Invoice Items</p><ul class="text-sm space-y-1">'; foreach ($items as $it) echo '<li class="flex justify-between"><span>'.h($it['name']).'</span><span class="font-medium">'.money((float)$it['amount'],$o['currency']).'</span></li>'; echo '</ul></div>'; }
    if (!empty($o['error_message']) && $o['status'] !== 'failed' && !($o['gateway'] === 'paypal' && $o['status'] === 'pending')) echo '<div class="mt-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-xs px-3 py-2">'.h($o['error_message']).'</div>';
    if ($o['gateway'] === 'paypal' && in_array($o['status'], ['pending','failed'], true)) {
        $isReview = stripos((string)($o['error_message'] ?? ''), 'reviewing') !== false;
        echo '<div class="mt-4 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs px-3 py-2 leading-relaxed" data-testid="paypal-status-note">';
        if ($o['status'] === 'pending' && $isReview) echo '<b>Pending review:</b> PayPal accepted the payment but is still reviewing it. It will switch to Paid automatically once PayPal releases it.';
        elseif ($o['status'] === 'pending') echo '<b>What "Pending" means:</b> the customer opened the PayPal / card window but the payment was <b>not approved or captured</b> - no money has been taken. They can simply pay again with the same link.';
        else echo '<b>Not completed:</b> PayPal or the bank did not approve this attempt - no money was taken.';
        echo ' Click <b>Verify with PayPal</b> to check the live status now.</div>';
    }
    // Feedback + captured device/location/IP
    $fbTxt = trim((string)($o['feedback_text'] ?? ''));
    $fbMeta = json_decode((string)($o['feedback_meta'] ?? ''), true) ?: [];
    if ($fbTxt !== '' || $fbMeta) {
        echo '<div class="mt-4 border-t border-slate-100 pt-3">'.feedback_meta_block($fbTxt, $fbMeta, (string)($o['feedback_signature'] ?? ''), (int)($o['company_id'] ?? 0)).'</div>';
    }
    echo '<div class="mt-5 flex items-center gap-3 flex-wrap">';
    if ($o['gateway'] === 'paypal' && in_array($o['status'], ['pending','failed'], true)) {
        echo '<form method="post" action="/admin/company/'.$cid.'/txn/'.h($uid).'/verify" class="inline">'.csrf_field().'<button type="submit" data-testid="verify-paypal-btn" class="px-4 py-2 rounded-xl bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700">&#8635; Verify with PayPal</button></form>';
    }
    if (!empty($o['invoice_no'])) { echo '<a href="/admin/company/'.$cid.'/doc/'.h($uid).'/invoice" target="_blank" class="text-sm font-semibold text-brand-600">Invoice PDF</a><a href="/admin/company/'.$cid.'/doc/'.h($uid).'/receipt" target="_blank" class="text-sm font-semibold text-brand-600">Receipt PDF</a>'; }
    if (in_array($o['status'], ['paid','disputed','refunded','partially_refunded'], true)) { $rvShort = ['supplier' => 'Proof of Supplier', 'txninfo' => 'Transaction Info', 'fulfillment' => 'Proof of Fulfillment']; foreach (review_pack_types($o) as $rt) echo '<a href="/admin/company/'.$cid.'/doc/'.h($uid).'/'.$rt.'" target="_blank" data-testid="txn-doc-'.$rt.'" class="text-sm font-semibold text-sky-700" title="'.h(review_pack_label($o)).': '.h(strtolower(review_pack_titles()[$rt])).'">'.$rvShort[$rt].'</a>'; }
    if ($fbTxt !== '' || $fbMeta) { echo '<a href="/admin/company/'.$cid.'/doc/'.h($uid).'/feedback_letter" target="_blank" class="text-sm font-semibold text-amber-600">Feedback (Customer)</a><a href="/admin/company/'.$cid.'/doc/'.h($uid).'/feedback" target="_blank" class="text-sm font-semibold text-amber-600">Feedback (IP)</a><a href="/admin/company/'.$cid.'/doc/'.h($uid).'/dispute" target="_blank" class="text-sm font-semibold text-rose-600" title="Chargeback evidence PDF">&#128737;&#65039; Dispute Shield</a>'; }
    if (in_array($o['status'], ['paid','partially_refunded'], true) && $remaining > 0.005) {
        $gwLabel = ['paypal'=>'PayPal','nmi'=>'NMI','authnet'=>'Authorize.Net','card'=>'the card processor'][$o['gateway']] ?? strtoupper((string)$o['gateway']);
        $act = '/admin/company/'.$cid.'/refund/'.h($uid);
        $remFmt = number_format($remaining,2,'.',''); $curH = h($o['currency']); $gwlH = h($gwLabel); $remMoney = money($remaining,$o['currency']);
        $onsub = "var p=this.mode.value==='partial';var a=this.amount.value;".
                 "if(p){if(!(parseFloat(a)>0)){alert('Enter an amount to refund');this.amount.focus();return false;}".
                 "return confirm('Partial refund of \$'+a+' ".$curH." on ".$gwlH."? Sent live, cannot be undone.');}".
                 "return confirm('Full refund of ".$remMoney." on ".$gwlH."? Sent live, cannot be undone.');";
        $onchg = "var p=this.value==='partial';var f=this.closest('form');".
                 "f.querySelector('.pl-amt').classList.toggle('hidden',!p);".
                 "f.querySelector('.pl-full').value=p?'0':'1';f.querySelector('.pl-btn').textContent=p?'Refund':'Full refund';if(p){f.amount.focus();}";
        echo '<div class="w-full sm:w-auto sm:ml-auto flex items-end gap-2 flex-wrap">';
        echo '<form method="post" action="'.$act.'" onsubmit="'.h($onsub).'" class="flex items-end gap-2 flex-wrap w-full sm:w-auto" data-testid="refund-form">'.csrf_field();
        echo '<input type="hidden" name="full" value="1" class="pl-full">';
        echo '<div class="pl-amt hidden"><label class="block text-[10px] uppercase text-slate-400 font-semibold mb-0.5">Amount</label><div class="flex items-center rounded-xl border border-slate-200 overflow-hidden focus-within:ring-2 focus-within:ring-rose-300"><span class="pl-2.5 text-slate-400 text-sm">$</span><input type="number" step="0.01" min="0.01" max="'.$remFmt.'" name="amount" placeholder="'.$remFmt.'" data-testid="refund-amount-input" class="w-24 px-2 py-2 text-sm outline-none"></div></div>';
        echo '<div><label class="block text-[10px] uppercase text-slate-400 font-semibold mb-0.5">Refund type</label><select name="mode" onchange="'.h($onchg).'" data-testid="refund-mode" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 outline-none cursor-pointer focus:ring-2 focus:ring-rose-300"><option value="full">Full refund</option><option value="partial">Partial refund</option></select></div>';
        echo '<button type="submit" data-testid="refund-submit-btn" class="pl-btn px-5 py-2 rounded-xl bg-rose-500 text-white text-sm font-semibold hover:bg-rose-600">Full refund</button>';
        echo '</form></div>';
    }
    echo '</div>';
    if (in_array($o['status'], ['paid','partially_refunded'], true) && $remaining > 0.005) echo '<p class="text-[11px] text-slate-400 mt-2 text-right" data-testid="refund-hint"><b>Full refund</b> returns the whole remaining '.money($remaining,$o['currency']).'. <b>Refund partial</b> returns just the amount you type (status becomes "Partially refunded"). Processed live on '.h(['paypal'=>'PayPal','nmi'=>'NMI','authnet'=>'Authorize.Net'][$o['gateway']] ?? 'the payment gateway').'.</p>';
    echo '</div></main>'; layout_foot();
}

function admin_txn_verify(array $company, string $uid): void {
    csrf_check(); $cid = (int)$company['id'];
    $stmt = db()->prepare('SELECT * FROM orders WHERE company_id=? AND uid=?');
    $stmt->execute([$cid, $uid]);
    $o = $stmt->fetch();
    $back = '/admin/company/'.$cid.'/txn/'.$uid;
    if (!$o) { flash_set('error', 'Transaction not found.'); redirect('/admin/company/'.$cid.'/customers'); }
    if ($o['gateway'] !== 'paypal') { flash_set('error', 'Only PayPal transactions can be verified with PayPal.'); redirect($back); }
    $r = paypal_reconcile_order($company, $o, false);
    $msg = [
        'paid'     => 'PayPal confirms this payment WAS captured. The record is now Paid and its documents were generated.',
        'declined' => 'PayPal shows this attempt was declined / not approved. No money was taken.',
        'review'   => 'PayPal is still reviewing this payment. It will switch to Paid automatically once released.',
        'open'     => 'PayPal shows the customer never completed this checkout. No money was taken - they can pay again with the same link.',
        'unknown'  => 'Could not verify with PayPal right now. Please try again in a moment.',
    ][$r];
    flash_set($r === 'paid' ? 'success' : ($r === 'unknown' ? 'error' : 'info'), $msg);
    redirect($back);
}

function admin_refund(array $company, string $uid): void {
    csrf_check(); $cid = (int)$company['id'];
    $stmt = db()->prepare('SELECT * FROM orders WHERE company_id=? AND uid=?');
    $stmt->execute([$cid, $uid]);
    $o = $stmt->fetch();
    $back = '/admin/company/'.$cid.'/txn/'.$uid;
    if (!$o) { flash_set('error','Transaction not found.'); redirect('/admin/company/'.$cid.'/customers'); }
    if (!in_array($o['status'], ['paid','partially_refunded'], true)) { flash_set('error','Only paid transactions can be refunded.'); redirect($back); }

    $orderTotal = round((float)$o['amount'], 2);
    $already = round((float)($o['refunded_amount'] ?? 0), 2);
    $remaining = round($orderTotal - $already, 2);
    if ($remaining <= 0.005) { flash_set('error','This transaction is already fully refunded.'); redirect($back); }

    // "Full refund" (full=1) refunds the whole remaining balance; otherwise use the
    // manually entered partial amount.
    if (!empty($_POST['full'])) {
        $amt = $remaining;
    } else {
        $raw = trim((string)($_POST['amount'] ?? ''));
        $amt = $raw === '' ? $remaining : round((float)$raw, currency_decimals((string)$o['currency']));
    }
    if ($amt <= 0) { flash_set('error','Enter a refund amount greater than zero.'); redirect($back); }
    if ($amt > $remaining + 0.005) { flash_set('error','Refund amount cannot exceed the remaining '.money($remaining, $o['currency']).'.'); redirect($back); }

    try { $res = gateway_refund($cid, $o, $amt); }
    catch (Throwable $e) { flash_set('error','Refund error: '.$e->getMessage()); redirect($back); }
    if (!empty($res['ok'])) {
        $rr = order_record_refund($o, $amt, (string)($res['transaction_id'] ?? ''));
        $newRefunded = $rr['total']; $isFull = $rr['full'];
        flash_set('success', ($isFull ? 'Full refund' : 'Partial refund of '.money($amt, $o['currency'])).' processed on '.strtoupper((string)$o['gateway']).': '.$res['message']
            . ($isFull ? '' : ' - status is now Partially refunded, '.money(round($orderTotal - $newRefunded, 2), $o['currency']).' still remaining.'));
    } else {
        flash_set('error','Refund failed on '.strtoupper((string)$o['gateway']).': '.($res['message'] ?? 'unknown'));
    }
    redirect($back);
}


/* ================= Staff users (super-admin management) ================= */
function staff_assigned_company_ids(int $sid): array { return staff_company_ids($sid); }

/* Admin view of ONE staff user: their sales across all companies (everything tagged with
 * their prefix), KPIs, revenue by company / month, personal links and the full transaction
 * list. ?view=staff renders the table exactly as the user sees it (masked, read-only). */
function admin_user_overview(int $sid): void {
    $us = db()->prepare('SELECT * FROM staff_users WHERE id=?'); $us->execute([$sid]);
    $user = $us->fetch();
    if (!$user) { flash_set('error', 'Staff user not found.'); redirect('/admin/users'); }
    $prefIds = staff_prefix_ids($sid);
    $cids = staff_company_ids($sid);
    $pmap = prefix_code_map();
    $codes = []; foreach ($prefIds as $p) if (isset($pmap[$p])) $codes[] = $pmap[$p];
    $cmap = []; foreach (db()->query('SELECT id, name, slug FROM companies')->fetchAll() as $c) $cmap[(int)$c['id']] = $c;
    $staffView = (($_GET['view'] ?? '') === 'staff');
    $status = (string)($_GET['status'] ?? 'all');
    if (!in_array($status, ['all','paid','failed','pending','disputed','refunded'], true)) $status = 'all';
    [$per, $page, $allowed] = pager_params(10);

    $scope = ($prefIds ? 'CAST(COALESCE(o.prefix_id, cp.prefix_id) AS INTEGER) IN ('.implode(',', array_map('intval', $prefIds)).')' : '0 = 1').' AND '.sql_visible_orders('o');
    $from = ' FROM orders o JOIN companies c ON c.id=o.company_id LEFT JOIN customer_prefixes cp ON cp.company_id=o.company_id AND cp.customer_email=o.customer_email WHERE '.$scope;
    $mNow = gmdate('Y-m');
    $k = db()->query("SELECT COUNT(*) total,
            ".sql_net('o')." rev,
            ".sql_sale_sum('o')." sales,
            ".sql_cb_sum('o')." cb_deducted,
            ".sql_refund_sum('o')." rf_deducted,
            ".sql_net('o', $mNow)." month_rev,
            ".sql_cb_sum('o', $mNow)." month_cb,
            ".sql_refund_sum('o', $mNow)." month_rf,
            SUM(CASE WHEN ".sql_sale('o')." THEN 1 ELSE 0 END) sales_n,
            SUM(CASE WHEN o.status='paid' THEN 1 ELSE 0 END) paid,
            SUM(CASE WHEN o.status='paid' AND substr(o.created_at,1,7)='$mNow' THEN 1 ELSE 0 END) month_paid,
            SUM(CASE WHEN o.status='failed' THEN 1 ELSE 0 END) failed,
            SUM(CASE WHEN o.status='pending' THEN 1 ELSE 0 END) pending,
            SUM(CASE WHEN o.status='disputed' THEN 1 ELSE 0 END) disputed,
            COALESCE(SUM(CASE WHEN o.status='disputed' THEN ".sql_amt('o')." ELSE 0 END),0) disputed_amt,
            MAX(CASE WHEN ".sql_sale('o')." THEN o.created_at END) last_sale".$from)->fetch() ?: [];
    $paidN = (int)($k['paid'] ?? 0); $failedN = (int)($k['failed'] ?? 0); $pendingN = (int)($k['pending'] ?? 0); $dispN = (int)($k['disputed'] ?? 0); $salesN = (int)($k['sales_n'] ?? 0);
    $decided = $salesN + $failedN;
    $approval = $decided > 0 ? (int)round($salesN / $decided * 100) : 0;
    $byCo = db()->query("SELECT o.company_id, c.name, ".sql_net('o')." amt, SUM(CASE WHEN o.status='paid' THEN 1 ELSE 0 END) n".$from." GROUP BY o.company_id, c.name ORDER BY amt DESC")->fetchAll();
    $byMonth = [];
    foreach (db()->query("SELECT substr(o.created_at,1,7) ym, COALESCE(SUM(".sql_amt('o')."),0) amt, COUNT(*) n".$from." AND ".sql_sale('o')." GROUP BY ym")->fetchAll() as $r) { $byMonth[$r['ym']] = ['amt' => (float)$r['amt'], 'n' => (int)$r['n']]; }
    foreach (db()->query("SELECT ".sql_cb_month('o')." ym, COALESCE(SUM(".sql_cb_amt('o')."),0) amt".$from." AND ".sql_cb('o')." GROUP BY ym")->fetchAll() as $r) { $byMonth[$r['ym']] = ['amt' => ($byMonth[$r['ym']]['amt'] ?? 0.0) - (float)$r['amt'], 'n' => $byMonth[$r['ym']]['n'] ?? 0]; }
    foreach (db()->query("SELECT ".sql_refund_month('o')." ym, COALESCE(SUM(".sql_refund_amt('o')."),0) amt".$from." AND ".sql_refund('o')." GROUP BY ym")->fetchAll() as $r) { $byMonth[$r['ym']] = ['amt' => ($byMonth[$r['ym']]['amt'] ?? 0.0) - (float)$r['amt'], 'n' => $byMonth[$r['ym']]['n'] ?? 0]; }
    $months = []; for ($i = 5; $i >= 0; $i--) { $ym = gmdate('Y-m', strtotime("first day of -$i month")); $months[$ym] = $byMonth[$ym] ?? ['amt' => 0.0, 'n' => 0]; }

    $where = $status !== 'all' ? ' AND o.status = '.db()->quote($status) : '';
    $total = (int)db()->query('SELECT COUNT(*)'.$from.$where)->fetchColumn();
    $off = ($page - 1) * $per;
    $rows = db()->query('SELECT o.*, c.name AS company_name, COALESCE(o.prefix_id, cp.prefix_id) AS prefix_id'.$from.$where.' ORDER BY o.created_at DESC LIMIT '.$per.' OFFSET '.$off)->fetchAll();
    $pl = db()->prepare("SELECT l.*, c.name company_name, c.slug FROM payment_links l JOIN companies c ON c.id=l.company_id WHERE l.staff_id=? AND COALESCE(l.expired_at,'')='' ORDER BY c.name, l.created_at");
    $pl->execute([$sid]); $links = $pl->fetchAll();

    $self = '/admin/users/'.$sid;
    $qs = fn(array $ov) => $self.'?'.http_build_query(array_filter(array_merge(['view' => $staffView ? 'staff' : '', 'status' => $status, 'per' => $per], $ov), fn($v) => $v !== '' && $v !== null));

    layout_head('Staff user - '.$user['username']); admin_topbar();
    echo '<main class="max-w-7xl mx-auto px-4 py-8" data-testid="user-overview">'; render_flashes();
    echo '<a href="/admin/users" class="text-sm text-slate-400 hover:text-slate-600">&larr; Users</a>';
    // Header
    echo '<div class="mt-3 bg-white rounded-2xl border border-slate-100 shadow-sm p-5 flex flex-wrap items-start justify-between gap-4">';
    echo '<div class="min-w-0"><div class="flex items-center gap-2 flex-wrap"><h1 class="text-2xl font-extrabold text-slate-800" data-testid="user-overview-name">'.h($user['username']).'</h1>';
    echo ((int)$user['enabled'] === 1) ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold">ENABLED</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-500 font-bold">DISABLED</span>';
    foreach ($codes as $code) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-brand-50 text-brand-700 font-bold" data-testid="user-overview-prefix">PREFIX '.h($code).'</span>';
    echo '</div><p class="text-sm text-slate-500">'.h($user['name'] ?: '-').' &middot; every sale through their links is tagged '.($codes ? '<b class="text-brand-600">'.h(implode(', ', $codes)).'</b>' : 'to them').'</p>';
    echo '<div class="mt-2 flex flex-wrap gap-1.5" data-testid="user-overview-companies">';
    if (!$cids) echo '<span class="text-xs text-slate-400">No company assigned</span>';
    foreach ($cids as $c) if (isset($cmap[$c])) echo '<a href="/admin/company/'.$c.'" class="text-xs font-semibold bg-slate-50 border border-slate-200 rounded-lg px-2 py-1 text-slate-600 hover:border-brand-300">'.h($cmap[$c]['name']).'</a>';
    echo '</div></div>';
    echo '<div class="flex items-center gap-2 flex-wrap">';
    echo '<a href="'.h($qs(['view' => $staffView ? '' : 'staff', 'page' => 1])).'" data-testid="user-overview-toggle-view" class="text-xs font-bold px-3 py-2 rounded-xl '.($staffView ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200').'">'.($staffView ? '&#128065; Staff view ON - back to admin view' : '&#128065; See it as '.h($user['username']).' sees it').'</a>';
    echo '<a href="/admin/users#user-row-'.$sid.'" class="text-xs font-bold px-3 py-2 rounded-xl bg-brand-500 text-white hover:bg-brand-600">Edit access &amp; links</a>';
    echo '</div></div>';
    if ($staffView) echo '<div class="mt-3 rounded-xl bg-slate-800 text-white text-xs px-4 py-2.5" data-testid="user-overview-staffview-note">&#128065; <b>Staff view</b> - this is exactly what '.h($user['username']).' sees after logging in: only their own sales, phone numbers masked, no invoice / receipt / IP report / Dispute Shield, nothing editable.</div>';

    // KPIs
    $kpi = function(string $label, string $value, string $sub, string $color, string $tid): string {
        return '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-4 relative overflow-hidden" data-testid="'.$tid.'"><div class="absolute inset-x-0 top-0 h-1" style="background:'.$color.'"></div><div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">'.$label.'</div><div class="text-xl font-extrabold text-slate-800 mt-1 dash-num">'.$value.'</div><div class="text-[11px] text-slate-400 mt-0.5">'.$sub.'</div></div>';
    };
    echo '<div class="mt-4 grid grid-cols-2 lg:grid-cols-5 gap-3" data-testid="user-overview-kpis">';
    $mRev = (float)($k['month_rev'] ?? 0); $mCb = (float)($k['month_cb'] ?? 0); $mRf = (float)($k['month_rf'] ?? 0); $cbDed = (float)($k['cb_deducted'] ?? 0); $rfDed = (float)($k['rf_deducted'] ?? 0);
    echo $kpi('Revenue this month', money($mRev), (int)($k['month_paid'] ?? 0).' paid in '.date('M').deduction_note($mCb, $mRf), $mRev < 0 ? '#ef4444' : '#10b981', 'uk-month');
    echo $kpi('All-time revenue', money((float)($k['rev'] ?? 0)), (($k['last_sale'] ?? '') ? 'Last sale '.h(date('M j, Y', strtotime((string)$k['last_sale']))) : 'No sale yet').(($cbDed > 0 || $rfDed > 0) ? ' &middot; net of'.deduction_note($cbDed, $rfDed, ' ', false) : ''), '#4f46e5', 'uk-all');
    echo $kpi('Paid transactions', number_format($paidN), 'Avg. '.money($salesN > 0 ? (float)($k['sales'] ?? 0) / $salesN : 0.0), '#0ea5e9', 'uk-paid');
    echo $kpi('Approval rate', $approval.'%', $failedN.' failed &middot; '.$pendingN.' pending', $approval >= 60 ? '#f59e0b' : '#ef4444', 'uk-approval');
    echo $kpi('Chargebacks', number_format($dispN), $dispN > 0 ? h(money((float)($k['disputed_amt'] ?? 0))) : 'All clear', '#ef4444', 'uk-cb');
    echo '</div>';

    // Breakdown: by company + last 6 months (CSS bars, no JS)
    $maxCo = 0.0; foreach ($byCo as $r) $maxCo = max($maxCo, (float)$r['amt']);
    $maxM = 0.0; foreach ($months as $m) $maxM = max($maxM, abs($m['amt']));
    echo '<div class="mt-4 grid grid-cols-1 lg:grid-cols-2 gap-4">';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5" data-testid="user-overview-bycompany"><h4 class="font-bold text-slate-800">Revenue by company</h4><p class="text-xs text-slate-400 mb-3">Which of their companies is selling</p>';
    if (!$byCo) echo '<p class="text-sm text-slate-400">No sales tagged to this user yet.</p>';
    foreach ($byCo as $r) {
        $w = $maxCo > 0 ? max(2, (int)round((float)$r['amt'] / $maxCo * 100)) : 2;
        echo '<div class="mb-2.5"><div class="flex items-center justify-between text-xs mb-1"><a href="/admin/company/'.(int)$r['company_id'].'/transactions" class="font-semibold text-slate-700 hover:text-brand-600 break-words">'.h($r['name']).'</a><span class="text-slate-500 whitespace-nowrap ml-2"><b class="text-slate-800">'.h(money((float)$r['amt'])).'</b> &middot; '.(int)$r['n'].' paid</span></div><div class="h-2 rounded-full bg-slate-100 overflow-hidden"><div class="h-full rounded-full bg-brand-500" style="width:'.$w.'%"></div></div></div>';
    }
    echo '</div>';
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5" data-testid="user-overview-bymonth"><h4 class="font-bold text-slate-800">Monthly revenue</h4><p class="text-xs text-slate-400 mb-3">Last 6 months</p><div class="flex items-end gap-2 h-36">';
    foreach ($months as $ym => $m) {
        $hpx = $maxM > 0 ? max(4, (int)round(abs($m['amt']) / $maxM * 110)) : 4;
        echo '<div class="flex-1 flex flex-col items-center justify-end h-full min-w-0" title="'.h($ym).': '.h(money($m['amt'])).' ('.$m['n'].' sales)"><span class="text-[10px] '.($m['amt'] < 0 ? 'text-rose-600 font-semibold' : 'text-slate-500').' mb-1 whitespace-nowrap">'.(abs($m['amt']) > 0.004 ? h(money($m['amt'])) : '').'</span><div class="w-full max-w-[42px] rounded-t-lg '.($m['amt'] > 0 ? 'bg-emerald-500' : ($m['amt'] < 0 ? 'bg-rose-500' : 'bg-slate-200')).'" style="height:'.$hpx.'px"></div><span class="text-[10px] text-slate-400 mt-1">'.h(date('M', strtotime($ym.'-01'))).'</span></div>';
    }
    echo '</div></div></div>';

    // Personal links
    echo '<div class="mt-4 bg-white rounded-2xl border border-slate-100 shadow-sm p-5" data-testid="user-overview-links"><div class="flex items-center justify-between gap-2 flex-wrap mb-2"><h4 class="font-bold text-slate-800">Personal payment links <span class="text-slate-400 font-normal text-sm">('.count($links).')</span></h4><a href="/admin/users#user-row-'.$sid.'" class="text-xs font-semibold text-brand-600 hover:underline">Generate more &rarr;</a></div>';
    if (!$links) echo '<p class="text-sm text-slate-400">No personal links yet.</p>';
    foreach ($links as $l) {
        $lurl = base_url().'/'.$l['slug'].'/'.$l['token']; $lid = (int)$l['id'];
        echo '<div class="flex items-center gap-2 flex-wrap py-1.5 border-t border-slate-100 first:border-t-0" data-testid="user-overview-link-'.$lid.'">';
        echo '<span class="text-xs font-semibold text-slate-700 break-words max-w-[200px]" title="'.h($l['title']).'">'.h($l['company_name']).'</span>';
        echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-sky-100 text-sky-700 font-bold whitespace-nowrap">'.h(link_gateway_label($l)).'</span>';
        echo $l['active'] ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold">ACTIVE</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-500 font-bold">OFF</span>';
        if ((int)($l['open_amount'] ?? 0) === 1) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 font-bold">OPEN</span>'; else echo '<span class="text-[10px] font-bold text-slate-500">'.h(money((float)$l['amount'], $l['currency'])).'</span>';
        if ((int)($l['passcode_on'] ?? 0) === 1 && trim((string)($l['passcode'] ?? '')) !== '') echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold">&#128274; '.h((string)$l['passcode']).'</span>';
        echo '<textarea readonly rows="1" data-autosize onclick="this.select()" class="text-[11px] text-slate-600 bg-slate-50 rounded-lg border border-slate-200 px-2 py-1 flex-1 min-w-[160px] font-mono resize-none overflow-hidden break-all leading-snug align-middle">'.h($lurl).'</textarea>';
        echo '<button type="button" onclick="navigator.clipboard.writeText(\''.h($lurl).'\');this.textContent=\'Copied!\'" data-testid="user-link-copy-'.(int)$l['id'].'" class="text-[11px] font-semibold text-brand-600 whitespace-nowrap">Copy</button>';
        echo admin_link_passcode_edit(['id' => (int)$l['company_id']], $l, $self);
        echo '<a href="/admin/company/'.(int)$l['company_id'].'/links" class="text-[11px] font-semibold text-slate-500 hover:text-brand-600 whitespace-nowrap">Manage &rarr;</a></div>';
    }
    echo '</div>';
    echo '<script>document.addEventListener("click",function(e){document.querySelectorAll("details[data-testid^=link-passcode-details-][open]").forEach(function(d){if(!d.contains(e.target))d.removeAttribute("open");});});</script>';

    // Transactions
    echo '<div class="mt-4 bg-white rounded-2xl border border-slate-100 shadow-sm overflow-hidden" data-testid="user-overview-txns">';
    echo '<div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-bold text-slate-800">Transactions through '.h($user['username']).'\'s links</h3><p class="text-xs text-slate-400">'.$total.' transaction(s)'.($status !== 'all' ? ' &middot; '.h($status) : '').' across all companies &middot; tagged '.($codes ? h(implode(', ', $codes)) : '-').'</p></div>';
    echo '<div class="flex items-center gap-1 flex-wrap" data-testid="user-overview-status-filter">';
    foreach (['all' => 'All', 'paid' => 'Paid', 'failed' => 'Failed', 'pending' => 'Pending', 'disputed' => 'Chargebacks', 'refunded' => 'Refunded'] as $sv => $sl) {
        echo '<a href="'.h($qs(['status' => $sv, 'page' => 1])).'" data-testid="uo-status-'.$sv.'" class="text-xs font-semibold px-3 py-1.5 rounded-lg '.($status === $sv ? 'bg-brand-500 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200').'">'.$sl.'</a>';
    }
    echo '</div></div>';
    render_txn_table($rows, all_prefixes(), true, $qs(['page' => $page]), $staffView, false);
    echo pager_bar($total, $page, $per, $allowed, $self, ['view' => $staffView ? 'staff' : '', 'status' => $status], 'user-overview-pager');
    echo '</div></main>'; layout_foot();
}

/* Payment methods a personal link can use for this company - one chip per CONFIGURED
 * gateway (same rule as the company's Payment Links page: a link uses exactly one). */
function company_link_methods(int $cid): array {
    $out = configured_card_gateway_accounts($cid);
    if (paypal_configured($cid)) { $out['paypal'] = 'PayPal - Pay with Card'; $out['paypal_express'] = 'PayPal - Pay with PayPal'; }
    return $out;
}

function link_method_label(string $pm): string {
    return ['authnet'=>'Authorize.Net','nmi'=>'NMI','stripe'=>'Stripe','quickbooks'=>'QuickBooks','custom'=>'Custom gateway',
            'paypal'=>'PayPal - Card','paypal_express'=>'PayPal','all'=>'Any gateway'][$pm] ?? strtoupper($pm);
}

/* Company chips for the user forms: tick a company, then tick which gateway(s) the
 * personal link(s) should use. $existing = [cid => [pay_method,...]] links already owned. */
function staff_company_gateway_picker(string $tid, array $companies, array $checkedCids, array $existing = []): string {
    $o = '<div class="space-y-2" data-testid="'.$tid.'">';
    foreach ($companies as $c) {
        $cid = (int)$c['id']; $on = in_array($cid, $checkedCids, true);
        $methods = company_link_methods($cid);
        $have = $existing[$cid] ?? [];
        $o .= '<div class="rounded-xl border '.($on ? 'border-brand-300 bg-brand-50/30' : 'border-slate-200 bg-slate-50').' px-3 py-2" data-testid="'.$tid.'-co-'.$cid.'">';
        $o .= '<label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700 cursor-pointer"><input type="checkbox" name="company_ids[]" value="'.$cid.'"'.($on ? ' checked' : '').' class="rounded" data-testid="'.$tid.'-company-'.$cid.'" onchange="var g=this.closest(\'div\').querySelector(\'.gw-opts\');if(g)g.classList.toggle(\'hidden\',!this.checked);this.closest(\'div\').classList.toggle(\'border-brand-300\',this.checked);">'.h($c['name']).'</label>';
        $o .= '<div class="gw-opts mt-1.5 flex flex-wrap items-center gap-1.5 '.($on ? '' : 'hidden').'">';
        $o .= '<span class="text-[10px] uppercase tracking-wide text-slate-400 font-semibold mr-1">Personal link via</span>';
        if (!$methods) {
            $o .= '<span class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2 py-0.5" data-testid="'.$tid.'-nogw-'.$cid.'">&#9888; No gateway configured for this company yet - <a href="/admin/company/'.$cid.'/gateway" class="underline font-semibold">set one up</a>, then generate the link.</span>';
        } else {
            $i = 0;
            foreach ($methods as $k => $label) {
                $exists = in_array($k, $have, true);
                $pre = $exists || (!$have && $i === 0);
                $o .= '<label class="inline-flex items-center gap-1 text-xs bg-white border '.($exists ? 'border-emerald-300' : 'border-slate-200').' rounded-lg px-2 py-1 cursor-pointer"><input type="checkbox" name="link_methods['.$cid.'][]" value="'.h($k).'"'.($pre ? ' checked' : '').' class="rounded" data-testid="'.$tid.'-gw-'.$cid.'-'.h(str_replace(':', '-', $k)).'">'.h($label).($exists ? ' <span class="text-[9px] font-bold text-emerald-600">LINK EXISTS</span>' : '').'</label>';
                $i++;
            }
            // Access code for the NEW link(s) generated for this company (existing links: use the 🔒 Code button on the link row)
            $o .= '<span class="basis-full"></span>';
            $o .= '<label class="inline-flex items-center gap-1.5 text-xs text-slate-600 cursor-pointer"><input type="checkbox" name="link_code_on['.$cid.']" value="1" class="rounded" data-testid="'.$tid.'-code-on-'.$cid.'" onchange="var i=this.closest(\'label\').nextElementSibling;i.classList.toggle(\'hidden\',!this.checked);if(this.checked)i.focus();">&#128274; Require an access code to open the new link'.($have ? 's' : '').'</label>';
            $o .= '<input name="link_code['.$cid.']" value="36222" maxlength="64" placeholder="e.g. 36222" data-testid="'.$tid.'-code-'.$cid.'" class="hidden w-28 rounded-lg border border-amber-200 bg-amber-50 px-2 py-1 text-xs font-mono tracking-widest outline-none focus:ring-2 focus:ring-brand-500">';
        }
        $o .= '</div></div>';
    }
    return $o.'</div>';
}


function admin_users_page(): void {
    $users = db()->query('SELECT * FROM staff_users ORDER BY created_at DESC')->fetchAll();
    $companies = db()->query('SELECT id,name FROM companies WHERE enabled=1 ORDER BY name')->fetchAll();
    $allCompanies = db()->query('SELECT id,name FROM companies ORDER BY name')->fetchAll();
    $prefixes = all_prefixes();
    $cmap = []; foreach ($allCompanies as $c) $cmap[(int)$c['id']] = $c['name'];
    $pmap = []; foreach ($prefixes as $p) $pmap[(int)$p['id']] = $p['code'];

    layout_head('Staff Users'); admin_topbar();
    echo '<main class="max-w-4xl mx-auto px-4 py-8">'; render_flashes();
    echo '<a href="/admin" class="text-xs font-semibold text-slate-400 hover:text-slate-600">&larr; All Companies</a>';

    // Create form
    echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 mt-3" data-testid="create-user-card">';
    echo '<h3 class="font-bold text-slate-800 text-lg mb-1">Create Staff User</h3>';
    echo '<p class="text-sm text-slate-500 mb-5">A staff user signs in and only sees the companies you assign. For each company you can generate their <b>personal payment link</b>: every payment made through it is tagged to their prefix automatically, and they only see sales with their own prefix: Recent Transactions (approved, declined with the exact reason, pending) and Portal Customers. They can create General / Specific links, email links to customers and delete their own links. Phone numbers show only the last 4 digits, and they get no invoices, receipts, IP reports or Dispute Shield. Editing or turning links off stays here in the admin panel.</p>';
    echo '<form method="post" action="/admin/users/create" class="space-y-4" data-testid="create-user-form">'.csrf_field();
    echo '<div class="grid grid-cols-1 sm:grid-cols-3 gap-3">';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">USERNAME</label><input name="username" required maxlength="64" placeholder="e.g. agent_kate" data-testid="new-user-username" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">FULL NAME</label><input name="name" maxlength="120" placeholder="e.g. Kate Ross" data-testid="new-user-name" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">PASSWORD</label><input type="password" name="password" required minlength="6" autocomplete="new-password" placeholder="Min 6 characters" data-testid="new-user-password" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
    echo '</div>';
    // companies + per-company gateway for the personal link(s)
    echo '<div><label class="block text-xs font-semibold text-slate-500 mb-1">ASSIGN COMPANIES <span class="text-slate-400 normal-case font-normal">- tick a company, then pick which gateway(s) their personal link should use</span></label>';
    if (!$companies) echo '<p class="text-xs text-slate-400">No active companies yet.</p>';
    else echo staff_company_gateway_picker('new-user', $companies, []);
    echo '</div>';
    // prefix: automatic & unique per user
    $freePx = db()->query('SELECT code FROM prefixes WHERE company_id=0 AND COALESCE(deleted,0)=0 AND id NOT IN (SELECT prefix_id FROM staff_prefixes) ORDER BY code')->fetchAll(PDO::FETCH_COLUMN);
    echo '<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-start"><div><label class="block text-xs font-semibold text-slate-500 mb-1">PREFIX <span class="font-normal text-slate-400">(optional)</span></label><input name="prefix" maxlength="10" list="free-prefixes" placeholder="e.g. DA01" data-testid="new-user-prefix" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm uppercase font-bold tracking-wide focus:ring-2 focus:ring-brand-500 outline-none"><datalist id="free-prefixes">'.implode('', array_map(fn($c) => '<option value="'.h($c).'">', $freePx)).'</datalist></div>';
    echo '<div class="sm:col-span-2 rounded-xl bg-slate-50 border border-slate-200 px-3 py-2.5 text-xs text-slate-600" data-testid="new-user-prefix-note"><b class="text-slate-700">Prefix:</b> type the code this user works under (letters and numbers), or leave it empty to make one from the username (e.g. <span class="font-bold text-brand-700">AGENT_KATE &rarr; AGENTKATE</span>). It belongs to this user only, every sale through their links is tagged with it, and it shows on each payment here in the admin panel.</div></div>';
    echo '<label class="flex items-start gap-2 cursor-pointer rounded-xl bg-brand-50/60 border border-brand-100 px-3 py-2.5" data-testid="new-user-genlinks-label"><input type="checkbox" name="gen_links" value="1" checked class="mt-0.5 rounded" data-testid="new-user-genlinks"><span><span class="block text-sm font-semibold text-slate-700">Create the personal payment link(s) for each assigned company</span><span class="block text-xs text-slate-400">One open-amount link per ticked gateway, owned by this user and tagged to their prefix. Access codes, on/off and deletion are managed on each company\'s Payment Links page.</span></span></label>';
    echo staff_ip_create_fields();
    echo '<button data-testid="create-user-btn" class="rounded-xl bg-brand-500 text-white font-semibold px-6 py-2.5 hover:bg-brand-600">Create User</button>';
    echo '</form></div>';

    // Existing users
    echo '<div class="mt-6 space-y-4" data-testid="users-list">';
    if (!$users) echo '<div class="bg-white rounded-2xl border border-dashed border-slate-300 p-10 text-center text-slate-400 text-sm">No staff users yet.</div>';
    foreach ($users as $u) {
        $sid = (int)$u['id'];
        $ucids = staff_company_ids($sid);
        $upids = staff_prefix_ids($sid);
        $enabled = (int)$u['enabled'] === 1;
        $ucodes = []; foreach ($upids as $pp) if (isset($pmap[$pp])) $ucodes[] = $pmap[$pp];
        echo '<div class="bg-white rounded-2xl border border-slate-100 shadow-sm p-5" data-testid="user-row-'.$sid.'">';
        echo '<div class="flex flex-wrap items-start justify-between gap-3">';
        echo '<div><div class="flex items-center gap-2 flex-wrap"><h4 class="font-bold text-slate-800"><a href="/admin/users/'.$sid.'" class="hover:text-brand-600" data-testid="user-name-link-'.$sid.'">'.h($u['username']).'</a></h4>';
        echo $enabled ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold" data-testid="user-status-'.$sid.'">ENABLED</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-500 font-bold" data-testid="user-status-'.$sid.'">DISABLED</span>';
        if ($ucodes) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-brand-50 text-brand-700 font-bold" data-testid="user-prefix-'.$sid.'" title="Sales through this user\'s links are tagged with this prefix">PREFIX '.h(implode(', ', $ucodes)).'</span>';
        echo staff_ip_badge($u);
        echo '</div><p class="text-xs text-slate-400">'.h($u['name']?:'-').'</p></div>';
        echo '<div class="flex items-center gap-2 flex-wrap">';
        echo '<a href="/admin/users/'.$sid.'" data-testid="user-overview-btn-'.$sid.'" class="text-xs font-bold px-3 py-1.5 rounded-lg bg-brand-500 text-white hover:bg-brand-600">&#128200; Overview &amp; sales</a>';
        echo '<form method="post" action="/admin/users/'.$sid.'/setactive" class="inline">'.csrf_field().'<input type="hidden" name="enabled" value="'.($enabled?0:1).'"><button data-testid="user-toggle-'.$sid.'" class="text-xs font-semibold px-3 py-1.5 rounded-lg '.($enabled?'bg-amber-50 text-amber-700 hover:bg-amber-100':'bg-emerald-50 text-emerald-700 hover:bg-emerald-100').'">'.($enabled?'Disable':'Enable').'</button></form>';
        echo '<form method="post" action="/admin/users/'.$sid.'/delete" onsubmit="return confirm(\'Delete user '.h(addslashes($u['username'])).'?\')" class="inline">'.csrf_field().'<button data-testid="user-delete-'.$sid.'" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-100">Delete</button></form>';
        echo '</div></div>';

        // Shareable login URL (same login page for everyone; role auto-detected)
        $loginUrl = base_url().'/admin/login';
        echo '<div class="mt-3 rounded-xl bg-slate-50 border border-slate-100 px-3 py-2.5">';
        echo '<p class="text-[11px] font-semibold text-slate-400 uppercase mb-1">Login link (share with '.h($u['username']).')</p>';
        echo '<div class="flex items-center gap-2">';
        echo '<textarea readonly rows="1" data-autosize onclick="this.select()" data-testid="user-login-url-'.$sid.'" class="text-xs text-slate-600 bg-white rounded-lg border border-slate-200 px-2 py-1.5 w-full max-w-md font-mono resize-none overflow-hidden break-all leading-snug align-middle">'.h($loginUrl).'</textarea>';
        echo '<button type="button" onclick="navigator.clipboard.writeText(\''.h($loginUrl).'\');this.textContent=\'Copied!\'" class="text-xs font-semibold text-brand-600 hover:text-brand-700 whitespace-nowrap">Copy</button>';
        echo '<a href="'.h($loginUrl).'" target="_blank" class="text-xs font-semibold text-slate-500 hover:text-brand-600 whitespace-nowrap">Open &#8599;</a>';
        echo '</div>';
        echo '<p class="text-[11px] text-slate-400 mt-1">They sign in here with their username <b>'.h($u['username']).'</b> and password &mdash; and are taken straight to their assigned companies.</p>';
        echo '</div>';
        echo staff_ip_panel($u);

        // Personal payment links (one per company, owned by this user, tagged to their prefix)
        $pl = db()->prepare("SELECT l.*, c.name company_name, c.slug FROM payment_links l JOIN companies c ON c.id=l.company_id WHERE l.staff_id=? AND COALESCE(l.expired_at,'')='' ORDER BY c.name, l.created_at");
        $pl->execute([$sid]);
        $ulinks = $pl->fetchAll();
        $existing = [];
        foreach ($ulinks as $l) $existing[(int)$l['company_id']][] = link_method_key($l);
        echo '<div class="mt-3 rounded-xl border border-brand-100 bg-brand-50/40 px-3 py-2.5" data-testid="user-links-'.$sid.'">';
        echo '<div class="flex items-center justify-between gap-2 flex-wrap mb-1"><p class="text-[11px] font-semibold text-slate-400 uppercase">Personal payment links <span class="normal-case font-normal">(payments through these are tagged '.($ucodes ? '<b class="text-brand-600">'.h(implode(', ', $ucodes)).'</b>' : 'to this user').')</span></p></div>';
        if (!$ulinks) echo '<p class="text-xs text-slate-400" data-testid="user-links-empty-'.$sid.'">No personal links yet - tick a company and its gateway below, keep "Generate" ticked and Save Access.</p>';
        foreach ($ulinks as $l) {
            $lurl = base_url().'/'.$l['slug'].'/'.$l['token'];
            $lid = (int)$l['id'];
            echo '<div class="flex items-center gap-2 flex-wrap py-1 border-t border-brand-100/60 first:border-t-0" data-testid="user-link-'.$lid.'">';
            echo '<span class="text-xs font-semibold text-slate-700 min-w-0 break-words" title="'.h($l['title']).'">'.h($l['company_name']).'</span>';
            echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-sky-100 text-sky-700 font-bold whitespace-nowrap" data-testid="user-link-gw-'.$lid.'">'.h(link_gateway_label($l)).'</span>';
            if (!in_array((int)$l['company_id'], $ucids, true)) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500 font-bold" title="This company is no longer assigned to the user - they cannot see this link. Delete it from the company\'s Payment Links page if it should stop working." data-testid="user-link-unassigned-'.$lid.'">NOT ASSIGNED</span>';
            echo $l['active'] ? '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 font-bold">ACTIVE</span>' : '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-500 font-bold">OFF</span>';
            if ((int)($l['open_amount'] ?? 0) === 1) echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 font-bold">OPEN</span>'; else echo '<span class="text-[10px] font-bold text-slate-500">'.h(money((float)$l['amount'], $l['currency'])).'</span>';
            if ((int)($l['passcode_on'] ?? 0) === 1 && trim((string)($l['passcode'] ?? '')) !== '') echo '<span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold" data-testid="user-link-code-'.$lid.'">&#128274; '.h((string)$l['passcode']).'</span>';
            echo '<textarea readonly rows="1" data-autosize onclick="this.select()" data-testid="user-link-url-'.$lid.'" class="text-[11px] text-slate-600 bg-white rounded-lg border border-slate-200 px-2 py-1 flex-1 min-w-[160px] font-mono resize-none overflow-hidden break-all leading-snug align-middle">'.h($lurl).'</textarea>';
            echo '<button type="button" onclick="navigator.clipboard.writeText(\''.h($lurl).'\');this.textContent=\'Copied!\'" data-testid="user-link-copy-'.$lid.'" class="text-[11px] font-semibold text-brand-600 hover:text-brand-700 whitespace-nowrap">Copy</button>';
            echo admin_link_passcode_edit(['id' => (int)$l['company_id']], $l, '/admin/users#user-row-'.$sid);
            echo '<a href="/admin/company/'.(int)$l['company_id'].'/links" class="text-[11px] font-semibold text-slate-500 hover:text-brand-600 whitespace-nowrap" title="Access code, gateway, on/off, delete">Manage &rarr;</a>';
            echo '</div>';
        }
        echo '</div>';

        // Assignment editor
        echo '<form method="post" action="/admin/users/'.$sid.'/assign" class="mt-4 border-t border-slate-100 pt-4 space-y-3" data-testid="user-assign-form-'.$sid.'">'.csrf_field();
        echo '<div><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Companies <span class="normal-case font-normal">- and the gateway(s) for their personal link</span></label>';
        echo staff_company_gateway_picker('user-'.$sid, $allCompanies, $ucids, $existing);
        echo '</div>';
        echo '<label class="inline-flex items-center gap-2 text-xs text-slate-600 cursor-pointer"><input type="checkbox" name="gen_links" value="1" checked class="rounded" data-testid="user-'.$sid.'-genlinks"> Generate the personal payment link(s) for the gateways ticked above (existing ones are kept)</label>';
        echo '<div><button data-testid="user-save-access-'.$sid.'" class="text-xs font-bold text-white bg-brand-500 hover:bg-brand-600 rounded-lg px-4 py-2">Save Access</button></div>';
        echo '</form>';

        // Update staff password (admin-set; staff has no self-service)
        echo '<form method="post" action="/admin/users/'.$sid.'/password" class="mt-3 border-t border-slate-100 pt-4 flex flex-wrap items-end gap-2" data-testid="user-password-form-'.$sid.'">'.csrf_field();
        echo '<div class="flex-1 min-w-[200px]"><label class="block text-[11px] font-semibold text-slate-400 uppercase mb-1">Set / update password</label><input type="password" name="new_password" required minlength="6" autocomplete="new-password" placeholder="New password (min 6 chars)" data-testid="user-new-password-'.$sid.'" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-brand-500 outline-none"></div>';
        echo '<button data-testid="user-set-password-'.$sid.'" class="text-xs font-bold text-white bg-slate-700 hover:bg-slate-800 rounded-lg px-4 py-2">Update Password</button>';
        echo '</form>';
        echo '</div>';
    }
    echo '</div>';
    echo '<script>document.addEventListener("click",function(e){document.querySelectorAll("details[data-testid^=link-passcode-details-][open]").forEach(function(d){if(!d.contains(e.target))d.removeAttribute("open");});});</script>';
    echo '</main>'; layout_foot();
}

function admin_user_create(): void {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $companies = array_map('intval', (array)($_POST['company_ids'] ?? []));
    if (!preg_match('/\A[a-zA-Z0-9_.\-]{3,64}\z/', $username)) { flash_set('error','Username must be 3-64 chars (letters, numbers, . _ -).'); redirect('/admin/users'); }
    if (strlen($password) < 6) { flash_set('error','Password must be at least 6 characters.'); redirect('/admin/users'); }
    if (!array_filter($companies)) { flash_set('error','Assign at least one company.'); redirect('/admin/users'); }
    $db = db();
    try {
        $db->beginTransaction();
        $ins = $db->prepare('INSERT INTO staff_users (username,password_hash,name,enabled,created_at) VALUES (?,?,?,1,?)');
        $ins->execute([$username, password_hash($password, PASSWORD_DEFAULT), $name, gmdate('c')]);
        $sid = (int)$db->lastInsertId();
        $ci = $db->prepare(''.sql_insert_ignore().' staff_companies (staff_id,company_id) VALUES (?,?)');
        foreach ($companies as $cid) if ($cid > 0) $ci->execute([$sid,$cid]);
        $db->commit();
        // Every staff user gets their OWN prefix: the one the admin typed, else one made from the username.
        $pxErr = trim((string)($_POST['prefix'] ?? '')) !== '' ? staff_set_prefix($sid, (string)$_POST['prefix']) : '';
        if ($pxErr !== '') flash_set('error', $pxErr.' A prefix was made from the username instead.');
        $pid = staff_primary_prefix_id($sid);
        $made = 0;
        if (isset($_POST['gen_links'])) { $made = staff_personal_links_from_post($sid, $companies); }
        $ipErrs = staff_ip_save_from_post($sid);
        $ipN = staff_ip_active_count($sid);
        $code = prefix_code_map()[$pid] ?? '';
        flash_set('success','Staff user "'.$username.'" created'.($code !== '' ? ' with prefix '.$code : '').($made ? ' and '.$made.' personal payment link'.($made===1?'':'s').' generated' : '').'.'.($ipN ? ' Sign-in is restricted to '.$ipN.' IP address'.($ipN===1?'':'es').'.' : ''));
        if ($ipErrs) flash_set('error', 'Not added: '.implode(' ', $ipErrs));
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash_set('error', str_contains($e->getMessage(),'UNIQUE') ? 'That username already exists.' : 'Could not create user.');
    }
    redirect('/admin/users');
}

function admin_user_setactive(int $sid): void {
    csrf_check();
    $en = ((int)($_POST['enabled'] ?? 0) === 1) ? 1 : 0;
    db()->prepare('UPDATE staff_users SET enabled=? WHERE id=?')->execute([$en,$sid]);
    flash_set('success', $en ? 'User enabled.' : 'User disabled.');
    redirect('/admin/users');
}

function admin_user_delete(int $sid): void {
    csrf_check();
    $db = db();
    $db->prepare('DELETE FROM staff_companies WHERE staff_id=?')->execute([$sid]);
    $db->prepare('DELETE FROM staff_prefixes WHERE staff_id=?')->execute([$sid]);
    $db->prepare('DELETE FROM staff_ips WHERE staff_id=?')->execute([$sid]);
    $db->prepare('DELETE FROM login_blocks WHERE staff_id=?')->execute([$sid]);
    // Their links stay (sales history), but no longer belong to anyone.
    $db->prepare('UPDATE payment_links SET staff_id=NULL WHERE staff_id=?')->execute([$sid]);
    $db->prepare('DELETE FROM staff_users WHERE id=?')->execute([$sid]);
    // Archive prefixes that are now completely unused (no user, no link, no sale).
    $db->exec("UPDATE prefixes SET deleted=1 WHERE company_id=0 AND COALESCE(deleted,0)=0
        AND id NOT IN (SELECT prefix_id FROM staff_prefixes)
        AND id NOT IN (SELECT prefix_id FROM payment_links WHERE prefix_id IS NOT NULL)
        AND id NOT IN (SELECT prefix_id FROM orders WHERE prefix_id IS NOT NULL)
        AND id NOT IN (SELECT prefix_id FROM customer_prefixes WHERE prefix_id IS NOT NULL)");
    flash_set('success','Staff user deleted.');
    redirect('/admin/users');
}

function admin_user_assign(int $sid): void {
    csrf_check();
    $companies = array_map('intval', (array)($_POST['company_ids'] ?? []));
    $db = db();
    $db->beginTransaction();
    $db->prepare('DELETE FROM staff_companies WHERE staff_id=?')->execute([$sid]);
    $ci = $db->prepare(''.sql_insert_ignore().' staff_companies (staff_id,company_id) VALUES (?,?)');
    foreach ($companies as $cid) if ($cid > 0) $ci->execute([$sid,$cid]);
    $db->commit();
    $pid = staff_primary_prefix_id($sid);
    // Keep this user's links tagged to their own prefix.
    if ($pid > 0) $db->prepare('UPDATE payment_links SET prefix_id=? WHERE staff_id=?')->execute([$pid, $sid]);
    $made = 0;
    if (isset($_POST['gen_links'])) { $made = staff_personal_links_from_post($sid, $companies); }
    flash_set('success','Access updated.'.($made ? ' '.$made.' personal payment link'.($made===1?'':'s').' generated.' : ''));
    redirect('/admin/users');
}

function admin_password_change(): void {
    csrf_check();
    $cur = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $admin = db()->prepare('SELECT * FROM admins WHERE id=?');
    $admin->execute([(int)($_SESSION['admin_id'] ?? 0)]);
    $row = $admin->fetch();
    if (!$row) { redirect('/admin/login'); }
    if (!password_verify($cur, $row['password_hash'])) { flash_set('error','Your current password is incorrect.'); redirect('/admin/settings'); }
    if (strlen($new) < 6) { flash_set('error','New password must be at least 6 characters.'); redirect('/admin/settings'); }
    if ($new !== $confirm) { flash_set('error','New passwords do not match.'); redirect('/admin/settings'); }
    db()->prepare('UPDATE admins SET password_hash=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), (int)$row['id']]);
    session_regenerate_id(true);
    flash_set('success','Password updated successfully.');
    redirect('/admin/settings');
}

function admin_user_password(int $sid): void {
    csrf_check();
    $new = (string)($_POST['new_password'] ?? '');
    if (strlen($new) < 6) { flash_set('error','Password must be at least 6 characters.'); redirect('/admin/users'); }
    $ex = db()->prepare('SELECT username FROM staff_users WHERE id=?'); $ex->execute([$sid]);
    $u = $ex->fetch();
    if (!$u) { flash_set('error','User not found.'); redirect('/admin/users'); }
    db()->prepare('UPDATE staff_users SET password_hash=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $sid]);
    flash_set('success','Password updated for "'.$u['username'].'".');
    redirect('/admin/users');
}
