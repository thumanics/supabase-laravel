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
# Remote repository (studio > Database > Remote storage)
# - the settings are a row of `backup_remote_settings`; the secret is
#   decrypted with BACKUP_SETTINGS_KEY, the same value as on the API;
# - they become the repository 2 of pgBackRest (conf.d/repo2.conf, read by
#   the primary at every WAL segment it archives and by this companion);
# - a repository that stops answering is set aside after a few minutes: a
#   primary that cannot archive keeps its WAL and fills its disk. It is put
#   back, with a fresh backup, as soon as it answers again.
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
INTERVAL_HOURS="${BACKUP_INTERVAL_HOURS:-24}"
FULL_EVERY_DAYS="${BACKUP_FULL_EVERY_DAYS:-7}"
TICK="${BACKUP_TICK_SECONDS:-30}"
REPORT_EVERY="${BACKUP_REPORT_SECONDS:-300}"
REMOTE_FAILURES_MAX="${BACKUP_REMOTE_FAILURES_MAX:-3}"
DB_USER="${POSTGRES_USER:-postgres}"
DB_NAME="${POSTGRES_DB:-$DB_USER}"

CONF_DIR=/etc/pgbackrest/conf.d
LIVE="$CONF_DIR/repo2.conf"
STAGING_DIR=/tmp/pgbackrest-staging
STAGING="$STAGING_DIR/repo2.conf"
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

remote_live() { [ -s "$LIVE" ]; }

has_full() { pgbackrest --stanza="$STANZA" --repo="$1" info --output=json 2>/dev/null | grep -q '"type":"full"'; }

backup() { # repository, type
  log "$2 backup in repository $1"
  pgbackrest --stanza="$STANZA" --repo="$1" --type="$2" backup
}

set_remote_state() { # state, error
  has_table backup_status || return 0
  sql -v state="$1" -v error="$2" <<'SQL' >/dev/null 2>&1 || true
insert into backup_status (id, remote_state, remote_error, remote_checked_at)
values (1, :'state', nullif(:'error', ''), now())
on conflict (id) do update set remote_state = excluded.remote_state,
  remote_error = excluded.remote_error, remote_checked_at = excluded.remote_checked_at;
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

sync_remote() {
  has_table backup_remote_settings || return 0

  if [ -z "${BACKUP_SETTINGS_KEY:-}" ]; then
    if [ "$(echo "select count(*) from backup_remote_settings where enabled" | sql 2>/dev/null)" = "1" ]; then
      set_remote_state error "BACKUP_SETTINGS_KEY is not set on the database stack."
    fi
    return 0
  fi

  mkdir -p "$STAGING_DIR"
  # The key is a setting of the session (PGOPTIONS), never part of the text
  # of the statement: a statement that fails is written to the server log.
  if ! wanted=$(PGOPTIONS="-c backup.key=$BACKUP_SETTINGS_KEY" sql <<'SQL' 2>/dev/null
select format(
  E'[global]\nrepo2-type=s3\nrepo2-s3-endpoint=%s\nrepo2-s3-region=%s\nrepo2-s3-bucket=%s\nrepo2-path=%s\nrepo2-s3-uri-style=%s\nrepo2-s3-key=%s\nrepo2-s3-key-secret=%s\nrepo2-storage-verify-tls=%s\nrepo2-retention-full=%s',
  regexp_replace(s3_endpoint, '[\r\n]', '', 'g'), regexp_replace(s3_region, '[\r\n]', '', 'g'),
  regexp_replace(s3_bucket, '[\r\n]', '', 'g'), regexp_replace(s3_path, '[\r\n]', '', 'g'),
  regexp_replace(s3_uri_style, '[\r\n]', '', 'g'), regexp_replace(s3_key_id, '[\r\n]', '', 'g'),
  regexp_replace(pgp_sym_decrypt(s3_secret, current_setting('backup.key')), '[\r\n]', '', 'g'),
  case when verify_tls then 'y' else 'n' end, retention_full)
from backup_remote_settings
where enabled and s3_secret is not null;
SQL
  ); then
    set_remote_state error "The secret cannot be decrypted: BACKUP_SETTINGS_KEY differs from the one of the API."
    return 0
  fi

  if [ -z "$wanted" ]; then
    if remote_live || [ -s "$STAGING" ]; then
      log "remote repository: switched off"
      rm -f "$LIVE" "$STAGING"
      report
    fi
    remote_failures=0
    set_remote_state disabled ""
    return 0
  fi

  if [ ! -s "$STAGING" ] || [ "$wanted" != "$(cat "$STAGING")" ]; then
    log "remote repository: new settings"
    (umask 077; printf '%s\n' "$wanted" > "$STAGING")
    rm -f "$LIVE"
    remote_failures=0
  fi

  if remote_live; then
    # In service: does it still answer?
    if pgbackrest --stanza="$STANZA" --repo=2 --io-timeout=20 info --output=json 2>/dev/null | grep -q '"status":{"code":0'; then
      remote_failures=0
      set_remote_state ok ""
    else
      remote_failures=$((remote_failures + 1))
      if [ "$remote_failures" -ge "$REMOTE_FAILURES_MAX" ]; then
        log "remote repository: no answer, set aside so that the primary keeps archiving"
        rm -f "$LIVE"
        set_remote_state error "The remote storage stopped answering; it is retried every few minutes. Local backups continue."
        report
      fi
    fi
    return 0
  fi

  # Not in service (new settings, or set aside): try it apart from the live
  # configuration, and only then let the primary archive to it.
  if output=$(pgbackrest --config-include-path="$STAGING_DIR" --stanza="$STANZA" stanza-create 2>&1); then
    (umask 077; cp "$STAGING" "$LIVE")
    remote_failures=0
    log "remote repository: in service"
    set_remote_state ok ""
    if has_full 2; then backup 2 diff; else backup 2 full; fi
    report
  else
    set_remote_state error "$(printf '%s' "$output" | grep -m1 -E 'ERROR|WARN' | cut -c1-400)"
  fi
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
    if remote_live; then backup 2 full; fi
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
remote_failures=0
report

while true; do
  sleep "$TICK"
  pg_isready -q -h /var/run/postgresql -U "$DB_USER" || { wait_primary; }

  restore_result
  restore_request
  sync_remote

  now=$(date +%s)
  if [ "$((now - last_backup))" -ge "$((INTERVAL_HOURS * 3600))" ]; then
    type=diff
    if [ "$((now - last_full))" -ge "$((FULL_EVERY_DAYS * 86400))" ]; then type=full; fi
    backup 1 "$type" && { last_backup=$now; if [ "$type" = full ]; then last_full=$now; fi; }
    if remote_live; then
      if has_full 2; then backup 2 "$type"; else backup 2 full; fi
    fi
    report
  fi

  if [ "$((now - last_report))" -ge "$REPORT_EVERY" ]; then report; fi
done
