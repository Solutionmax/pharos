#!/bin/sh
# One image, two jobs. The scheduler container runs no web server, so asking it for
# /up failed for ever and it showed "unhealthy". It is healthy while the checks run:
# the stamp that every check run leaves is younger than five minutes, the same limit
# after which the admin says nothing is being checked. A fresh container gets those
# five minutes for its first run.
if tr '\0' ' ' < /proc/1/cmdline | grep -q 'schedule:work'; then
    stamp=/var/www/html/storage/framework/pharos-scheduler-last-run
    last=$(stat -c %Y "$stamp" 2>/dev/null || echo 0)
    started=$(stat -c %Y /tmp/pharos-container-started 2>/dev/null || echo 0)
    [ "$started" -gt "$last" ] && last=$started
    [ $(($(date +%s) - last)) -lt 300 ]
    exit
fi

# The framework's health route; curl is not in the image, PHP is.
exec php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);'
