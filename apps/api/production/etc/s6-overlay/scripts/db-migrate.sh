#!/bin/sh

# Run by the db-migration one-shot: the migrations of the installation. A
# failed migration fails the one-shot: the services that depend on it
# (init-script, then horizon, the scheduler and the realtime listener) are
# not started, and the container stops (S6_BEHAVIOUR_IF_STAGE2_FAILS=2, set
# in the Dockerfile) instead of serving a schema that is half migrated.
#
# Several replicas starting together: `--isolated` takes Laravel's cache lock
# so only one of them migrates. The lock is only asked for when it does not
# live in the database being migrated: with CACHE_STORE=database (the default
# of config/cache.php) the table `cache_locks` does not exist before the
# first migration, and a first install would never start. MIGRATE_ISOLATED=1
# / 0 forces the choice.
#
# A replica that does not get the lock must not go on and serve a schema the
# other one is still migrating: `--isolated=75` makes that case exit 75, and
# this script then waits, asking again every MIGRATE_RETRY_SECONDS (5), until
# nothing is pending any more (`migrate:status --pending`), for at most
# MIGRATE_WAIT_SECONDS (600). After that it exits 1 and the container stops:
# a migrator that was killed leaves its lock for up to an hour, and a
# container that restarts until the lock is gone is better than one that
# serves an old schema. Any other failure of `migrate` ends the script at
# once with its code.
cd /var/www/html || exit 1

# Behind a connection pooler (DB_DIRECT_HOST set) the migrations go straight
# to the database: `pgsql_direct` (config/database.php).
database=
if [ -n "${DB_DIRECT_HOST:-}" ]; then
    database="--database=pgsql_direct"
fi

case "${MIGRATE_ISOLATED:-auto}" in
    1 | true) isolated=1 ;;
    0 | false) isolated=0 ;;
    *)
        case "${CACHE_STORE:-database}" in
            redis | memcached | dynamodb) isolated=1 ;;
            *) isolated=0 ;;
        esac
        ;;
esac

if [ "$isolated" = "0" ]; then
    exec php artisan migrate --force $database
fi

# A positive whole number, or the default.
seconds() {
    case "$1" in
        '' | *[!0-9]*) echo "$2" ;;
        *) [ "$1" -gt 0 ] && echo "$1" || echo "$2" ;;
    esac
}

wait_seconds=$(seconds "${MIGRATE_WAIT_SECONDS:-}" 600)
retry_seconds=$(seconds "${MIGRATE_RETRY_SECONDS:-}" 5)
busy=75
waited=0

# 0: nothing is pending. Anything else (pending migrations, no migrations
# table yet, database unreachable) counts as "not migrated".
nothing_pending() {
    php artisan migrate:status $database --pending=3 > /dev/null 2>&1
}

while :; do
    php artisan migrate --force $database --isolated="$busy"
    code=$?

    if [ "$code" -ne 0 ] && [ "$code" -ne "$busy" ]; then
        echo "db-migrate: migrate failed (exit $code)" >&2
        exit "$code"
    fi

    if nothing_pending; then
        exit 0
    fi

    if [ "$waited" -ge "$wait_seconds" ]; then
        echo "db-migrate: migrations still pending after ${waited}s (another instance holds the lock, or it was left by one that was killed): stopping" >&2
        exit 1
    fi

    if [ "$code" -eq "$busy" ]; then
        echo "db-migrate: another instance is migrating, waiting ${retry_seconds}s (${waited}/${wait_seconds}s)"
    else
        echo "db-migrate: migrate returned 0 but migrations are still pending, trying again in ${retry_seconds}s (${waited}/${wait_seconds}s)" >&2
    fi

    sleep "$retry_seconds"
    waited=$((waited + retry_seconds))
done
