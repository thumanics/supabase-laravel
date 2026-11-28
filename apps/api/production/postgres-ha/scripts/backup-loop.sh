#!/bin/sh
# Backup companion of the primary (service `postgres-backup`): shares its
# data directory, its socket, the pgBackRest repository and the directory of
# the pgBackRest configuration.
#
# Backups
# - creates the stanza once the primary answers (until then the primary
#   cannot archive its WAL: it keeps the segments and retries);
# - takes a full backup when a repository has none;
# - then, every BACKUP_INTERVAL_HOURS: a differential backup, or a full one
#   every BACKUP_FULL_EVERY_DAYS, in each repository. pgBackRest expires what
#   the retention no longer keeps, WAL included.
#
# Remote storages (studio > Database > Remote storage)
# - each row of `backup_remotes` is one more repository of pgBackRest, the
#   number being its `repo_key` (2 to 9): conf.d/repoN.conf, read by the
#   primary at every WAL segment it archives and by this companion. The
#   secret is decrypted with BACKUP_SETTINGS_KEY, the same value as on the API;
# - a storage is tried apart before the primary is allowed to archive to
#   it, then gets a first full backup;
# - a storage that stops answering is set aside after a few minutes: a
#   primary that cannot archive to ALL its repositories keeps its WAL and
#   fills its disk. It is put back, with a fresh backup, as soon as it
#   answers again;
# - the state of each one (ok, error, disabled) is written in its row.
#
# Restore asked from the studio (`database_restore_requests`)
# - only with RESTORE_FROM_STUDIO=true; the instant must lie between the
#   oldest full backup and now;
# - the request is written in the repository volume and the primary is
#   stopped: its entrypoint restores, then PostgreSQL replays up to the
#   instant (primary-entrypoint.sh). The result is written back afterwards
#   (the row of the request went back in time with everything else), and a
#   full backup starts the new timeline.
#
# What the studio shows (`backup_status`) is refreshed after every change
# and every few minutes. The tables belong to the API: until its migrations
# ran, this companion only takes the backups.
set -u

STANZA="${PGBACKREST_STANZA:-main}"

# Optional encryption of the repository (unset when empty).
. /usr/local/bin/pgbackrest-cipher.sh
INTERVAL_HOURS="${BACKUP_INTERVAL_HOURS:-24}"
FULL_EVERY_DAYS="${BACKUP_FULL_EVERY_DAYS:-7}"
TICK="${BACKUP_TICK_SECONDS:-30}"
REPORT_EVERY="${BACKUP_REPORT_SECONDS:-300}"
REMOTE_FAILURES_MAX="${BACKUP_REMOTE_FAILURES_MAX:-3}"
DB_USER="${POSTGRES_USER:-postgres}"
DB_NAME="${POSTGRES_DB:-$DB_USER}"

CONF_DIR=/etc/pgbackrest/conf.d
STAGING_DIR=/tmp/pgbackrest-staging
CONTROL=/var/lib/pgbackrest/control
REQUEST="$CONTROL/restore.request"
RESULT="$CONTROL/restore.result"
SEEN="$CONTROL/restore.seen"

log() { echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) backup: $*"; }

# psql on the socket of the primary; the script comes on stdin so that
# variables (:'name') are available.
sql() { psql -h /var/run/postgresql -U "$DB_USER" -d "$DB_NAME" -XAtq -v ON_ERROR_STOP=1 "$@"; }

has_table() { [ "$(echo "select to_regclass('public.$1') is not null" | sql 2>/dev/null)" = "t" ]; }

wait_primary() {
  until pg_isready -q -h /var/run/postgresql -U "$DB_USER"; do
    log "waiting for the primary"
    sleep 3
  done
}

# The numbers of the remote repositories in service, one per line.
live_keys() {
  for key in 2 3 4 5 6 7 8 9; do
    if [ -s "$CONF_DIR/repo$key.conf" ]; then echo "$key"; fi
  done
}

