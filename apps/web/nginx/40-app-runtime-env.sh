#!/bin/sh
# Configuration d'exécution du frontend.
#
# Exécuté par l'entrypoint de l'image nginx (/docker-entrypoint.d) à chaque
# démarrage du conteneur. Il écrit /usr/share/nginx/html/env.js (lu par
# index.html avant les bundles Angular) et rend la configuration nginx avec une
# Content-Security-Policy qui autorise exactement l'API et le serveur Soketi
# configurés. Une même image sert ainsi la recette et la production.
#
# Variables (toutes optionnelles ; sans elles, les valeurs compilées dans
# environment.prod.ts s'appliquent) :
#   APP_API_URL            ex. https://api.example.com/api
#   APP_PUSHER_KEY         clé publique de l'application Soketi
#   APP_PUSHER_HOST        ex. ws.example.com (hôte seul, sans port)
#   APP_PUSHER_PORT        port ws:// (page servie en http), ex. 6001
#   APP_PUSHER_WSS_PORT    port wss:// (page servie en https), ex. 443
#   APP_CSP_CONNECT_EXTRA  origines supplémentaires pour connect-src
set -eu

HTML_DIR=/usr/share/nginx/html
TEMPLATE=/etc/nginx/app/default.conf.template
TARGET=/etc/nginx/conf.d/default.conf

# Échappe une valeur pour une chaîne JavaScript entre guillemets doubles.
js_escape() {
    printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'
}

entry() {
    # entry <clé> <valeur> : n'émet la clé que si la valeur est non vide.
    if [ -n "$2" ]; then
        printf '  "%s": "%s",\n' "$1" "$(js_escape "$2")"
    fi
}

{
    echo "// Généré au démarrage du conteneur par 40-app-runtime-env.sh"
    echo "window.__env = {"
    entry apiUrl "${APP_API_URL:-}"
    entry pusherKey "${APP_PUSHER_KEY:-}"
    entry pusherHost "${APP_PUSHER_HOST:-}"
    entry pusherPort "${APP_PUSHER_PORT:-}"
    entry pusherWssPort "${APP_PUSHER_WSS_PORT:-}"
    echo "};"
} > "$HTML_DIR/env.js"

# connect-src : origines historiques + celles dérivées de la configuration.
connect="'self' http://server.192.168.1.13.sslip.io ws://soketi.192.168.1.13.sslip.io"
connect="$connect https://js.pusher.com wss://*.pusher.com wss://ws.humanicsgroup.com"

if [ -n "${APP_API_URL:-}" ]; then
    # Origine = schéma + hôte[:port], sans le chemin.
    api_origin=$(printf '%s' "$APP_API_URL" | sed -E 's#^([a-zA-Z]+://[^/]+).*#\1#')
    connect="$connect $api_origin"
fi
if [ -n "${APP_PUSHER_HOST:-}" ]; then
    ws_port=${APP_PUSHER_PORT:+:$APP_PUSHER_PORT}
    wss_port=${APP_PUSHER_WSS_PORT:+:$APP_PUSHER_WSS_PORT}
    connect="$connect ws://$APP_PUSHER_HOST$ws_port wss://$APP_PUSHER_HOST$wss_port"
fi
if [ -n "${APP_CSP_CONNECT_EXTRA:-}" ]; then
    connect="$connect $APP_CSP_CONNECT_EXTRA"
fi

# index.html porte une CSP <meta> pour `ng serve` (elle n'autorise en HTTP que
# localhost:8000). Dans l'image, la CSP est servie par nginx en en-tête : la
# balise s'y ajouterait et bloquerait toute API en HTTP hors localhost. Retirée.
sed -i 's#<meta http-equiv="Content-Security-Policy"[^>]*>##' "$HTML_DIR/index.html"

# Le gabarit est conservé intact pour que chaque redémarrage reparte de zéro.
sed "s#__APP_CONNECT_SRC__#$connect#" "$TEMPLATE" > "$TARGET"

echo "40-app-runtime-env: env.js écrit, connect-src = $connect"
