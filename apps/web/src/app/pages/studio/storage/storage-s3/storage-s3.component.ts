import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { ConfirmDialogComponent, ConfirmDialogData } from '../../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../../ops/ops-http';
import { CreatedS3AccessKey, S3AccessKey, S3AccessMeta, StorageS3Service } from './storage-s3.service';

/**
 * Studio › Stockage › Accès S3: the access keys of the S3 compatible
 * endpoint (rclone, aws-cli, backup tools). A key is limited to buckets
 * and read-only or read-write; inside them it acts as the service, without
 * the row policies. Its secret is shown once, when the server makes it,
 * and forgotten when the screen is left.
 */
@Component({
  selector: 'vex-studio-storage-s3',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, ReactiveFormsModule, RouterLink, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, PageToolbarComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_storage.s3.title' | translate" [trail]="[{ label: 'studio_storage.title' | translate, link: root }]">
        <a mat-stroked-button [routerLink]="root">{{ 'studio_storage.title' | translate }}</a>
        <button mat-stroked-button type="button" data-testid="s3-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </vex-page-toolbar>

      @if (error(); as key) {
        <p role="alert" class="sp-alert" data-testid="s3-error">{{ key | translate }}</p>
      }

      <div class="sp-tabpanel sp-stack">
        <p class="sp-note" data-testid="s3-lead">{{ 'studio_storage.s3.lead' | translate }}</p>

        @if (meta(); as info) {
          <div class="sp-kpis" data-testid="s3-summary">
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_storage.s3.summary.endpoint' | translate }}</span>
              <span class="sp-kpi__value sp-mono text-sm break-all" data-testid="s3-endpoint">{{ info.endpoint }}</span>
              <span class="sp-kpi__note">{{ 'studio_storage.s3.summary.path_style' | translate }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_storage.s3.summary.region' | translate }}</span>
              <span class="sp-kpi__value" data-testid="s3-region">{{ info.region }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_storage.s3.summary.active' | translate }}</span>
              <span class="sp-kpi__value" data-testid="s3-active-count">{{ activeCount() }} / {{ keys().length }}</span>
            </div>
          </div>

          @if (!info.enabled) {
            <p class="sp-alert" data-testid="s3-disabled">{{ 'studio_storage.s3.disabled' | translate }}</p>
          }

          @if (created(); as key) {
            <section class="sp-card" data-testid="s3-secret">
              <div class="sp-card__head">
                <h3 class="m-0 text-base font-medium">{{ 'studio_storage.s3.secret.title' | translate: { name: key.name } }}</h3>
              </div>
              <div class="sp-card__body">
                <p class="mt-0">{{ 'studio_storage.s3.secret.intro' | translate }}</p>
                <div class="sp-muted sp-small">{{ 'studio_storage.s3.columns.access_key' | translate }}</div>
                <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="s3-secret-id">{{ key.access_key_id }}</pre>
                <div class="sp-muted sp-small mt-3">{{ 'studio_storage.s3.secret.label' | translate }}</div>
                <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="s3-secret-value">{{ key.secret_access_key }}</pre>
                <button mat-button type="button" class="mt-2" data-testid="s3-secret-done" (click)="forgetSecret()">{{ 'studio_storage.s3.secret.done' | translate }}</button>
              </div>
            </section>
          }

          <section class="sp-card" data-testid="s3-create">
            <div class="sp-card__head">
              <h3 class="m-0 text-base font-medium">{{ 'studio_storage.s3.create.title' | translate }}</h3>
            </div>
            <div class="sp-card__body">
              <form [formGroup]="form" (ngSubmit)="create()">
                <div class="sp-fields">
                  <mat-form-field>
                    <mat-label>{{ 'studio_storage.s3.fields.name' | translate }}</mat-label>
                    <input matInput formControlName="name" maxlength="100" autocomplete="off" data-testid="s3-name" />
                  </mat-form-field>

                  <mat-form-field>
                    <mat-label>{{ 'studio_storage.s3.fields.buckets' | translate }}</mat-label>
                    <mat-select formControlName="buckets" multiple data-testid="s3-buckets">
                      @for (bucket of info.buckets; track bucket) {
                        <mat-option [value]="bucket">{{ bucket }}</mat-option>
                      }
                    </mat-select>
                    <mat-hint>{{ 'studio_storage.s3.fields.buckets_hint' | translate }}</mat-hint>
                  </mat-form-field>

                  <mat-form-field>
                    <mat-label>{{ 'studio_storage.s3.fields.expires_at' | translate }}</mat-label>
                    <input matInput type="date" formControlName="expires_at" data-testid="s3-expires" />
                    <mat-hint>{{ 'studio_storage.s3.fields.expires_hint' | translate }}</mat-hint>
                  </mat-form-field>
                </div>

                <div class="sp-row mt-3">
                  <div class="sp-row__text">
                    <div>{{ 'studio_storage.s3.fields.read_only' | translate }}</div>
                    <div class="sp-row__help">{{ 'studio_storage.s3.fields.read_only_help' | translate }}</div>
                  </div>
                  <mat-slide-toggle formControlName="read_only" data-testid="s3-read-only" [attr.aria-label]="'studio_storage.s3.fields.read_only' | translate" />
                </div>

                @if (formError(); as message) {
                  <p class="text-red-600 text-sm" role="alert" data-testid="s3-form-error">{{ message }}</p>
                }

                <div class="mt-3">
                  <button mat-flat-button color="primary" type="submit" data-testid="s3-submit" [disabled]="busy()">
                    {{ 'studio_storage.s3.create.submit' | translate }}
                  </button>
                </div>
              </form>
            </div>
          </section>

          <section class="sp-card sp-card--flush" data-testid="s3-keys">
            <div class="sp-card__head">
              <h3 class="m-0 text-base font-medium">{{ 'studio_storage.s3.keys' | translate }}</h3>
            </div>
            @if (keys().length === 0) {
              <p class="sp-muted m-0 p-4" data-testid="s3-empty">{{ 'studio_storage.s3.empty' | translate }}</p>
            } @else {
              <div class="sp-scroll">
                <table class="sp-table sp-table--flush">
                  <thead>
                    <tr>
                      <th>{{ 'studio_storage.s3.fields.name' | translate }}</th>
                      <th>{{ 'studio_storage.s3.columns.access_key' | translate }}</th>
                      <th>{{ 'studio_storage.s3.fields.buckets' | translate }}</th>
                      <th>{{ 'studio_storage.s3.columns.access' | translate }}</th>
                      <th>{{ 'studio_storage.s3.columns.status' | translate }}</th>
                      <th>{{ 'studio_storage.s3.columns.last_used' | translate }}</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    @for (key of keys(); track key.id) {
                      <tr [attr.data-testid]="'s3-key-' + key.id">
                        <td>{{ key.name }}</td>
                        <td class="sp-mono">{{ key.access_key_id }}</td>
                        <td>{{ key.buckets.join(', ') }}</td>
                        <td>{{ (key.read_only ? 'studio_storage.s3.access.read' : 'studio_storage.s3.access.write') | translate }}</td>
                        <td>
                          <span class="sp-pill" [class.sp-pill--ok]="key.status === 'active'" [class.sp-pill--danger]="key.status === 'revoked'" [class.sp-pill--warn]="key.status === 'expired'">
                            {{ 'studio_storage.s3.status.' + key.status | translate }}
                          </span>
                          @if (key.status === 'active' && key.expires_at) {
                            <div class="sp-muted sp-small">{{ 'studio_storage.s3.expires' | translate }} {{ key.expires_at | date: 'shortDate' }}</div>
                          }
                        </td>
                        <td>{{ key.last_used_at ? (key.last_used_at | date: 'short') : '—' }}</td>
                        <td class="text-right">
                          @if (key.status !== 'revoked') {
                            <button mat-button color="warn" type="button" [attr.data-testid]="'s3-revoke-' + key.id" [disabled]="busy()" (click)="revoke(key)">
                              {{ 'studio_storage.s3.revoke' | translate }}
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

          <section class="sp-card" data-testid="s3-usage">
            <div class="sp-card__head">
              <h3 class="m-0 text-base font-medium">{{ 'studio_storage.s3.usage.title' | translate }}</h3>
            </div>
            <div class="sp-card__body">
              <p class="sp-muted mt-0">{{ 'studio_storage.s3.usage.help' | translate }}</p>
              <pre class="sp-mono m-0 p-3 border rounded whitespace-pre-wrap break-all">{{ usage(info) }}</pre>
            </div>
          </section>
        }
      </div>
    </div>
  `
})
export class StorageS3Component implements OnInit, OnDestroy {
  private readonly api = inject(StorageS3Service);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly root = '/index/studio/storage';

  readonly keys = signal<S3AccessKey[]>([]);
  readonly meta = signal<S3AccessMeta | null>(null);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly formError = signal<string | null>(null);
  /** The key just made by the server, with its secret: shown once. */
  readonly created = signal<CreatedS3AccessKey | null>(null);

  readonly activeCount = computed(() => this.keys().filter((key) => key.status === 'active').length);

  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(100)] }),
    buckets: new FormControl<string[]>([], { nonNullable: true, validators: [Validators.required] }),
    read_only: new FormControl(true, { nonNullable: true }),
    expires_at: new FormControl('', { nonNullable: true })
  });

  ngOnInit(): void {
    void this.load();
  }

  /** A secret is never kept once the screen is left. */
  ngOnDestroy(): void {
    this.created.set(null);
  }

  forgetSecret(): void {
    this.created.set(null);
  }

  usage(info: S3AccessMeta): string {
    return [
      '# rclone.conf',
      '[platform]',
      'type = s3',
      'provider = Other',
      'access_key_id = <access key>',
      'secret_access_key = <secret>',
      `endpoint = ${info.endpoint}`,
      `region = ${info.region}`,
      'force_path_style = true',
      '',
      '# aws-cli',
      `aws configure set default.s3.addressing_style path`,
      `aws --endpoint-url ${info.endpoint} --region ${info.region} s3 ls`
    ].join('\n');
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error ? 'studio_storage.s3.errors.load' : null);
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
    if (this.form.invalid || value.name.trim() === '' || value.buckets.length === 0) {
      this.form.markAllAsTouched();
      this.formError.set(this.translate.instant('studio_storage.s3.errors.invalid'));
      return;
    }
    this.busy.set(true);
    this.formError.set(null);
    const { data, error } = await this.api.create({
      name: value.name.trim(),
      buckets: value.buckets,
      read_only: value.read_only,
      // The key stops working at the end of the chosen day.
      expires_at: value.expires_at ? new Date(`${value.expires_at}T23:59:59`).toISOString() : null
    });
    this.busy.set(false);
    if (error || !data) {
      this.formError.set(this.message(error));
      return;
    }
    const { secret_access_key: _secret, ...key } = data;
    this.keys.update((list) => [key, ...list]);
    this.created.set(data);
    this.form.reset({ name: '', buckets: [], read_only: true, expires_at: '' });
  }

  async revoke(key: S3AccessKey): Promise<void> {
    if (this.busy()) {
      return;
    }
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_storage.s3.revoke_confirm', { name: key.name }) }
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
    this.snackbar.open(this.translate.instant('studio_storage.s3.revoked'), undefined, { duration: 4000 });
  }

  private message(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return this.translate.instant('studio_storage.s3.errors.reauthentication_required');
    }
    const detail = error?.details ? Object.values(error.details)[0]?.[0] : undefined;
    return detail ?? this.translate.instant(error?.status === 422 ? 'studio_storage.s3.errors.invalid' : 'studio_storage.s3.errors.generic');
  }
}
