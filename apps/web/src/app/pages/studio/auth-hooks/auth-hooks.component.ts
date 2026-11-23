import { JsonPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { OpsError } from '../ops/ops-http';
import { AuthHook, AuthHookFailureMode, AuthHookTestResult, AuthHookType, AuthHooksMeta, AuthHooksService } from './auth-hooks.service';

type HookForm = FormGroup<{
  enabled: FormControl<boolean>;
  type: FormControl<AuthHookType>;
  target: FormControl<string>;
  failure_mode: FormControl<AuthHookFailureMode>;
  timeout_ms: FormControl<number>;
}>;

/**
 * Studio › Hooks d'authentification: for each hook point, on or off, a
 * PostgreSQL function or a signed webhook, what a failure does, and a test
 * call with a sample event. The signing secret of a webhook is shown once,
 * when the server makes it, and forgotten when the screen is left.
 */
@Component({
  selector: 'vex-studio-auth-hooks',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [JsonPipe, ReactiveFormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, PageToolbarComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_auth_hooks.title' | translate">
        <button mat-stroked-button type="button" data-testid="hooks-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </vex-page-toolbar>

      @if (error(); as key) {
        <p role="alert" class="sp-alert" data-testid="hooks-error">{{ key | translate }}</p>
      }

      <div class="sp-tabpanel sp-stack">
        <p class="sp-note" data-testid="hooks-lead">{{ 'studio_auth_hooks.lead' | translate }}</p>

        @if (meta(); as info) {
          <div class="sp-kpis" data-testid="hooks-summary">
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_auth_hooks.summary.enabled' | translate }}</span>
              <span class="sp-kpi__value" data-testid="hooks-enabled-count">{{ enabledCount() }} / {{ hooks().length }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_auth_hooks.summary.functions' | translate }}</span>
              <span class="sp-kpi__value">{{ countOf('postgres') }}</span>
              <span class="sp-kpi__note">{{ 'studio_auth_hooks.summary.role' | translate }} : <code>{{ info.postgres_role }}</code></span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_auth_hooks.summary.webhooks' | translate }}</span>
              <span class="sp-kpi__value">{{ countOf('http') }}</span>
              <span class="sp-kpi__note">{{ 'studio_auth_hooks.summary.signed' | translate }}</span>
            </div>
          </div>

          @for (hook of hooks(); track hook.hook) {
            @let form = forms[hook.hook];
            <section class="sp-card" [attr.data-testid]="'hook-' + hook.hook">
              <div class="sp-card__head">
                <h3 class="m-0 text-base font-medium">{{ 'studio_auth_hooks.hooks.' + hook.hook + '.title' | translate }}</h3>
                <span class="sp-pill" [class.sp-pill--ok]="hook.enabled" [attr.data-testid]="'hook-state-' + hook.hook">
                  {{ (hook.enabled ? 'studio_auth_hooks.on' : 'studio_auth_hooks.off') | translate }}
                </span>
              </div>
              <div class="sp-card__body">
                <p class="sp-muted mt-0">{{ 'studio_auth_hooks.hooks.' + hook.hook + '.help' | translate }}</p>

                <form [formGroup]="form" (ngSubmit)="save(hook)">
                  <div class="sp-row">
                    <div class="sp-row__text">
                      <div>{{ 'studio_auth_hooks.fields.enabled' | translate }}</div>
                    </div>
                    <mat-slide-toggle formControlName="enabled" [attr.data-testid]="'hook-enabled-' + hook.hook" [attr.aria-label]="'studio_auth_hooks.fields.enabled' | translate" />
                  </div>

                  <div class="sp-fields mt-3">
                    <mat-form-field>
                      <mat-label>{{ 'studio_auth_hooks.fields.type' | translate }}</mat-label>
                      <mat-select formControlName="type" [attr.data-testid]="'hook-type-' + hook.hook">
                        @for (type of info.types; track type) {
                          <mat-option [value]="type">{{ 'studio_auth_hooks.types.' + type | translate }}</mat-option>
                        }
                      </mat-select>
                    </mat-form-field>

                    <mat-form-field>
                      <mat-label>{{ 'studio_auth_hooks.fields.failure_mode' | translate }}</mat-label>
                      <mat-select formControlName="failure_mode" [attr.data-testid]="'hook-failure-' + hook.hook">
                        @for (mode of info.failure_modes; track mode) {
                          <mat-option [value]="mode">{{ 'studio_auth_hooks.failure_modes.' + mode | translate }}</mat-option>
                        }
                      </mat-select>
                    </mat-form-field>

                    <mat-form-field>
                      <mat-label>{{ 'studio_auth_hooks.fields.timeout' | translate }}</mat-label>
                      <input matInput type="number" formControlName="timeout_ms" [min]="info.timeout_ms.min" [max]="info.timeout_ms.max" [attr.data-testid]="'hook-timeout-' + hook.hook" />
                      <mat-hint>{{ info.timeout_ms.min }} – {{ info.timeout_ms.max }} ms</mat-hint>
                    </mat-form-field>

                    <mat-form-field class="sp-field--full">
                      <mat-label>{{ (form.controls.type.value === 'postgres' ? 'studio_auth_hooks.fields.function' : 'studio_auth_hooks.fields.url') | translate }}</mat-label>
                      <input matInput formControlName="target" maxlength="2048" autocomplete="off" spellcheck="false" [attr.data-testid]="'hook-target-' + hook.hook" />
                      <mat-hint>
                        {{ (form.controls.type.value === 'postgres' ? 'studio_auth_hooks.fields.function_hint' : 'studio_auth_hooks.fields.url_hint') | translate: { role: info.postgres_role } }}
                      </mat-hint>
                    </mat-form-field>
                  </div>

                  @if (hook.hook === 'custom_access_token') {
                    <p class="sp-muted sp-small">{{ 'studio_auth_hooks.protected_claims' | translate }} <code>{{ info.protected_claims.join(', ') }}</code></p>
                  }

                  @if (formErrors()[hook.hook]; as message) {
                    <p class="text-red-600 text-sm" role="alert" [attr.data-testid]="'hook-form-error-' + hook.hook">{{ message }}</p>
                  }

                  @if (secrets()[hook.hook]; as secret) {
                    <div class="sp-section" [attr.data-testid]="'hook-secret-' + hook.hook">
                      <p class="m-0">{{ 'studio_auth_hooks.secret_intro' | translate }}</p>
                      <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" [attr.data-testid]="'hook-secret-value-' + hook.hook">{{ secret }}</pre>
                      <button mat-button type="button" (click)="forgetSecret(hook.hook)">{{ 'studio_auth_hooks.secret_done' | translate }}</button>
                    </div>
                  }

                  <div class="flex flex-wrap gap-2 mt-3">
                    <button mat-flat-button color="primary" type="submit" [attr.data-testid]="'hook-save-' + hook.hook" [disabled]="busy() !== null">
                      {{ 'studio_auth_hooks.save' | translate }}
                    </button>
                    <button mat-stroked-button type="button" [attr.data-testid]="'hook-test-' + hook.hook" [disabled]="busy() !== null || !hook.target" (click)="test(hook)">
                      {{ 'studio_auth_hooks.test' | translate }}
                    </button>
                    @if (hook.type === 'http' && hook.secret_configured) {
                      <button mat-button type="button" [attr.data-testid]="'hook-rotate-' + hook.hook" [disabled]="busy() !== null" (click)="rotate(hook)">
                        {{ 'studio_auth_hooks.rotate' | translate }}
                      </button>
                    }
                  </div>
                </form>

                @if (results()[hook.hook]; as result) {
                  <div class="sp-section mt-3" [attr.data-testid]="'hook-result-' + hook.hook">
                    <p class="m-0">
                      <span class="sp-pill" [class.sp-pill--ok]="result.ok" [class.sp-pill--danger]="!result.ok">
                        {{ (result.ok ? 'studio_auth_hooks.result.ok' : 'studio_auth_hooks.result.failed') | translate }}
                      </span>
                      <span class="sp-muted ml-2">{{ result.duration_ms }} ms</span>
                      @if (result.reason) {
                        <span class="ml-2">{{ 'studio_auth_hooks.reasons.' + reasonKey(result.reason) | translate }}</span>
                      }
                    </p>
                    @if (result.detail) {
                      <p class="sp-muted sp-small m-0">{{ result.detail }}</p>
                    }
                    <p class="sp-small m-0 mt-2">{{ 'studio_auth_hooks.result.event' | translate }}</p>
                    <pre class="sp-mono sp-small m-0 p-3 border rounded whitespace-pre-wrap break-all">{{ result.event | json }}</pre>
                    @if (result.response) {
                      <p class="sp-small m-0 mt-2">{{ 'studio_auth_hooks.result.response' | translate }}</p>
                      <pre class="sp-mono sp-small m-0 p-3 border rounded whitespace-pre-wrap break-all" [attr.data-testid]="'hook-response-' + hook.hook">{{ result.response | json }}</pre>
                    }
                  </div>
                }
              </div>
            </section>
          }
        }
      </div>
    </div>
  `
})
export class AuthHooksComponent implements OnInit, OnDestroy {
  private readonly api = inject(AuthHooksService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  private static readonly REASONS = ['timeout', 'unreachable', 'unsafe_url', 'http_status', 'invalid_response', 'database', 'misconfigured'];

  readonly hooks = signal<AuthHook[]>([]);
  readonly meta = signal<AuthHooksMeta | null>(null);
  readonly loading = signal(false);
  /** The hook a call is running for. */
  readonly busy = signal<string | null>(null);
  readonly error = signal<string | null>(null);
  readonly formErrors = signal<Record<string, string>>({});
  /** Signing secrets just made by the server, by hook: shown once. */
  readonly secrets = signal<Record<string, string>>({});
  readonly results = signal<Record<string, AuthHookTestResult>>({});

  readonly enabledCount = computed(() => this.hooks().filter((hook) => hook.enabled).length);

  /** One form per hook, rebuilt from what the server holds. */
  forms: Record<string, HookForm> = {};

  ngOnInit(): void {
    void this.load();
  }

  /** A secret is never kept once the screen is left. */
  ngOnDestroy(): void {
    this.secrets.set({});
  }

  countOf(type: AuthHookType): number {
    return this.hooks().filter((hook) => hook.enabled && hook.type === type).length;
  }

  reasonKey(reason: string): string {
    return AuthHooksComponent.REASONS.includes(reason) ? reason : 'error';
  }

  forgetSecret(hook: string): void {
    this.secrets.update((all) => this.without(all, hook));
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error ? 'studio_auth_hooks.errors.load' : null);
    if (data) {
      this.forms = Object.fromEntries(data.hooks.map((hook) => [hook.hook, this.formOf(hook, data.meta)]));
      this.meta.set(data.meta);
      this.hooks.set(data.hooks);
    }
  }

  async save(hook: AuthHook): Promise<void> {
    const form = this.forms[hook.hook];
    if (!form || this.busy() !== null) {
      return;
    }
    const value = form.getRawValue();
    if (form.invalid || (value.enabled && value.target.trim() === '')) {
      form.markAllAsTouched();
      this.setFormError(hook.hook, this.translate.instant('studio_auth_hooks.errors.invalid'));
      return;
    }
    this.busy.set(hook.hook);
    this.setFormError(hook.hook, null);
    const { data, error } = await this.api.save(hook.hook, { ...value, target: value.target.trim(), timeout_ms: Number(value.timeout_ms) });
    this.busy.set(null);
    if (error || !data) {
      this.setFormError(hook.hook, this.message(error));
      return;
    }
    this.replace(data);
    this.snackbar.open(this.translate.instant('studio_auth_hooks.saved'), undefined, { duration: 4000 });
  }

  async rotate(hook: AuthHook): Promise<void> {
    if (this.busy() !== null) {
      return;
    }
    this.busy.set(hook.hook);
    const { data, error } = await this.api.rotateSecret(hook.hook);
    this.busy.set(null);
    if (error || !data) {
      this.setFormError(hook.hook, this.message(error));
      return;
    }
    this.replace(data);
  }

  async test(hook: AuthHook): Promise<void> {
    if (this.busy() !== null) {
      return;
    }
    this.busy.set(hook.hook);
    const { data, error } = await this.api.test(hook.hook);
    this.busy.set(null);
    if (error || !data) {
      this.setFormError(hook.hook, this.message(error));
      return;
    }
    this.results.update((all) => ({ ...all, [hook.hook]: data }));
  }

  /** The saved hook replaces its row; its secret, when the answer carries one, is shown once. */
  private replace(saved: AuthHook & { secret?: string }): void {
    const { secret, ...hook } = saved;
    this.hooks.update((list) => list.map((item) => (item.hook === hook.hook ? hook : item)));
    if (secret) {
      this.secrets.update((all) => ({ ...all, [hook.hook]: secret }));
    }
  }

  private formOf(hook: AuthHook, meta: AuthHooksMeta): HookForm {
    return new FormGroup({
      enabled: new FormControl(hook.enabled, { nonNullable: true }),
      type: new FormControl<AuthHookType>(hook.type, { nonNullable: true }),
      target: new FormControl(hook.target ?? '', { nonNullable: true, validators: [Validators.maxLength(2048)] }),
      failure_mode: new FormControl<AuthHookFailureMode>(hook.failure_mode, { nonNullable: true }),
      timeout_ms: new FormControl(hook.timeout_ms, {
        nonNullable: true,
        validators: [Validators.required, Validators.min(meta.timeout_ms.min), Validators.max(meta.timeout_ms.max)]
      })
    });
  }

  private setFormError(hook: string, message: string | null): void {
    this.formErrors.update((all) => (message === null ? this.without(all, hook) : { ...all, [hook]: message }));
  }

  private without(record: Record<string, string>, key: string): Record<string, string> {
    return Object.fromEntries(Object.entries(record).filter(([name]) => name !== key));
  }

  /** The reason the server gave for a refused target, else a fixed message. */
  private message(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return this.translate.instant('studio_auth_hooks.errors.reauthentication_required');
    }
    const detail = error?.details?.['target']?.[0];
    return detail ?? this.translate.instant(error?.status === 422 ? 'studio_auth_hooks.errors.invalid' : 'studio_auth_hooks.errors.generic');
  }
}
