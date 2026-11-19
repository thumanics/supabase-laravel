#!/bin/sh
# Who may reach PostgreSQL over the network, and how (sourced by the
# entrypoints of the primary and of the replica, as root, before the server
# starts). It writes the access rules (pg_hba.conf) and the TLS settings
# from three variables:
#
#   POSTGRES_SSL              require (default): every network connection is
#                             encrypted, a plain one is refused; prefer: TLS is
#                             offered, plain connections are still accepted;
#                             off: no TLS at all (development only).
#   POSTGRES_ALLOWED_CIDRS    comma-separated networks allowed to connect,
#                             e.g. "10.0.0.0/8,192.168.1.0/24"; `samenet` = the
#                             networks this container is on (the Docker network
#                             of the stack); default `all`, i.e. any address
#                             that can reach the published port — narrow it in
#                             production, or keep POSTGRES_BIND=127.0.0.1.
#   POSTGRES_TLS_CERT / POSTGRES_TLS_KEY
#                             paths of a certificate and its key mounted in the
#                             container; without them a self-signed pair is
#                             made once and kept in the data volume (enough
#                             for encryption; clients that verify the server
#                             need a real certificate).
#
# Connections from inside the container (unix socket, 127.0.0.1) are always
# trusted: whoever is in the container already owns the data.
#
# Sets POSTGRES_TLS_ARGS for the caller: the `-c` options to give the server.

SSL_MODE="${POSTGRES_SSL:-require}"
CIDRS="${POSTGRES_ALLOWED_CIDRS:-all}"
HBA=/etc/postgresql/pg_hba.conf
TLS_DIR=/var/lib/postgresql/tls

case "$SSL_MODE" in
  require | prefer | off) ;;
  *)
    echo "network-policy: POSTGRES_SSL must be require, prefer or off (got '$SSL_MODE')" >&2
    exit 1
    ;;
esac

POSTGRES_TLS_ARGS=""
host_kind=host

if [ "$SSL_MODE" != off ]; then
  cert="${POSTGRES_TLS_CERT:-}"
  key="${POSTGRES_TLS_KEY:-}"

  # The TLS directory lives in the data volume, which the postgres user
  # controls: every file operation there runs AS postgres (never as root),
  # so a link planted in it can never make root read, chmod or overwrite
  # another file of the container.
  as_pg() { gosu postgres "$@"; }

  if [ -L "$TLS_DIR" ]; then
    echo "network-policy: $TLS_DIR is a symbolic link, refused" >&2
    exit 1
  fi
  as_pg mkdir -p "$TLS_DIR"
  as_pg chmod 700 "$TLS_DIR"

  if [ -z "$cert" ] || [ -z "$key" ]; then
    cert="$TLS_DIR/server.crt"
    key="$TLS_DIR/server.key"
    if [ -L "$cert" ] || [ -L "$key" ] || [ ! -s "$cert" ] || [ ! -s "$key" ]; then
      echo "network-policy: making a self-signed certificate"
      as_pg rm -f "$cert" "$key"
      as_pg sh -c 'umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -keyout "$1" -out "$2" -subj "/CN=postgres" >/dev/null 2>&1' sh "$key" "$cert"
    fi
  else
    # A mounted key may belong to root and be readable by all: PostgreSQL
    # refuses that, so postgres gets a private copy. Root only READS the
    # mounted files (paths chosen by the operator); postgres writes the copy.
    as_pg rm -f "$TLS_DIR/mounted.crt" "$TLS_DIR/mounted.key"
    as_pg sh -c 'umask 022; cat > "$1"' sh "$TLS_DIR/mounted.crt" < "$cert"
    as_pg sh -c 'umask 077; cat > "$1"' sh "$TLS_DIR/mounted.key" < "$key"
    cert="$TLS_DIR/mounted.crt"
    key="$TLS_DIR/mounted.key"
  fi

  as_pg chmod 600 "$key"
  POSTGRES_TLS_ARGS="-c ssl=on -c ssl_cert_file=$cert -c ssl_key_file=$key -c ssl_min_protocol_version=TLSv1.2"

  if [ "$SSL_MODE" = require ]; then
    host_kind=hostssl
  fi
fi

{
  echo "# Written at start by network-policy.sh (POSTGRES_SSL=$SSL_MODE, POSTGRES_ALLOWED_CIDRS=$CIDRS)."
  echo "local   all             all                                     trust"
  echo "host    all             all             127.0.0.1/32            trust"
  echo "host    all             all             ::1/128                 trust"

  # Streaming replication: the role `replicator` only, from the Docker network
  # of the stack, never from the outside.
  echo "$host_kind replication     replicator      samenet                 scram-sha-256"

  old_ifs=$IFS
  IFS=,
  for cidr in $CIDRS; do
    cidr=$(printf '%s' "$cidr" | tr -d ' ')
    [ -n "$cidr" ] || continue
    case "$cidr" in
      all | samenet | samehost | */* | *:*) ;;
      *) cidr="$cidr/32" ;;
    esac
    echo "$host_kind all             all             $cidr            scram-sha-256"
  done
  IFS=$old_ifs

  # Anything else is refused, encrypted or not.
  echo "host    all             all             all                     reject"
} > "$HBA"

chown postgres:postgres "$HBA"
chmod 640 "$HBA"
