#!/bin/sh
# Entrypoint wrapper of sl-preprod-pg: TLS on, then the entrypoint of the
# image, unchanged. Run with `sh` (the bit +x does not survive every
# checkout), as root, before the server starts.
#
#   POSTGRES_SSL              on (default; require and prefer, the values of
#                             postgres-ha, mean the same here): the server
#                             offers TLS; the API (DB_SSLMODE=prefer) then
#                             encrypts its sessions.
#                             Plain connections are still accepted (the
#                             pg_hba.conf of the image): set DB_SSLMODE=require
#                             on the API to refuse them from its side.
#                             off: no TLS (the server says ssl = off).
#   POSTGRES_TLS_CERT / POSTGRES_TLS_KEY
#                             a certificate and its key mounted in the
#                             container; without them a self-signed pair is
#                             made once (openssl, or the snakeoil pair of the
#                             ssl-cert package when openssl is missing) and
#                             kept in the data volume, outside PGDATA.
#
# Same layout as ../postgres-ha/scripts/network-policy.sh (POSTGRES_SSL
# there also writes the access rules; here they stay those of the image).
# Every file operation in the volume runs AS postgres, so a link planted in
# it never makes root read, chmod or overwrite another file.
set -eu

SSL_MODE="${POSTGRES_SSL:-on}"
TLS_DIR=/var/lib/postgresql/tls

case "$SSL_MODE" in
  on | off) ;;
  require | prefer) SSL_MODE=on ;;
  *)
    echo "postgres-ssl: POSTGRES_SSL must be on, require, prefer or off (got '$SSL_MODE')" >&2
    exit 1
    ;;
esac

if [ "$SSL_MODE" = off ] || [ "${1:-}" != postgres ]; then
  exec docker-entrypoint.sh "$@"
fi

if [ "$(id -u)" = 0 ]; then
  as_pg() { gosu postgres "$@"; }
else
  as_pg() { "$@"; }
fi

if [ -L "$TLS_DIR" ]; then
  echo "postgres-ssl: $TLS_DIR is a symbolic link, refused" >&2
  exit 1
fi
as_pg mkdir -p "$TLS_DIR"
as_pg chmod 700 "$TLS_DIR"

cert="${POSTGRES_TLS_CERT:-}"
key="${POSTGRES_TLS_KEY:-}"
snakeoil_cert=/etc/ssl/certs/ssl-cert-snakeoil.pem
snakeoil_key=/etc/ssl/private/ssl-cert-snakeoil.key

# Root only READS the source files (mounted by the operator, or the
# snakeoil pair of the image); postgres writes its private copy.
copy_pair() {
  as_pg rm -f "$TLS_DIR/server.crt" "$TLS_DIR/server.key"
  as_pg sh -c 'umask 022; cat > "$1"' sh "$TLS_DIR/server.crt" < "$1"
  as_pg sh -c 'umask 077; cat > "$1"' sh "$TLS_DIR/server.key" < "$2"
}

if [ -n "$cert" ] && [ -n "$key" ]; then
  copy_pair "$cert" "$key"
elif [ -L "$TLS_DIR/server.crt" ] || [ -L "$TLS_DIR/server.key" ] || [ ! -s "$TLS_DIR/server.crt" ] || [ ! -s "$TLS_DIR/server.key" ]; then
  if command -v openssl >/dev/null 2>&1; then
    echo "postgres-ssl: making a self-signed certificate"
    as_pg rm -f "$TLS_DIR/server.crt" "$TLS_DIR/server.key"
    as_pg sh -c 'umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -keyout "$1" -out "$2" -subj "/CN=sl-preprod-pg" >/dev/null 2>&1' sh "$TLS_DIR/server.key" "$TLS_DIR/server.crt"
  elif [ -s "$snakeoil_cert" ] && [ -s "$snakeoil_key" ]; then
    echo "postgres-ssl: openssl is missing, using the snakeoil pair of the image"
    copy_pair "$snakeoil_cert" "$snakeoil_key"
  fi
fi

if [ ! -s "$TLS_DIR/server.crt" ] || [ ! -s "$TLS_DIR/server.key" ]; then
  echo "postgres-ssl: WARNING no certificate could be made (neither openssl nor the snakeoil pair): PostgreSQL starts WITHOUT TLS" >&2
  exec docker-entrypoint.sh "$@"
fi

as_pg chmod 644 "$TLS_DIR/server.crt"
as_pg chmod 600 "$TLS_DIR/server.key"

exec docker-entrypoint.sh "$@" \
  -c ssl=on \
  -c "ssl_cert_file=$TLS_DIR/server.crt" \
  -c "ssl_key_file=$TLS_DIR/server.key" \
  -c ssl_min_protocol_version=TLSv1.2
