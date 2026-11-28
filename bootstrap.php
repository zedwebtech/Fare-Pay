<?php
declare(strict_types=1);

/**
 * FARE PAY - multi-tenant payment link admin panel.
 * Bootstrap: session, error handling, library loading.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

define('APP_ROOT', __DIR__);
define('DATA_DIR', __DIR__ . '/data');
define('DEFAULT_CURRENCY', 'USD');

if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0775, true);
}

// Database configuration. Defaults to the built-in SQLite file (zero-config,
// portable). To run on MySQL/MariaDB (e.g. Namecheap/GoDaddy phpMyAdmin), either
// set env vars (DB_DRIVER=mysql, MYSQL_HOST, MYSQL_PORT, MYSQL_DB, MYSQL_USER,
// MYSQL_PASS) or create data/db.config.php returning an array with those keys.
$__dbcfg = ['driver' => 'sqlite', 'host' => '127.0.0.1', 'port' => '3306', 'name' => '', 'user' => '', 'pass' => ''];
$__cfgFile = DATA_DIR . '/db.config.php';
if (is_file($__cfgFile)) {
    $c = @include $__cfgFile;
    if (is_array($c)) { $__dbcfg = array_merge($__dbcfg, $c); }
}
foreach (['driver' => 'DB_DRIVER', 'host' => 'MYSQL_HOST', 'port' => 'MYSQL_PORT', 'name' => 'MYSQL_DB', 'user' => 'MYSQL_USER', 'pass' => 'MYSQL_PASS'] as $k => $env) {
    $v = getenv($env);
    if ($v !== false && $v !== '') { $__dbcfg[$k] = $v; }
}
$GLOBALS['DB_CONFIG'] = $__dbcfg;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('farepay_sess');
    // Reverse proxies may leave the browser holding two session cookies; use the newest one.
    if (preg_match_all('/(?:^|;\s*)farepay_sess=([A-Za-z0-9,-]+)/', (string)($_SERVER['HTTP_COOKIE'] ?? ''), $__m) && count($__m[1]) > 1) {
        session_id(end($__m[1]));
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,      // preview + production are HTTPS
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/staffip.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/gwaccounts.php';
require_once __DIR__ . '/lib/gateways.php';
require_once __DIR__ . '/lib/gateways_ext.php';
require_once __DIR__ . '/lib/finance.php';
require_once __DIR__ . '/lib/ai.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/imap.php';
require_once __DIR__ . '/lib/mailqueue.php';
require_once __DIR__ . '/lib/documents.php';
require_once __DIR__ . '/lib/documents_paypal.php';
require_once __DIR__ . '/lib/designs.php';
require_once __DIR__ . '/lib/doclayouts.php';
require_once __DIR__ . '/lib/brandmail.php';
require_once __DIR__ . '/lib/brandlogo.php';
require_once __DIR__ . '/lib/autofeedback.php';
require_once __DIR__ . '/lib/reports.php';
require_once __DIR__ . '/lib/push.php';
require_once __DIR__ . '/lib/chargeback_mail.php';
require_once __DIR__ . '/lib/cbalerts.php';
require_once __DIR__ . '/lib/cb911.php';
require_once __DIR__ . '/lib/ppsdk.php';
require_once __DIR__ . '/lib/disputes.php';
require_once __DIR__ . '/lib/declines.php';
require_once __DIR__ . '/lib/currency.php';
require_once __DIR__ . '/lib/ppdirect.php';
require_once __DIR__ . '/lib/cbreview.php';
require_once __DIR__ . '/lib/ppmoney.php';
require_once __DIR__ . '/lib/updates.php';
require_once __DIR__ . '/lib/ppstatus.php';
require_once __DIR__ . '/lib/bins.php';
require_once __DIR__ . '/lib/payanim.php';
require_once __DIR__ . '/lib/linksends.php';
require_once __DIR__ . '/lib/niches.php';
require_once __DIR__ . '/lib/aisearch.php';
require_once __DIR__ . '/lib/aisearch_view.php';

// Ensure schema exists on every boot (idempotent).
db_seed_install();
db_init();
fp_isolate_once();
