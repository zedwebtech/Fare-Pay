#!/bin/bash
# Build the UPDATE ZIP for an existing live site: all code + assets + vendor, but NO data/ folder,
# so extracting it over the live site never touches the live database, secret.key or PDFs.
set -e
cd /app
STAMP=$(date +%Y%m%d-%H%M%S)
STAGE=$(mktemp -d)
mkdir -p "$STAGE/database"
cp database/README-IMPORT.txt database/db.config.php.example "$STAGE/database/" 2>/dev/null || true
cp -r .htaccess README-DEPLOY.md bootstrap.php composer.json index.php manifest.webmanifest router.php sw.js tailwind.config.js assets controllers lib scripts vendor views "$STAGE/"
rm -rf "$STAGE/assets/node_modules" "$STAGE/scripts/qa_checkout_setup.php" "$STAGE/scripts/qa_paypal_setup.php"
find "$STAGE/vendor/dompdf/dompdf/lib/fonts" \( -name '*.ufm.json' -o -name '*.afm.json' -o -name 'installed-fonts.json' \) -delete
cat > "$STAGE/UPDATE-README.txt" <<'TXT'
FARE PAY - update package (code only)
====================================
This ZIP contains the new program files only. It has NO data/ folder, so your live database
(data/paylink.sqlite), data/secret.key, data/db.config.php and generated PDFs are never replaced.

1. On the live site open Admin -> Backup -> "Download Full Project" and keep that ZIP (safety copy).
2. cPanel -> File Manager -> your site folder (usually public_html).
3. Upload this ZIP there and choose Extract. Allow it to overwrite the existing files.
   Do NOT delete the data/ folder.
4. Open https://YOUR-DOMAIN/admin and log in as usual. The database is upgraded automatically
   on the first page view; all companies, links, payments and keys stay as they are.
TXT
NAME="fare-pay-update-$STAMP-$(head -c4 /dev/urandom | od -An -tx1 | tr -d ' \n').zip"
mkdir -p /app/download
( cd "$STAGE" && zip -qr -9 "/app/download/$NAME" . -x "*.DS_Store" )
rm -rf "$STAGE"
ls -la "/app/download/$NAME"
unzip -l "/app/download/$NAME" | tail -1
echo "/download/$NAME"
