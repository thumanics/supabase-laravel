import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { ConfirmDialogComponent, ConfirmDialogData } from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import { ApiKeysMeta, ApiKeysService, CreatedProjectApiKey, ProjectApiKey } from './api-keys.service';

/**
 * Studio › API keys: the publishable (`sl_pk_`) and secret (`sl_sk_`) keys of
 * the project, the API URL and the JWKS URL. A key is shown once, when the
 * server makes it, and forgotten when the screen is left. Without a project
 * (single installation) the screen explains why there is nothing to manage.
 */
@Component({
  selector: 'vex-studio-api-keys',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, ReactiveFormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, PageToolbarComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_api_keys.title' | translate">
        <button mat-stroked-button type="button" data-testid="keys-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </vex-page-toolbar>

      @if (error(); as key) {
        <p role="alert" class="sp-alert" data-testid="keys-error">{{ key | translate }}</p>
      }

      @if (meta(); as info) {
        <div class="sp-tabpanel sp-stack">
          <p class="sp-note" data-testid="keys-lead">{{ 'studio_api_keys.lead' | translate }}</p>

          <div class="sp-kpis" data-testid="keys-summary">
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_api_keys.summary.api_url' | translate }}</span>
              <span class="sp-kpi__value sp-mono text-sm break-all" data-testid="keys-api-url">{{ info.api_url }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_api_keys.summary.jwks_url' | translate }}</span>
              <span class="sp-kpi__value sp-mono text-sm break-all" data-testid="keys-jwks-url">{{ info.jwks_url }}</span>
            </div>
            @if (info.available) {
              <div class="sp-kpi">
                <span class="sp-kpi__label">{{ 'studio_api_keys.summary.active' | translate }}</span>
                <span class="sp-kpi__value" data-testid="keys-active-count">{{ activeCount() }} / {{ keys().length }}</span>
              </div>
            }
          </div>

          @if (!info.available) {
            <section class="sp-card" data-testid="keys-unavailable">
              <div class="sp-card__body">
                <h3 class="mt-0 text-base font-medium">{{ 'studio_api_keys.unavailable.title' | translate }}</h3>
                <p class="mb-0">{{ 'studio_api_keys.unavailable.' + (info.reason ?? 'single_mode') | translate }}</p>
              </div>
            </section>
          } @else {
            @if (created(); as key) {
              <section class="sp-card" data-testid="keys-secret">
                <div class="sp-card__head">
                  <h3 class="m-0 text-base font-medium">{{ 'studio_api_keys.secret.title' | translate: { name: key.name } }}</h3>
                </div>
                <div class="sp-card__body">
                  <p class="mt-0">{{ 'studio_api_keys.secret.intro' | translate }}</p>
                  <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="keys-secret-value">{{ key.key }}</pre>
                  <button mat-button type="button" class="mt-2" data-testid="keys-secret-copy" (click)="copy(key.key)">{{ 'studio_api_keys.secret.copy' | translate }}</button>
                  <button mat-button type="button" class="mt-2" data-testid="keys-secret-done" (click)="forgetSecret()">{{ 'studio_api_keys.secret.done' | translate }}</button>
                </div>
              </section>
            }

            <section class="sp-card" data-testid="keys-create">
              <div class="sp-card__head">
                <h3 class="m-0 text-base font-medium">{{ 'studio_api_keys.create.title' | translate }}</h3>
              </div>
              <div class="sp-card__body">
                <form [formGroup]="form" (ngSubmit)="create()">
                  <div class="sp-fields">
                    <mat-form-field>
                      <mat-label>{{ 'studio_api_keys.fields.name' | translate }}</mat-label>
                      <input matInput formControlName="name" maxlength="100" autocomplete="off" data-testid="keys-name" />
                    </mat-form-field>

                    <mat-form-field>
                      <mat-label>{{ 'studio_api_keys.fields.kind' | translate }}</mat-label>
                      <mat-select formControlName="kind" data-testid="keys-kind">
                        <mat-option value="publishable">{{ 'studio_api_keys.kind.publishable' | translate }}</mat-option>
                        <mat-option value="secret">{{ 'studio_api_keys.kind.secret' | translate }}</mat-option>
                      </mat-select>
                      <mat-hint>{{ 'studio_api_keys.fields.kind_hint' | translate }}</mat-hint>
                    </mat-form-field>

                    <mat-form-field>
                      <mat-label>{{ 'studio_api_keys.fields.expires_at' | translate }}</mat-label>
                      <input matInput type="date" formControlName="expires_at" data-testid="keys-expires" />
                      <mat-hint>{{ 'studio_api_keys.fields.expires_hint' | translate }}</mat-hint>
                    </mat-form-field>
                  </div>

                  @if (formError(); as message) {
                    <p class="text-red-600 text-sm" role="alert" data-testid="keys-form-error">{{ message }}</p>
                  }

                  <div class="mt-3">
                    <button mat-flat-button color="primary" type="submit" data-testid="keys-submit" [disabled]="busy()">
                      {{ 'studio_api_keys.create.submit' | translate }}
                    </button>
                  </div>
                </form>
              </div>
            </section>

            <section class="sp-card sp-card--flush" data-testid="keys-list">
              <div class="sp-card__head">
                <h3 class="m-0 text-base font-medium">{{ 'studio_api_keys.keys' | translate }}</h3>
              </div>
              @if (keys().length === 0) {
                <p class="sp-muted m-0 p-4" data-testid="keys-empty">{{ 'studio_api_keys.empty' | translate }}</p>
              } @else {
                <div class="sp-scroll">
                  <table class="sp-table sp-table--flush" [attr.aria-label]="'studio_api_keys.keys' | translate">
                    <thead>
                      <tr>
                        <th>{{ 'studio_api_keys.fields.name' | translate }}</th>
                        <th>{{ 'studio_api_keys.columns.prefix' | translate }}</th>
                        <th>{{ 'studio_api_keys.fields.kind' | translate }}</th>
                        <th>{{ 'studio_api_keys.columns.created' | translate }}</th>
                        <th>{{ 'studio_api_keys.columns.last_used' | translate }}</th>
                        <th>{{ 'studio_api_keys.columns.status' | translate }}</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      @for (key of keys(); track key.id) {
                        <tr [attr.data-testid]="'keys-key-' + key.id">
                          <td>{{ key.name }}</td>
                          <td class="sp-mono">{{ key.prefix }}…</td>
                          <td>{{ 'studio_api_keys.kind.' + key.kind | translate }}</td>
                          <td>{{ key.created_at ? (key.created_at | date: 'short') : '—' }}</td>
                          <td>{{ key.last_used_at ? (key.last_used_at | date: 'short') : '—' }}</td>
                          <td>
                            <span class="sp-pill" [class.sp-pill--ok]="key.status === 'active'" [class.sp-pill--danger]="key.status === 'revoked'" [class.sp-pill--warn]="key.status === 'expired'">
                              {{ 'studio_api_keys.status.' + key.status | translate }}
                            </span>
                          </td>
                          <td class="text-right">
                            @if (key.status !== 'revoked') {
                              <button mat-button color="warn" type="button" [attr.data-testid]="'keys-revoke-' + key.id" [disabled]="busy()" (click)="revoke(key)">
                                {{ 'studio_api_keys.revoke' | translate }}
                              </button>
                            }
                          </td>
                        </tr>
                      }
                    </tbody>
                  </table>
                </div>
              }
            </section>
          }
        </div>
      }
    </div>
  `
})
export class ApiKeysComponent implements OnInit, OnDestroy {
  private readonly api = inject(ApiKeysService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly keys = signal<ProjectApiKey[]>([]);
  readonly meta = signal<ApiKeysMeta | null>(null);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly formError = signal<string | null>(null);
  /** The key just made by the server: shown once. */
  readonly created = signal<CreatedProjectApiKey | null>(null);

  readonly activeCount = computed(() => this.keys().filter((key) => key.status === 'active').length);

  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(100)] }),
    kind: new FormControl<'publishable' | 'secret'>('publishable', { nonNullable: true }),
    expires_at: new FormControl('', { nonNullable: true })
  });

  ngOnInit(): void {
    void this.load();
  }

  /** A key is never kept once the screen is left. */
  ngOnDestroy(): void {
    this.created.set(null);
  }

  forgetSecret(): void {
    this.created.set(null);
  }

  async copy(text: string): Promise<void> {
    try {
      await navigator.clipboard.writeText(text);
      this.snackbar.open(this.translate.instant('studio_api_keys.secret.copied'), undefined, { duration: 3000 });
    } catch {
      this.snackbar.open(this.translate.instant('studio_api_keys.secret.copy_failed'), undefined, { duration: 4000 });
    }
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error ? 'studio_api_keys.errors.load' : null);
    if (data) {
      this.meta.set(data.meta);
      this.keys.set(data.keys);
    }
  }

  async create(): Promise<void> {
    if (this.busy()) {
      return;
    }
    const value = this.form.getRawValue();
    if (this.form.invalid || value.name.trim() === '') {
      this.form.markAllAsTouched();
      this.formError.set(this.translate.instant('studio_api_keys.errors.invalid'));
      return;
    }
    this.busy.set(true);
    this.formError.set(null);
    const { data, error } = await this.api.create({
      name: value.name.trim(),
      kind: value.kind,
      // The key stops working at the end of the chosen day.
      expires_at: value.expires_at ? new Date(`${value.expires_at}T23:59:59`).toISOString() : null
    });
    this.busy.set(false);
    if (error || !data) {
      this.formError.set(this.message(error));
      return;
    }
    const { key: _key, ...record } = data;
    this.keys.update((list) => [record, ...list]);
    this.created.set(data);
    this.form.reset({ name: '', kind: 'publishable', expires_at: '' });
  }

  async revoke(key: ProjectApiKey): Promise<void> {
    if (this.busy()) {
      return;
    }
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_api_keys.revoke_confirm', { name: key.name }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.revoke(key.id);
    this.busy.set(false);
    if (error || !data) {
      this.snackbar.open(this.message(error), undefined, { duration: 6000 });
      return;
    }
    this.keys.update((list) => list.map((item) => (item.id === data.id ? data : item)));
    if (this.created()?.id === data.id) {
      this.created.set(null);
    }
    this.snackbar.open(this.translate.instant('studio_api_keys.revoked'), undefined, { duration: 4000 });
  }

  private message(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return this.translate.instant('studio_api_keys.errors.reauthentication_required');
    }
    if (error?.code === 'api_keys_unavailable') {
      return this.translate.instant('studio_api_keys.errors.unavailable');
    }
    const detail = error?.details ? Object.values(error.details)[0]?.[0] : undefined;
    return detail ?? this.translate.instant(error?.status === 422 ? 'studio_api_keys.errors.invalid' : 'studio_api_keys.errors.generic');
  }
}
