#!/bin/bash
# Acceptance list of PROJECTS_MODE=registry on the stack of up.sh. Starts from
# the single mode, switches to the registry, creates two projects and checks
# what the tests cannot: non-superuser roles, the production image, real
# hosts. Prints one line per check and exits 1 when one fails.
#
# Secrets (passwords, keys, tokens) are written under the state directory and
# never printed.
#
# Two ways to run it:
#   bash check.sh                      on the stack of up.sh (loopback ports)
#   SL_REG_MANAGED=1 SL_PREPROD_DOMAIN=<base domain> bash check.sh
#                                      on the stack of ../preprod/docker-compose.yml,
#                                      deployed by an orchestrator: the requests go
#                                      through its proxy (port 80 of this server),
#                                      and the stack already runs in the registry mode.
#                                      SL_API_CONTAINER, SL_PG_CONTAINER and
#                                      SL_WEB_CONTAINER name its containers.
set -u

DIR=$(cd "$(dirname "$0")" && pwd)
STATE=${SL_REG_STATE:-/root/sl-reg/state}
API_PORT=${SL_REG_API_PORT:-18080}
WEB_PORT=${SL_REG_WEB_PORT:-18081}
B="http://127.0.0.1:$API_PORT"
MANAGED=${SL_REG_MANAGED:-0}
API=${SL_API_CONTAINER:-sl-reg-api}
PG=${SL_PG_CONTAINER:-sl-reg-pg}
WEB=${SL_WEB_CONTAINER:-sl-reg-web}
HOST_PREFIX=''
HOST_SUFFIX='.localhost'
FRONT="http://127.0.0.1:$WEB_PORT"
FRONT_A="http://127.0.0.1:$((WEB_PORT + 1))"
FRONT_A_ORIGIN="http://a.localhost:$((WEB_PORT + 1))"
FRONT_HOST=''
FRONT_A_HOST=''

if [ "$MANAGED" = "1" ]; then
    DOMAIN=${SL_PREPROD_DOMAIN:?SL_PREPROD_DOMAIN is required with SL_REG_MANAGED=1}
    STATE=${SL_REG_STATE:-/etc/dokploy/sl-preprod/state}
    B="http://127.0.0.1"
    HOST_PREFIX='slp-'
    HOST_SUFFIX=".$DOMAIN"
    FRONT="http://127.0.0.1"
    FRONT_A="http://127.0.0.1"
    # One address per project: its front and its API share the host.
    FRONT_HOST="slp-p1.$DOMAIN"
    FRONT_A_HOST="slp-a.$DOMAIN"
    FRONT_A_ORIGIN="${SL_PREPROD_SCHEME:-http}://slp-a.$DOMAIN"
    mkdir -p "$STATE"
fi
h() { echo "$HOST_PREFIX$1$HOST_SUFFIX"; }
RA=aaaaaaaaaaaaaaaaaaa1
RB=bbbbbbbbbbbbbbbbbbb2
FAILED=0
umask 077
if [ "$MANAGED" = "1" ]; then
    # shellcheck disable=SC1091
    . /etc/dokploy/sl-preprod/db.env
    PG_SUPER_PASSWORD=$POSTGRES_PASSWORD
else
    # shellcheck disable=SC1091
    . "$STATE/secrets"
fi

artisan() { docker exec "$API" php artisan "$@"; }
sql() { docker exec -e PGPASSWORD="$PG_SUPER_PASSWORD" "$PG" psql -U postgres -At -d "$1" -c "$2" 2>&1; }
code() { local host=$1; shift; curl -s -o /dev/null -w '%{http_code}' -H "Host: $(h "$host")" -H 'Accept: application/json' -H 'Content-Type: application/json' "$@"; }
body() { local host=$1; shift; curl -s -H "Host: $(h "$host")" -H 'Accept: application/json' -H 'Content-Type: application/json' "$@"; }

check() { # check <label> <actual> <expected>
    if [ "$2" = "$3" ]; then
        echo "ok    $1"
    else
        echo "FAIL  $1 (got: $2, expected: $3)"
        FAILED=$((FAILED + 1))
    fi
}

