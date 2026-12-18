#!/bin/sh
set -e

APP=/var/www/html
WEB_USER=www-data

# Apache starts as root to bind port 80 and drops to www-data on its own. Everything
# else runs as www-data. A file that root creates in storage (the day's log, a
# compiled view, the setup key, the scheduler stamp) cannot be written by the website
# afterwards: its errors went unlogged and the installer stopped with a 500.
if [ "$(id -u)" = 0 ]; then
    as_web() { HOME=/var/www setpriv --reuid="$WEB_USER" --regid="$WEB_USER" --init-groups -- "$@"; }
    give_to_web() { chown -R "$WEB_USER:$WEB_USER" "$@"; }
else
    as_web() { "$@"; }
    give_to_web() { :; }
fi

# Compose files from before 1.5 put the database volume over all of database/, so the
# migrations in there are those of the image that first made the volume. A newer
# image then found "Nothing to migrate" and failed on every page. The image keeps its
# own copy outside that folder; it replaces the old one before migrating. Database
# files are never touched, and a folder that holds one is left alone.
refresh_database_code() {
    for dir in migrations seeders factories; do
        src="/opt/pharos/database/$dir"
        dst="$APP/database/$dir"
        [ -d "$src" ] || continue
        if diff -r "$src" "$dst" >/dev/null 2>&1; then
            continue
        fi
        if [ -n "$(find "$dst" -name '*.sqlite*' 2>/dev/null | head -n 1)" ]; then
            echo "pharos: $dst holds a database file, so it was not refreshed." >&2
            continue
        fi
        rm -rf "$dst.new"
        cp -R "$src" "$dst.new"
        rm -rf "$dst"
        mv "$dst.new" "$dst"
        give_to_web "$dst"
        echo "pharos: database/$dir refreshed from the image."
    done
}

# The app and the scheduler start from one image on the same volumes: one at a time
# through the steps below, or both migrate at once. The lock goes with the process.
mkdir -p "$APP/storage/framework"
exec 9>"$APP/storage/framework/pharos-start.lock"
flock 9

refresh_database_code

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    DB_PATH="${DB_DATABASE:-$APP/database/database.sqlite}"
    mkdir -p "$(dirname "$DB_PATH")"
    [ -f "$DB_PATH" ] || touch "$DB_PATH"
    # SQLite writes its journal next to the file, so the directory has to be
    # writable too, not just the database itself.
    give_to_web "$(dirname "$DB_PATH")"
fi

# Tell the app that the host owns the image. With this file present the Updates
# screen says the install is managed from outside and points at
# `docker compose pull && docker compose up -d` instead of replacing its own
# files inside a container that would lose them on the next restart.
OTA_DIR="$APP/storage/app/ota"
mkdir -p "$OTA_DIR"
printf '{"host":"docker","version":"%s","update":"docker compose pull && docker compose up -d"}\n' \
    "${PHAROS_VERSION:-unknown}" > "$OTA_DIR/update-status.json"

# Also takes back what a root `docker compose exec ... php artisan` left behind.
give_to_web "$APP/storage" "$APP/bootstrap/cache"

# A missing key means every session and every encrypted value breaks, so generate
# one rather than starting a broken container.
if [ -z "${APP_KEY:-}" ] && [ ! -f "$APP/.env" ]; then
    cp "$APP/.env.example" "$APP/.env"
    give_to_web "$APP/.env"
    as_web php artisan key:generate --force
fi

as_web php artisan migrate --force --no-interaction

as_web php artisan optimize:clear
as_web php artisan config:cache
as_web php artisan route:cache
as_web php artisan view:cache

# A scheduler that was stopped halfway through a task (an update, a restart) leaves that
# task's overlap lock behind, and the task then waits up to ten minutes: no checks, and the
# admin says nothing is being checked. Only one scheduler runs, so at its start every lock
# is stale.
case " $* " in
    *" schedule:work "*)
        as_web php artisan schedule:clear-cache \
            || echo "pharos: could not clear old scheduler locks; checks resume within ten minutes." >&2
        ;;
esac

exec 9>&-

# The scheduler's healthcheck allows a fresh container a few minutes for its first run.
touch /tmp/pharos-container-started

if [ "$1" = "apache2-foreground" ] || [ "$(id -u)" != 0 ]; then
    exec "$@"
fi
exec env HOME=/var/www setpriv --reuid="$WEB_USER" --regid="$WEB_USER" --init-groups -- "$@"
