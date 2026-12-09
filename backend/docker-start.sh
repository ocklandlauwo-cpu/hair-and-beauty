#!/bin/sh
set -e

PORT=${PORT:-8999}
echo "[start] PORT=${PORT} FRONTEND_URL=${FRONTEND_URL}"
echo "[env] $(env | grep -E 'PORT|HOST|RAILWAY' | tr '\n' ' ')"

# Uploaded files (business logos) live on a Railway volume mounted at storage/app/public, which
# the platform mounts as root. Make it writable for www-data on every start (idempotent).
# This runs as root on a volume www-data can write: never follow a symlink planted there
# (a link to /etc/passwd would otherwise be chowned to www-data), and never recurse.
PUBLIC_STORAGE=/var/www/html/storage/app/public
for dir in "${PUBLIC_STORAGE}" "${PUBLIC_STORAGE}/logos"; do
    if [ -L "${dir}" ]; then
        echo "[start] removing unexpected symlink ${dir}"
        rm -f "${dir}"
    fi
    mkdir -p "${dir}"
    if [ -d "${dir}" ] && [ ! -L "${dir}" ]; then
        chown -h www-data:www-data "${dir}"
        chmod 775 "${dir}"
    fi
done

gosu www-data php artisan config:cache
gosu www-data php artisan route:cache
gosu www-data php artisan view:cache
gosu www-data php artisan storage:link --force --quiet
gosu www-data php artisan db:bootstrap
gosu www-data php artisan migrate --force --database=pgsql_owner
gosu www-data php artisan db:bootstrap

echo "[start] launching on port ${PORT}"
# PHP_CLI_SERVER_WORKERS allows concurrent connections; bypassing artisan to reduce startup overhead
export PHP_CLI_SERVER_WORKERS=4
# Laravel scheduler (SMS summaries). A failed run must never stop the web server: the loop ignores the
# exit code, and set -e does not apply inside the background subshell's loop body (|| true).
( while true; do gosu www-data php artisan schedule:run --no-interaction >> /proc/1/fd/1 2>&1 || true; sleep 60; done ) &

exec gosu www-data php -S 0.0.0.0:${PORT} -t public/
