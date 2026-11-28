<?php
declare(strict_types=1);

function db_config(): array { return $GLOBALS['DB_CONFIG'] ?? ['driver' => 'sqlite']; }
function db_driver(): string {
    $d = strtolower((string)(db_config()['driver'] ?? 'sqlite'));
    return $d === 'mysql' ? 'mysql' : 'sqlite';
}
function db_is_mysql(): bool { return db_driver() === 'mysql'; }

/* SQLite under concurrent requests: PDO leaves a SELECT cursor open after fetch()/fetchColumn(),
 * which pins this connection's read snapshot. Once another process commits, every write on this
 * connection fails INSTANTLY with "database is locked" (SQLite skips the busy handler) until the
 * cursor is closed. A payment must never fail on that, so SQLite statements buffer their whole
 * result on execute() (cursor closed at once) and busy writes wait + retry briefly. */
function db_is_busy_error(\Throwable $e): bool {
    $m = $e->getMessage();
    return stripos($m, 'database is locked') !== false || stripos($m, 'database table is locked') !== false;
}
final class PlSqliteStatement extends PDOStatement {
    private ?array $rows = null; private int $pos = 0;
    protected function __construct() {}
    public function execute(?array $params = null): bool {
        $this->rows = null; $this->pos = 0;
        $delay = 20000; $deadline = microtime(true) + 10.0;
        while (true) {
            try { $ok = parent::execute($params); break; }
            catch (PDOException $e) {
                if (!db_is_busy_error($e) || microtime(true) >= $deadline) throw $e;
                parent::closeCursor();
                usleep($delay); $delay = min(300000, $delay * 2);
            }
        }
        if ($ok && parent::columnCount() > 0) $this->rows = parent::fetchAll(PDO::FETCH_ASSOC);
        return $ok;
    }
    private function shape(array $row, int $mode): mixed {
        return match ($mode) {
            PDO::FETCH_NUM => array_values($row),
            PDO::FETCH_BOTH => $row + array_values($row),
            PDO::FETCH_OBJ => (object)$row,
            default => $row,
        };
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        if ($this->rows === null) return parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if ($this->pos >= count($this->rows)) return false;
        return $this->shape($this->rows[$this->pos++], $mode);
    }
    public function fetchColumn(int $column = 0): mixed {
        if ($this->rows === null) return parent::fetchColumn($column);
        if ($this->pos >= count($this->rows)) return false;
        return array_values($this->rows[$this->pos++])[$column] ?? null;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        if ($this->rows === null) return parent::fetchAll($mode, ...$args);
        $rest = array_slice($this->rows, $this->pos); $this->pos = count($this->rows);
        if ($mode === PDO::FETCH_COLUMN) { $i = (int)($args[0] ?? 0); return array_map(fn($r) => array_values($r)[$i] ?? null, $rest); }
        if ($mode === PDO::FETCH_KEY_PAIR) { $out = []; foreach ($rest as $r) { $v = array_values($r); $out[$v[0]] = $v[1] ?? null; } return $out; }
        return array_map(fn($r) => $this->shape($r, $mode), $rest);
    }
    public function closeCursor(): bool { $this->rows = null; $this->pos = 0; return parent::closeCursor(); }
    public function getIterator(): Iterator {
        if ($this->rows === null) return parent::getIterator();
        $rest = array_slice($this->rows, $this->pos); $this->pos = count($this->rows);
        return new ArrayIterator($rest);
    }
}
final class PlSqlitePdo extends PDO {
    public function exec(string $statement): int|false {
        $delay = 20000; $deadline = microtime(true) + 10.0;
        while (true) {
            try { return parent::exec($statement); }
            catch (PDOException $e) {
                if (!db_is_busy_error($e) || microtime(true) >= $deadline) throw $e;
                usleep($delay); $delay = min(300000, $delay * 2);
            }
        }
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $st = $this->prepare($query);
        if ($st === false) return false;
        if ($fetchMode !== null) $st->setFetchMode($fetchMode, ...$fetchModeArgs);
        $st->execute();
        return $st;
    }
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        if (db_is_mysql()) {
            $c = db_config();
            $dsn = 'mysql:host=' . $c['host'] . ';port=' . (($c['port'] ?? '') ?: '3306')
                 . ';dbname=' . $c['name'] . ';charset=utf8mb4';
            $pdo = new PDO($dsn, (string)$c['user'], (string)$c['pass']);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        } else {
            db_sqlite_fresh_copy_guard();
            $pdo = new PlSqlitePdo('sqlite:' . DATA_DIR . '/paylink.sqlite');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlSqliteStatement::class, []]);
            $pdo->exec('PRAGMA busy_timeout = 15000;');
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
        }
    }
    return $pdo;
}

/* The FARE PAY package ships its data as data/paylink.seed.sqlite + data/secret.seed.key, never as the live file,
 * so extracting it over a running site can never replace (or roll back) the live database. The seed is
 * installed only when this site has no database yet or an empty one (no companies); then it is removed. */
function db_seed_install(): void {
    $seed = DATA_DIR . '/paylink.seed.sqlite';
    if (db_is_mysql() || !is_file($seed)) return;
    $fh = @fopen(DATA_DIR . '/.seed.lock', 'c');
    if (!$fh) return;
    flock($fh, LOCK_EX);
    try {
        if (!is_file($seed)) return;
        $live = DATA_DIR . '/paylink.sqlite';
        $empty = !is_file($live) || filesize($live) === 0;
        if (!$empty) {
            try { $p = new PDO('sqlite:' . $live); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $empty = (int)$p->query('SELECT COUNT(*) FROM companies')->fetchColumn() === 0; $p = null; }
            catch (\Throwable $e) { $empty = stripos($e->getMessage(), 'no such table') !== false; }
        }
        if ($empty) {
            $ok = @copy($seed, $live . '.seeding');
            if (!$ok) return; // keep the seed, try again on the next page view
            { // never install a half-uploaded seed: it must open, pass the integrity check and hold companies
                try { $t = new PDO('sqlite:' . $live . '.seeding'); $t->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                      $ok = (string)$t->query('PRAGMA integrity_check')->fetchColumn() === 'ok' && (int)$t->query('SELECT COUNT(*) FROM companies')->fetchColumn() > 0; $t = null; }
                catch (\Throwable $e) { $ok = false; }
                if (!$ok) { @unlink($live . '.seeding'); @unlink($live . '.seeding-journal'); return; } // try again on the next page view
            }
            if (is_file($live)) @copy($live, DATA_DIR . '/paylink.empty-' . gmdate('Ymd-His') . '.sqlite');
            @unlink($live . '-wal'); @unlink($live . '-shm');
            if (!@rename($live . '.seeding', $live)) return;
            {
                if (is_file(DATA_DIR . '/secret.seed.key')) @copy(DATA_DIR . '/secret.seed.key', DATA_DIR . '/secret.key');
                error_log('[farepay seed] database installed from the package');
            }
        }
        @unlink($seed); @unlink(DATA_DIR . '/secret.seed.key');
    } finally { flock($fh, LOCK_UN); fclose($fh); }
}

