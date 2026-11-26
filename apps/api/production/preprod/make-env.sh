#!/bin/sh
# Writes the two environment files of the pre-production stack (stack.env for
# the application, db.env for PostgreSQL, redis.env for Redis), with generated secrets that are
# never printed. Run once on the server, as root:
#
#   sh make-env.sh 192.168.1.13.sslip.io          (HTTP, LAN)
#   sh make-env.sh preprod.example.com https      (HTTPS)
#
# Kept when it already exists: the secrets must not change under a database
# that was initialised with them (remove the volumes and the file together).
set -eu

DOMAIN=${1:?usage: sh make-env.sh <base domain> [http|https]}
SCHEME=${2:-http}
DIR=${SL_PREPROD_DIR:-/etc/dokploy/sl-preprod}
FILE="$DIR/stack.env"
DBFILE="$DIR/db.env"
REDISFILE="$DIR/redis.env"

if [ -f "$FILE" ]; then
    echo "$FILE already exists: left as it is"
    exit 0
fi

umask 077
mkdir -p "$DIR"
secret() { openssl rand -hex 24; }
SECURE=false
if [ "$SCHEME" = "https" ]; then
    SECURE=true
fi

INSTALL_DB_PASSWORD=$(secret)
REGISTRY_DB_PASSWORD=$(secret)
ADMIN_DB_PASSWORD=$(secret)
REDIS_PASSWORD=$(secret)

# For the PostgreSQL container only: the application never gets the password
# of the superuser.
cat > "$DBFILE" <<ENV
POSTGRES_PASSWORD=$(secret)
INSTALL_DB_PASSWORD=$INSTALL_DB_PASSWORD
REGISTRY_DB_PASSWORD=$REGISTRY_DB_PASSWORD
ADMIN_DB_PASSWORD=$ADMIN_DB_PASSWORD
ENV

# For the Redis container only.
cat > "$REDISFILE" <<ENV
REDIS_PASSWORD=$REDIS_PASSWORD
ENV

cat > "$FILE" <<ENV
APP_NAME=sl-preprod
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=$SCHEME://slp-p1.$DOMAIN
APP_URL_API=$SCHEME://slp-p1.$DOMAIN/api
APP_URL_FRONTEND=$SCHEME://slp-p1.$DOMAIN
ADMIN_EMAIL=admin@sl-preprod.test
ADMIN_PASSWORD=Aa1!$(secret)
LOG_CHANNEL=stderr
LOG_LEVEL=warning
DB_CONNECTION=pgsql
DB_HOST=sl-preprod-pg
DB_PORT=5432
DB_DATABASE=sl_install
DB_USERNAME=sl_install
DB_PASSWORD=$INSTALL_DB_PASSWORD
REDIS_HOST=sl-preprod-redis
REDIS_PORT=6379
REDIS_PASSWORD=$REDIS_PASSWORD
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
BROADCAST_CONNECTION=log
MAIL_MAILER=log
FILESYSTEM_DISK=local
TRUSTED_PROXIES=*
# SESSION_DOMAIN stays empty: a cookie belongs to the host that set it, so to
# one project (docs/conception-multi-projets.md).
SESSION_SECURE_COOKIE=$SECURE
SANCTUM_STATEFUL_DOMAINS=slp-p1.$DOMAIN
CORS_ALLOWED_ORIGINS=$SCHEME://slp-p1.$DOMAIN
BACKUP_SETTINGS_KEY=base64:$(openssl rand -base64 32)
PROJECTS_MODE=registry
PROJECTS_CONSOLE_HOST=slp-console.$DOMAIN
PLATFORM_DB_HOST=sl-preprod-pg
PLATFORM_DB_PORT=5432
PLATFORM_DB_DATABASE=sl_registry
PLATFORM_DB_USERNAME=sl_registry
PLATFORM_DB_PASSWORD=$REGISTRY_DB_PASSWORD
PLATFORM_ADMIN_DB_DATABASE=postgres
PLATFORM_ADMIN_DB_USERNAME=sl_admin
PLATFORM_ADMIN_DB_PASSWORD=$ADMIN_DB_PASSWORD
PROJECTS_DB_TEMPLATE=sl_template
PROJECTS_BACKUP_ROOT=/var/backups/projects
PROJECTS_BACKUP_KEY=base64:$(openssl rand -base64 32)
ENV

echo "$FILE, $DBFILE and $REDISFILE written (0600). Variables of the orchestrator: SL_PREPROD_DOMAIN=$DOMAIN SL_PREPROD_SCHEME=$SCHEME SL_PREPROD_SECURE_COOKIE=$SECURE"
