#!/bin/bash
# Preview server launcher: after a pod restart PHP and its extensions (PDO, mbstring, curl ...) are wired up
# a few seconds after supervisor starts us. A server started too early keeps running WITHOUT them and
# answers every page with an empty 500 - so wait until PHP has everything the app needs.
cd /app
PHP=""
for i in $(seq 1 300); do
  for c in /usr/bin/php /usr/local/bin/php /etc/alternatives/php /usr/bin/php8.2 /usr/bin/php8.3; do
    if [ -x "$c" ] && "$c" -r 'foreach (["pdo_sqlite","mbstring","curl","openssl","json","dom","gd","zip","fileinfo","iconv"] as $e) if (!extension_loaded($e)) exit(1);' >/dev/null 2>&1; then PHP="$c"; break; fi
  done
  [ -n "$PHP" ] && break
  sleep 1
done
if [ -z "$PHP" ]; then echo "php with the required extensions not found after 300s" >&2; exit 1; fi
sleep 2 # let the last extension links settle
( "$PHP" -S 127.0.0.1:9099 /app/scripts/mock_gateway.php > /tmp/mock_gw.log 2>&1 & )
exec env PHP_CLI_SERVER_WORKERS=10 "$PHP" -S 0.0.0.0:3000 -t /app /app/router.php