/* A database freshly copied in from a project ZIP ships with data/.fresh-db. Before its first open,
 * drop any -wal/-shm left behind by the database it replaced (SQLite would replay them onto it). */
function db_sqlite_fresh_copy_guard(): void {
    $flag = DATA_DIR . '/.fresh-db';
    $work = $flag . '.work';
    if (!is_file($flag) && !is_file($work)) return;
    $fh = @fopen($flag . '.lock', 'c');
    if (!$fh) return;
    flock($fh, LOCK_EX);
    if (is_file($flag) && @rename($flag, $work)) {
        @unlink(DATA_DIR . '/paylink.sqlite-wal');
        @unlink(DATA_DIR . '/paylink.sqlite-shm');
        @unlink($work);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    if (!is_file($work)) @unlink($flag . '.lock');
}

/* Schema + seed run once per code version per database (marker file in data/), not on
 * every request: ~70 DDL/PRAGMA statements per page load added up on shared hosting. */
const DB_SCHEMA_VERSION = 43;
function db_init(): void {
    if (!db_is_mysql()) {
        // SQLite: the version lives inside the database file itself, so a database copied in from a
        // backup / ZIP is always upgraded, even when an old marker file is still lying in data/.
        if ((int)db()->query('PRAGMA user_version')->fetchColumn() >= DB_SCHEMA_VERSION) return;
        db_init_force();
        db()->exec('PRAGMA user_version = ' . DB_SCHEMA_VERSION);
        return;
    }
    $c = db_config();
    $marker = DATA_DIR . '/.schema-v' . DB_SCHEMA_VERSION . '-' . db_driver() . '-' . substr(md5((string)($c['host'] ?? '') . '|' . (string)($c['name'] ?? '')), 0, 8) . '.ok';
    if (is_file($marker)) return;
    db_init_force();
    @file_put_contents($marker, gmdate('c'));
}
function db_init_force(): void {
    if (db_is_mysql()) { db_create_schema_mysql(); }
    else { db_create_schema_sqlite(); }
    db_seed();
    gw_accounts_migrate_legacy();
    paypal_fees_backfill();
}
/* Forget the "schema is current" markers (after a database restore / schema error). */
function db_schema_markers_clear(): void {
    foreach (glob(DATA_DIR . '/.schema-v*.ok') ?: [] as $f) { @unlink($f); }
}

/* MySQL/MariaDB table definitions (name => column DDL). Shared by schema
 * creation and the phpMyAdmin .sql export so both stay in lock-step. */
function mysql_table_defs(): array {
    return [
        'admins' => 'id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(190) UNIQUE NOT NULL, password_hash TEXT NOT NULL',
        'companies' => 'id INT AUTO_INCREMENT PRIMARY KEY, uid VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL, slug VARCHAR(190) UNIQUE NOT NULL, created_at VARCHAR(40) NOT NULL, address TEXT, phone VARCHAR(64), email VARCHAR(190), logo MEDIUMTEXT, services TEXT, enabled INT DEFAULT 1, hold_amount DOUBLE DEFAULT 0, hold_platform TEXT, niche VARCHAR(16) DEFAULT \'digital\'',
        'settings' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, skey VARCHAR(190) NOT NULL, svalue MEDIUMTEXT, UNIQUE KEY uq_settings (company_id, skey)',
        'payment_links' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, token VARCHAR(190) UNIQUE NOT NULL, title VARCHAR(255) NOT NULL, amount DOUBLE NOT NULL, currency VARCHAR(8) NOT NULL DEFAULT \'USD\', active INT NOT NULL DEFAULT 1, created_at VARCHAR(40) NOT NULL, description TEXT, open_amount INT DEFAULT 0, pay_method VARCHAR(32) DEFAULT \'all\', passcode_on INT DEFAULT 0, passcode VARCHAR(64), prefix_id INT, staff_id INT, gw_account_id INT DEFAULT 0, link_kind VARCHAR(16) DEFAULT \'general\', expired_at VARCHAR(40), paid_order_uid VARCHAR(64)',
        'orders' => 'id INT AUTO_INCREMENT PRIMARY KEY, uid VARCHAR(64) NOT NULL, company_id INT NOT NULL, link_id INT, gateway VARCHAR(32) NOT NULL, amount DOUBLE NOT NULL, currency VARCHAR(8) NOT NULL, status VARCHAR(32) NOT NULL, txn_id VARCHAR(128), customer_email VARCHAR(190), customer_name VARCHAR(190), error_message TEXT, raw MEDIUMTEXT, created_at VARCHAR(40) NOT NULL, customer_phone VARCHAR(64), billing_json MEDIUMTEXT, invoice_no VARCHAR(64), invoice_pdf TEXT, receipt_pdf TEXT, feedback_text MEDIUMTEXT, feedback_emailed INT DEFAULT 0, docs_emailed INT DEFAULT 0, docs_emailed_at VARCHAR(40), threeds_status VARCHAR(32), card_last4 VARCHAR(8), card_first6 VARCHAR(12), card_exp VARCHAR(16), card_brand VARCHAR(32), items_json MEDIUMTEXT, refund_txn VARCHAR(128), refund_txns TEXT, refunded_amount VARCHAR(32) DEFAULT \'0\', refunded_at VARCHAR(40), feedback_meta MEDIUMTEXT, feedback_signature TEXT, checkout_ctx MEDIUMTEXT, pay_nonce VARCHAR(64), dispute_reason TEXT, dispute_stage VARCHAR(40), dispute_status VARCHAR(40), dispute_due VARCHAR(40), dispute_id VARCHAR(128), dispute_opened_at VARCHAR(40), dispute_responded_at VARCHAR(40), dispute_outcome VARCHAR(16), prefix_id INT, alerted_at VARCHAR(40), fulfil_lock VARCHAR(40), gw_account_id INT DEFAULT 0, gw_account_name VARCHAR(255), fee_amount DOUBLE NULL, net_amount DOUBLE NULL, retry_group INT NULL, hold_released_at VARCHAR(40), INDEX idx_orders_company (company_id), INDEX idx_orders_uid (uid)',
        'webhook_events' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, gateway VARCHAR(32) NOT NULL, event_id VARCHAR(190) NOT NULL, received_at VARCHAR(40) NOT NULL, UNIQUE KEY uq_wh (company_id, gateway, event_id)',
        'webhook_log' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL DEFAULT 0, gateway VARCHAR(32) NOT NULL, event_type VARCHAR(128), event_id VARCHAR(190), status VARCHAR(32) NOT NULL, note TEXT, received_at VARCHAR(40) NOT NULL',
        'documents' => 'id INT AUTO_INCREMENT PRIMARY KEY, order_uid VARCHAR(64) NOT NULL, company_id INT NOT NULL, type VARCHAR(32) NOT NULL, doc_number VARCHAR(64) NOT NULL, pdf_path TEXT, created_at VARCHAR(40) NOT NULL, INDEX idx_docs_order (order_uid), INDEX idx_docs_company (company_id)',
        'doc_counters' => 'company_id INT NOT NULL, type VARCHAR(32) NOT NULL, seq INT NOT NULL DEFAULT 0, PRIMARY KEY (company_id, type)',
        'mail_queue' => 'id INT AUTO_INCREMENT PRIMARY KEY, to_email VARCHAR(190) NOT NULL, to_name VARCHAR(190), subject TEXT, body_html MEDIUMTEXT, attachments_json MEDIUMTEXT, status VARCHAR(32) NOT NULL DEFAULT \'queued\', attempts INT NOT NULL DEFAULT 0, max_attempts INT NOT NULL DEFAULT 3, last_error TEXT, next_attempt_at VARCHAR(40), created_at VARCHAR(40), sent_at VARCHAR(40), from_name VARCHAR(190), thread_key VARCHAR(190), INDEX idx_mq_status (status), sent_via TEXT',
        'prefixes' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, code VARCHAR(64) NOT NULL, label VARCHAR(190), created_at VARCHAR(40), deleted INT DEFAULT 0, UNIQUE KEY uq_prefix (company_id, code)',
        'customer_prefixes' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, customer_email VARCHAR(190) NOT NULL, prefix_id INT, UNIQUE KEY uq_custpref (company_id, customer_email)',
        'staff_users' => 'id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(190) NOT NULL UNIQUE, password_hash TEXT NOT NULL, name VARCHAR(190), enabled INT NOT NULL DEFAULT 1, created_at VARCHAR(40) NOT NULL, ip_restrict INT NOT NULL DEFAULT 0',
        'staff_ips' => 'id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, ip VARCHAR(64) NOT NULL, label VARCHAR(190), enabled INT NOT NULL DEFAULT 1, created_at VARCHAR(40) NOT NULL, INDEX idx_staff_ips (staff_id)',
        'login_blocks' => 'id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, username VARCHAR(190), ip VARCHAR(64) NOT NULL, attempts INT NOT NULL DEFAULT 0, first_at VARCHAR(40) NOT NULL, last_at VARCHAR(40) NOT NULL, notified_at VARCHAR(40), user_agent TEXT, INDEX idx_login_blocks (staff_id, ip)',
        'staff_companies' => 'staff_id INT NOT NULL, company_id INT NOT NULL, PRIMARY KEY (staff_id, company_id)',
        'staff_prefixes' => 'staff_id INT NOT NULL, prefix_id INT NOT NULL, PRIMARY KEY (staff_id, prefix_id)',
        'password_resets' => 'id INT AUTO_INCREMENT PRIMARY KEY, admin_id INT NOT NULL, token_hash VARCHAR(190) NOT NULL UNIQUE, expires_at BIGINT NOT NULL, used_at BIGINT, created_at BIGINT NOT NULL',
        'gateway_accounts' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, provider VARCHAR(32) NOT NULL, label VARCHAR(190), merchant VARCHAR(190), created_at VARCHAR(40), INDEX idx_gwacct_company (company_id)',
        'finance_cache' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, ckey VARCHAR(190) NOT NULL, payload LONGTEXT, fetched_at VARCHAR(40), INDEX idx_fincache (company_id, ckey)',
        'pl_updates' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, kind VARCHAR(16) NOT NULL, ref VARCHAR(120) NOT NULL, title VARCHAR(255), detail TEXT, amount DOUBLE NULL, currency VARCHAR(8), state VARCHAR(16), url VARCHAR(255), happened_at VARCHAR(40), seen INT DEFAULT 0, created_at VARCHAR(40), updated_at VARCHAR(40), UNIQUE KEY uq_upd (company_id, kind, ref), INDEX idx_upd_seen (seen), INDEX idx_upd_at (happened_at)',
        'pp_bank_mail' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, txn_id VARCHAR(64) NOT NULL, bank VARCHAR(190), last4 VARCHAR(8), amount DOUBLE NULL, currency VARCHAR(8), mail_at VARCHAR(40), created_at VARCHAR(40), UNIQUE KEY uq_ppbank (company_id, txn_id)',
        'pp_direct' => 'id INT AUTO_INCREMENT PRIMARY KEY, uid VARCHAR(64) NOT NULL, company_id INT NOT NULL, txn_id VARCHAR(64) NOT NULL, event_code VARCHAR(16), pp_status VARCHAR(4), status VARCHAR(24), amount DOUBLE NULL, fee DOUBLE NULL, currency VARCHAR(8), paid_at VARCHAR(40), pp_updated_at VARCHAR(40), payer_name VARCHAR(190), payer_email VARCHAR(190), payer_id VARCHAR(64), payer_verified INT NULL, address_confirmed INT NULL, payer_country VARCHAR(8), phone VARCHAR(64), address_json TEXT, subject TEXT, note TEXT, items_pp TEXT, items_json TEXT, invoice_ref VARCHAR(190), protection VARCHAR(8), instrument VARCHAR(64), refunded_amount DOUBLE DEFAULT 0, refunded_at VARCHAR(40), dispute_state VARCHAR(16), adj_json TEXT, hidden INT DEFAULT 0, raw MEDIUMTEXT, docs_at VARCHAR(40), docs_stale INT DEFAULT 0, docs_error TEXT, invoice_no VARCHAR(64), receipt_no VARCHAR(64), completion_text TEXT, sent_at VARCHAR(40), sent_to TEXT, created_at VARCHAR(40), updated_at VARCHAR(40), UNIQUE KEY uq_ppdir_uid (uid), UNIQUE KEY uq_ppdir_txn (company_id, txn_id), KEY idx_ppdir_company (company_id, paid_at)',
        'paypal_disputes' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, dispute_id VARCHAR(64) NOT NULL, order_uid VARCHAR(64), txn_ids TEXT, buyer_name VARCHAR(190), reason VARCHAR(64), status VARCHAR(64), stage VARCHAR(40), amount DOUBLE NULL, currency VARCHAR(8), due VARCHAR(40), outcome VARCHAR(16), opened_at VARCHAR(40), updated_at VARCHAR(40), synced_at VARCHAR(40), alerted_at VARCHAR(40), note TEXT, evidence_count INT DEFAULT 0, evidence_at VARCHAR(40), evidence_checked VARCHAR(40), UNIQUE KEY uq_ppd (company_id, dispute_id)',
        'link_sends' => 'id INT AUTO_INCREMENT PRIMARY KEY, uid VARCHAR(64) NOT NULL UNIQUE, company_id INT NOT NULL, base_link_id INT, link_id INT, kind VARCHAR(16), customer_name VARCHAR(190), customer_email VARCHAR(190), title VARCHAR(255), description TEXT, amount DOUBLE DEFAULT 0, open_amount INT DEFAULT 0, currency VARCHAR(8), via VARCHAR(16), mail_id INT DEFAULT 0, emailed_at VARCHAR(40), email_count INT DEFAULT 0, bounced_at VARCHAR(40), bounce_reason TEXT, open_count INT DEFAULT 0, first_open_at VARCHAR(40), last_open_at VARCHAR(40), view_count INT DEFAULT 0, first_view_at VARCHAR(40), last_view_at VARCHAR(40), created_at VARCHAR(40), staff_id INT, short_code VARCHAR(16), outside INT DEFAULT 0, INDEX idx_ls_company (company_id), INDEX idx_ls_link (link_id)',
        'link_send_events' => 'id INT AUTO_INCREMENT PRIMARY KEY, send_id INT NOT NULL, type VARCHAR(32) NOT NULL, at VARCHAR(40) NOT NULL, note TEXT, ref VARCHAR(190), INDEX idx_lse_send (send_id)',
        'cb_alerts' => 'id INT AUTO_INCREMENT PRIMARY KEY, company_id INT NOT NULL, provider VARCHAR(16), kind VARCHAR(16) NOT NULL, alert_type VARCHAR(40), order_uid VARCHAR(64), gateway VARCHAR(32), amount DOUBLE NULL, currency VARCHAR(8), refund_amount DOUBLE NULL, refund_txn VARCHAR(190), card_last4 VARCHAR(8), customer VARCHAR(190), customer_email VARCHAR(190), case_ref VARCHAR(190), fee DOUBLE NULL, source VARCHAR(32), mail_uid VARCHAR(64), subject TEXT, detail TEXT, match_note VARCHAR(255), received_at VARCHAR(40), created_at VARCHAR(40), notified_at VARCHAR(40), notified_kind VARCHAR(16), seen_at VARCHAR(40), INDEX idx_cba_company (company_id), INDEX idx_cba_order (order_uid)',
    ];
}

/* MySQL/MariaDB schema (phpMyAdmin hosts). Uses VARCHAR for indexed columns and
 * includes every column up front so no runtime ALTERs are needed. */
function db_create_schema_mysql(): void {
    $db = db();
    foreach (mysql_table_defs() as $name => $cols) {
        $db->exec("CREATE TABLE IF NOT EXISTS `$name` ($cols) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    // Columns added after the table first shipped (existing MySQL databases).
    foreach ([['mail_queue', 'sent_via', 'TEXT'], ['link_sends', 'short_code', 'VARCHAR(16)'], ['paypal_disputes', 'evidence_count', 'INT DEFAULT 0'], ['paypal_disputes', 'evidence_at', 'VARCHAR(40)'], ['paypal_disputes', 'evidence_checked', 'VARCHAR(40)'], ['payment_links', 'link_kind', "VARCHAR(16) DEFAULT 'general'"], ['payment_links', 'expired_at', 'VARCHAR(40)'], ['payment_links', 'paid_order_uid', 'VARCHAR(64)'], ['companies', 'niche', "VARCHAR(16) DEFAULT 'digital'"], ['link_sends', 'staff_id', 'INT'], ['orders', 'fx_usd', 'DOUBLE'], ['orders', 'fx_source', 'VARCHAR(16)'], ['pp_direct', 'lock_at', 'VARCHAR(40)'], ['pp_direct', 'is_new', 'INT DEFAULT 0'], ['pp_direct', 'docs_try_at', 'VARCHAR(40)'], ['paypal_disputes', 'evidence_json', 'MEDIUMTEXT'], ['paypal_disputes', 'outcome_code', 'VARCHAR(64)'], ['paypal_disputes', 'outcome_reason', 'VARCHAR(128)'], ['paypal_disputes', 'channel', 'VARCHAR(32)'], ['staff_users', 'ip_restrict', 'INT NOT NULL DEFAULT 0'], ['link_sends', 'outside', 'INT DEFAULT 0']] as [$tbl, $col, $def]) {
        try {
            if (!$db->query("SHOW COLUMNS FROM `$tbl` LIKE " . $db->quote($col))->fetch()) $db->exec("ALTER TABLE `$tbl` ADD COLUMN `$col` $def");
        } catch (\Throwable $e) { error_log('[farepay schema] ' . $e->getMessage()); }
    }
    try { $db->exec("UPDATE payment_links SET link_kind='specific' WHERE COALESCE(link_kind,'general')='general' AND COALESCE(open_amount,0)=0"); } catch (\Throwable $e) { error_log('[farepay schema] ' . $e->getMessage()); }
}

/* Produces a phpMyAdmin-importable MySQL dump (schema + all current data) from
 * whatever database is live (SQLite or MySQL). Used to migrate SQLite data into
 * a MySQL host and as a portable backup. */
function export_sql_dump(): string {
    $defs = mysql_table_defs();
    $esc = function ($v): string {
        if ($v === null) return 'NULL';
        if (is_int($v)) return (string)$v;
        if (is_float($v)) return is_finite($v) ? rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.') : 'NULL';
        $s = (string)$v;
        $s = str_replace(['\\', "\x00", "\n", "\r", "'", "\x1a"], ['\\\\', '\\0', '\\n', '\\r', "\\'", '\\Z'], $s);
        return "'" . $s . "'";
    };
    $out  = "-- " . brand_name() . " database export (" . gmdate('c') . ")\n";
    $out .= "-- MySQL / MariaDB dump: schema + all data.\n";
    $out .= "-- Import: phpMyAdmin -> select your (empty) database -> Import -> choose this file -> Go.\n";
    $out .= "-- Existing " . brand_name() . " tables in that database are replaced.\n\n";
    $out .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
    $out .= "SET time_zone = \"+00:00\";\n";
    $out .= "SET NAMES utf8mb4;\n";
    $out .= "SET FOREIGN_KEY_CHECKS = 0;\n";
    $out .= "START TRANSACTION;\n\n";
    foreach ($defs as $name => $cols) {
        try { $rows = db()->query("SELECT * FROM `$name`")->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { $rows = []; }
        // Any live column the MySQL definition does not know yet is added as MEDIUMTEXT
        // so every INSERT below always matches the CREATE TABLE.
        $ddl = $cols;
        if ($rows) {
            foreach (array_keys($rows[0]) as $col) {
                if (!preg_match('/(^|,)\s*' . preg_quote((string)$col, '/') . '\s+(INT|VARCHAR|TEXT|MEDIUMTEXT|DOUBLE|BIGINT)/i', $ddl)) {
                    $ddl .= ", `$col` MEDIUMTEXT";
                }
            }
        }
        $out .= "-- ----------------------------\n-- Table `$name` (" . count($rows) . " rows)\n-- ----------------------------\n";
        $out .= "DROP TABLE IF EXISTS `$name`;\n";
        $out .= "CREATE TABLE `$name` ($ddl) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n";
        foreach ($rows as $r) {
            $colNames = array_map(fn($c) => "`$c`", array_keys($r));
            $vals = array_map($esc, array_values($r));
            $out .= "INSERT INTO `$name` (" . implode(',', $colNames) . ") VALUES (" . implode(',', $vals) . ");\n";
        }
        $out .= "\n";
    }
    $out .= "COMMIT;\n";
    $out .= "SET FOREIGN_KEY_CHECKS = 1;\n";
    return $out;
}

/* SQLite schema (default, portable single-file). */
function db_create_schema_sqlite(): void {
    $db = db();
    $db->exec('CREATE TABLE IF NOT EXISTS admins (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT UNIQUE NOT NULL,
        password_hash TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS companies (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid TEXT NOT NULL,
        name TEXT NOT NULL,
        slug TEXT UNIQUE NOT NULL,
        created_at TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS settings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        skey TEXT NOT NULL,
        svalue TEXT,
        UNIQUE(company_id, skey)
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS payment_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        token TEXT UNIQUE NOT NULL,
        title TEXT NOT NULL,
        amount REAL NOT NULL,
        currency TEXT NOT NULL DEFAULT "USD",
        active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid TEXT NOT NULL,
        company_id INTEGER NOT NULL,
        link_id INTEGER,
        gateway TEXT NOT NULL,
        amount REAL NOT NULL,
        currency TEXT NOT NULL,
        status TEXT NOT NULL,
        txn_id TEXT,
        customer_email TEXT,
        customer_name TEXT,
        error_message TEXT,
        raw TEXT,
        created_at TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS webhook_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        gateway TEXT NOT NULL,
        event_id TEXT NOT NULL,
        received_at TEXT NOT NULL,
        UNIQUE(company_id, gateway, event_id)
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS webhook_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL DEFAULT 0,
        gateway TEXT NOT NULL,
        event_type TEXT,
        event_id TEXT,
        status TEXT NOT NULL,
        note TEXT,
        received_at TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS documents (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_uid TEXT NOT NULL,
        company_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        doc_number TEXT NOT NULL,
        pdf_path TEXT,
        created_at TEXT NOT NULL
    )');
    // Atomic per-company / per-type document sequence (never derived from COUNT(*)).
    $db->exec('CREATE TABLE IF NOT EXISTS doc_counters (
        company_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        seq INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (company_id, type)
    )');

    // Idempotent column migrations (SQLite has no ADD COLUMN IF NOT EXISTS).
    add_column_if_missing('companies', 'address', 'TEXT');
    add_column_if_missing('companies', 'niche', "TEXT DEFAULT 'digital'"); // digital | ticket | car (lib/niches.php)
    add_column_if_missing('companies', 'phone', 'TEXT');
    add_column_if_missing('companies', 'email', 'TEXT');
    add_column_if_missing('companies', 'logo', 'TEXT');
    add_column_if_missing('companies', 'services', 'TEXT');
    add_column_if_missing('companies', 'enabled', 'INTEGER DEFAULT 1');
    add_column_if_missing('companies', 'hold_amount', 'REAL DEFAULT 0');
    add_column_if_missing('companies', 'hold_platform', 'TEXT');
    add_column_if_missing('payment_links', 'description', 'TEXT');
    add_column_if_missing('payment_links', 'open_amount', 'INTEGER DEFAULT 0');
    add_column_if_missing('orders', 'customer_phone', 'TEXT');
    add_column_if_missing('orders', 'billing_json', 'TEXT');
    add_column_if_missing('orders', 'invoice_no', 'TEXT');
    add_column_if_missing('orders', 'invoice_pdf', 'TEXT');
    add_column_if_missing('orders', 'receipt_pdf', 'TEXT');
    add_column_if_missing('orders', 'feedback_text', 'TEXT');
    add_column_if_missing('orders', "feedback_emailed", 'INTEGER DEFAULT 0');
    add_column_if_missing('orders', "docs_emailed", 'INTEGER DEFAULT 0');
    add_column_if_missing('orders', "docs_emailed_at", 'TEXT');
    add_column_if_missing('orders', "threeds_status", 'TEXT');
    add_column_if_missing('orders', 'card_last4', 'TEXT');
    add_column_if_missing('orders', 'card_first6', 'TEXT');
    add_column_if_missing('orders', 'card_exp', 'TEXT');
    add_column_if_missing('orders', 'card_brand', 'TEXT');
    add_column_if_missing('payment_links', 'pay_method', "TEXT DEFAULT 'all'");
    add_column_if_missing('payment_links', 'passcode_on', 'INTEGER DEFAULT 0');
    add_column_if_missing('payment_links', 'passcode', 'TEXT');
    add_column_if_missing('orders', 'items_json', 'TEXT');
    add_column_if_missing('orders', 'refund_txn', 'TEXT');
    add_column_if_missing('orders', 'refund_txns', 'TEXT');
    add_column_if_missing('orders', 'refunded_amount', "TEXT DEFAULT '0'");
    add_column_if_missing('orders', 'refunded_at', 'TEXT');
    add_column_if_missing('orders', 'feedback_meta', 'TEXT');
    add_column_if_missing('orders', 'feedback_signature', 'TEXT');
    add_column_if_missing('orders', 'checkout_ctx', 'TEXT');
    add_column_if_missing('orders', 'pay_nonce', 'TEXT');
    // Chargeback / PayPal dispute details (captured from CUSTOMER.DISPUTE webhooks).
    add_column_if_missing('orders', 'dispute_reason', 'TEXT');
    add_column_if_missing('orders', 'dispute_stage', 'TEXT');
    add_column_if_missing('orders', 'dispute_status', 'TEXT');
    add_column_if_missing('orders', 'dispute_due', 'TEXT');
    add_column_if_missing('orders', 'dispute_id', 'TEXT');
    add_column_if_missing('orders', 'dispute_opened_at', 'TEXT');
    add_column_if_missing('orders', 'dispute_responded_at', 'TEXT');
    add_column_if_missing('orders', 'dispute_outcome', 'TEXT');
    // Staff personal payment links: a link can carry a prefix (sales through it are
    // tagged to that prefix automatically) and the staff user who owns it.
    add_column_if_missing('payment_links', 'prefix_id', 'INTEGER');
    add_column_if_missing('payment_links', 'staff_id', 'INTEGER');
    add_column_if_missing('orders', 'prefix_id', 'INTEGER');
    add_column_if_missing('orders', 'alerted_at', 'TEXT'); // phone alert fired for this sale (once)
    add_column_if_missing('orders', 'fulfil_lock', 'TEXT'); // lease: one fulfilment run at a time per order
    // Multiple gateway accounts per company (lib/gwaccounts.php): which account a link / order uses.
    add_column_if_missing('payment_links', 'gw_account_id', 'INTEGER DEFAULT 0');
    add_column_if_missing('payment_links', 'link_kind', "TEXT DEFAULT 'general'"); // General (as before) or Specific (fixed price only) tab
    add_column_if_missing('payment_links', 'expired_at', 'TEXT');     // Specific links are one-time: set when paid
    add_column_if_missing('payment_links', 'paid_order_uid', 'TEXT'); // the order that paid (and expired) it
    add_column_if_missing('orders', 'gw_account_id', 'INTEGER DEFAULT 0');
    add_column_if_missing('orders', 'gw_account_name', 'TEXT'); // "Billing name · Merchant" at payment time (survives account deletion)
    add_column_if_missing('orders', 'fee_amount', 'REAL');      // gateway fee (PayPal: paypal_fee from the capture)
    add_column_if_missing('orders', 'net_amount', 'REAL');      // what the gateway actually paid out (gross - fee)
    add_column_if_missing('orders', 'retry_group', 'INTEGER');  // same purchase by the same customer (email / phone / name+card), see retry_groups_refresh()
    add_column_if_missing('orders', 'hold_released_at', 'TEXT'); // PayPal held the payment (review) and released it at this time
    add_column_if_missing('orders', 'fx_usd', 'REAL');     // non-USD sale: USD per 1 unit (PayPal's conversion, else the day's market rate)
    add_column_if_missing('orders', 'fx_source', 'TEXT'); // 'paypal' | 'market'
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_retry_group ON orders(retry_group)');
    $db->exec('CREATE TABLE IF NOT EXISTS finance_cache (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, ckey TEXT NOT NULL, payload TEXT, fetched_at TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_finance_cache ON finance_cache(company_id, ckey)');
    // PayPal disputes seen by the chargeback monitor (lib/disputes.php), incl. ones with no FARE PAY sale.
    // PayPal Direct Customers: paid straight into the company's PayPal account (not through FARE PAY). Never part of revenue.
    $db->exec('CREATE TABLE IF NOT EXISTS pp_direct (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid TEXT NOT NULL UNIQUE, company_id INTEGER NOT NULL, txn_id TEXT NOT NULL, event_code TEXT, pp_status TEXT, status TEXT,
        amount REAL, fee REAL, currency TEXT, paid_at TEXT, pp_updated_at TEXT,
        payer_name TEXT, payer_email TEXT, payer_id TEXT, payer_verified INTEGER, address_confirmed INTEGER, payer_country TEXT, phone TEXT, address_json TEXT,
        subject TEXT, note TEXT, items_pp TEXT, items_json TEXT, invoice_ref TEXT, protection TEXT, instrument TEXT,
        refunded_amount REAL DEFAULT 0, refunded_at TEXT, dispute_state TEXT, adj_json TEXT, hidden INTEGER DEFAULT 0, raw TEXT,
        docs_at TEXT, docs_stale INTEGER DEFAULT 0, docs_error TEXT, invoice_no TEXT, receipt_no TEXT, completion_text TEXT,
        sent_at TEXT, sent_to TEXT, created_at TEXT, updated_at TEXT,
        UNIQUE(company_id, txn_id)
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_pp_direct_company ON pp_direct(company_id, paid_at)');
    add_column_if_missing('pp_direct', 'lock_at', 'TEXT'); // documents being built (3-minute lease)
    add_column_if_missing('pp_direct', 'is_new', 'INTEGER DEFAULT 0'); // red bell until the admin opens it
    add_column_if_missing('pp_direct', 'docs_try_at', 'TEXT'); // last failed document build (retried after an hour)
    // Bank name + last 4 digits of each PayPal withdrawal, read from PayPal's transfer e-mails (the API does not return them).
    // Updates feed (lib/updates.php): withdrawals, money sent, Working Capital, chargebacks, direct PayPal payments.
    $db->exec('CREATE TABLE IF NOT EXISTS pl_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, kind TEXT NOT NULL, ref TEXT NOT NULL, title TEXT, detail TEXT, amount REAL, currency TEXT, state TEXT, url TEXT, happened_at TEXT, seen INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT, UNIQUE(company_id, kind, ref))');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upd_seen ON pl_updates(seen)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upd_at ON pl_updates(happened_at)');
    $db->exec('CREATE TABLE IF NOT EXISTS pp_bank_mail (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, txn_id TEXT NOT NULL, bank TEXT, last4 TEXT, amount REAL, currency TEXT, mail_at TEXT, created_at TEXT, UNIQUE(company_id, txn_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS paypal_disputes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        dispute_id TEXT NOT NULL,
        order_uid TEXT, txn_ids TEXT, buyer_name TEXT, reason TEXT, status TEXT, stage TEXT,
        amount REAL, currency TEXT, due TEXT, outcome TEXT, opened_at TEXT, updated_at TEXT,
        synced_at TEXT, alerted_at TEXT, note TEXT,
        UNIQUE(company_id, dispute_id)
    )');
    add_column_if_missing('paypal_disputes', 'evidence_count', 'INTEGER DEFAULT 0'); // documents the seller sent to PayPal
    add_column_if_missing('paypal_disputes', 'evidence_at', 'TEXT');
    add_column_if_missing('paypal_disputes', 'evidence_checked', 'TEXT');
    foreach (['evidence_json', 'outcome_code', 'outcome_reason', 'channel'] as $c) add_column_if_missing('paypal_disputes', $c, 'TEXT'); // files sent to PayPal + its decision
    // Payment links sent to one customer (lib/linksends.php) + their timeline events.
    $db->exec('CREATE TABLE IF NOT EXISTS link_sends (
        id INTEGER PRIMARY KEY AUTOINCREMENT, uid TEXT NOT NULL UNIQUE, company_id INTEGER NOT NULL,
        base_link_id INTEGER, link_id INTEGER, kind TEXT, customer_name TEXT, customer_email TEXT,
        title TEXT, description TEXT, amount REAL DEFAULT 0, open_amount INTEGER DEFAULT 0, currency TEXT,
        via TEXT, mail_id INTEGER DEFAULT 0, emailed_at TEXT, email_count INTEGER DEFAULT 0,
        bounced_at TEXT, bounce_reason TEXT, open_count INTEGER DEFAULT 0, first_open_at TEXT, last_open_at TEXT,
        view_count INTEGER DEFAULT 0, first_view_at TEXT, last_view_at TEXT, created_at TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ls_company ON link_sends(company_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ls_link ON link_sends(link_id)');
    add_column_if_missing('link_sends', 'staff_id', 'INTEGER'); // staff user who sent it (null = admin)
    add_column_if_missing('link_sends', 'short_code', 'TEXT'); // short backup address /go/K7M2QX (works from Spam / Junk)
    add_column_if_missing('link_sends', 'outside', 'INTEGER DEFAULT 0'); // 1 = Specific link shared outside the panel, 2 = removed from the list
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_ls_short ON link_sends(short_code)');
    $db->exec('CREATE TABLE IF NOT EXISTS link_send_events (id INTEGER PRIMARY KEY AUTOINCREMENT, send_id INTEGER NOT NULL, type TEXT NOT NULL, at TEXT NOT NULL, note TEXT, ref TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_lse_send ON link_send_events(send_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS cb_alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NOT NULL, provider TEXT, kind TEXT NOT NULL, alert_type TEXT, order_uid TEXT, gateway TEXT, amount REAL, currency TEXT, refund_amount REAL, refund_txn TEXT, card_last4 TEXT, customer TEXT, customer_email TEXT, case_ref TEXT, fee REAL, source TEXT, mail_uid TEXT, subject TEXT, detail TEXT, match_note TEXT, received_at TEXT, created_at TEXT, notified_at TEXT, notified_kind TEXT, seen_at TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cba_company ON cb_alerts(company_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cba_order ON cb_alerts(order_uid)');
    // General links are always "customer enters the amount": older fixed-price General links move to Specific.
    $db->exec("UPDATE payment_links SET link_kind='specific' WHERE COALESCE(link_kind,'general')='general' AND COALESCE(open_amount,0)=0");
    $db->exec('CREATE TABLE IF NOT EXISTS gateway_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        provider TEXT NOT NULL,
        label TEXT,
        merchant TEXT,
        created_at TEXT
    )');

    // Outgoing mail queue (retries + stats + REST/cron drain)
    $db->exec('CREATE TABLE IF NOT EXISTS mail_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        to_email TEXT NOT NULL,
        to_name TEXT,
        subject TEXT,
        body_html TEXT,
        attachments_json TEXT,
        status TEXT NOT NULL DEFAULT "queued",
        attempts INTEGER NOT NULL DEFAULT 0,
        max_attempts INTEGER NOT NULL DEFAULT 3,
        last_error TEXT,
        next_attempt_at TEXT,
        created_at TEXT,
        sent_at TEXT
    )');
    add_column_if_missing('mail_queue', 'from_name', 'TEXT');
    add_column_if_missing('mail_queue', 'thread_key', 'TEXT');
    add_column_if_missing('mail_queue', 'sent_via', 'TEXT');

    $db->exec('CREATE TABLE IF NOT EXISTS prefixes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        code TEXT NOT NULL,
        label TEXT,
        created_at TEXT,
        UNIQUE(company_id, code)
    )');

    add_column_if_missing('prefixes', 'deleted', 'INTEGER DEFAULT 0');

    $db->exec('CREATE TABLE IF NOT EXISTS customer_prefixes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        company_id INTEGER NOT NULL,
        customer_email TEXT NOT NULL,
        prefix_id INTEGER,
        UNIQUE(company_id, customer_email)
    )');

    // Restricted staff users (scoped read-only access to assigned companies + prefixes)
    $db->exec('CREATE TABLE IF NOT EXISTS staff_users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL COLLATE NOCASE UNIQUE,
        password_hash TEXT NOT NULL,
        name TEXT,
        enabled INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS staff_companies (
        staff_id INTEGER NOT NULL,
        company_id INTEGER NOT NULL,
        PRIMARY KEY (staff_id, company_id)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS staff_prefixes (
        staff_id INTEGER NOT NULL,
        prefix_id INTEGER NOT NULL,
        PRIMARY KEY (staff_id, prefix_id)
    )');
    // Staff IP restriction: approved sign-in addresses per staff user (lib/staffip.php)
    add_column_if_missing('staff_users', 'ip_restrict', 'INTEGER NOT NULL DEFAULT 0');
    $db->exec('CREATE TABLE IF NOT EXISTS staff_ips (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        staff_id INTEGER NOT NULL,
        ip TEXT NOT NULL,
        label TEXT,
        enabled INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_staff_ips ON staff_ips(staff_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS login_blocks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        staff_id INTEGER NOT NULL,
        username TEXT,
        ip TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        first_at TEXT NOT NULL,
        last_at TEXT NOT NULL,
        notified_at TEXT,
        user_agent TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_login_blocks ON login_blocks(staff_id, ip)');

    // Admin password-reset tokens (hashed, single-use, expiring)
    $db->exec('CREATE TABLE IF NOT EXISTS password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        expires_at INTEGER NOT NULL,
        used_at INTEGER,
        created_at INTEGER NOT NULL
    )');

    // Hot-path indexes so lookups stay fast as data grows (idempotent).
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_uid ON orders(uid)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_company ON orders(company_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_link ON orders(link_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_docs_order ON documents(order_uid)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_docs_company ON documents(company_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mq_status ON mail_queue(status)');
}

/* Shared seeding (driver-agnostic; uses prepared statements + setting helpers). */
function db_seed(): void {
    $db = db();

    // Seed the temporary admin login (idempotent).
    $count = (int)$db->query('SELECT COUNT(*) FROM admins')->fetchColumn();
    if ($count === 0) {
        $stmt = $db->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)');
        $stmt->execute(['admin', password_hash('Admin@123', PASSWORD_DEFAULT)]);
    }

    // Seed the default Emergent Universal LLM key if none is configured yet (idempotent).
    if (trim((string)global_get('emergent_llm_key', '')) === '') {
        global_set('emergent_llm_key', 'sk-emergent-7E4251f0235F40dA13');
    }

    // Seed the default Gmail SMTP + company mailbox (IMAP) config (idempotent-if-unset).
    seed_default_mail();
}

/**
 * Idempotently seed the default Gmail SMTP sending credentials (global) only.
 * Company mailboxes (IMAP) are intentionally NOT pre-filled - each company's
 * inbox must be configured by the admin with their own webmail credentials.
 */
/* Gmail app password from SMTP_PASSWORD: the 16 letters, even if a label or the address was saved with it. */
function smtp_env_app_password(): string {
    $v = app_env('SMTP_PASSWORD');
    return preg_match('/([a-z]{4})\s*([a-z]{4})\s*([a-z]{4})\s*([a-z]{4})\s*$/', $v, $m) ? $m[1] . $m[2] . $m[3] . $m[4] : str_replace(' ', '', $v);
}

function seed_default_mail(): void {
    $GMAIL_USER = app_env('SMTP_EMAIL');
    $GMAIL_APP_PASS = smtp_env_app_password();

    // --- Global outgoing SMTP defaults (for sending receipts/invoices) ---
    if (trim((string)global_get('smtp_user', '')) === '' && $GMAIL_USER !== '' && $GMAIL_APP_PASS !== '') {
        global_set('smtp_host', 'smtp.gmail.com');
        global_set('smtp_port', '587');
        global_set('smtp_secure', 'tls');
        global_set('smtp_user', $GMAIL_USER);
        global_set('smtp_pass', $GMAIL_APP_PASS);
        global_set('smtp_from_email', $GMAIL_USER);
        global_set('smtp_reply_to', $GMAIL_USER);
        global_set('smtp_from_name', '' . brand_name() . '');
        global_set('smtp_enabled', '1');
    }
    // NOTE: no per-company IMAP mailbox is seeded - the Company Mailbox fields
    // start empty so each company can connect its own Namecheap/Hostinger/Spacemail/etc.
}

/* ---------- Settings (per company key/value, secrets encrypted) ---------- */
$GLOBALS['__SECRET_KEYS'] = [
    'authnet_transaction_key_test', 'authnet_transaction_key_live',
    'authnet_signature_key_test', 'authnet_signature_key_live',
    'nmi_security_key_test', 'nmi_security_key_live',
    'paypal_secret_test', 'paypal_secret_live',
    'nmi_password_test', 'nmi_password_live',
    'stripe_sk_test', 'stripe_sk_live',
    'stripe_whsec_test', 'stripe_whsec_live',
    'qb_client_secret_test', 'qb_client_secret_live',
    'qb_access_token_test', 'qb_access_token_live',
    'qb_refresh_token_test', 'qb_refresh_token_live',
    'custom_secret_test', 'custom_secret_live',
    'cba_cb911_api_pass', 'cba_cb911_api_token',
    'smtp_pass', 'smtp_fb_pass',
    'imap_pass',
];

/* Number of invoice line items to generate for a given order total (amount tiers):
 *   $1 - $100     -> 2 services
 *   $100 - $200   -> 4 services
 *   $200 - $500   -> 7 services
 *   $500 - $1000  -> 9 services
 *   above $1000   -> 10 services
 */
function services_count_for_amount(float $total): int {
    // One service per $100 band: $1-100 -> 1, $100-200 -> 2, ... up to $900-1000 -> 10.
    // $1000 and anything above is capped at 10 services.
    $n = (int)ceil($total / 100);
    if ($n < 1)  $n = 1;
    if ($n > 10) $n = 10;
    return $n;
}

/* Cryptographically-strong Fisher-Yates shuffle (uses random_int, so it does not
 * depend on the process RNG seed - every call yields a genuinely different order). */
function secure_shuffle(array $a): array {
    for ($i = count($a) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
    }
    return $a;
}

/* Pick a random subset of the company's services (count driven by the amount tier)
 * and split an amount into line items that sum exactly to the total. A different,
 * unique combination is chosen on every call.
 * Returns [['name'=>..,'amount'=>..], ...] */
function services_line_items(string $servicesRaw, float $total, string $fallbackTitle, bool $useAll = false): array {
    $list = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', (string)$servicesRaw))));
    if (!$list) return [['name' => $fallbackTitle, 'amount' => $total]];
    $list = secure_shuffle($list); // randomise WHICH services appear (unique per order)
    $k = min(count($list), services_count_for_amount($total));
    if ($k < 1) $k = 1;
    $chosen = array_slice($list, 0, $k);
    $chosen = secure_shuffle($chosen); // randomise the ORDER they are listed in too
    $k = count($chosen);
    // random weights so the per-line amounts differ every time as well
    $weights = [];
    $sum = 0.0;
    foreach ($chosen as $c) { $w = random_int(10, 100) / 100; $weights[] = $w; $sum += $w; }
    $items = [];
    $acc = 0.0;
    foreach ($chosen as $i => $name) {
        if ($i === $k - 1) { $amt = round($total - $acc, 2); }
        else { $amt = round($total * ($weights[$i] / $sum), 2); $acc += $amt; }
        if ($amt < 0) $amt = 0.0;
        $items[] = ['name' => $name, 'amount' => $amt];
    }
    return $items;
}

/* Invoice line items for an order: always a random selection from the company's
 * service list (defined in the company Overview), with the number of services
 * determined by the order amount tier (see services_count_for_amount). */
function order_line_items(array $company, array $link, float $amount): array {
    // Ticket Booking / Car Rental: the payment link itself is the item (title, description under it).
    if (niche_is_booking(company_niche($company))) {
        $it = ['name' => trim((string)($link['title'] ?? '')) ?: 'Payment', 'amount' => round($amount, 2)];
        if (trim((string)($link['description'] ?? '')) !== '') $it['description'] = trim((string)$link['description']);
        return [$it];
    }
    return services_line_items((string)($company['services'] ?? ''), $amount, (string)($link['title'] ?? 'Payment'));
}

function add_column_if_missing(string $table, string $col, string $def): void {
    // MySQL schema is created complete up front (db_create_schema_mysql), so no ALTERs.
    if (db_is_mysql()) return;
    $cols = db()->query("PRAGMA table_info($table)")->fetchAll();
    foreach ($cols as $c) { if (($c['name'] ?? '') === $col) return; }
    db()->exec("ALTER TABLE $table ADD COLUMN $col $def");
}

/* Global (non company-scoped) settings live under company_id = 0 */
function global_get(string $key, ?string $default = null): ?string { return setting_get(0, $key, $default); }
function global_set(string $key, ?string $value): void { setting_set(0, $key, $value); }

function is_secret_key(string $key): bool {
    // Extra gateway accounts store the same keys under an "a{id}:" prefix (lib/gwaccounts.php).
    return in_array(preg_replace('/^a\d+:/', '', $key), $GLOBALS['__SECRET_KEYS'], true);
}

/* Driver-aware "insert or ignore" prefix (includes INTO). */
function sql_insert_ignore(): string {
    return db_is_mysql() ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
}

function setting_get(int $companyId, string $key, ?string $default = null): ?string {
    $stmt = db()->prepare('SELECT svalue FROM settings WHERE company_id = ? AND skey = ?');
    $stmt->execute([$companyId, $key]);
    $row = $stmt->fetch();
    if ($row === false) return $default;
    $val = $row['svalue'];
    if ($val === null) return $default;
    return is_secret_key($key) ? dec($val) : $val;
}

function setting_set(int $companyId, string $key, ?string $value): void {
    $store = ($value !== null && is_secret_key($key)) ? enc($value) : $value;
    $sql = db_is_mysql()
        ? 'INSERT INTO settings (company_id, skey, svalue) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)'
        : 'INSERT INTO settings (company_id, skey, svalue) VALUES (?, ?, ?)
            ON CONFLICT(company_id, skey) DO UPDATE SET svalue = excluded.svalue';
    db()->prepare($sql)->execute([$companyId, $key, $store]);
}

/* ---------- Company helpers ---------- */
function company_by_slug(string $slug): ?array {
    $stmt = db()->prepare('SELECT * FROM companies WHERE slug = ?');
    $stmt->execute([$slug]);
    $r = $stmt->fetch();
    return $r === false ? null : $r;
}
function company_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT * FROM companies WHERE id = ?');
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r === false ? null : $r;
}

/* ---------- Gateway config resolution for a company ---------- */
function company_mode(int $cid): string {
    return setting_get($cid, 'gw_mode', 'test') === 'live' ? 'live' : 'test';
}

/* Provider of the company's DEFAULT card account (used by "Any gateway" links and summaries). */
function card_provider(int $cid): string {
    $d = gw_default_account($cid);
    if ($d) return (string)$d['provider'];
    $p = setting_get($cid, 'card_provider', 'authnet');
    return in_array($p, ['authnet', 'nmi', 'stripe', 'quickbooks', 'custom'], true) ? $p : 'authnet';
}
/* Merchant / Company Name as it appears on card statements, billing notes and terms for ONE
 * card provider (each provider can bill under a different name). Defaults to the active
 * provider; falls back to the legacy single card_business_name. */
function card_business_name(int $cid, string $provider = '', int $acct = 0): string {
    if ($acct > 0) { $n = trim((string)(gw_account_get($cid, $acct)['label'] ?? '')); if ($n !== '') return $n; }
    if ($acct <= 0) { $d = gw_default_account($cid); if ($d && ($provider === '' || $d['provider'] === $provider)) { $n = trim((string)$d['label']); if ($n !== '') return $n; } }
    return trim((string)setting_get($cid, 'card_business_name', ''));
}
function is_card_provider(string $g): bool { return in_array($g, ['authnet', 'nmi', 'stripe', 'quickbooks', 'custom'], true); }

/* True when at least one card account has complete credentials for its own mode. */
function card_configured(int $cid): bool {
    return count(configured_card_gateway_accounts($cid)) > 0;
}

function paypal_configured(int $cid): bool {
    $mode = company_mode($cid);
    return trim((string)setting_get($cid, 'paypal_client_id_' . $mode, '')) !== ''
        && trim((string)setting_get($cid, 'paypal_secret_' . $mode, '')) !== '';
}

function card_enabled(int $cid): bool { return setting_get($cid, 'card_enabled', '0') === '1'; }
function paypal_enabled(int $cid): bool { return setting_get($cid, 'paypal_enabled', '0') === '1'; }

function card_active(int $cid): bool { return card_enabled($cid) && card_configured($cid); }
function paypal_active(int $cid): bool { return paypal_enabled($cid) && paypal_configured($cid); }
