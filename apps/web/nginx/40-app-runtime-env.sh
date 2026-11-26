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
#   APP_CONSOLE_HOST       hôte de la console de plateforme (PROJECTS_CONSOLE_HOST de
#                          l'API) : sur cet hôte, tout écran hors /console redirige vers /console.
#   APP_REALTIME           `off` : ce déploiement n'a pas de serveur temps réel.
#                          Le front n'ouvre alors aucune connexion (ni Soketi,
#                          ni Supabase Realtime) et les origines Soketi/Pusher
#                          sortent de connect-src. Toute autre valeur, ou
#                          l'absence de la variable : temps réel actif.
#   APP_CSP_CONNECT_EXTRA  origines supplémentaires pour connect-src
#   APP_API_UPSTREAM       ex. http://api:8080 — mode « même origine » : nginx
#                          relaie vers ce conteneur les chemins de l'API
#                          (/api, /auth/v1, /rest/v1, /storage, /platform/v1…)
#                          en gardant l'hôte demandé. Le front et l'API d'un
#                          projet partagent alors une seule adresse : le cookie
#                          de session reste lié à cet hôte (mode multi-projets),
#                          et un seul conteneur sert tous les hôtes. APP_API_URL
#                          vaut alors /api par défaut.
#   APP_API_MAX_BODY       taille maximale d'un envoi relayé à l'API (défaut 100m ;
#                          l'API garde ses propres limites, plus strictes).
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

PROXY_HTTP=/etc/nginx/app/api-proxy-http.conf
PROXY_SERVER=/etc/nginx/app/api-proxy-server.conf
CONSOLE_SERVER=/etc/nginx/app/api-proxy-server-console.conf
rm -f "$PROXY_HTTP" "$PROXY_SERVER" "$CONSOLE_SERVER"

# Sur l'hôte de la console, tout écran mène à /console : les écrans d'un
# projet n'y existent pas (toutes ses routes y répondent 404).
if [ -n "${APP_CONSOLE_HOST:-}" ]; then
    if ! printf '%s' "$APP_CONSOLE_HOST" | grep -Eq '^[A-Za-z0-9.-]+$'; then
        echo "40-app-runtime-env: APP_CONSOLE_HOST invalide (attendu un nom d'hôte)" >&2
        exit 1
    fi
    # Au niveau du serveur, pour garder les limites et les en-têtes de `location /`.
    # Tout écran (un chemin sans extension) hors /console y mène : la connexion
    # d'un projet ouverte ici n'aurait que des 404 pour réponse. Les fichiers,
    # /console, /platform et /health passent.
    cat > "$CONSOLE_SERVER" <<CONF
    if (\$host = "$APP_CONSOLE_HOST") { rewrite "^/(?!console(/|\$)|platform/|assets/|health\$)[^.]*\$" /console redirect; }
CONF
fi

if [ -n "${APP_API_UPSTREAM:-}" ]; then
    # Une adresse http(s)://hôte[:port] et rien d'autre : elle est écrite dans la configuration.
    if ! printf '%s' "$APP_API_UPSTREAM" | grep -Eq '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$'; then
        echo "40-app-runtime-env: APP_API_UPSTREAM invalide (attendu http://hôte:port)" >&2
        exit 1
    fi
    APP_API_URL=${APP_API_URL:-/api}
    if ! printf '%s' "${APP_API_MAX_BODY:-100m}" | grep -Eq '^[0-9]+[kKmMgG]?$' || [ "${APP_API_MAX_BODY:-100m}" = "0" ]; then
        echo "40-app-runtime-env: APP_API_MAX_BODY invalide (ex. 100m ; 0, sans limite, est refusé)" >&2
        exit 1
    fi

    cat > "$PROXY_HTTP" <<'CONF'
# Le schéma vu par le client : celui que le proxy amont annonce, sinon le nôtre.
map $http_x_forwarded_proto $app_forwarded_proto {
    default $http_x_forwarded_proto;
    ''      $scheme;
}
CONF

    {
        # `^~` : ces préfixes passent avant les règles par extension (.js, .png…).
        for prefix in /api/ /auth/v1/ /rest/v1 /storage/ /realtime/v1/ /sync/v1/ /vector/v1/ /platform/v1/             /graphql/ /horizon /vendor/horizon/ /.well-known/ /oauth/authorize /oauth/register /oauth/revoke /oauth/token; do
            echo "    location ^~ $prefix { include /etc/nginx/app/api-proxy-pass.conf; }"
        done
        echo "    location = /up { include /etc/nginx/app/api-proxy-pass.conf; }"
    } > "$PROXY_SERVER"

    cat > /etc/nginx/app/api-proxy-pass.conf <<CONF
proxy_pass $APP_API_UPSTREAM;
proxy_http_version 1.1;
proxy_set_header Host \$host;
proxy_set_header X-Real-IP \$remote_addr;
proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto \$app_forwarded_proto;
proxy_set_header Connection "";
proxy_buffering off;
proxy_read_timeout 300s;
client_max_body_size ${APP_API_MAX_BODY:-100m};
# Un en-tête déclaré ici : les en-têtes du front (sa CSP) ne s'ajoutent pas aux réponses de l'API.
add_header X-Content-Type-Options "nosniff" always;
CONF
fi

# Seule la valeur exacte `off` coupe le temps réel.
REALTIME=on
if [ "${APP_REALTIME:-}" = "off" ]; then
    REALTIME=off
fi

{
    echo "// Généré au démarrage du conteneur par 40-app-runtime-env.sh"
    echo "window.__env = {"
    entry apiUrl "${APP_API_URL:-}"
    entry pusherKey "${APP_PUSHER_KEY:-}"
    entry pusherHost "${APP_PUSHER_HOST:-}"
    entry pusherPort "${APP_PUSHER_PORT:-}"
    entry pusherWssPort "${APP_PUSHER_WSS_PORT:-}"
    if [ "$REALTIME" = "off" ]; then
        entry realtime off
    fi
    echo "};"
} > "$HTML_DIR/env.js"

# connect-src : origines historiques + celles dérivées de la configuration.
# Sans temps réel (APP_REALTIME=off), aucune origine Soketi/Pusher n'est autorisée.
connect="'self' http://server.192.168.1.13.sslip.io"
if [ "$REALTIME" != "off" ]; then
    connect="$connect ws://soketi.192.168.1.13.sslip.io"
    connect="$connect https://js.pusher.com wss://*.pusher.com wss://ws.humanicsgroup.com"
fi

# Une adresse relative (/api, mode « même origine ») est couverte par 'self'.
if printf '%s' "${APP_API_URL:-}" | grep -Eq '^[a-zA-Z]+://'; then
    # Origine = schéma + hôte[:port], sans le chemin.
    api_origin=$(printf '%s' "$APP_API_URL" | sed -E 's#^([a-zA-Z]+://[^/]+).*#\1#')
    connect="$connect $api_origin"
fi
if [ -n "${APP_PUSHER_HOST:-}" ] && [ "$REALTIME" != "off" ]; then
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
