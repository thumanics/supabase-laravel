#!/bin/bash
# What a browser does on the pre-production stack, replayed with curl through
# the proxy: the cookie session of the screens (CSRF cookie, sign-in, a Studio
# call, a write) for each project, and the first step of the console. Run
# after check.sh, on the same stack and with the same variables. Passwords are
# read from the state directory and never printed.
set -u

DOMAIN=${SL_PREPROD_DOMAIN:?SL_PREPROD_DOMAIN is required}
STATE=${SL_REG_STATE:-/etc/dokploy/sl-preprod/state}
SCHEME=${SL_PREPROD_SCHEME:-http}
B=${SL_REG_BASE:-http://127.0.0.1}
FAILED=0
JAR=$(mktemp -d)
trap 'rm -rf "$JAR"' EXIT

check() {
    if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1 (got: $2, expected: $3)"; FAILED=$((FAILED + 1)); fi
}

# req <jar> <host> <method> <path> [json]: prints the status code; the body goes to $JAR/body.
req() {
    local jar=$1 host=$2 method=$3 path=$4 data=${5:-}
    local origin="$SCHEME://slp-$host.$DOMAIN"
    local xsrf
    xsrf=$(awk '$6 == "XSRF-TOKEN" { print $7 }' "$JAR/$jar" 2>/dev/null | tail -1 | sed 's/%3D/=/g')
    curl -s -o "$JAR/body" -w '%{http_code}' -b "$JAR/$jar" -c "$JAR/$jar" -X "$method" \
        -H "Host: slp-$host.$DOMAIN" -H "Origin: $origin" -H "Referer: $origin/" \
        -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' \
        ${xsrf:+-H "X-XSRF-TOKEN: $xsrf"} ${data:+-d "$data"} "$B$path"
}

session() { # session <host> <email> <password file> <login path>
    local host=$1 email=$2 file=$3 login=$4 jar="jar-$1"
    echo "== screens of $host (cookie session, as the browser)"
    check "$host: page of the front" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: slp-$host.$DOMAIN" "$B/")" 200
    check "$host: sign-in screen" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: slp-$host.$DOMAIN" "$B$login")" 200
    check "$host: CSRF cookie" "$(req "$jar" "$host" GET /api/csrf-cookie)" 204
    check "$host: nobody signed in yet" "$(req "$jar" "$host" GET /api/user-menus)" 401
    check "$host: sign-in" "$(req "$jar" "$host" POST "/api${login}" "{\"email\":\"$email\",\"password\":\"$(cat "$file")\"}")" 200
    check "$host: who am I" "$(req "$jar" "$host" GET /api/authenticate)" 200
    check "$host: the session is this administrator" "$(grep -c "$email" "$JAR/body")" 1
    check "$host: menus of the sidebar" "$(req "$jar" "$host" GET /api/user-menus)" 200
    check "$host: the sidebar is not empty" "$(grep -o '"slug"' "$JAR/body" | head -1 | wc -l)" 1
    check "$host: a Studio screen (platform modules)" "$(req "$jar" "$host" GET /api/studio/features)" 200
    check "$host: tables of the Studio" "$(req "$jar" "$host" GET /rest/v1/admin/tables)" 200
    check "$host: a write passes the CSRF check" "$(req "$jar" "$host" POST /api/logout-probe-does-not-exist '{}')" 404
}

session a admin@a.test "$STATE/admin-a.password" /admin/login
session b admin@b.test "$STATE/admin-b.password" /admin/login

echo "== a session does not cross projects"
cp "$JAR/jar-a" "$JAR/jar-cross"
sed -i "s/slp-a\.$DOMAIN/slp-b.$DOMAIN/g" "$JAR/jar-cross"
check "cookies of A replayed on B are refused" "$(req jar-cross b GET /api/user-menus)" 401
check "cookie names carry no Domain attribute" "$(grep -c "^\.$DOMAIN\|^#HttpOnly_\.$DOMAIN" "$JAR/jar-a")" 0
check "sign-out of A" "$(req jar-a a POST /api/logout '{}')" 200
check "A: signed out" "$(req jar-a a GET /api/user-menus)" 401

if [ -f "$STATE/console-admin.txt" ]; then
    echo "== console of the platform"
    EMAIL=$(grep -o '[^ ]*@[^ ]*' "$STATE/console-admin.txt" | head -1)
    PASSWORD=$(sed -n 2p "$STATE/console-admin.txt" | tr -d '[:space:]')
    check "console: screen" "$(curl -s -o /dev/null -w '%{http_code}' -H "Host: slp-console.$DOMAIN" "$B/console")" 200
    check "console: nobody signed in" "$(req jar-console console GET /platform/v1/auth/me)" 401
    check "console: a wrong password is refused" "$(req jar-console console POST /platform/v1/auth/login "{\"email\":\"$EMAIL\",\"password\":\"wrong-$RANDOM-password\"}")" 401
    CODE=$(req jar-console console POST /platform/v1/auth/login "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}")
    check "console: password accepted" "$CODE" 200
    check "console: asks for the authenticator (enrolment or code), no session yet" "$(grep -ciE 'totp|enrol|challenge' "$JAR/body" | awk '{print ($1 > 0) ? "yes" : "no"}')" yes
    check "console: no access before the second factor" "$(req jar-console console GET /platform/v1/projects)" 401
    check "console: unreachable from a project host" "$(req jar-console a GET /platform/v1/auth/me)" 404
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "ALL BROWSER-FLOW CHECKS PASSED"; else echo "$FAILED CHECK(S) FAILED"; exit 1; fi
