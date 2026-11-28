#!/bin/bash
# Build a compact project ZIP: live SQLite (all business data, only the regenerable PayPal report cache cleared)
# + secret key + code + vendor; no caches/logs/generated PDFs/old SQL dumps/tests.
set -e
cd /app
STAMP=$(date +%Y%m%d-%H%M%S)
STAGE=$(mktemp -d)
mkdir -p "$STAGE/data" "$STAGE/database"
php -r 'require "/app/bootstrap.php"; $dst = $argv[1]; db()->exec("VACUUM INTO " . db()->quote($dst)); $c = new PDO("sqlite:" . $dst); $c->exec("DELETE FROM finance_cache"); $c->exec("VACUUM"); echo "db ok\n";' "$STAGE/data/paylink.sqlite" 2>&1 | grep -v Deprecated
cp data/secret.key "$STAGE/data/" 2>/dev/null || true
cp database/README-IMPORT.txt database/db.config.php.example "$STAGE/database/" 2>/dev/null || true
cp -r .htaccess README-DEPLOY.md bootstrap.php composer.json index.php manifest.webmanifest router.php sw.js tailwind.config.js assets controllers lib scripts vendor views "$STAGE/"
rm -rf "$STAGE/assets/node_modules" "$STAGE/lib/data/"*.dat  # the BIN lookup ships as compact packs (lib/bins.php expands them)
HASH=$(sha1sum "$STAGE/data/paylink.sqlite" | cut -c1-8)
NAME="fare-pay-project-$STAMP-$HASH.zip"
mkdir -p /app/download
find "$STAGE/vendor/dompdf/dompdf/lib/fonts" -name '*.ufm.json' -o -name '*.afm.json' -o -name 'installed-fonts.json' | xargs rm -f  # dompdf rebuilds these metric caches itself
# zopfli deflate = standard ZIP, ~5% smaller than zip -9; plain zip -9 if python/zopfli is missing
python3 scripts/zip_zopfli.py "$STAGE" "/app/download/$NAME" 2>/dev/null || { rm -f "/app/download/$NAME"; ( cd "$STAGE" && zip -qr -9 "/app/download/$NAME" . -x "*.DS_Store" ); }
rm -rf "$STAGE"
ls -la "/app/download/$NAME"
unzip -l "/app/download/$NAME" | tail -1
echo "/download/$NAME"