has_full() { pgbackrest --stanza="$STANZA" --repo="$1" info --output=json 2>/dev/null | grep -q '"type":"full"'; }

backup() { # repository, type
  log "$2 backup in repository $1"
  pgbackrest --stanza="$STANZA" --repo="$1" --type="$2" backup
}

set_state() { # repository, state, error
  sql -v key="$1" -v state="$2" -v error="$3" <<'SQL' >/dev/null 2>&1 || true
update backup_remotes set state = :'state', error = nullif(:'error', ''), checked_at = now()
where repo_key = :'key'::smallint;
SQL
}

report() {
  has_table backup_status || return 0
  info=$(pgbackrest --stanza="$STANZA" info --output=json 2>/dev/null) || return 0
  sql -v info="$info" <<'SQL' >/dev/null 2>&1 || true
insert into backup_status (id, checked_at, info) values (1, now(), :'info'::jsonb)
on conflict (id) do update set checked_at = excluded.checked_at, info = excluded.info;
SQL
  last_report=$(date +%s)
}

# The configuration of one remote repository, from its row; empty when the
# storage is switched off. Fails when the secret cannot be decrypted. The
# key is a setting of the session (PGOPTIONS), never part of the text of
# the statement: a statement that fails is written to the server log.
wanted_conf() { # repository
  PGOPTIONS="-c backup.key=$BACKUP_SETTINGS_KEY" sql -v key="$1" <<'SQL' 2>/dev/null
select format(
  E'[global]\nrepo%1$s-type=s3\nrepo%1$s-s3-endpoint=%2$s\nrepo%1$s-s3-region=%3$s\nrepo%1$s-s3-bucket=%4$s\nrepo%1$s-path=%5$s\nrepo%1$s-s3-uri-style=%6$s\nrepo%1$s-s3-key=%7$s\nrepo%1$s-s3-key-secret=%8$s\nrepo%1$s-storage-verify-tls=%9$s\nrepo%1$s-retention-full=%10$s',
  repo_key,
  regexp_replace(s3_endpoint, '[\r\n]', '', 'g'), regexp_replace(s3_region, '[\r\n]', '', 'g'),
  regexp_replace(s3_bucket, '[\r\n]', '', 'g'), regexp_replace(s3_path, '[\r\n]', '', 'g'),
  regexp_replace(s3_uri_style, '[\r\n]', '', 'g'), regexp_replace(s3_key_id, '[\r\n]', '', 'g'),
  regexp_replace(pgp_sym_decrypt(s3_secret, current_setting('backup.key')), '[\r\n]', '', 'g'),
  case when verify_tls then 'y' else 'n' end, retention_full)
from backup_remotes
where repo_key = :'key'::smallint and enabled;
SQL
}

