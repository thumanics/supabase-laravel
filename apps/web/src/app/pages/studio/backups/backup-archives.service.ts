import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

/** One archive of the backup disk. */
export interface BackupArchive {
  name: string;
  /** Bytes. */
  size: number;
  last_modified: string;
}

export interface BackupSchedule {
  enabled: boolean;
  /** "HH:MM", in `timezone`. */
  run_at: string;
  clean_at: string;
  only_db: boolean;
  timezone: string;
}

export interface BackupRetention {
  keep_all_days: number;
  keep_daily_days: number;
  keep_weekly_weeks: number;
  keep_monthly_months: number;
  keep_yearly_years: number;
}

export interface BackupOverview {
  archives: BackupArchive[];
  disk: string;
  running: boolean;
  schedule: BackupSchedule | null;
  retention: BackupRetention | null;
  restore: { doc: string; command: string } | null;
}

export interface BackupLink {
  name: string;
  url: string;
  expires_at: string;
}

interface ArchivesBody {
  data: BackupArchive[];
  meta?: {
    disk?: string;
    running?: boolean;
    schedule?: BackupSchedule;
    retention?: BackupRetention;
    restore?: { doc: string; command: string };
  };
}

/**
 * /api/backup/archives: the archives `backup:run` wrote, the schedule and
 * the retention read from config/backup.php, and a temporary signed link
 * to download one. Running a backup stays on `BackupService`.
 */
@Injectable({ providedIn: 'root' })
export class BackupArchivesService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/backup/archives`;

  overview(): Promise<OpsResult<BackupOverview>> {
    return runOps(this.http.get<ArchivesBody>(this.url), (body) => ({
      archives: Array.isArray(body.data) ? body.data : [],
      disk: body.meta?.disk ?? '',
      running: body.meta?.running ?? false,
      schedule: body.meta?.schedule ?? null,
      retention: body.meta?.retention ?? null,
      restore: body.meta?.restore ?? null
    }));
  }

  /** A link valid a few minutes: the browser downloads the archive with it. */
  link(name: string): Promise<OpsResult<BackupLink>> {
    return runOps(
      this.http.post<{ data: BackupLink }>(`${this.url}/${encodeURIComponent(name)}/link`, {}),
      (body) => body.data
    );
  }
}
