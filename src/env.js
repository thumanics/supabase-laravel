// Configuration d'exécution. En développement ce fichier reste vide et
// l'application utilise src/environments/environment.ts ; dans l'image Docker
// il est réécrit au démarrage par nginx/40-app-runtime-env.sh (copié dans
// /docker-entrypoint.d) à partir des variables APP_API_URL, APP_PUSHER_KEY,
// APP_PUSHER_HOST, APP_PUSHER_PORT et APP_PUSHER_WSS_PORT.
window.__env = window.__env || {};
