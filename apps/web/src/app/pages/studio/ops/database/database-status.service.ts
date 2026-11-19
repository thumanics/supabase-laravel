import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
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

/**
 * Where a backup lives: the local repository of the database host (key 1,
 * `remote: false`) or a remote storage, under its name — null once that
 * storage was removed.
 */
export interface BackupPlace {
  key: number;
  name: string | null;
  remote: boolean;
}

/** One backup pgBackRest holds, as the backup companion reported it. */
export interface BackupItem {
  label: string;
  /** `full`, `diff` or `incr`. */
  type: string;
  started_at: string | null;
  stopped_at: string | null;
  /** Bytes of the database at the time of the backup. */
  size: number | null;
  repository: BackupPlace;
}

export interface BackupRepository extends BackupPlace {
  ok: boolean;
  message: string | null;
}

/** What the backup companion of the database stack last reported. */
export interface BackupsStatus {
  available: boolean;
  /** `no_report`: the companion has written nothing yet. */
  reason: ProbeReason | 'no_report' | null;
  checked_at: string | null;
  /** The most recent first. */
  items: BackupItem[];
  repositories: BackupRepository[];
  /** End of the oldest full backup: nothing older can be restored. */
  restorable_from: string | null;
}

export type S3UriStyle = 'host' | 'path';

/**
 * State of a remote storage, written by the backup companion: `pending`
 * until it has applied what was saved here, then `ok`, `error` (with the
 * reason) or `disabled`.
 */
export type RemoteState = 'pending' | 'ok' | 'error' | 'disabled';

