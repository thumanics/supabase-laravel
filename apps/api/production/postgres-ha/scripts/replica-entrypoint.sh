#!/bin/sh
# Read replica (service `postgres-replica`): a hot standby that follows the
# primary by streaming replication.
#
# First start (empty data directory): copies the primary with pg_basebackup,
# which also writes the standby settings (-R) and creates the replication
# slot that keeps on the primary the WAL this replica has not received yet.
# Next starts: PostgreSQL resumes from where it stopped.
#
# After the primary is restored to a point in time, this replica follows a
# history that no longer exists and can never catch up. A watchdog notices
# it (the primary answers, yet nothing is received for
# REPLICA_RECLONE_AFTER_SECONDS): it stops PostgreSQL, Docker restarts the
# container and the copy is taken again. 0 turns the watchdog off (then
# remove the volume by hand after a restore).
set -eu

PRIMARY_HOST="${PRIMARY_HOST:-postgres}"
PRIMARY_PORT="${PRIMARY_PORT:-5432}"
SLOT="${REPLICA_SLOT:-replica1}"
RECLONE_AFTER="${REPLICA_RECLONE_AFTER_SECONDS:-120}"
RECLONE_MARK="$(dirname "$PGDATA")/reclone"

if [ -e "$RECLONE_MARK" ]; then
  echo "replica: the history of the primary changed, copying it again"
  rm -rf "${PGDATA:?}"
  rm -f "$RECLONE_MARK"
fi

if [ ! -s "$PGDATA/PG_VERSION" ]; then
  echo "replica: first start, copying the primary ($PRIMARY_HOST:$PRIMARY_PORT)"
  mkdir -p "$PGDATA"
  chown -R postgres:postgres "$(dirname "$PGDATA")"
  chmod 700 "$PGDATA"

  until gosu postgres pg_isready -q -h "$PRIMARY_HOST" -p "$PRIMARY_PORT"; do
    echo "replica: waiting for the primary"
    sleep 3
  done

  # --create-slot fails when the slot is already there (a replica rebuilt on
  # a primary that kept it): the slot is then simply reused.
  if ! gosu postgres env PGPASSWORD="$REPLICATION_PASSWORD" pg_basebackup \
        -h "$PRIMARY_HOST" -p "$PRIMARY_PORT" -U replicator -D "$PGDATA" -R -X stream --create-slot --slot="$SLOT"; then
    rm -rf "${PGDATA:?}"/*
    gosu postgres env PGPASSWORD="$REPLICATION_PASSWORD" pg_basebackup \
        -h "$PRIMARY_HOST" -p "$PRIMARY_PORT" -U replicator -D "$PGDATA" -R -X stream --slot="$SLOT"
  fi
fi

# The copy of a primary that was restored to a point in time carries the
# settings of that restore (postgresql.auto.conf: where to stop, the command
# that fetches the archive). On a standby they stop the replay before it is
# consistent, and PostgreSQL refuses to start: they are removed, at every
# start, the streaming settings written by pg_basebackup are kept.
AUTO_CONF="$PGDATA/postgresql.auto.conf"
if [ -f "$AUTO_CONF" ] && grep -qE '^[[:space:]]*(restore_command|recovery_target[a-z_]*)[[:space:]]*=' "$AUTO_CONF"; then
  echo "replica: dropping the restore settings inherited from the primary"
  sed -i -E '/^[[:space:]]*(restore_command|recovery_target[a-z_]*)[[:space:]]*=/d' "$AUTO_CONF"
fi

if [ "$RECLONE_AFTER" -gt 0 ]; then
  (
    silent=0
    while sleep 30; do
      receiving=$(gosu postgres psql -h /var/run/postgresql -U "${POSTGRES_USER:-postgres}" -d postgres -XAtqc \
        "select count(*) from pg_stat_wal_receiver where status = 'streaming'" 2>/dev/null) || continue
      if [ "$receiving" = "1" ] || ! gosu postgres pg_isready -q -h "$PRIMARY_HOST" -p "$PRIMARY_PORT"; then
        silent=0
        continue
      fi
      silent=$((silent + 30))
      if [ "$silent" -ge "$RECLONE_AFTER" ]; then
        echo "replica: nothing received for ${silent}s while the primary answers"
        touch "$RECLONE_MARK"
        kill -INT "$(head -n 1 "$PGDATA/postmaster.pid")"
        exit 0
      fi
    done
  ) &
fi

# Access rules and TLS from the environment, as on the primary.
. /usr/local/bin/network-policy.sh

# A standby archives nothing and takes no backup of its own.
# shellcheck disable=SC2086 # the options are words on purpose
exec gosu postgres postgres -c hot_standby=on -c archive_mode=off -c hba_file=/etc/postgresql/pg_hba.conf $POSTGRES_TLS_ARGS
