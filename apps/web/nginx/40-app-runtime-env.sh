#!/bin/sh
# Configuration d'exécution du frontend.
#
# Exécuté par l'entrypoint de l'image nginx (/docker-entrypoint.d) à chaque
# démarrage du conteneur. Il écrit /usr/share/nginx/html/env.js (lu par
# index.html avant les bundles Angular) et rend la configuration nginx avec une
# Content-Security-Policy qui autorise exactement l'API et le serveur Soketi
# configurés. Une même image sert ainsi la recette et la production.
#
# Deux modes pour connect-src :
#   - strict, dès que APP_API_URL, APP_API_UPSTREAM ou APP_PUSHER_HOST est
#     fourni : 'self', l'origine de APP_API_URL (si absolue), ws(s)://APP_PUSHER_HOST
#     (sauf APP_REALTIME=off) et APP_CSP_CONNECT_EXTRA. Rien d'autre.
#   - historique, quand aucune des trois n'est fournie : le conteneur vit sur
#     les valeurs compilées dans environment.prod.ts, et la liste d'origines qui
#     va avec est gardée telle quelle.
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
#   APP_REALTIME_DRIVER    `pusher` (Soketi, défaut) ou `phoenix` (Supabase
#                          Realtime) : le serveur sur lequel l'API diffuse
#                          (BROADCAST_CONNECTION). Avec `phoenix` en mode strict,
#                          l'adresse ws(s):// que l'API annonce au front doit
#                          figurer dans APP_CSP_CONNECT_EXTRA si elle n'est pas
#                          celle de la page.
#   APP_CSP_CONNECT_EXTRA  origines supplémentaires pour connect-src
#   APP_API_UPSTREAM       ex. http://api:8080 — mode « même origine » : nginx
#                          relaie vers ce conteneur les chemins de l'API
#                          (/api, /auth/v1, /rest/v1, /storage, /functions/v1,
#                          /platform/v1…)
#                          en gardant l'hôte demandé. Le front et l'API d'un
#                          projet partagent alors une seule adresse : le cookie
#                          de session reste lié à cet hôte (mode multi-projets),
#                          et un seul conteneur sert tous les hôtes. APP_API_URL
#                          vaut alors /api par défaut.
#   APP_API_MAX_BODY       taille maximale d'un envoi relayé à l'API (défaut 100m ;
#                          l'API garde ses propres limites, plus strictes).
#   APP_REALTIME_UPSTREAM  ex. http://realtime-dev.supabase-realtime:4000 — le
#                          serveur Supabase Realtime (Phoenix). nginx lui relaie
#                          /realtime/v1/websocket (vers /socket/websocket, avec
#                          l'Upgrade WebSocket) et /realtime/v1/api/broadcast
#                          (vers /api/broadcast) : ce qu'ouvre un client
#                          @supabase/supabase-js d'origine. Rien d'autre du
#                          serveur (ni /api/tenants) n'est exposé ; le reste de
#                          /realtime/v1 reste à l'API. Vide : rien ne change.
#   APP_REALTIME_TENANT    locataire fixe du serveur (ex. realtime-dev). Le
#                          serveur lit son locataire dans le premier libellé de
#                          l'en-tête Host : vide, nginx transmet l'hôte du
#                          visiteur (un projet par hôte, le locataire est le
#                          premier libellé de l'hôte du projet) ; renseigné,
#                          nginx envoie Host: <locataire>.realtime pour tous.
#   APP_REAL_IP_FROM       adresses ou plages CIDR (IPv4 ou IPv6, séparées par des
#                          virgules) des proxys placés devant ce conteneur, ex.
#                          10.0.0.0/8,172.16.0.0/12,192.168.0.0/16 pour Traefik
#                          sur un réseau Docker. nginx lit alors l'adresse du
#                          visiteur dans X-Forwarded-For quand la requête vient de
#                          l'un d'eux (set_real_ip_from, real_ip_recursive on) :
#                          les limites de débit comptent par visiteur, et l'API
#                          reçoit cette adresse (X-Real-IP, X-Forwarded-For).
#                          Ne lister que des proxys qui écrivent eux-mêmes
#                          X-Forwarded-For : un visiteur dont l'adresse est dans
#                          la liste choisirait la sienne.
#                          Sans cette variable, nginx ne voit que l'adresse du
#                          proxy : la limite de l'API relayée (100 requêtes/s)
#                          deviendrait un seul compteur pour tous les visiteurs.
#                          Elle ne s'applique donc qu'aux requêtes arrivées sans
#                          X-Forwarded-For (aucun proxy devant), comptées par
#                          adresse ; les autres ne sont pas limitées par nginx
#                          (clé vide) et il reste les limites de l'API. Derrière
#                          un proxy, renseigner APP_REAL_IP_FROM.
set -eu