/** One remote (S3-compatible) storage. Its secret is written, never read back. */
export interface RemoteStorage {
  id: number;
  name: string;
  /** Its pgBackRest repository (2 to 9), given once by the API. */
  repo_key: number;
  enabled: boolean;
  s3_endpoint: string;
  s3_region: string;
  s3_bucket: string;
  s3_path: string;
  s3_uri_style: S3UriStyle;
  s3_key_id: string;
  verify_tls: boolean;
  retention_full: number;
  state: RemoteState;
  error: string | null;
  checked_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/** `GET …/remotes`. */
export interface RemoteStorages extends Probe {
  /** BACKUP_SETTINGS_KEY is set on the API: a secret can be encrypted. */
  key_configured: boolean;
  /** How many storages the backup service takes. */
  max: number;
  /** In the order of their repositories. */
  items: RemoteStorage[];
}

/** The storages in short, for the overview. */
export interface RemotesSummary extends Probe {
  total: number;
  ok: number;
  error: number;
  pending: number;
  disabled: number;
  key_configured: boolean;
}

/** Body of `POST …/remotes`. */
export interface RemoteInput {
  name: string;
  enabled: boolean;
  s3_endpoint: string;
  s3_region: string;
  s3_bucket: string;
  s3_path: string;
  s3_uri_style: S3UriStyle;
  s3_key_id: string;
  s3_secret: string;
  verify_tls: boolean;
  retention_full: number;
}

/** Body of `PUT …/remotes/{id}`: a field left out keeps its value, and so does the secret. */
export type RemoteChanges = Partial<RemoteInput>;

export interface RestoreRequest {
  id: string;
  target: string | null;
  /** `pending` → `accepted` → `completed` | `failed`; `refused` by the companion. */
  status: string;
  message: string | null;
  requested_by: number | null;
  requested_at: string | null;
  finished_at: string | null;
}

export interface RestoreRequests extends Probe {
  /** STUDIO_DATABASE_RESTORE: a restore may be asked from the Studio. */
  enabled: boolean;
  /** The five latest, the most recent first. */
  items: RestoreRequest[];
}

/** TLS of the session the API reads with (pg_stat_ssl). */
export interface NetworkSession extends Probe {
  ssl: boolean | null;
  version: string | null;
  cipher: string | null;
  bits: number | null;
}

/** One rule of pg_hba.conf (pg_hba_file_rules). */
export interface HbaRule {
  line: number;
  type: string | null;
  database: string | null;
  user: string | null;
  address: string | null;
  method: string | null;
}

/** Network and TLS of the server, read only. */
export interface NetworkStatus {
  server: Probe & { ssl: boolean | null };
  session: NetworkSession;
  /** Needs a superuser: otherwise `available` is false with a reason. */
  hba: Probe & { items: HbaRule[] };
  how: { env: string[]; directory: string };
}

export interface DatabaseStatus {
  checked_at: string;
  primary: PrimaryStatus;
  archiving: ArchivingStatus;
  replicas: ReplicasStatus;
  read_connection: ReadConnectionStatus;
  restore: RestoreHelp;
  backups: BackupsStatus;
  remotes: RemotesSummary;
  restore_requests: RestoreRequests;
  /** Absent on an API older than Studio > Configuration. */
  network?: NetworkStatus;
}

/** The word to type before a restore is asked. */
export const RESTORE_CONFIRMATION = 'RESTORE';

const REMOTE_TONES: Readonly<Record<RemoteState, string>> = {
  disabled: '',
  pending: 'sp-pill--warn',
  ok: 'sp-pill--ok',
  error: 'sp-pill--danger'
};

export function remoteTone(state: RemoteState): string {
  return REMOTE_TONES[state] ?? '';
}

/** The states the overview counts, the ones to look at first. */
export const REMOTE_SUMMARY_STATES: readonly RemoteState[] = ['error', 'pending', 'ok', 'disabled'];

const RESTORE_TONES: Readonly<Record<string, string>> = {
  pending: 'sp-pill--warn',
  accepted: 'sp-pill--info',
  completed: 'sp-pill--ok',
  failed: 'sp-pill--danger',
  refused: 'sp-pill--danger'
};

export function restoreTone(status: string | null | undefined): string {
  return RESTORE_TONES[status ?? ''] ?? '';
}

/** A request the companion has not finished: no other one may be asked. */
export function isOpenRestore(request: RestoreRequest): boolean {
  return request.status === 'pending' || request.status === 'accepted';
}

/** The instants a restore can reach: from the oldest full backup to the last archived segment. */
export interface RestoreWindow {
  from: string;
  until: string;
}

/**
 * Null when nothing can be restored: no full backup reported, or one more
 * recent than the last archived segment. Without a known last segment
 * (archiving not readable) the window ends at `now`.
 */
export function restoreWindow(status: DatabaseStatus, now: Date = new Date()): RestoreWindow | null {
  const from = status.backups.restorable_from;
  if (!status.backups.available || from === null) {
    return null;
  }
  const until = status.archiving.restorable_until ?? now.toISOString();
  return Date.parse(from) <= Date.parse(until) ? { from, until } : null;
}

const pad = (value: number): string => String(value).padStart(2, '0');

/** An instant as a `datetime-local` field takes it: local time, to the second. */
export function toLocalInput(iso: string | null | undefined): string {
  const date = new Date(iso ?? '');
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  return (
    `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
    `T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`
  );
}

/** The value of a `datetime-local` field as an ISO 8601 instant (UTC, to the second), or null. */
export function fromLocalInput(value: string | null | undefined): string | null {
  if (!value) {
    return null;
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : `${date.toISOString().slice(0, 19)}Z`;
}

/** Why an instant cannot be asked, or null when it lies in the window. */
export type TargetProblem = 'missing' | 'too_old' | 'too_recent';

export function targetProblem(target: string | null, window: RestoreWindow): TargetProblem | null {
  if (target === null) {
    return 'missing';
  }
  const instant = Date.parse(target);
  if (instant < Date.parse(window.from)) {
    return 'too_old';
  }
  return instant > Date.parse(window.until) ? 'too_recent' : null;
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
 * `/api/studio/database` (administrators). `status`: what PostgreSQL tells
 * of its WAL archiving and of its replicas, and what the backup companion of
 * the database stack reported; `remotes`: the remote storages of the backups.
 * The writes only file rows that companion picks up (a remote storage, a
 * restore to a point in time); each needs
 * a recent authentication: when the API answers `reauthentication_required`
 * the password is asked once and the write is retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class DatabaseStatusService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/database`;

  status(): Promise<OpsResult<DatabaseStatus>> {
    return runOps(this.http.get<{ data: DatabaseStatus }>(`${this.base}/status`), (body) => body.data);
  }

  remotes(): Promise<OpsResult<RemoteStorages>> {
    return runOps(this.http.get<{ data: RemoteStorages }>(`${this.base}/remotes`), (body) => body.data);
  }

  createRemote(input: RemoteInput): Promise<OpsResult<RemoteStorage>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: RemoteStorage }>(`${this.base}/remotes`, input), (body) => body.data)
    );
  }

  updateRemote(id: number, changes: RemoteChanges): Promise<OpsResult<RemoteStorage>> {
    return this.reauth.run(() =>
      runOps(this.http.put<{ data: RemoteStorage }>(`${this.base}/remotes/${id}`, changes), (body) => body.data)
    );
  }

  /** Removes a storage and its credentials; resolves to `true`. */
  deleteRemote(id: number): Promise<OpsResult<boolean>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/remotes/${id}`), () => true));
  }

  /** Asks the companion to restore the database to `target` (ISO 8601). */
  requestRestore(target: string): Promise<OpsResult<RestoreRequest>> {
    return this.reauth.run(() =>
      runOps(
        this.http.post<{ data: RestoreRequest }>(`${this.base}/restore`, { target, confirm: RESTORE_CONFIRMATION }),
        (body) => body.data
      )
    );
  }
}