if [ "$MANAGED" = "1" ]; then
    echo "== 1-2. registry (the stack was deployed in that mode)"
    check "every migration ran" "$(artisan migrate:status 2>&1 | grep -c Pending)" 0
    check "no role of the application is a superuser" "$(sql postgres "select count(*) from pg_roles where rolsuper and rolname <> 'postgres'")" 0
    artisan platform:install > "$STATE/install.log" 2>&1
    check "platform:install" "$?" 0
    i=0
    until [ "$(code p1 "$B/api/settings")" = "200" ] || [ "$i" -gt 45 ]; do i=$((i + 1)); sleep 2; done
    check "installation answers through the proxy" "$(code p1 "$B/api/settings")" 200
    check "installation answers /up" "$(code p1 "$B/up")" 200
else
    echo "== 1. single mode"
    check "installation answers /up" "$(code p1 "$B/up")" 200
    check "installation answers /api/settings" "$(code p1 "$B/api/settings")" 200
    check "every migration ran" "$(artisan migrate:status 2>&1 | grep -c Pending)" 0
    check "no role of the application is a superuser" "$(sql postgres "select count(*) from pg_roles where rolsuper and rolname <> 'postgres'")" 0

    echo "== 2. registry"
    artisan platform:install > "$STATE/install.log" 2>&1
    check "platform:install" "$?" 0
    echo "PROJECTS_DB_TEMPLATE=sl_template" > "$STATE/extra.env"
    PROJECTS_MODE=registry sh "$DIR/up.sh" > "$STATE/up-registry.log" 2>&1
    check "the image starts in the registry mode" "$?" 0
    check "installation still answers" "$(code p1 "$B/api/settings")" 200
fi

