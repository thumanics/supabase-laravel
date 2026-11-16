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
# history that no longer exists: remove its volume and start it again.
set -eu

PRIMARY_HOST="${PRIMARY_HOST:-postgres}"
PRIMARY_PORT="${PRIMARY_PORT:-5432}"
SLOT="${REPLICA_SLOT:-replica1}"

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

# A standby archives nothing and takes no backup of its own.
exec gosu postgres postgres -c hot_standby=on -c archive_mode=off -c hba_file=/etc/postgresql/pg_hba.conf
