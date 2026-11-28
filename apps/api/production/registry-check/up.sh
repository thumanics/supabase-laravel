#!/bin/sh
# Preproduction check of PROJECTS_MODE=registry: an isolated stack on a real
# server (docs/deploiement.md § 6). Everything it creates is prefixed
# `sl-reg-`; nothing is published outside the loopback of the server, and no
# existing container, network or database is touched.
#
#   sh up.sh          create the network, PostgreSQL, Redis and the API (mode single)
#   sh check.sh       run the acceptance list (switches to the registry mode)
#   sh down.sh        remove everything
#
# Images expected: sl-reg-api:test (apps/api/production/Dockerfile) and
# sl-reg-web:test (apps/web/Dockerfile). Secrets are generated here, kept in
# ./secrets (0600) and never printed.
set -eu

DIR=$(cd "$(dirname "$0")" && pwd)
STATE=${SL_REG_STATE:-/root/sl-reg/state}
NET=sl-reg-net
API_PORT=${SL_REG_API_PORT:-18080}
WEB_PORT=${SL_REG_WEB_PORT:-18081}

if [ -d "$STATE" ] && [ ! -f "$STATE/.sl-reg-state" ] && [ -n "$(ls -A "$STATE")" ]; then
    echo "$STATE exists and was not made by this script: choose another SL_REG_STATE"; exit 1
fi
mkdir -p "$STATE"
chmod 700 "$STATE"
: > "$STATE/.sl-reg-state"
SECRETS="$STATE/secrets"

secret() { openssl rand -hex 24; }

if [ ! -f "$SECRETS" ]; then
    umask 077
    cat > "$SECRETS" <<EOF
PG_SUPER_PASSWORD=$(secret)
INSTALL_DB_PASSWORD=$(secret)
REGISTRY_DB_PASSWORD=$(secret)
ADMIN_DB_PASSWORD=$(secret)
APP_KEY=base64:$(openssl rand -base64 32)
ADMIN_PASSWORD=Aa1!$(secret)
BACKUP_SETTINGS_KEY=base64:$(openssl rand -base64 32)
PROJECTS_BACKUP_KEY=base64:$(openssl rand -base64 32)
EOF
fi
# shellcheck disable=SC1090
. "$SECRETS"

docker network inspect "$NET" >/dev/null 2>&1 || docker network create "$NET" >/dev/null

if ! docker inspect sl-reg-pg >/dev/null 2>&1; then
    docker run -d --name sl-reg-pg --network "$NET" \
        -e POSTGRES_PASSWORD="$PG_SUPER_PASSWORD" -e POSTGRES_INITDB_ARGS="--locale=C" \
        -v sl-reg-pgdata:/var/lib/postgresql \
        pgvector/pgvector:pg18 >/dev/null
fi
docker inspect sl-reg-redis >/dev/null 2>&1 || docker run -d --name sl-reg-redis --network "$NET" redis:7-alpine >/dev/null

echo "waiting for PostgreSQL"
i=0
until docker exec sl-reg-pg pg_isready -U postgres -q; do
    i=$((i + 1)); [ "$i" -gt 60 ] && { echo "PostgreSQL did not start"; exit 1; }
    sleep 1
done
sleep 2

# What a database administrator does once, as a superuser. The application
# never gets this role: the installation, the registry and the administration
# of projects each have their own, none of them a superuser.
#   sl_install   owns the database of the installation
#   sl_registry  owns the registry
#   sl_admin     CREATEDB + CREATEROLE only: creates the projects
psql_super() { docker exec -i -e PGPASSWORD="$PG_SUPER_PASSWORD" sl-reg-pg psql -v ON_ERROR_STOP=1 -q -U postgres "$@"; }

if [ "$(psql_super -At -c "select count(*) from pg_roles where rolname = 'sl_install'")" = "0" ]; then
    psql_super <<EOF
create role sl_install login password '$INSTALL_DB_PASSWORD';
create role sl_registry login password '$REGISTRY_DB_PASSWORD';
create role sl_admin login createdb createrole password '$ADMIN_DB_PASSWORD';
create database sl_install owner sl_install;
create database sl_registry owner sl_registry;
EOF
    # Extra statements of the administrator, added as the check finds what a
    # non-superuser installation needs (see dba.sql).
    psql_super < "$DIR/dba.sql"
fi

