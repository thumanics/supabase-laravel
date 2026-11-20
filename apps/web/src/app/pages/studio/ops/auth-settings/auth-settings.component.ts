import { NgTemplateOutlet } from '@angular/common';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  Injector,
  OnInit,
  afterNextRender,
  computed,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { PageTabsComponent, PageTab } from 'src/app/shared/page-tabs/page-tabs.component';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom, merge } from 'rxjs';
import { VEX_THEMES } from '@vex/config/config.token';
import { VexConfigService } from '@vex/config/vex-config.service';
import { CaptchaProvider } from 'src/app/core/captcha/captcha.types';
import { Setting } from 'src/app/interfaces/setting';
import { SettingsService } from 'src/app/services/settings.service';
import { OpsError, toOpsError } from '../ops-http';
import {
  AuthSettingsMeta,
  AuthSettingsProvider,
  AuthSettingsService,
  AuthSettingsUpdate,
  AuthSettingsValues
} from './auth-settings.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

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
 * Studio › auth settings: one settings page (sections, Material fields in a
 * grid, switches on full-width rows, one row per OAuth provider, a single Save in the header that sends each changed form to its own
 * endpoint). Two forms on one screen:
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
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    MatSlideToggleModule,
    PageTabsComponent,
    NgTemplateOutlet,
    RouterLink,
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
  private readonly vexConfig = inject(VexConfigService);
  /** The Vex themes the application declares: stored without the `vex-theme-` prefix. */
  protected readonly themes = inject(VEX_THEMES).map((theme) => ({
    name: theme.name,
    value: theme.className.replace('vex-theme-', '')
  }));

  protected readonly bounds = AUTH_SETTINGS_BOUNDS;
  protected readonly numericKeys = Object.keys(
    AUTH_SETTINGS_BOUNDS
  ) as NumericKey[];
  protected readonly toggleKeys = [
    'signup_enabled',
    'mfa_required_for_admins',
    'passkeys_enabled',
    'sms_enabled',
    'sso_enabled',
    'captcha_enabled'
  ] as const;
  /** Numeric settings of the "Sessions et jetons" tab (the password length sits with the sign-ups). */
  protected readonly sessionKeys: NumericKey[] = ['session_idle_minutes', 'session_max_minutes', 'jwt_ttl_seconds', 'refresh_ttl_minutes'];
  protected readonly methodKeys = ['passkeys_enabled', 'sms_enabled', 'sso_enabled'] as const;
  /** Tabs, in order; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ['registration', 'sessions', 'second-factor', 'methods', 'captcha', 'application']);
  protected readonly pageTabs: PageTab[] = [
    { key: 'registration', label: 'studio_ops.auth.tabs.registration' },
    { key: 'sessions', label: 'studio_ops.auth.tabs.sessions' },
    { key: 'second-factor', label: 'studio_ops.auth.tabs.second_factor' },
    { key: 'methods', label: 'studio_ops.auth.tabs.methods' },
    { key: 'captcha', label: 'studio_ops.auth.tabs.captcha' },
    { key: 'application', label: 'studio_ops.auth.tabs.application' }
  ];
  protected readonly captchaProviders: CaptchaProvider[] = [
    'pow',
    'turnstile',
    'hcaptcha'
  ];
  protected readonly appTextKeys = [
    'site_name',
    'site_subtitle',
    'site_web',
    'site_description'
  ] as const;

  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);

  readonly loading = signal(true);
  readonly savingAuth = signal(false);
  readonly savingApp = signal(false);
  readonly loadError = signal<OpsError | null>(null);
  readonly appLoadError = signal<OpsError | null>(null);
  readonly meta = signal<AuthSettingsMeta | null>(null);
  /** Field messages of the last 422 of the auth form. */
  readonly fieldErrors = signal<Record<string, string[]>>({});
  /** "Default values" was clicked: the next save removes the stored overrides. */
  readonly resetPending = signal(false);
  /** The API asked for the password again before storing the settings (`auth.reauth`). */
  readonly reauthRequired = signal(false);
  readonly reauthenticating = signal(false);
  readonly reauthFailed = signal(false);
  readonly reauthPassword = this.fb.nonNullable.control('', [
    Validators.required
  ]);

  readonly availableProviders = computed(
    () => this.meta()?.available_providers ?? []
  );
  /**
   * Every provider the API supports, configured or not. An API that does not
   * send the list yet only knows the configured ones.
   */
  readonly providers = computed<AuthSettingsProvider[]>(() => {
    const meta = this.meta();
    if (!meta) {
      return [];
    }

    return (
      meta.providers ??
      meta.available_providers.map((name) => ({
        name,
        configured: true,
        enabled: false,
        env: []
      }))
    );
  });
  /** At least one third-party CAPTCHA lacks its keys on the server. */
  readonly captchaKeysMissing = computed(() =>
    (this.meta()?.captcha?.providers ?? []).some((item) => !item.configured)
  );
  readonly overridden = computed(
    () => new Set<string>(this.meta()?.overridden ?? [])
  );

  readonly authForm = this.fb.nonNullable.group({
    signup_enabled: [true],
    mfa_required_for_admins: [false],
    passkeys_enabled: [false],
    sms_enabled: [false],
    sso_enabled: [false],
    captcha_enabled: [false],
    captcha_provider: ['pow' as CaptchaProvider],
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
    // AppSettingsRequest: site_web is `max:20`.
    site_web: ['', [Validators.required, Validators.maxLength(20)]],
    site_description: ['', [Validators.maxLength(500)]],
    site_active: [true],
    site_theme: ['apple']
  });

  /** Bumped on every form event: the forms are not signals. */
  private readonly formTick = signal(0);
  /** Unsaved settings of both forms, shown next to the single Save. */
  readonly pending = computed(() => {
    this.formTick();
    const dirty = (controls: Record<string, { dirty: boolean }>) =>
      Object.values(controls).filter((control) => control.dirty).length;
    const count = dirty(this.authForm.controls) + dirty(this.appForm.controls);

    // "Default values" alone changes no control but still has something to save.
    return count === 0 && this.resetPending() ? 1 : count;
  });
  /** A changed form holds a refused value: nothing is sent. */
  readonly invalid = computed(() => {
    this.formTick();
    return (
      (this.authForm.dirty && this.authForm.invalid) ||
      (this.appForm.dirty && this.appForm.invalid) ||
      this.captchaBlocked()
    );
  });
  /**
   * A third-party CAPTCHA the server holds no keys for would refuse every
   * sign-in: it cannot be chosen, nor switched on (the API refuses it too).
   */
  readonly captchaBlocked = computed(() => {
    this.formTick();
    const { captcha_enabled, captcha_provider } = this.authForm.controls;
    return (
      (captcha_provider.dirty || (captcha_enabled.dirty && captcha_enabled.value)) &&
      !this.captchaConfigured(captcha_provider.value)
    );
  });
  readonly saving = computed(() => this.savingAuth() || this.savingApp());

  /** Values last loaded or stored, what "Cancel" goes back to. */
  private storedAuth: AuthSettingsValues | null = null;
  private storedApp: ReturnType<typeof this.appForm.getRawValue> | null = null;

  constructor() {
    merge(this.authForm.events, this.appForm.events)
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.formTick.update((tick) => tick + 1));
  }

  /** The single Save: each changed form goes to its own endpoint. */
  async save(): Promise<void> {
    if (this.authForm.dirty || this.resetPending()) {
      await this.saveAuth();
      if (this.reauthRequired() || this.authForm.dirty || this.resetPending()) {
        // Refused or waiting for the password: the general settings wait too.
        return;
      }
    }
    if (this.appForm.dirty) {
      await this.saveApp();
    }
  }

  /** The switch of a provider follows the `external_providers` control. */
  protected isProviderEnabled(name: string): boolean {
    this.formTick();
    return this.authForm.controls.external_providers.value.includes(name);
  }

  /** Enables or disables a provider: the list is sent by the single Save. */
  toggleProvider(name: string, enabled: boolean): void {
    const control = this.authForm.controls.external_providers;
    const others = control.value.filter((provider) => provider !== name);
    control.setValue(enabled ? [...others, name].sort() : others);
    control.markAsDirty();
  }

  /** Drops the unsaved changes; nothing is sent. */
  cancelChanges(): void {
    if (this.storedAuth) {
      this.authForm.reset({ ...this.storedAuth });
    }
    if (this.storedApp) {
      this.appForm.reset({ ...this.storedApp });
    }
    this.resetPending.set(false);
    this.fieldErrors.set({});
    this.cancelReauth();
  }

  /** Logo of the loaded settings, sent back untouched (it is edited elsewhere). */
  private currentLogo: Setting['site_logo'] = null;

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const [auth] = await Promise.all([
      this.authSettings.load(),
      this.loadApp()
    ]);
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
    const payload = this.authPayload();
    if (Object.keys(payload).length === 0) {
      // Nothing differs from what is stored: no override to write or remove.
      this.resetPending.set(false);
      this.authForm.markAsPristine();
      return;
    }
    this.savingAuth.set(true);
    this.fieldErrors.set({});

    const { data, error } = await this.authSettings.update(payload);
    this.savingAuth.set(false);

    if (error?.code === 'reauthentication_required') {
      // The form keeps its changes: they are sent again once the password is confirmed.
      this.reauthFailed.set(false);
      this.reauthRequired.set(true);
      this.showReauth();
      return;
    }
    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.notify(
        error.details ? 'studio_ops.auth.invalid' : 'studio_ops.common.error',
        error
      );
      return;
    }
    if (data) {
      this.apply(data.values, data.meta);
      // The guest pages read this flag from the shared settings: keep it in step
      // so "Create an account" follows without a page reload.
      const shared = this.appSettings.setting;
      if (shared) {
        this.appSettings.setting = {
          ...shared,
          signup_enabled: data.values.signup_enabled,
          sign_in_methods: {
            passkey: data.values.passkeys_enabled,
            sms: data.values.sms_enabled,
            sso: data.values.sso_enabled
          },
          captcha: {
            enabled: data.values.captcha_enabled,
            provider: data.values.captcha_provider,
            site_key: shared.captcha?.site_key ?? null
          }
        };
        if (data.values.captcha_provider !== 'pow') {
          void this.refreshPublicCaptcha();
        }
      }
    }
    this.notify('studio_ops.auth.saved');
  }

  /**
   * Back to the value of config/supabase-auth.php for every key: the next
   * save REMOVES the stored overrides (it does not store the defaults), so
   * the config and the .env apply again.
   */
  resetAuthToDefaults(): void {
    const defaults = this.meta()?.defaults;
    if (!defaults) {
      return;
    }
    this.authForm.reset({ ...defaults });
    this.resetPending.set(true);
    this.authForm.markAsDirty();
  }

  /**
   * The confirmation sits at the top of the page: bring it into view and put
   * the cursor in it, so a Save that needs the password never looks ignored.
   */
  private showReauth(): void {
    afterNextRender(
      () => {
        const input = this.host.nativeElement.querySelector<HTMLInputElement>(
          '[data-testid="reauth-password"]'
        );
        input?.scrollIntoView({ block: 'center' });
        input?.focus();
      },
      { injector: this.injector }
    );
  }

  /** Confirms the password (POST /auth/v1/reauthenticate) then saves again. */
  async confirmReauth(): Promise<void> {
    if (this.reauthPassword.invalid || this.reauthenticating()) {
      this.reauthPassword.markAsTouched();
      return;
    }
    this.reauthenticating.set(true);
    const { error } = await this.authSettings.reauthenticate(
      this.reauthPassword.value
    );
    this.reauthenticating.set(false);
    this.reauthPassword.reset('');

    if (error) {
      this.reauthFailed.set(true);
      return;
    }
    this.reauthFailed.set(false);
    this.reauthRequired.set(false);
    await this.saveAuth();
  }

  cancelReauth(): void {
    this.reauthPassword.reset('');
    this.reauthFailed.set(false);
    this.reauthRequired.set(false);
  }

  async saveApp(): Promise<void> {
    if (this.appForm.invalid || this.savingApp()) {
      this.appForm.markAllAsTouched();
      return;
    }
    this.savingApp.set(true);
    try {
      await firstValueFrom(
        this.appSettings.updateSetting({
          ...this.appForm.getRawValue(),
          site_logo: this.currentLogo
        })
      );
      this.storedApp = this.appForm.getRawValue();
      this.appForm.markAsPristine();
      // The chosen theme applies at once, without reloading the page.
      const shared = this.appSettings.setting;
      if (shared) {
        this.appSettings.setting = {
          ...shared,
          site_theme: this.storedApp.site_theme
        };
      }
      this.vexConfig.updateConfig({
        style: { themeClassName: `vex-theme-${this.storedApp.site_theme}` }
      });
      this.notify('studio_ops.auth.app_saved');
    } catch (error) {
      const failure = toOpsError(error);
      // A 422 carries the message of the refused field: show the first one.
      const detail = Object.values(failure.details ?? {})[0]?.[0];
      this.notify(
        'studio_ops.common.error',
        detail ? new OpsError(detail, failure.status, failure.code) : failure
      );
    } finally {
      this.savingApp.set(false);
    }
  }

  /** The provider can be used: the proof of work always, the others once the server holds their keys. */
  protected captchaConfigured(provider: CaptchaProvider): boolean {
    if (provider === 'pow') {
      return true;
    }
    // An API that does not say is trusted: it refuses (422) what it cannot do.
    return (
      this.meta()?.captcha?.providers.find((item) => item.name === provider)
        ?.configured ?? true
    );
  }

  /** The public site key comes from the public settings, not from the admin ones. */
  private async refreshPublicCaptcha(): Promise<void> {
    try {
      const fresh = await firstValueFrom(this.appSettings.getSettings());
      const shared = this.appSettings.setting;
      if (shared && fresh.captcha) {
        this.appSettings.setting = { ...shared, captcha: fresh.captcha };
      }
    } catch {
      // The next page load reads it.
    }
  }

  /** Bounds of a numeric setting (the field template gets its key untyped). */
  protected boundOf(key: string): { readonly min: number; readonly max: number } {
    return this.bounds[key as NumericKey];
  }

  protected isInvalid(key: string): boolean {
    return this.authForm.controls[key as NumericKey].invalid;
  }

  protected defaultOf(key: string): number | string {
    return this.meta()?.defaults[key as NumericKey] ?? '∞';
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
        site_active: Boolean(settings.site_active),
        site_theme: settings.site_theme ?? 'apple'
      });
      this.storedApp = this.appForm.getRawValue();
      this.appLoadError.set(null);
    } catch (error) {
      this.appLoadError.set(toOpsError(error));
    }
  }

  private apply(values: AuthSettingsValues, meta: AuthSettingsMeta): void {
    this.meta.set(meta);
    this.resetPending.set(false);
    this.storedAuth = values;
    this.authForm.reset({ ...values });
  }

  /**
   * What the PUT sends: the controls the administrator changed only (an
   * untouched key is never stored, so config/.env keeps applying to it),
   * and after "default values" the overrides to remove.
   */
  private authPayload(): AuthSettingsUpdate {
    const controls = this.authForm.controls;
    const dirty = (
      Object.keys(controls) as (keyof AuthSettingsValues)[]
    ).filter((key) => controls[key].dirty);
    const payload: AuthSettingsUpdate = {};
    const raw = this.authForm.getRawValue();

    for (const key of dirty) {
      Object.assign(payload, { [key]: raw[key] });
    }
    if (payload.external_providers) {
      // A provider that lost its credentials on the server would be refused (422).
      const available = this.availableProviders();
      payload.external_providers = payload.external_providers.filter(
        (provider) => available.includes(provider)
      );
    }
    if (this.resetPending()) {
      const reset = [...this.overridden()].filter(
        (key): key is keyof AuthSettingsValues =>
          !dirty.includes(key as keyof AuthSettingsValues)
      );
      if (reset.length > 0) {
        payload.reset = reset;
      }
    }

    return payload;
  }

  private range(key: NumericKey) {
    return [
      Validators.required,
      Validators.min(AUTH_SETTINGS_BOUNDS[key].min),
      Validators.max(AUTH_SETTINGS_BOUNDS[key].max)
    ];
  }

  private notify(key: string, error?: OpsError): void {
    const message = this.translate.instant(key);
    this.snackbar.open(
      error && !error.details ? `${message} ${error.message}` : message,
      undefined,
      {
        duration: 4000
      }
    );
  }
}