sync_one() { # repository
  key=$1
  live="$CONF_DIR/repo$key.conf"
  staging="$STAGING_DIR/repo$key.conf"
  eval "failures=\${failures_$key:-0}"

  if [ -z "${BACKUP_SETTINGS_KEY:-}" ]; then
    set_state "$key" error "BACKUP_SETTINGS_KEY is not set on the database stack."
    return 0
  fi

  if ! wanted=$(wanted_conf "$key"); then
    set_state "$key" error "The secret cannot be decrypted: BACKUP_SETTINGS_KEY differs from the one of the API."
    return 0
  fi

  if [ -z "$wanted" ]; then
    if [ -e "$live" ] || [ -e "$staging" ]; then
      log "remote storage $key: switched off"
      rm -f "$live" "$staging"
      changed=1
    fi
    eval "failures_$key=0"
    set_state "$key" disabled ""
    return 0
  fi

  if [ ! -s "$staging" ] || [ "$wanted" != "$(cat "$staging")" ]; then
    log "remote storage $key: new settings"
    (umask 077; printf '%s\n' "$wanted" > "$staging")
    rm -f "$live"
    failures=0
    changed=1
  fi

  if [ -s "$live" ]; then
    # In service: does it still answer?
    if pgbackrest --stanza="$STANZA" --repo="$key" --io-timeout=20 info --output=json 2>/dev/null | grep -q '"status":{"code":0'; then
      failures=0
      set_state "$key" ok ""
    else
      failures=$((failures + 1))
      if [ "$failures" -ge "$REMOTE_FAILURES_MAX" ]; then
        log "remote storage $key: no answer, set aside so that the primary keeps archiving"
        rm -f "$live"
        changed=1
        set_state "$key" error "The storage stopped answering; it is retried every few minutes. The other backups continue."
      fi
    fi
    eval "failures_$key=$failures"
    return 0
  fi

  # Not in service (new settings, or set aside): try it apart, next to the
  # repositories already in service, and only then let the primary archive
  # to it.
  try="$STAGING_DIR/try"
  rm -rf "$try"; mkdir -p "$try"
  for other in $(live_keys); do cp "$CONF_DIR/repo$other.conf" "$try/"; done
  cp "$staging" "$try/"
  if output=$(pgbackrest --config-include-path="$try" --stanza="$STANZA" stanza-create 2>&1); then
    (umask 077; cp "$staging" "$live")
    failures=0
    changed=1
    log "remote storage $key: in service"
    set_state "$key" ok ""
    if has_full "$key"; then backup "$key" diff; else backup "$key" full; fi
  else
    set_state "$key" error "$(printf '%s' "$output" | grep -m1 -E 'ERROR|WARN' | cut -c1-400)"
  fi
  rm -rf "$try"
  eval "failures_$key=$failures"
}

sync_remotes() {
  has_table backup_remotes || return 0
  keys=$(echo "select repo_key from backup_remotes order by repo_key" | sql 2>/dev/null) || return 0
  mkdir -p "$STAGING_DIR"
  changed=0

  # A storage that was removed leaves the configuration.
  for key in 2 3 4 5 6 7 8 9; do
    if ! printf '%s\n' "$keys" | grep -qx "$key"; then
      if [ -e "$CONF_DIR/repo$key.conf" ] || [ -e "$STAGING_DIR/repo$key.conf" ]; then
        log "remote storage $key: removed"
        rm -f "$CONF_DIR/repo$key.conf" "$STAGING_DIR/repo$key.conf"
        eval "failures_$key=0"
        changed=1
      fi
    fi
  done

  for key in $keys; do sync_one "$key"; done

  if [ "$changed" = 1 ]; then report; fi
}

restore_result() {
  [ -s "$RESULT" ] || return 0
  id=$(sed -n 1p "$RESULT"); target=$(sed -n 2p "$RESULT"); state=$(sed -n 3p "$RESULT"); message=$(sed -n 4p "$RESULT")

  if [ "$state" = "restored" ]; then
    # Open for writes again once the replay reached the instant.
    waited=0
    until [ "$(echo 'select not pg_is_in_recovery()' | sql 2>/dev/null)" = "t" ] || [ "$waited" -ge 900 ]; do
      sleep 5; waited=$((waited + 5))
    done
    if [ "$waited" -ge 900 ]; then state=failed; message="The replay did not finish within 15 minutes."; else state=completed; fi
  fi

  log "restore $id: $state"
  if has_table database_restore_requests; then
    sql -v id="$id" -v target="$target" -v state="$state" -v message="$message" <<'SQL' >/dev/null 2>&1 || true
insert into database_restore_requests (id, target, status, message, finished_at)
values (:'id'::uuid, :'target'::timestamptz, :'state', :'message', now())
on conflict (id) do update set status = excluded.status, message = excluded.message, finished_at = excluded.finished_at;
SQL
  fi
  rm -f "$RESULT"

  if [ "$state" = "completed" ]; then
    # The settings of the restore stay in postgresql.auto.conf once it is
    # over: a later restart, or a copy of this server, must not find them.
    sql <<'SQL' >/dev/null 2>&1 || true
alter system reset recovery_target_time;
alter system reset recovery_target_action;
alter system reset recovery_target_timeline;
alter system reset restore_command;
SQL
    pgbackrest --stanza="$STANZA" stanza-create >/dev/null 2>&1 || true
    backup 1 full && last_full=$(date +%s)
    for key in $(live_keys); do backup "$key" full; done
  fi
  report
}

