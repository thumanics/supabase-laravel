import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { ActivatedRoute } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { statusPill } from './console-projects.component';
import { ConsoleArchive, ConsoleError, ConsoleKey, ConsoleLimits, ConsoleOperation, ConsoleProject, ConsoleProjectLimits, ConsoleService, ConsoleUsageDay } from './console.service';

const MEGABYTE = 1024 * 1024;

/** What the limits form holds: an empty field follows the default of the installation. */
export interface LimitsForm {
  maxUsers: number | null;
  maxStorageMb: number | null;
  restrictFeatures: boolean;
  features: string[];
}

/** The override sent to the API: only what the form sets (null when it sets nothing). */
export function limitsPayload(form: LimitsForm): Partial<ConsoleLimits> | null {
  const payload: Partial<ConsoleLimits> = {};
  if (form.maxUsers !== null && Number.isFinite(form.maxUsers)) {
    payload.max_users = Math.max(0, Math.floor(form.maxUsers));
  }
  if (form.maxStorageMb !== null && Number.isFinite(form.maxStorageMb)) {
    payload.max_storage_bytes = Math.max(0, Math.floor(form.maxStorageMb * MEGABYTE));
  }
  if (form.restrictFeatures) {
    payload.allowed_features = [...form.features];
  }
  return Object.keys(payload).length === 0 ? null : payload;
}

/**
 * Console › one project: status and domains, the limits the platform sets
 * for it, its API keys (a key is shown once, when created), its daily usage,
 * its backups and the journal of its operations.
 */
@Component({
  selector: 'vex-console-project',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, DecimalPipe, FormsModule, MatButtonModule, MatCheckboxModule, MatFormFieldModule, MatInputModule, MatSelectModule, PageToolbarComponent, TranslateModule],
  templateUrl: './console-project.component.html'
})
export class ConsoleProjectComponent implements OnInit {
  private readonly api = inject(ConsoleService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly ref = inject(ActivatedRoute).snapshot.paramMap.get('ref') ?? '';

  readonly project = signal<ConsoleProject | null>(null);
  readonly limits = signal<ConsoleProjectLimits | null>(null);
  readonly keys = signal<ConsoleKey[]>([]);
  readonly usage = signal<ConsoleUsageDay[]>([]);
  readonly archives = signal<ConsoleArchive[]>([]);
  readonly operations = signal<ConsoleOperation[]>([]);
  readonly features = signal<string[]>([]);
  readonly created = signal<ConsoleKey | null>(null);
  readonly error = signal<ConsoleError | null>(null);
  readonly busy = signal(false);
  readonly pill = statusPill;
  readonly megabyte = MEGABYTE;
  readonly trail = [{ label: '', link: '/console' }];

  form: LimitsForm = { maxUsers: null, maxStorageMb: null, restrictFeatures: false, features: [] };
  keyName = '';
  keyKind: ConsoleKey['kind'] = 'publishable';

  ngOnInit(): void {
    this.trail[0].label = this.translate.instant('platform_console.projects.title');
    void this.load();
  }

  async load(): Promise<void> {
    const [project, limits, keys, usage, archives, operations, settings] = await Promise.all([
      this.api.project(this.ref),
      this.api.limits(this.ref),
      this.api.keys(this.ref),
      this.api.usage(this.ref),
      this.api.backups(this.ref),
      this.api.operations(this.ref),
      this.api.settings()
    ]);
    this.error.set(project.error);
    this.project.set(project.data);
    this.keys.set(keys.data ?? []);
    this.usage.set(usage.data?.days ?? []);
    this.archives.set(archives.data ?? []);
    this.operations.set(operations.data ?? []);
    this.features.set(settings.data?.features ?? []);
    if (limits.data) {
      this.setLimits(limits.data);
    }
  }

  toggleFeature(feature: string, on: boolean): void {
    this.form.features = on ? [...new Set([...this.form.features, feature])] : this.form.features.filter((key) => key !== feature);
  }

  async saveLimits(): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.updateLimits(this.ref, limitsPayload(this.form));
    this.busy.set(false);
    if (error || !data) {
      this.fail(error);
      return;
    }
    this.setLimits(data);
    this.notify('platform_console.limits.saved');
  }

  async createKey(): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.createKey(this.ref, this.keyName.trim(), this.keyKind);
    this.busy.set(false);
    if (error || !data) {
      this.fail(error);
      return;
    }
    this.keyName = '';
    this.created.set(data);
    this.keys.set((await this.api.keys(this.ref)).data ?? this.keys());
  }

  async revokeKey(key: ConsoleKey): Promise<void> {
    this.busy.set(true);
    const { error } = await this.api.revokeKey(this.ref, key.id);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.notify('platform_console.keys.revoked');
    this.keys.set((await this.api.keys(this.ref)).data ?? this.keys());
  }

  async backupNow(): Promise<void> {
    this.busy.set(true);
    const { error } = await this.api.backupNow(this.ref);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.notify('platform_console.backups.queued');
  }

  private setLimits(limits: ConsoleProjectLimits): void {
    this.limits.set(limits);
    const own = limits.own ?? {};
    this.form = {
      maxUsers: own.max_users ?? null,
      maxStorageMb: own.max_storage_bytes === null || own.max_storage_bytes === undefined ? null : own.max_storage_bytes / MEGABYTE,
      restrictFeatures: Array.isArray(own.allowed_features),
      features: [...(own.allowed_features ?? [])]
    };
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }

  private fail(error: ConsoleError | null): void {
    const key = error?.code === 'reauthentication_required' ? 'platform_console.errors.reauthentication_required' : 'platform_console.errors.generic';
    this.snackbar.open(`${this.translate.instant(key)} ${error?.code === 'reauthentication_required' ? '' : (error?.message ?? '')}`.trim(), undefined, { duration: 6000 });
  }
}
