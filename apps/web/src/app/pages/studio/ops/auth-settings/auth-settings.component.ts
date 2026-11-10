import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { Setting } from 'src/app/interfaces/setting';
import { SettingsService } from 'src/app/services/settings.service';
import { OpsError, toOpsError } from '../ops-http';
import { AuthSettingsMeta, AuthSettingsService, AuthSettingsValues } from './auth-settings.service';

/** Bounds of `UpdateAuthSettingsRequest` (packages/auth). */
export const AUTH_SETTINGS_BOUNDS = {
  password_min_length: { min: 8, max: 128 },
  session_idle_minutes: { min: 5, max: 525600 },
  session_max_minutes: { min: 5, max: 525600 },
  jwt_ttl_seconds: { min: 60, max: 86400 },
  refresh_ttl_minutes: { min: 5, max: 525600 }
} as const;

type NumericKey = keyof typeof AUTH_SETTINGS_BOUNDS;

/**
 * Studio › auth settings. Two forms on one screen:
 * - the general settings of the application (GET / POST /api/settings,
 *   the existing `SettingsService`);
 * - the auth settings of packages/auth (sign-ups, password length, MFA for
 *   administrators, session and token lifetimes, OAuth providers), the
 *   "General configuration" page of the Supabase dashboard
 *   (https://supabase.com/docs/guides/auth/general-configuration).
 */
@Component({
  selector: 'vex-studio-auth-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  templateUrl: './auth-settings.component.html'
})
export class AuthSettingsComponent implements OnInit {
  private readonly authSettings = inject(AuthSettingsService);
  private readonly appSettings = inject(SettingsService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly fb = inject(FormBuilder);

  protected readonly bounds = AUTH_SETTINGS_BOUNDS;
  protected readonly numericKeys = Object.keys(AUTH_SETTINGS_BOUNDS) as NumericKey[];

  readonly loading = signal(true);
  readonly savingAuth = signal(false);
  readonly savingApp = signal(false);
  readonly loadError = signal<OpsError | null>(null);
  readonly appLoadError = signal<OpsError | null>(null);
  readonly meta = signal<AuthSettingsMeta | null>(null);
  /** Field messages of the last 422 of the auth form. */
  readonly fieldErrors = signal<Record<string, string[]>>({});

  readonly availableProviders = computed(() => this.meta()?.available_providers ?? []);
  readonly overridden = computed(() => new Set<string>(this.meta()?.overridden ?? []));

  readonly authForm = this.fb.nonNullable.group({
    signup_enabled: [true],
    mfa_required_for_admins: [false],
    password_min_length: [12, this.range('password_min_length')],
    session_idle_minutes: [120, this.range('session_idle_minutes')],
    session_max_minutes: this.fb.control<number | null>(null, [
      Validators.min(AUTH_SETTINGS_BOUNDS.session_max_minutes.min),
      Validators.max(AUTH_SETTINGS_BOUNDS.session_max_minutes.max)
    ]),
    jwt_ttl_seconds: [3600, this.range('jwt_ttl_seconds')],
    refresh_ttl_minutes: [43200, this.range('refresh_ttl_minutes')],
    external_providers: [[] as string[]]
  });

  readonly appForm = this.fb.nonNullable.group({
    site_name: ['', [Validators.required, Validators.maxLength(100)]],
    site_subtitle: ['', [Validators.maxLength(100)]],
    site_web: ['', [Validators.required]],
    site_description: ['', [Validators.maxLength(500)]],
    site_active: [true]
  });

  /** Logo of the loaded settings, sent back untouched (it is edited elsewhere). */
  private currentLogo: Setting['site_logo'] = null;

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const [auth] = await Promise.all([this.authSettings.load(), this.loadApp()]);
    this.loadError.set(auth.error);
    if (auth.data) {
      this.apply(auth.data.values, auth.data.meta);
    }
    this.loading.set(false);
  }

  async saveAuth(): Promise<void> {
    if (this.authForm.invalid || this.savingAuth()) {
      this.authForm.markAllAsTouched();
      return;
    }
    this.savingAuth.set(true);
    this.fieldErrors.set({});

    const { data, error } = await this.authSettings.update(this.authForm.getRawValue());
    this.savingAuth.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.notify(error.details ? 'studio_ops.auth.invalid' : 'studio_ops.common.error', error);
      return;
    }
    if (data) {
      this.apply(data.values, data.meta);
    }
    this.notify('studio_ops.auth.saved');
  }

  /** Back to the value of config/supabase-auth.php for every key. */
  resetAuthToDefaults(): void {
    const defaults = this.meta()?.defaults;
    if (!defaults) {
      return;
    }
    this.authForm.reset({ ...defaults });
    this.authForm.markAsDirty();
  }

  async saveApp(): Promise<void> {
    if (this.appForm.invalid || this.savingApp()) {
      this.appForm.markAllAsTouched();
      return;
    }
    this.savingApp.set(true);
    try {
      await firstValueFrom(
        this.appSettings.updateSetting({ ...this.appForm.getRawValue(), site_logo: this.currentLogo })
      );
      this.appForm.markAsPristine();
      this.notify('studio_ops.auth.app_saved');
    } catch (error) {
      this.notify('studio_ops.common.error', toOpsError(error));
    } finally {
      this.savingApp.set(false);
    }
  }

  protected errorOf(key: string): string | null {
    return this.fieldErrors()[key]?.[0] ?? null;
  }

  private async loadApp(): Promise<void> {
    try {
      const settings = await firstValueFrom(this.appSettings.getSettings());
      this.currentLogo = settings.site_logo;
      this.appForm.reset({
        site_name: settings.site_name ?? '',
        site_subtitle: settings.site_subtitle ?? '',
        site_web: settings.site_web ?? '',
        site_description: settings.site_description ?? '',
        site_active: Boolean(settings.site_active)
      });
      this.appLoadError.set(null);
    } catch (error) {
      this.appLoadError.set(toOpsError(error));
    }
  }

  private apply(values: AuthSettingsValues, meta: AuthSettingsMeta): void {
    this.meta.set(meta);
    this.authForm.reset({ ...values });
  }

  private range(key: NumericKey) {
    return [Validators.required, Validators.min(AUTH_SETTINGS_BOUNDS[key].min), Validators.max(AUTH_SETTINGS_BOUNDS[key].max)];
  }

  private notify(key: string, error?: OpsError): void {
    const message = this.translate.instant(key);
    this.snackbar.open(error && !error.details ? `${message} ${error.message}` : message, undefined, {
      duration: 4000
    });
  }
}
