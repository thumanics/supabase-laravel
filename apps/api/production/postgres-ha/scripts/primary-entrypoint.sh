#!/bin/sh
# Entrypoint of the primary (service `postgres`).
#
# A restore to a point in time asked from the studio cannot be done while
# PostgreSQL runs. The backup companion writes the request in the repository
# volume and stops the server; Docker restarts the container, and this
# script, before PostgreSQL starts, rewrites the data directory as it was at
# the instant asked. PostgreSQL then replays the WAL up to that instant and
# opens for writes on a new timeline.
#
# Without a request this is the entrypoint of the image, unchanged.
set -u

CONTROL=/var/lib/pgbackrest/control
REQUEST="$CONTROL/restore.request"
RESULT="$CONTROL/restore.result"
STANZA="${PGBACKREST_STANZA:-main}"

# Optional encryption of the repository (unset when empty).
. /usr/local/bin/pgbackrest-cipher.sh

if [ -s "$REQUEST" ] && [ -s "${PGDATA:-/nonexistent}/PG_VERSION" ]; then
  id=$(sed -n 1p "$REQUEST")
  target=$(sed -n 2p "$REQUEST")
  mv "$REQUEST" "$CONTROL/restore.running"
  echo "restore: request $id, to $target"

  if output=$(gosu postgres pgbackrest --stanza="$STANZA" --delta --type=time "--target=$target" --target-action=promote restore 2>&1); then
    state=restored
    message="Restored to $target."
  else
    state=failed
    message=$(printf '%s' "$output" | tail -n 1 | cut -c1-400)
  fi

  echo "restore: $state"
  printf '%s\n%s\n%s\n%s\n' "$id" "$target" "$state" "$message" > "$RESULT"
  chown postgres:postgres "$RESULT"
  rm -f "$CONTROL/restore.running"
fi

# Access rules and TLS from the environment (network-policy.sh).
. /usr/local/bin/network-policy.sh

# shellcheck disable=SC2086 # the options are words on purpose
exec docker-entrypoint.sh "$@" $POSTGRES_TLS_ARGS
