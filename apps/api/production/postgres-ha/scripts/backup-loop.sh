#!/bin/sh
# Backup companion of the primary (service `postgres-backup`): shares its
# data directory, its socket and the pgBackRest repository.
#
# - creates the stanza once the primary answers (until then the primary
#   cannot archive its WAL: it keeps the segments and retries);
# - takes a full backup when the repository has none;
# - then, every BACKUP_INTERVAL_HOURS: a differential backup, or a full one
#   every BACKUP_FULL_EVERY_DAYS. pgBackRest expires what the retention
#   (PGBACKREST_REPO1_RETENTION_FULL) no longer keeps, WAL included.
#
# Restoring to a point in time needs one base backup taken BEFORE that
# point and every WAL segment since: both live in the repository.
set -u

STANZA="${PGBACKREST_STANZA:-main}"
INTERVAL_HOURS="${BACKUP_INTERVAL_HOURS:-24}"
FULL_EVERY_DAYS="${BACKUP_FULL_EVERY_DAYS:-7}"

log() { echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) backup: $*"; }

until pg_isready -q -h /var/run/postgresql -U "${POSTGRES_USER:-postgres}"; do
  log "waiting for the primary"
  sleep 3
done

# Idempotent: creates the stanza, or checks the existing one matches this cluster.
until pgbackrest --stanza="$STANZA" stanza-create; do
  log "the stanza could not be created yet, retrying"
  sleep 10
done

last_full=0
if ! pgbackrest --stanza="$STANZA" info --output=json | grep -q '"type":"full"'; then
  log "no backup yet: taking the first full backup"
  pgbackrest --stanza="$STANZA" --type=full backup && last_full=$(date +%s)
else
  last_full=$(date +%s)
fi

while true; do
  sleep "$((INTERVAL_HOURS * 3600))"
  now=$(date +%s)
  if [ "$((now - last_full))" -ge "$((FULL_EVERY_DAYS * 86400))" ]; then
    log "full backup"
    pgbackrest --stanza="$STANZA" --type=full backup && last_full=$now
  else
    log "differential backup"
    pgbackrest --stanza="$STANZA" --type=diff backup
  fi
done
