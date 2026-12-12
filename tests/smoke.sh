#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
freescout="$root/.freescout"
package_dir="$(cd "${1:?Pass the verified package directory}" && pwd)"
work="$(mktemp -d)"
origin='https://127.0.0.1:8443'
email='smoke@example.test'
password='FreeScout-Smoke-Test-Only-42'

cleanup() {
    local status=$?
    if [[ -n ${nginx_pid:-} ]]; then sudo nginx -p "$work/" -c "$work/nginx.conf" -s quit 2>/dev/null || true; fi
    if [[ -n ${php_pid:-} ]]; then kill "$php_pid" 2>/dev/null || true; fi
    if (( status != 0 )); then
        for log in "$work/php.log" "$work/nginx.log" "$freescout/storage/logs/"*.log; do
            if [[ -f "$log" ]]; then tail -n 40 "$log"; fi
        done
    fi
    rm -rf "$work"
}
trap cleanup EXIT

(cd "$package_dir"; sha256sum --check SHA256SUMS)

cd "$freescout"
cat > .env <<ENV
APP_ENV=local
APP_KEY=
APP_DEBUG=false
APP_URL=$origin
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=${DB_PORT:?Set DB_PORT to the disposable MariaDB port}
DB_DATABASE=freescout_smoke
DB_USERNAME=freescout
DB_PASSWORD=freescout-smoke-db
MAIL_DRIVER=log
ENV
php artisan key:generate --no-interaction
php artisan migrate --force --no-interaction
php artisan freescout:create-user --role=admin --firstName=CI --lastName=Smoke \
    --email="$email" --password="$password" --no-interaction

php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mailbox = new App\Mailbox();
$mailbox->name = 'CI Smoke Mailbox';
$mailbox->email = 'ci-mailbox@example.test';
if (!$mailbox->save()) {
    throw new RuntimeException('Could not seed the smoke-test mailbox.');
}
PHP

unzip -q "$package_dir/freescout-mcp.zip" -d Modules
php artisan config:clear
php artisan cache:clear
php artisan module:enable Mcp --no-interaction
php artisan cache:clear
php artisan module:migrate Mcp --force --no-interaction
php "$root/tests/conversations.php" | tee "$work/conversations.log"
grep -Fxq 'Conversation tool tests passed.' "$work/conversations.log"
php artisan route:list > "$work/routes.log"
grep -F ".well-known/oauth-protected-resource/mcp" "$work/routes.log"

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
    -addext 'subjectAltName=IP:127.0.0.1' -keyout "$work/key.pem" \
    -out "$work/cert.pem" >"$work/openssl.log" 2>&1
cat > "$work/nginx.conf" <<NGINX
user $(id -un);
pid $work/nginx.pid;
error_log $work/nginx.log;
events {}
http {
    access_log off;
    server {
        listen 127.0.0.1:8443 ssl;
        ssl_certificate $work/cert.pem;
        ssl_certificate_key $work/key.pem;
        root "$freescout/public";
        location / {
            try_files \$uri /index.php?\$query_string;
        }
        location = /index.php {
            include /etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
            fastcgi_pass 127.0.0.1:9000;
        }
    }
}
NGINX

PHP_INI_SCAN_DIR=/etc/php/8.3/cli/conf.d php-cgi8.3 -b 127.0.0.1:9000 >"$work/php.log" 2>&1 &
php_pid=$!
sudo nginx -p "$work/" -c "$work/nginx.conf" -g 'daemon off;' &
nginx_pid=$!
curl --fail --silent --show-error --retry 10 --retry-connrefused \
    --retry-delay 1 --max-time 10 --cacert "$work/cert.pem" "$origin/login" >/dev/null
python3 "$root/tests/smoke.py" "$origin" "$work/cert.pem" "$email" "$password"
