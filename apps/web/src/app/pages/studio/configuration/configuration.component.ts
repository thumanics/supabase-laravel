import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, WritableSignal, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, FormRecord, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { PageTabsComponent, PageTab } from 'src/app/shared/page-tabs/page-tabs.component';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { OpsError } from '../ops/ops-http';
import {
  ConfigurationService,
  EnvOnlyGroup,
  PlatformSettingGroup,
  PlatformSettingItem,
  PlatformSettingsState,
  PlatformSettingsUpdate,
  SettingValue
} from './configuration.service';
import { MetricsTokenDialogComponent } from './metrics-token-dialog.component';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

type SettingControl = FormControl<SettingValue>;

/** One tab of the page: a settings group, or a few small ones under "Divers". */
export interface ConfigurationTab {
  id: string;
  groups: PlatformSettingGroup[];
}

/** Tabs in order and the groups each one holds; a group listed nowhere goes to "misc". */
export const CONFIGURATION_TABS: readonly { id: string; groups: readonly string[] }[] = [
  { id: 'captcha', groups: ['captcha'] },
  { id: 'sms', groups: ['sms'] },
  { id: 'backups', groups: ['backups'] },
  { id: 'graphql', groups: ['graphql'] },
  { id: 'sync', groups: ['sync'] },
  { id: 'metrics', groups: ['metrics'] },
  { id: 'log_drains', groups: ['log_drains'] },
  { id: 'payments', groups: ['payments'] },
  { id: 'ai', groups: ['ai'] },
  { id: 'misc', groups: ['sql', 'rest', 'cron', 'alerts'] }
];

/** Tabs of the settings groups the API sent (no empty tab), "misc" taking the groups no tab names. */
export function configurationTabs(groups: readonly PlatformSettingGroup[]): ConfigurationTab[] {
  const named = new Set(CONFIGURATION_TABS.flatMap((tab) => tab.groups));
  return CONFIGURATION_TABS.map((tab) => ({
    id: tab.id,
    groups: groups.filter((group) => tab.groups.includes(group.group) || (tab.id === 'misc' && !named.has(group.group)))
  })).filter((tab) => tab.groups.length > 0);
}

/** Value shown by the control of a setting: a secret is write-only, hence always empty. */
export function controlValue(item: PlatformSettingItem): SettingValue {
  if (item.type === 'secret') {
    return '';
  }
  if (item.type === 'bool') {
    return item.value === true;
  }
  return item.value ?? (item.type === 'int' ? null : '');
}

/** The value sent for a changed control: empty text and empty number are null. */
export function sentValue(item: PlatformSettingItem, raw: SettingValue): SettingValue {
  if (item.type === 'bool') {
    return raw === true;
  }
  if (item.type === 'int') {
    return raw === null || raw === '' ? null : Number(raw);
  }
  const text = typeof raw === 'string' ? raw.trim() : '';
  return text === '' ? null : text;
}

/**
 * Studio › Configuration: the platform settings an administrator changes here
 * instead of the .env (captcha, SMS, backups, GraphQL, offline sync, metrics,
 * log drains, SQL console, Data API, cron), one section per group and a single
 * Save in the header. Each setting shows where its value comes from (the .env
 * or the studio) and can go back to the .env value. A secret is a write-only
 * field: the API only says whether it is configured; an empty field keeps it,
 * "Clear" removes it. The Prometheus token is rotated in a dialog that shows
 * the new one once. What stays in the environment is listed read only.
 */
@Component({
  selector: 'vex-studio-configuration',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    PageTabsComponent,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './configuration.component.html'
})
export class ConfigurationComponent implements OnInit {
  private readonly api = inject(ConfigurationService);
  private readonly reauth = inject(ReauthService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  readonly loading = signal(true);
  readonly saving = signal(false);
  readonly loadError = signal<OpsError | null>(null);
  readonly groups = signal<PlatformSettingGroup[]>([]);
  readonly envOnly = signal<EnvOnlyGroup[]>([]);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  /** Keys that go back to the .env value on the next save. */
  readonly resets = signal<ReadonlySet<string>>(new Set());
  /** Secrets that are removed on the next save. */
  readonly clears = signal<ReadonlySet<string>>(new Set());
  readonly form = new FormRecord<SettingControl>({});

  /** Bumped on every change of the form: it is not made of signals. */
  private readonly tick = signal(0);
  private readonly items = computed(() => new Map(this.groups().flatMap((group) => group.items.map((item) => [item.key, item] as const))));

  readonly pending = computed(() => {
    this.tick();
    const changed = Object.entries(this.form.controls).filter(([key, control]) => control.dirty && !this.resets().has(key) && !this.clears().has(key));
    return changed.length + this.resets().size + this.clears().size;
  });

  readonly tabList = computed(() => configurationTabs(this.groups()));
  /** Tabs shown, the environment one last; the active one lives in the URL (`?tab=`). */
  readonly tabIds = computed(() => [...this.tabList().map((tab) => tab.id), ...(this.envOnly().length > 0 ? ['env'] : [])]);
  readonly tabs = tabQuery(() => this.tabIds());
  /** The links of the tab bar (a dot on a tab holding an unsaved change). */
  readonly pageTabs = computed<PageTab[]>(() =>
    this.tabIds().map((key) => ({ key, label: 'studio_configuration.tabs.' + key, dot: this.dirtyTabs().has(key) }))
  );

  /** Tabs holding a change not saved yet: a dot on their label. */
  readonly dirtyTabs = computed(() => {
    this.tick();
    const touched = new Set<string>([...this.resets(), ...this.clears()]);
    for (const [key, control] of Object.entries(this.form.controls)) {
      if (control.dirty) {
        touched.add(key);
      }
    }
    return new Set(
      this.tabList()
        .filter((tab) => tab.groups.some((group) => group.items.some((item) => touched.has(item.key))))
        .map((tab) => tab.id)
    );
  });

  constructor() {
    this.form.events.pipe(takeUntilDestroyed()).subscribe(() => this.tick.update((value) => value + 1));
  }

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.load();
    this.loading.set(false);
    this.loadError.set(error);
    if (data) {
      this.adopt(data);
    }
  }