refuse() { # id, message
  sql -v id="$1" -v message="$2" <<'SQL' >/dev/null 2>&1 || true
update database_restore_requests set status = 'refused', message = :'message', finished_at = now() where id = :'id'::uuid;
SQL
}

restore_request() {
  has_table database_restore_requests || return 0
  row=$(echo "select id || '|' || to_char(target at time zone 'utc', 'YYYY-MM-DD HH24:MI:SS') || '+00' || '|' || (target <= now())::text || '|' || extract(epoch from target)::bigint from database_restore_requests where status = 'pending' order by requested_at limit 1" | sql 2>/dev/null) || return 0
  [ -n "$row" ] || return 0

  id=${row%%|*}; rest=${row#*|}; target=${rest%%|*}; rest=${rest#*|}; past=${rest%%|*}; epoch=${rest#*|}

  # A restore brings the table back as it was: a request already handled
  # (carried out, or refused) may read `pending` again. Each one is acted on
  # once, and that memory lives outside the database.
  if grep -qxF "$id" "$SEEN" 2>/dev/null; then
    refuse "$id" "This request was already handled before a restore; ask again if it is still wanted."; return 0
  fi
  echo "$id" >> "$SEEN"

  if [ "${RESTORE_FROM_STUDIO:-false}" != "true" ]; then
    refuse "$id" "Restoring from the studio is switched off on the database stack (RESTORE_FROM_STUDIO)."; return 0
  fi

  oldest=$(pgbackrest --stanza="$STANZA" info --output=json 2>/dev/null | grep -oE '"stop":[0-9]+' | head -n 1 | tr -dc '0-9')
  if [ "$past" != "true" ] || [ -z "$oldest" ] || [ "$epoch" -lt "$oldest" ]; then
    refuse "$id" "The instant is outside what the backups can restore."; return 0
  fi

  log "restore $id: to $target, stopping the primary"
  mkdir -p "$CONTROL"
  printf '%s\n%s\n' "$id" "$target" > "$REQUEST"
  echo "update database_restore_requests set status = 'accepted' where id = '$id'; checkpoint;" | sql >/dev/null 2>&1 || true
  # Ends the connection it runs on: the error is expected.
  echo "copy (select 1) to program 'kill -INT \$(head -n 1 \"\$PGDATA/postmaster.pid\")'" | sql >/dev/null 2>&1 || true
  sleep 10
  wait_primary
}

mkdir -p "$CONTROL"
wait_primary

# Idempotent: creates the stanza, or checks the existing one matches this cluster.
until pgbackrest --stanza="$STANZA" stanza-create; do
  log "the stanza could not be created yet, retrying"
  sleep 10
done

last_full=$(date +%s)
if ! has_full 1; then
  log "no backup yet"
  backup 1 full || last_full=0
fi

last_backup=$(date +%s)
last_report=0
report

while true; do
  sleep "$TICK"
  pg_isready -q -h /var/run/postgresql -U "$DB_USER" || { wait_primary; }

  restore_result
  restore_request
  sync_remotes

  now=$(date +%s)
  if [ "$((now - last_backup))" -ge "$((INTERVAL_HOURS * 3600))" ]; then
    type=diff
    if [ "$((now - last_full))" -ge "$((FULL_EVERY_DAYS * 86400))" ]; then type=full; fi
    backup 1 "$type" && { last_backup=$now; if [ "$type" = full ]; then last_full=$now; fi; }
    for key in $(live_keys); do
      if has_full "$key"; then backup "$key" "$type"; else backup "$key" full; fi
    done
    report
  fi

  if [ "$((now - last_report))" -ge "$REPORT_EVERY" ]; then report; fi
done
