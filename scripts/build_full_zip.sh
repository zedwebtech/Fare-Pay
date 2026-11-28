#!/bin/bash
# Build the FULL PROJECT ZIP (same layout as the user's original ZIP): code + vendor + assets
# + data/paylink.sqlite + data/secret.key. The database is taken from SOURCE_DB (default: the user's
# own uploaded database in git commit db11a84), upgraded to the current schema and compacted
# losslessly (VACUUM INTO). No generated PDFs - the app re-creates them on demand with the same numbers.
set -e
cd /app
SRC_COMMIT=${SRC_COMMIT:-db11a84}
STAMP=$(date +%Y%m%d-%H%M%S)
STAGE=$(mktemp -d)
mkdir -p "$STAGE/data" "$STAGE/database"
cp database/README-IMPORT.txt database/db.config.php.example "$STAGE/database/" 2>/dev/null || true
cp -r .htaccess README-DEPLOY.md bootstrap.php composer.json index.php manifest.webmanifest router.php sw.js tailwind.config.js assets controllers lib scripts vendor views "$STAGE/"
rm -rf "$STAGE/assets/node_modules" "$STAGE/scripts/qa_checkout_setup.php" "$STAGE/scripts/qa_paypal_setup.php"
find "$STAGE/vendor/dompdf/dompdf/lib/fonts" \( -name '*.ufm.json' -o -name '*.afm.json' -o -name 'installed-fonts.json' \) -delete
git show "$SRC_COMMIT:data/paylink.sqlite" > "$STAGE/data/source.sqlite"
git show "$SRC_COMMIT:data/secret.key" > "$STAGE/data/secret.key"
cp "$STAGE/data/source.sqlite" "$STAGE/data/paylink.sqlite"
# Upgrade the copy to the current schema with the new code (same thing the site does on first load).
( cd "$STAGE" && php -r 'require "bootstrap.php"; db()->exec("PRAGMA wal_checkpoint(TRUNCATE)"); echo "schema v", db()->query("PRAGMA user_version")->fetchColumn(), "\n";' )
php -r '$d=new PDO("sqlite:".$argv[1]); $d->exec("PRAGMA wal_checkpoint(TRUNCATE)"); $d->exec("VACUUM INTO ".$d->quote($argv[2])); $n=new PDO("sqlite:".$argv[2]); $n->exec("PRAGMA journal_mode=DELETE"); $n->exec("PRAGMA user_version=".(int)$d->query("PRAGMA user_version")->fetchColumn()); echo "integrity: ", $n->query("PRAGMA integrity_check")->fetchColumn(), "\n";' "$STAGE/data/paylink.sqlite" "$STAGE/data/clean.sqlite"
mv "$STAGE/data/clean.sqlite" "$STAGE/data/paylink.sqlite"
rm -f "$STAGE/data/paylink.sqlite-wal" "$STAGE/data/paylink.sqlite-shm" "$STAGE"/data/.schema-v*.ok
rm -rf "$STAGE/data/cache" "$STAGE/data/docs"
# Proof of no data loss: every table of the source database must have the same rows in the shipped one.
python3 - "$STAGE/data/source.sqlite" "$STAGE/data/paylink.sqlite" <<'PY'
import sqlite3, sys, hashlib
a = sqlite3.connect(sys.argv[1]); b = sqlite3.connect(sys.argv[2])
bad = 0
for (t,) in a.execute("select name from sqlite_master where type='table' and name not like 'sqlite_%'"):
    ca = [r[1] for r in a.execute(f'pragma table_info("{t}")')]
    sel = ','.join(f'"{c}"' for c in ca)
    ra = sorted(map(repr, a.execute(f'select {sel} from "{t}"'))); rb = sorted(map(repr, b.execute(f'select {sel} from "{t}"')))
    ok = ra == rb
    bad += not ok
    print(('OK  ' if ok else 'DIFF'), t, len(ra), '->', len(rb))
print('paid:', b.execute("select count(*), round(sum(amount),2) from orders where status='paid'").fetchone())
sys.exit(1 if bad else 0)
PY
rm -f "$STAGE/data/source.sqlite"
cat > "$STAGE/HOW-TO-INSTALL.txt" <<'TXT'
FARE PAY - full project with your data
=====================================
This ZIP is the complete site WITH your database (data/paylink.sqlite) and key (data/secret.key):
all companies, payment links, transactions, customers, chargebacks, emails, users and documents.

1. cPanel -> File Manager -> your site folder (usually public_html). Turn on "Show Hidden Files".
2. DELETE the existing "data" folder there (it only holds the empty database the site created).
   If a file data/db.config.php exists it is deleted with it - the site then uses this ZIP's database.
3. Upload this ZIP, choose Extract, allow it to overwrite all files.
4. Right-click the new "data" folder -> Change Permissions -> 755 (or 775).
5. Open https://YOUR-DOMAIN/admin and log in with your usual admin account.
   Dashboard: 688 paid transactions, $91,082.26 revenue in November.
PDF documents (invoices, receipts, letters...) are created again automatically with the same numbers
the first time each one is opened or downloaded.
TXT
NAME="fare-pay-project-$STAMP-$(head -c4 /dev/urandom | od -An -tx1 | tr -d ' \n').zip"
mkdir -p /app/download
: > "$STAGE/data/.fresh-db"
( cd "$STAGE" && zip -q -9 "/app/download/$NAME" data/.fresh-db && zip -qr -9 "/app/download/$NAME" . -x "*.DS_Store" -x "data/.fresh-db" )
rm -rf "$STAGE"
ls -la "/app/download/$NAME"
unzip -l "/app/download/$NAME" | tail -1
echo "/download/$NAME"