HTML_DIR=/usr/share/nginx/html
TEMPLATE=/etc/nginx/app/default.conf.template
TARGET=/etc/nginx/conf.d/default.conf
# Les en-têtes de sécurité (CSP comprise) : un seul fichier, inclus par TARGET.
HEADERS_TEMPLATE=/etc/nginx/app/security-headers.conf.template
HEADERS_TARGET=/etc/nginx/app/security-headers.conf

# Mode strict : décidé sur ce que le conteneur a reçu, avant toute valeur par
# défaut posée plus bas (APP_API_URL=/api en mode « même origine »).
STRICT=off
if [ -n "${APP_API_URL:-}" ] || [ -n "${APP_API_UPSTREAM:-}" ] || [ -n "${APP_PUSHER_HOST:-}" ]; then
    STRICT=on
fi

if [ -n "${APP_REALTIME_DRIVER:-}" ] && [ "$APP_REALTIME_DRIVER" != "pusher" ] && [ "$APP_REALTIME_DRIVER" != "phoenix" ]; then
    echo "40-app-runtime-env: APP_REALTIME_DRIVER invalide (attendu pusher ou phoenix)" >&2
    exit 1
fi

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

# PROXY_HTTP n'est plus écrit (le schéma du client est calculé dans nginx.conf) :
# il n'est nommé que pour retirer celui qu'un démarrage précédent aurait laissé.
PROXY_HTTP=/etc/nginx/app/api-proxy-http.conf
PROXY_SERVER=/etc/nginx/app/api-proxy-server.conf
CONSOLE_SERVER=/etc/nginx/app/api-proxy-server-console.conf
REALTIME_SERVER=/etc/nginx/app/api-proxy-server-realtime.conf
rm -f "$PROXY_HTTP" "$PROXY_SERVER" "$CONSOLE_SERVER" "$REALTIME_SERVER"

