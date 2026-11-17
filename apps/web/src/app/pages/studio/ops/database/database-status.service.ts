import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, formatDuration, runOps } from '../ops-http';

/** Why a block could not be read: a short code, never the message of the driver. */
export type ProbeReason = 'insufficient_privilege' | 'timeout' | 'unsupported' | 'unreachable' | 'error';

interface Probe {
  available: boolean;
  reason: ProbeReason | null;
}

export interface PrimaryStatus extends Probe {
  version: string | null;
  in_recovery: boolean | null;
  wal_level: string | null;
  archive_mode: string | null;
  /** Whether an archive command is set; its text is never sent. */
  archive_command_set: boolean | null;
  /** Seconds; 0 = a segment is only shipped when full. */
  archive_timeout: number | null;
  current_lsn: string | null;
  /** Bytes. */
  database_size: number | null;
}

export interface ArchivingStatus extends Probe {
  enabled: boolean | null;
  archived_count: number | null;
  last_archived_wal: string | null;
  last_archived_time: string | null;
  failed_count: number | null;
  last_failed_wal: string | null;
  last_failed_time: string | null;
  /** Archiving on, and no failure more recent than the last success. */
  healthy: boolean | null;
  /** The latest instant a restore can certainly reach. */
  restorable_until: string | null;
  restorable_age_seconds: number | null;
}

export interface ReplicaStatus {
  application_name: string | null;
  client_addr: string | null;
  state: string | null;
  sync_state: string | null;
  sent_lsn: string | null;
  replay_lsn: string | null;
  lag_bytes: number | null;
  write_lag_seconds: number | null;
  flush_lag_seconds: number | null;
  replay_lag_seconds: number | null;
}

export interface ReplicasStatus extends Probe {
  items: ReplicaStatus[];
}

export interface ReadConnectionStatus {
  /** DB_READ_HOST names another server than the primary. */
  configured: boolean;
  host: string | null;
  port: number | null;
  reachable: boolean | null;
  reason: ProbeReason | null;
  in_recovery: boolean | null;
  replay_lag_seconds: number | null;
}

export interface RestoreHelp {
  script: string;
  directory: string;
  target: string;
  command: string;
  steps: string[];
}

export interface DatabaseStatus {
  checked_at: string;
  primary: PrimaryStatus;
  archiving: ArchivingStatus;
  replicas: ReplicasStatus;
  read_connection: ReadConnectionStatus;
  restore: RestoreHelp;
}

/**
 * State of the archiving, in the order it is decided:
 * `unavailable` (not readable), `off`, `failing` (a failure after the last
 * success), `waiting` (on, nothing archived yet), `late` (nothing archived
 * for much longer than the archive timeout), `ok`.
 */
export type ArchivingState = 'unavailable' | 'off' | 'failing' | 'waiting' | 'late' | 'ok';

/** A segment is "late" after ten archive timeouts, and never before 15 minutes. */
export function lateAfterSeconds(archiveTimeout: number | null | undefined): number | null {
  return archiveTimeout && archiveTimeout > 0 ? Math.max(archiveTimeout * 10, 900) : null;
}

export function archivingState(
  archiving: ArchivingStatus,
  archiveTimeout: number | null | undefined
): ArchivingState {
  if (!archiving.available) {
    return 'unavailable';
  }
  if (!archiving.enabled) {
    return 'off';
  }
  if (!archiving.healthy) {
    return 'failing';
  }
  if (archiving.restorable_until === null || archiving.restorable_age_seconds === null) {
    return 'waiting';
  }
  const limit = lateAfterSeconds(archiveTimeout);
  return limit !== null && archiving.restorable_age_seconds > limit ? 'late' : 'ok';
}

const ARCHIVING_TONES: Readonly<Record<ArchivingState, string>> = {
  unavailable: '',
  off: 'sp-pill--warn',
  waiting: 'sp-pill--warn',
  late: 'sp-pill--warn',
  failing: 'sp-pill--danger',
  ok: 'sp-pill--ok'
};

/** Tone of the pill: green, amber, red; neutral when nothing is known. */
export function archivingTone(state: ArchivingState): string {
  return ARCHIVING_TONES[state];
}

/** Tone of a standby: streaming is fine, anything else is still catching up. */
export function replicaTone(state: string | null | undefined): string {
  if (state === 'streaming') {
    return 'sp-pill--ok';
  }
  return state ? 'sp-pill--warn' : '';
}

/**
 * An age or a lag given in seconds: "340 ms", "12.0 s", "4 min 5 s" (as
 * `formatDuration`), then "3 h 12 min" and, from two days, "5 d" — `dayUnit`
 * is the translated letter.
 */
export function formatSeconds(seconds: number | null | undefined, dayUnit = 'd'): string {
  if (seconds === null || seconds === undefined || !Number.isFinite(seconds)) {
    return '—';
  }
  if (seconds < 3600) {
    return formatDuration(Math.round(seconds * 1000));
  }
  const hours = Math.floor(seconds / 3600);
  if (hours < 48) {
    return `${hours} h ${Math.floor((seconds % 3600) / 60)} min`;
  }
  return `${Math.floor(hours / 24)} ${dayUnit}`;
}

/**
 * `/api/studio/database/status` (administrators): what PostgreSQL tells of
 * its WAL archiving (restore to a point in time) and of its replicas. Read
 * only: restoring is a console operation.
 */
@Injectable({ providedIn: 'root' })
export class DatabaseStatusService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/studio/database/status`;

  status(): Promise<OpsResult<DatabaseStatus>> {
    return runOps(this.http.get<{ data: DatabaseStatus }>(this.url), (body) => body.data);
  }
}
