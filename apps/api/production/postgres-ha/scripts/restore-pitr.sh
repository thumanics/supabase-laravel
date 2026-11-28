#!/bin/sh
# Restores the primary to a point in time. Run it with the stack stopped:
#
#   docker compose stop postgres postgres-backup postgres-replica
#   docker compose run --rm --entrypoint restore-pitr.sh postgres "2026-11-16 12:00:00+00"
#   docker compose up -d postgres postgres-backup
#   docker compose up -d postgres-replica   (it copies the primary again by itself, after a couple of minutes)
#
# Without an argument, restores to the end of the archived WAL (the latest
# state the repository knows). The data directory is rewritten in place
# (--delta: only what differs is copied); everything written after the
# target is gone, which is the point. PostgreSQL replays the WAL up to the
# target at its next start, then opens for writes on a new timeline.
set -eu

STANZA="${PGBACKREST_STANZA:-main}"
TARGET="${1:-}"

# Optional encryption of the repository (unset when empty).
. /usr/local/bin/pgbackrest-cipher.sh

if [ "$(id -u)" = "0" ]; then
  exec gosu postgres "$0" "$@"
fi

if [ -n "$TARGET" ]; then
  echo "restore: to $TARGET"
  pgbackrest --stanza="$STANZA" --delta --type=time "--target=$TARGET" --target-action=promote restore
else
  echo "restore: to the end of the archive"
  pgbackrest --stanza="$STANZA" --delta restore
fi

echo "restore: done, start the primary to replay the WAL"