  /** Reads the answer of the API into the form (every control back to pristine). */
  private adopt(state: PlatformSettingsState): void {
    for (const key of Object.keys(this.form.controls)) {
      this.form.removeControl(key);
    }
    for (const group of state.groups) {
      for (const item of group.items) {
        // Reserved to the platform (hosted project): shown, never sent.
        const control: SettingControl = new FormControl<SettingValue>({ value: controlValue(item), disabled: item.locked === true });
        control.valueChanges.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => {
          if (control.dirty) {
            this.without(this.resets, item.key);
            this.without(this.clears, item.key);
          }
        });
        this.form.addControl(item.key, control);
      }
    }
    this.groups.set(state.groups);
    this.envOnly.set(state.env_only);
    this.resets.set(new Set());
    this.clears.set(new Set());
    this.fieldErrors.set({});
    this.tick.update((value) => value + 1);
  }

  private without(signalOf: WritableSignal<ReadonlySet<string>>, key: string): void {
    signalOf.update((set) => (set.has(key) ? new Set([...set].filter((entry) => entry !== key)) : set));
  }

  /** Shows the default and removes the stored value on the next save. */
  markReset(item: PlatformSettingItem): void {
    const control = this.form.controls[item.key];
    if (item.type === 'secret') {
      control.reset('');
    } else {
      control.setValue(controlValue({ ...item, value: item.default ?? null }));
    }
    control.markAsPristine();
    this.without(this.clears, item.key);
    this.resets.update((set) => new Set([...set, item.key]));
  }

  markClear(item: PlatformSettingItem): void {
    this.form.controls[item.key].reset('');
    this.without(this.resets, item.key);
    this.clears.update((set) => new Set([...set, item.key]));
  }

  cancelChanges(): void {
    this.adopt({ groups: this.groups(), env_only: this.envOnly() });
  }

  errorOf(key: string): string | null {
    return this.fieldErrors()[`settings.${key}`]?.[0] ?? null;
  }

  isReset(key: string): boolean {
    return this.resets().has(key);
  }

  isCleared(key: string): boolean {
    return this.clears().has(key);
  }

  inputType(item: PlatformSettingItem): string {
    switch (item.type) {
      case 'int':
        return 'number';
      case 'time':
        return 'time';
      case 'email':
        return 'email';
      case 'url':
        return 'url';
      case 'secret':
        return 'password';
      default:
        return 'text';
    }
  }

  /** The body of the PUT: what changed, what goes back to the .env, what is cleared. */
  buildUpdate(): PlatformSettingsUpdate {
    const settings: Record<string, SettingValue> = {};
    for (const [key, control] of Object.entries(this.form.controls)) {
      const item = this.items().get(key);
      if (!item || !control.dirty || this.resets().has(key) || this.clears().has(key)) {
        continue;
      }
      if (item.type === 'secret') {
        if (typeof control.value === 'string' && control.value !== '') {
          settings[key] = control.value;
        }
        continue;
      }
      settings[key] = sentValue(item, control.value);
    }

    const body: PlatformSettingsUpdate = {};
    if (Object.keys(settings).length > 0) {
      body.settings = settings;
    }
    if (this.resets().size > 0) {
      body.reset = [...this.resets()];
    }
    if (this.clears().size > 0) {
      body.clear = [...this.clears()];
    }
    return body;
  }

  async save(): Promise<void> {
    const body = this.buildUpdate();
    if (this.saving() || (!body.settings && !body.reset && !body.clear)) {
      return;
    }
    this.saving.set(true);
    this.fieldErrors.set({});
    const { data, error } = await this.reauth.run(() => this.api.update(body));
    this.saving.set(false);

    if (data) {
      this.adopt(data);
      this.snackbar.open(this.translate.instant('studio_configuration.saved'), undefined, { duration: 3000 });
      return;
    }
    this.fieldErrors.set(error?.details ?? {});
    this.snackbar.open(error?.details ? this.translate.instant('studio_configuration.invalid') : (error?.message ?? this.translate.instant('studio_ops.common.error')), undefined, {
      duration: 5000
    });
  }

  /** Rotation of the Prometheus token: confirmation, then the new token, once. */
  openTokenDialog(): void {
    this.dialog.open(MetricsTokenDialogComponent, {
      width: '480px',
      maxWidth: '95vw',
      data: {
        rotate: async () => {
          const result = await this.reauth.run(() => this.api.rotateMetricsToken());
          if (result.data) {
            // The token is now configured, from the studio.
            void this.refreshAfterRotation();
          }
          return result;
        }
      }
    });
  }

  /** Reloads the state without losing what the administrator typed. */
  private async refreshAfterRotation(): Promise<void> {
    if (this.pending() > 0) {
      return;
    }
    const { data } = await this.api.load();
    if (data) {
      this.adopt(data);
    }
  }
}