ENVFILE="$STATE/api.env"
MODE=${PROJECTS_MODE:-single}
umask 077
cat > "$ENVFILE" <<EOF
APP_NAME=sl-reg
APP_ENV=production
APP_DEBUG=false
APP_KEY=$APP_KEY
APP_URL=http://p1.localhost:$API_PORT
APP_URL_API=http://p1.localhost:$API_PORT/api
APP_URL_FRONTEND=http://app.localhost:$WEB_PORT
ADMIN_EMAIL=admin@sl-reg.test
ADMIN_PASSWORD=$ADMIN_PASSWORD
LOG_CHANNEL=stderr
LOG_LEVEL=warning
DB_CONNECTION=pgsql
DB_HOST=sl-reg-pg
DB_PORT=5432
DB_DATABASE=sl_install
DB_USERNAME=sl_install
DB_PASSWORD=$INSTALL_DB_PASSWORD
REDIS_HOST=sl-reg-redis
REDIS_PORT=6379
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
BROADCAST_CONNECTION=log
MAIL_MAILER=log
FILESYSTEM_DISK=local
REALTIME_ENABLED=true
SESSION_DOMAIN=.localhost
SESSION_SECURE_COOKIE=false
SANCTUM_STATEFUL_DOMAINS=app.localhost:$WEB_PORT,a.localhost:$((WEB_PORT + 1))
CORS_ALLOWED_ORIGINS=http://app.localhost:$WEB_PORT,http://a.localhost:$((WEB_PORT + 1))
BACKUP_SETTINGS_KEY=$BACKUP_SETTINGS_KEY
PROJECTS_MODE=$MODE
PROJECTS_CONSOLE_HOST=console.localhost
PLATFORM_DB_HOST=sl-reg-pg
PLATFORM_DB_PORT=5432
PLATFORM_DB_DATABASE=sl_registry
PLATFORM_DB_USERNAME=sl_registry
PLATFORM_DB_PASSWORD=$REGISTRY_DB_PASSWORD
PLATFORM_ADMIN_DB_DATABASE=postgres
PLATFORM_ADMIN_DB_USERNAME=sl_admin
PLATFORM_ADMIN_DB_PASSWORD=$ADMIN_DB_PASSWORD
PROJECTS_DB_EXTENSIONS=vector
PROJECTS_BACKUP_ROOT=/var/backups/projects
PROJECTS_BACKUP_KEY=$PROJECTS_BACKUP_KEY
EOF
[ -f "$STATE/extra.env" ] && cat "$STATE/extra.env" >> "$ENVFILE"

docker rm -f sl-reg-api >/dev/null 2>&1 || true
# A new named volume belongs to root: the application runs as www-data.
docker run --rm -u root -v sl-reg-backups:/b --entrypoint sh sl-reg-api:test -c 'chown "$(stat -c %u:%g /var/www/html/storage)" /b'
docker run -d --name sl-reg-api --network "$NET" --env-file "$ENVFILE" \
    -p "127.0.0.1:$API_PORT:8080" \
    -v sl-reg-storage:/var/www/html/storage/app \
    -v sl-reg-backups:/var/backups/projects \
    sl-reg-api:test >/dev/null

echo "waiting for the API (mode $MODE)"
i=0
until [ "$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: p1.localhost' "http://127.0.0.1:$API_PORT/up")" = "200" ]; do
    i=$((i + 1)); [ "$i" -gt 180 ] && { echo "the API did not answer"; docker logs --tail 60 sl-reg-api; exit 1; }
    sleep 2
done
echo "API up on 127.0.0.1:$API_PORT (mode $MODE)"

# The front: one container per API host (the API URL is given at start, see
# apps/web/nginx/40-app-runtime-env.sh). `app` talks to the installation,
# `a` to project A once check.sh created it.
if docker image inspect sl-reg-web:test >/dev/null 2>&1; then
    docker rm -f sl-reg-web sl-reg-web-a >/dev/null 2>&1 || true
    docker run -d --name sl-reg-web --network "$NET" -p "127.0.0.1:$WEB_PORT:80" \
        -e APP_API_URL="http://p1.localhost:$API_PORT/api" -e APP_REALTIME=off sl-reg-web:test >/dev/null
    docker run -d --name sl-reg-web-a --network "$NET" -p "127.0.0.1:$((WEB_PORT + 1)):80" \
        -e APP_API_URL="http://a.localhost:$API_PORT/api" -e APP_REALTIME=off sl-reg-web:test >/dev/null
    echo "front up on 127.0.0.1:$WEB_PORT (installation) and 127.0.0.1:$((WEB_PORT + 1)) (project A)"
fi