echo "== 3. projects"
for pair in "$RA:a:Projet A" "$RB:b:Projet B"; do
    ref=${pair%%:*}; rest=${pair#*:}; host=${rest%%:*}; name=${rest#*:}
    artisan projects:create "$ref" "$name" --host="$(h "$host")" --admin-email="admin@$host.test" > "$STATE/create-$host.log" 2>&1
    check "projects:create $host (role, database, migrations, reference data, administrator)" "$?" 0
    # The password is on the line after "shown once": kept in a file, never printed.
    grep -A1 'shown once' "$STATE/create-$host.log" | tail -1 | tr -d '[:space:]' > "$STATE/admin-$host.password"
    check "administrator password of $host received" "$([ -s "$STATE/admin-$host.password" ] && echo yes || echo no)" yes
done

echo "== 4. what a project holds"
for ref in $RA $RB; do
    check "p_$ref: tables" "$(sql "p_$ref" "select count(*) > 100 from pg_tables where schemaname = 'public'")" t
    check "p_$ref: roles, permissions and menus seeded" "$(sql "p_$ref" "select (select count(*) from roles) > 0 and (select count(*) from permissions) > 0 and (select count(*) from menus) > 0")" t
    check "p_$ref: exactly one account (its administrator)" "$(sql "p_$ref" "select count(*) from users")" 1
    check "p_$ref: pgvector present (from the template)" "$(sql "p_$ref" "select count(*) from pg_extension where extname = 'vector'")" 1
    check "p_$ref: every table belongs to the role of the project" "$(sql "p_$ref" "select count(distinct tableowner) || ':' || min(tableowner) from pg_tables where schemaname = 'public'")" "1:p_$ref"
done

echo "== 5. isolation in PostgreSQL"
check "role of A opens only its own database" "$(sql postgres "select string_agg(datname, ',' order by datname) from pg_database where datallowconn and datname not in ('postgres', 'template1') and has_database_privilege('p_$RA', datname, 'CONNECT')")" "p_$RA"
check "role of B opens only its own database" "$(sql postgres "select string_agg(datname, ',' order by datname) from pg_database where datallowconn and datname not in ('postgres', 'template1') and has_database_privilege('p_$RB', datname, 'CONNECT')")" "p_$RB"
check "the installation role opens only its own database" "$(sql postgres "select string_agg(datname, ',' order by datname) from pg_database where datallowconn and datname not in ('postgres', 'template1') and has_database_privilege('sl_install', datname, 'CONNECT')")" "sl_install"
check "the registry role opens only the registry" "$(sql postgres "select string_agg(datname, ',' order by datname) from pg_database where datallowconn and datname not in ('postgres', 'template1') and has_database_privilege('sl_registry', datname, 'CONNECT')")" "sl_registry"
check "no project database is open to PUBLIC" "$(sql postgres "select count(*) from pg_database where datname ~ '^(p_|sl_install|sl_registry)' and has_database_privilege('public', datname, 'CONNECT')")" 0
check "project roles have no privilege attribute" "$(sql postgres "select count(*) from pg_roles where rolname ~ '^p_' and (rolsuper or rolcreatedb or rolcreaterole or rolbypassrls or rolreplication)")" 0

echo "== 6. isolation over HTTP"
check "unknown host" "$(code zzz "$B/api/settings")" 404
check "project A answers on its host" "$(code a "$B/api/settings")" 200
check "project B answers on its host" "$(code b "$B/api/settings")" 200
login() { # login <host> <email> <password file>
    body "$1" -X POST "$B/auth/v1/token?grant_type=password" -d "{\"email\":\"$2\",\"password\":\"$(cat "$3")\"}" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p'
}
TOKEN_A=$(login a admin@a.test "$STATE/admin-a.password")
check "administrator of A signs in on A" "$([ -n "$TOKEN_A" ] && echo yes || echo no)" yes
check "token of A accepted by A" "$(code a "$B/auth/v1/user" -H "Authorization: Bearer $TOKEN_A")" 200
check "token of A refused by B" "$(code b "$B/auth/v1/user" -H "Authorization: Bearer $TOKEN_A")" 401
check "token of A refused by the installation" "$(code p1 "$B/auth/v1/user" -H "Authorization: Bearer $TOKEN_A")" 401
check "account of A unknown to B" "$([ -z "$(login b admin@a.test "$STATE/admin-a.password")" ] && echo yes || echo no)" yes
check "administrator of A reaches an admin screen of A" "$(code a "$B/api/studio/features" -H "Authorization: Bearer $TOKEN_A")" 200

echo "== 7. management API"
if [ ! -s "$STATE/platform.key" ]; then
    artisan platform:key:create registry-check 2>&1 | grep -o 'sl_plk_[A-Za-z0-9]*' | head -1 > "$STATE/platform.key"
fi
KEY=$(cat "$STATE/platform.key")
# A key kept from an earlier run on a database that was reset since: replaced.
if [ "$(code console "$B/platform/v1/projects" -H "Authorization: Bearer $KEY")" = "401" ]; then
    artisan platform:key:create "registry-check-$(date +%s)" 2>&1 | grep -o 'sl_plk_[A-Za-z0-9]*' | head -1 > "$STATE/platform.key"
    KEY=$(cat "$STATE/platform.key")
fi
check "key accepted on the console host" "$(code console "$B/platform/v1/projects" -H "Authorization: Bearer $KEY")" 200
check "management API absent from a project host" "$(code a "$B/platform/v1/projects" -H "Authorization: Bearer $KEY")" 404
check "management API refuses a request without key" "$(code console "$B/platform/v1/projects")" 401
check "front of A declared (CORS)" "$(code console -X POST "$B/platform/v1/projects/$RA/origins" -H "Authorization: Bearer $KEY" -d "{\"kind\":\"cors\",\"origin\":\"$FRONT_A_ORIGIN\"}")" 201
# On its own address a project needs no stateful origin (browser-flow.sh
# proves it): declared only when the front is on another host or port.
if [ "$MANAGED" != "1" ]; then
    check "front of A declared (stateful)" "$(code console -X POST "$B/platform/v1/projects/$RA/origins" -H "Authorization: Bearer $KEY" -d "{\"kind\":\"stateful\",\"origin\":\"${FRONT_A_ORIGIN#*://}\"}")" 201
fi
sleep 2
cors() { curl -s -D - -o /dev/null -H "Host: $(h "$1")" -H "Origin: $FRONT_A_ORIGIN" "$B/api/settings" | grep -ci '^access-control-allow-origin'; }
check "A accepts its own front" "$(cors a)" 1
check "B refuses the front of A" "$(cors b)" 0

echo "== 8. backup and restore (administration role without superuser)"
sql "p_$RA" "insert into categories (name, slug, created_at, updated_at) values ('kept', 'kept', now(), now())" > /dev/null
sql "p_$RB" "insert into categories (name, slug, created_at, updated_at) values ('other', 'other', now(), now())" > /dev/null
artisan projects:backup "$RA" > "$STATE/backup.log" 2>&1
check "projects:backup A" "$?" 0
sql "p_$RA" "delete from categories where slug = 'kept'; insert into categories (name, slug, created_at, updated_at) values ('lost', 'lost', now(), now())" > /dev/null
artisan projects:restore "$RA" latest --force > "$STATE/restore.log" 2>&1
check "projects:restore A" "$?" 0
check "A: the row of the backup is back" "$(sql "p_$RA" "select count(*) from categories where slug = 'kept'")" 1
check "A: the row written after the backup is gone" "$(sql "p_$RA" "select count(*) from categories where slug = 'lost'")" 0
check "B untouched" "$(sql "p_$RB" "select count(*) from categories where slug = 'other'")" 1
check "A answers after the restore" "$(code a "$B/api/settings")" 200
check "administrator of A still signs in" "$([ -n "$(login a admin@a.test "$STATE/admin-a.password")" ] && echo yes || echo no)" yes
check "no database left open to PUBLIC after the swap" "$(sql postgres "select count(*) from pg_database where datname ~ '^p_' and has_database_privilege('public', datname, 'CONNECT')")" 0

echo "== 9. processes of the image"
sleep 65
LOGS=$(docker logs "$API" 2>&1)
for ref in $RA $RB; do
    check "scheduler ran for $ref" "$(echo "$LOGS" | grep -c "Project $ref: schedule run" | awk '{print ($1 > 0) ? "yes" : "no"}')" yes
    check "realtime listener started for $ref" "$(echo "$LOGS" | grep -c "Project $ref: listener started" | awk '{print ($1 > 0) ? "yes" : "no"}')" yes
done
check "Horizon is running" "$(docker exec "$API" php artisan horizon:status 2>&1 | grep -ci 'running')" 1
check "no error in the logs of the API" "$(echo "$LOGS" | grep -c 'production.ERROR')" 0

echo "== 10. front"
if docker inspect "$WEB" >/dev/null 2>&1; then
    check "front of the installation is served" "$(curl -s -o /dev/null -w '%{http_code}' ${FRONT_HOST:+-H "Host: $FRONT_HOST"} "$FRONT/")" 200
    check "front of project A is served" "$(curl -s -o /dev/null -w '%{http_code}' ${FRONT_A_HOST:+-H "Host: $FRONT_A_HOST"} "$FRONT_A/")" 200
    check "no development CSP left in the page" "$(docker exec "$WEB" grep -c 'http-equiv="Content-Security-Policy"' /usr/share/nginx/html/index.html)" 0
else
    echo "skip  no front container ($WEB)"
fi

if [ "$MANAGED" = "1" ]; then
    echo "== 11. one address per project (front and API on the same host)"
    check "screen of the console served on the console host" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $(h console)" "$B/console")" 200
    check "management API on the same host" "$(code console "$B/platform/v1/projects" -H "Authorization: Bearer $KEY")" 200
    COOKIES=$(curl -s -D - -o /dev/null -H "Host: $(h a)" "$B/api/csrf-cookie" | grep -i '^set-cookie')
    check "the API of A sets its CSRF cookie" "$(echo "$COOKIES" | grep -ci 'XSRF-TOKEN=')" 1
    check "cookies are bound to the host (no Domain attribute)" "$(echo "$COOKIES" | grep -ci 'domain=')" 0
    check "a screen path of the front is not sent to the API" "$(curl -s -H "Host: $(h a)" "$B/oauth/consent" | grep -c '<vex-root')" 1
fi

echo
if [ "$FAILED" -eq 0 ]; then
    echo "ALL CHECKS PASSED"
else
    echo "$FAILED CHECK(S) FAILED"
    exit 1
fi
