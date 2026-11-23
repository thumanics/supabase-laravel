import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../../studio/ops/ops-http';
import { AccessTokenScopes, AccessTokensService, BUCKET_SCOPES, CreatedAccessToken, TABLE_SCOPES, splitList } from './access-tokens.service';

const DAY = 86_400_000;

/** `yyyy-MM-dd` of a date, for the date input. */
function isoDay(date: Date): string {
  return date.toISOString().slice(0, 10);
}

/**
 * Creation form of a personal access token: name, expiry (required, at most
 * `max_days`), scopes of the catalogue (administrator scopes only when the
 * API offers them), optional tables / buckets and an optional address list.
 * Closes with the created token, which the caller shows once.
 */
@Component({
  selector: 'vex-access-token-create-dialog',
  imports: [ReactiveFormsModule, MatDialogModule, MatButtonModule, MatCheckboxModule, MatFormFieldModule, MatInputModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>{{ 'access_tokens.create.title' | translate }}</h2>
    <form [formGroup]="form" (ngSubmit)="submit()">
      <mat-dialog-content>
        <p class="mb-4 text-secondary">{{ 'access_tokens.create.intro' | translate }}</p>

        <mat-form-field class="w-full" appearance="outline">
          <mat-label>{{ 'access_tokens.fields.name' | translate }}</mat-label>
          <input matInput formControlName="name" maxlength="120" autocomplete="off" data-testid="pat-name" cdkFocusInitial />
          @if (form.controls.name.invalid && form.controls.name.touched) {
            <mat-error>{{ 'access_tokens.fields.name_required' | translate }}</mat-error>
          }
        </mat-form-field>

        <mat-form-field class="w-full" appearance="outline">
          <mat-label>{{ 'access_tokens.fields.expires' | translate }}</mat-label>
          <input matInput type="date" formControlName="expires" [min]="min" [max]="max()" data-testid="pat-expires" />
          <mat-hint>{{ 'access_tokens.fields.expires_hint' | translate: { days: catalogue()?.max_days ?? 365 } }}</mat-hint>
          @if (form.controls.expires.invalid && form.controls.expires.touched) {
            <mat-error>{{ 'access_tokens.fields.expires_invalid' | translate }}</mat-error>
          }
        </mat-form-field>

        <fieldset class="border rounded p-3 mb-4">
          <legend class="px-1 sp-heading">{{ 'access_tokens.fields.scopes' | translate }}</legend>
          <div class="grid grid-cols-1 sm:grid-cols-2">
            @for (scope of catalogue()?.scopes ?? []; track scope) {
              <mat-checkbox [checked]="selected().includes(scope)" [attr.data-testid]="'pat-scope-' + scope" (change)="toggle(scope, $event.checked)">
                <span class="sp-mono">{{ scope }}</span>
                <span class="sp-muted sp-small"> · {{ 'access_tokens.scopes.' + scopeKey(scope) | translate }}</span>
              </mat-checkbox>
            }
          </div>
          @if (scopesTouched() && selected().length === 0) {
            <p class="text-red-600 text-sm m-0" role="alert">{{ 'access_tokens.fields.scopes_required' | translate }}</p>
          }
        </fieldset>

        @if (tablesAllowed()) {
          <mat-form-field class="w-full" appearance="outline">
            <mat-label>{{ 'access_tokens.fields.tables' | translate }}</mat-label>
            <input matInput formControlName="tables" autocomplete="off" data-testid="pat-tables" />
            <mat-hint>{{ 'access_tokens.fields.tables_hint' | translate }}</mat-hint>
          </mat-form-field>
        }
        @if (bucketsAllowed()) {
          <mat-form-field class="w-full" appearance="outline">
            <mat-label>{{ 'access_tokens.fields.buckets' | translate }}</mat-label>
            <input matInput formControlName="buckets" autocomplete="off" data-testid="pat-buckets" />
            <mat-hint>{{ 'access_tokens.fields.buckets_hint' | translate }}</mat-hint>
          </mat-form-field>
        }

        <mat-form-field class="w-full" appearance="outline">
          <mat-label>{{ 'access_tokens.fields.ips' | translate }}</mat-label>
          <input matInput formControlName="ips" autocomplete="off" placeholder="203.0.113.0/24, 2001:db8::1" data-testid="pat-ips" />
          <mat-hint>{{ 'access_tokens.fields.ips_hint' | translate }}</mat-hint>
        </mat-form-field>

        @if (error(); as message) {
          <p class="text-red-600 text-sm" role="alert" data-testid="pat-error">{{ message | translate }}</p>
        }
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" mat-dialog-close [disabled]="busy()">{{ 'access_tokens.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" data-testid="pat-submit" [disabled]="busy()">{{ 'access_tokens.create.confirm' | translate }}</button>
      </mat-dialog-actions>
    </form>
  `
})
export class AccessTokenCreateDialogComponent implements OnInit {
  private readonly api = inject(AccessTokensService);
  private readonly ref = inject<MatDialogRef<AccessTokenCreateDialogComponent, CreatedAccessToken>>(MatDialogRef);

  readonly min = isoDay(new Date(Date.now() + DAY));
  readonly catalogue = signal<AccessTokenScopes | null>(null);
  readonly selected = signal<string[]>([]);
  readonly scopesTouched = signal(false);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);

  readonly max = computed(() => isoDay(new Date(Date.now() + (this.catalogue()?.max_days ?? 365) * DAY)));
  readonly tablesAllowed = computed(() => this.selected().some((scope) => TABLE_SCOPES.includes(scope)));
  readonly bucketsAllowed = computed(() => this.selected().some((scope) => BUCKET_SCOPES.includes(scope)));

  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.minLength(2), Validators.maxLength(120)] }),
    expires: new FormControl(isoDay(new Date(Date.now() + 90 * DAY)), { nonNullable: true, validators: [Validators.required] }),
    tables: new FormControl('', { nonNullable: true }),
    buckets: new FormControl('', { nonNullable: true }),
    ips: new FormControl('', { nonNullable: true })
  });

  async ngOnInit(): Promise<void> {
    const { data } = await this.api.scopes();
    this.catalogue.set(data);
  }

  /** `studio:read` → `studio_read`, the i18n key of the scope. */
  scopeKey(scope: string): string {
    return scope.replace(':', '_');
  }

  toggle(scope: string, checked: boolean): void {
    this.scopesTouched.set(true);
    this.selected.update((list) => (checked ? [...new Set([...list, scope])] : list.filter((item) => item !== scope)));
  }

  async submit(): Promise<void> {
    this.scopesTouched.set(true);
    if (this.form.invalid || this.selected().length === 0 || this.busy()) {
      this.form.markAllAsTouched();
      return;
    }
    const value = this.form.getRawValue();
    const tables = this.tablesAllowed() ? splitList(value.tables) : [];
    const buckets = this.bucketsAllowed() ? splitList(value.buckets) : [];
    const ips = splitList(value.ips);

    this.busy.set(true);
    this.error.set(null);
    const { data, error } = await this.api.create({
      name: value.name.trim(),
      expires_at: new Date(`${value.expires}T23:59:00`).toISOString(),
      scopes: this.selected(),
      ...(tables.length > 0 ? { tables } : {}),
      ...(buckets.length > 0 ? { buckets } : {}),
      ...(ips.length > 0 ? { ip_allowlist: ips } : {})
    });
    this.busy.set(false);

    if (error || !data) {
      this.error.set(this.message(error));
      return;
    }
    this.ref.close(data);
  }

  private message(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return 'access_tokens.errors.reauthentication_required';
    }
    return (error?.details ? Object.values(error.details)[0]?.[0] : null) ?? error?.message ?? 'access_tokens.errors.generic';
  }
}