# Qui est le visiteur (inclus au niveau http par la configuration nginx, donc
# toujours écrit) : les proxys de confiance, s'il y en a, et la clé de la
# limite de l'API relayée.
CLIENT_ADDRESS=/etc/nginx/app/client-address.conf
{
    echo "# Généré au démarrage du conteneur par 40-app-runtime-env.sh"
    if [ -n "${APP_REAL_IP_FROM:-}" ]; then
        # Chaque valeur est écrite dans la configuration : une adresse ou une
        # plage CIDR, rien d'autre.
        for range in $(printf '%s' "$APP_REAL_IP_FROM" | tr ',' ' '); do
            if ! printf '%s' "$range" | grep -Eq '^(([0-9]{1,3}\.){3}[0-9]{1,3}(/([0-9]|[12][0-9]|3[0-2]))?|[0-9A-Fa-f]*:[0-9A-Fa-f:]*(/([0-9]|[1-9][0-9]|1[01][0-9]|12[0-8]))?)$'; then
                echo "40-app-runtime-env: APP_REAL_IP_FROM invalide : « $range » (attendu des adresses ou plages CIDR séparées par des virgules)" >&2
                exit 1
            fi
            echo "set_real_ip_from $range;"
        done
        echo "real_ip_header X-Forwarded-For;"
        echo "real_ip_recursive on;"
        # $remote_addr est l'adresse du visiteur : la limite compte par visiteur.
        echo "map '' \$app_api_limit_key { default \$binary_remote_addr; }"
    else
        # Sans proxy déclaré : l'adresse vue n'est celle du visiteur que si
        # aucun proxy n'a relayé la requête. Sinon, clé vide : pas de limite ici.
        echo "map \$http_x_forwarded_for \$app_api_limit_key { default ''; '' \$binary_remote_addr; }"
    fi
} > "$CLIENT_ADDRESS"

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

    {
        # `^~` : ces préfixes passent avant les règles par extension (.js, .png…).
        for prefix in /api/ /auth/v1/ /rest/v1 /storage/ /realtime/v1/ /sync/v1/ /vector/v1/ /platform/v1/ /functions/v1/ /graphql/ /horizon /vendor/horizon/ /.well-known/ /oauth/authorize /oauth/register /oauth/revoke /oauth/token; do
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
proxy_set_header X-Forwarded-Proto \$app_client_scheme;
proxy_set_header Connection "";
proxy_buffering off;
proxy_read_timeout 300s;
client_max_body_size ${APP_API_MAX_BODY:-100m};
# Garde-fou, pas un quota : 100 requêtes/s par visiteur (zone api de nginx.conf,
# clé \$app_api_limit_key : voir APP_REAL_IP_FROM), 300 d'avance servies sans attente. 429 et non le 503 par défaut : le front lit
# un 503 comme « serveur injoignable » et passerait hors ligne.
limit_req zone=api burst=300 nodelay;
limit_req_status 429;
# Des en-têtes déclarés ici : ceux du front (sa CSP) ne s'ajoutent pas aux réponses de l'API.
add_header X-Content-Type-Options "nosniff" always;
add_header Strict-Transport-Security \$app_hsts always;
CONF
fi

# Supabase Realtime (Phoenix) pour un client @supabase/supabase-js d'origine :
# deux chemins exacts (`=` passe avant le préfixe ^~ /realtime/v1/ relayé à
# l'API), rien d'autre du serveur.
if [ -n "${APP_REALTIME_UPSTREAM:-}" ]; then
    if ! printf '%s' "$APP_REALTIME_UPSTREAM" | grep -Eq '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$'; then
        echo "40-app-runtime-env: APP_REALTIME_UPSTREAM invalide (attendu http://hôte:port)" >&2
        exit 1
    fi
    # Le serveur choisit le locataire d'après le premier libellé de Host.
    realtime_host='$host'
    if [ -n "${APP_REALTIME_TENANT:-}" ]; then
        if ! printf '%s' "$APP_REALTIME_TENANT" | grep -Eq '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$'; then
            echo "40-app-runtime-env: APP_REALTIME_TENANT invalide (attendu un libellé d'hôte : a-z, 0-9, tirets)" >&2
            exit 1
        fi
        realtime_host="$APP_REALTIME_TENANT.realtime"
    fi

    cat > "$REALTIME_SERVER" <<CONF
    # Généré au démarrage du conteneur par 40-app-runtime-env.sh (APP_REALTIME_UPSTREAM).
    location = /realtime/v1/websocket {
        rewrite ^ /socket/websocket break;
        proxy_pass $APP_REALTIME_UPSTREAM;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $realtime_host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$app_client_scheme;
        proxy_buffering off;
        # Une connexion vit longtemps : le client envoie un battement toutes les 25 s.
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
    location = /realtime/v1/api/broadcast {
        rewrite ^ /api/broadcast break;
        proxy_pass $APP_REALTIME_UPSTREAM;
        proxy_http_version 1.1;
        proxy_set_header Host $realtime_host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$app_client_scheme;
        proxy_set_header Connection "";
        client_max_body_size 1m;
        limit_req zone=api burst=300 nodelay;
        limit_req_status 429;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Strict-Transport-Security \$app_hsts always;
    }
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
    entry realtimeDriver "${APP_REALTIME_DRIVER:-}"
    if [ "$REALTIME" = "off" ]; then
        entry realtime off
    fi
    echo "};"
} > "$HTML_DIR/env.js"

# connect-src. Sans temps réel (APP_REALTIME=off), aucune origine Soketi/Pusher
# n'est autorisée, dans les deux modes.
connect="'self'"
if [ "$STRICT" = "off" ]; then
    # Repli historique : rien n'a été fourni, le front utilise l'API et le
    # Soketi compilés dans environment.prod.ts. Ces origines vont avec ces
    # valeurs-là et ne sont ajoutées dans aucun autre cas.
    connect="$connect http://server.192.168.1.13.sslip.io"
    if [ "$REALTIME" != "off" ]; then
        connect="$connect ws://soketi.192.168.1.13.sslip.io"
        connect="$connect https://js.pusher.com wss://*.pusher.com wss://ws.humanicsgroup.com"
    fi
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

# Les gabarits sont conservés intacts pour que chaque redémarrage reparte de zéro.
sed "s#__APP_CONNECT_SRC__#$connect#" "$HEADERS_TEMPLATE" > "$HEADERS_TARGET"
sed "s#__APP_CONNECT_SRC__#$connect#" "$TEMPLATE" > "$TARGET"

# En mode strict, ce que la CSP ne laisse plus passer se dit au démarrage.
if [ "$STRICT" = "on" ] && [ "$REALTIME" != "off" ]; then
    if [ "${APP_REALTIME_DRIVER:-pusher}" = "phoenix" ]; then
        if [ -z "${APP_CSP_CONNECT_EXTRA:-}" ]; then
            echo "40-app-runtime-env: attention, APP_REALTIME_DRIVER=phoenix sans APP_CSP_CONNECT_EXTRA : l'adresse ws(s):// de Supabase Realtime n'est autorisée que si elle est celle de la page" >&2
        fi
    elif [ -z "${APP_PUSHER_HOST:-}" ]; then
        echo "40-app-runtime-env: attention, APP_PUSHER_HOST absent : le front vise le Soketi compilé, que connect-src n'autorise plus. Fournir APP_PUSHER_HOST ou APP_REALTIME=off" >&2
    fi
fi

echo "40-app-runtime-env: env.js écrit, connect-src ($( [ "$STRICT" = "on" ] && echo strict || echo historique )) = $connect"
