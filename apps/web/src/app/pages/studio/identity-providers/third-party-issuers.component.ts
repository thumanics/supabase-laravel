import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import { IdentityProvidersService, ThirdPartyIssuer, ThirdPartyIssuersMeta, issuerInput, splitValues } from './identity-providers.service';

/**
 * Studio › Fournisseurs d'identité › Jetons tiers: the token issuers
 * (Firebase, Auth0, Clerk, Cognito, or any issuer of RS256 / ES256 tokens)
 * whose tokens the Data API and the storage accept, under the row policies.
 * An issuer is declared with its exact `iss`, the address of its keys
 * (JWKS), the audiences its tokens must name and the claims to read, then
 * opened to tables of the Data API and to the storage: to none by default.
 */
@Component({
  selector: 'vex-studio-third-party-issuers',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSlideToggleModule, TranslateModule],
  template: `
    @if (error(); as key) {
      <p role="alert" class="sp-alert" data-testid="issuers-error">{{ key | translate }}</p>
    }

    <p class="sp-note" data-testid="issuers-lead">{{ 'studio_identity.tokens.lead' | translate }}</p>

    @if (meta(); as info) {
      @if (!info.enabled) {
        <p class="sp-alert" data-testid="issuers-disabled">{{ 'studio_identity.tokens.disabled' | translate }}</p>
      }
    }

    @if (editing() !== null) {
      <form class="sp-card" [formGroup]="form" (ngSubmit)="submit()" data-testid="issuer-form">
        <div class="sp-card__head">
          <h3 class="m-0 text-base font-medium">{{ (editing() === 'new' ? 'studio_identity.tokens.create_title' : 'studio_identity.tokens.edit_title') | translate }}</h3>
        </div>
        <div class="sp-card__body">
          <div class="sp-fields">
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.name' | translate }}</mat-label>
              <input matInput formControlName="name" maxlength="120" autocomplete="off" data-testid="issuer-name" />
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.issuer' | translate }}</mat-label>
              <input matInput formControlName="issuer" maxlength="2048" autocomplete="off" spellcheck="false" placeholder="https://securetoken.google.com/project-id" data-testid="issuer-iss" />
              <mat-hint>{{ errorOf('issuer') ?? ('studio_identity.tokens.hints.issuer' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.jwks_url' | translate }}</mat-label>
              <input matInput type="url" formControlName="jwks_url" maxlength="2048" autocomplete="off" spellcheck="false" placeholder="https://…/.well-known/jwks.json" data-testid="issuer-jwks" />
              <mat-hint>{{ errorOf('jwks_url') ?? ('studio_identity.tokens.hints.jwks_url' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.audiences' | translate }}</mat-label>
              <input matInput formControlName="audiences" autocomplete="off" spellcheck="false" data-testid="issuer-audiences" />
              <mat-hint>{{ errorOf('audiences') ?? ('studio_identity.tokens.hints.audiences' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.claim_sub' | translate }}</mat-label>
              <input matInput formControlName="claim_sub" maxlength="100" autocomplete="off" spellcheck="false" />
              <mat-hint>{{ errorOf('claims.sub') ?? ('studio_identity.tokens.hints.claim_sub' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.claim_email' | translate }}</mat-label>
              <input matInput formControlName="claim_email" maxlength="100" autocomplete="off" spellcheck="false" />
              <mat-hint>{{ errorOf('claims.email') }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.claim_role' | translate }}</mat-label>
              <input matInput formControlName="claim_role" maxlength="100" autocomplete="off" spellcheck="false" />
              <mat-hint>{{ errorOf('claims.role') ?? ('studio_identity.tokens.hints.claim_role' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field>
              <mat-label>{{ 'studio_identity.tokens.fields.allowed_roles' | translate }}</mat-label>
              <input matInput formControlName="allowed_roles" autocomplete="off" spellcheck="false" data-testid="issuer-roles" />
              <mat-hint>{{ errorOf('allowed_roles') ?? ('studio_identity.tokens.hints.allowed_roles' | translate) }}</mat-hint>
            </mat-form-field>
            <mat-form-field class="sp-field--full">
              <mat-label>{{ 'studio_identity.tokens.fields.tables' | translate }}</mat-label>
              <input matInput formControlName="tables" autocomplete="off" spellcheck="false" data-testid="issuer-tables" />
              <mat-hint>{{ errorOf('tables') ?? ('studio_identity.tokens.hints.tables' | translate: { tables: (meta()?.tables ?? []).join(', ') }) }}</mat-hint>
            </mat-form-field>
          </div>

          <div class="sp-row mt-3">
            <div class="sp-row__text">
              <div>{{ 'studio_identity.tokens.fields.storage' | translate }}</div>
              <div class="sp-row__help">{{ 'studio_identity.tokens.hints.storage' | translate }}</div>
            </div>
            <mat-slide-toggle formControlName="storage" data-testid="issuer-storage" [attr.aria-label]="'studio_identity.tokens.fields.storage' | translate" />
          </div>

          <div class="sp-row mt-3">
            <div class="sp-row__text">
              <div>{{ 'studio_identity.tokens.fields.enabled' | translate }}</div>
              <div class="sp-row__help">{{ 'studio_identity.tokens.hints.enabled' | translate }}</div>
            </div>
            <mat-slide-toggle formControlName="enabled" [attr.aria-label]="'studio_identity.tokens.fields.enabled' | translate" />
          </div>

          @if (formError(); as key) {
            <p class="text-red-600 text-sm" role="alert" data-testid="issuer-form-error">{{ key | translate }}</p>
          }
          <div class="flex gap-2 mt-3">
            <button mat-flat-button color="primary" type="submit" data-testid="issuer-submit" [disabled]="busy() !== null">{{ 'studio_ops.common.save' | translate }}</button>
            <button mat-button type="button" (click)="close()">{{ 'studio_ops.common.cancel' | translate }}</button>
          </div>
        </div>
      </form>
    }

    @if (issuers().length === 0 && !loading()) {
      <p class="sp-muted" data-testid="issuers-empty">{{ 'studio_identity.tokens.empty' | translate }}</p>
    } @else {
      <div class="sp-scroll">
        <table class="sp-table" [attr.aria-label]="'studio_identity.tabs.tokens' | translate">
          <thead>
            <tr>
              <th>{{ 'studio_identity.tokens.fields.name' | translate }}</th>
              <th>{{ 'studio_identity.tokens.fields.audiences' | translate }}</th>
              <th>{{ 'studio_identity.tokens.fields.reach' | translate }}</th>
              <th>{{ 'studio_identity.tokens.fields.enabled' | translate }}</th>
              <th><span class="sr-only">{{ 'studio_ops.common.actions' | translate }}</span></th>
            </tr>
          </thead>
          <tbody>
            @for (issuer of issuers(); track issuer.id) {
              <tr [attr.data-testid]="'issuer-row-' + issuer.id">
                <td>
                  <div class="font-medium">{{ issuer.name }}</div>
                  <div class="sp-muted sp-small sp-mono break-all">{{ issuer.issuer }}</div>
                  <div class="sp-muted sp-small break-all">{{ issuer.jwks_url }}</div>
                </td>
                <td class="sp-small break-all">{{ issuer.audiences.join(', ') }}</td>
                <td class="sp-small" [attr.data-testid]="'issuer-reach-' + issuer.id">
                  @if (issuer.tables.length === 0 && !issuer.storage) {
                    <span class="sp-pill sp-pill--warn">{{ 'studio_identity.tokens.reach_nothing' | translate }}</span>
                  } @else {
                    <span class="break-all">{{ issuer.tables.join(', ') }}</span>
                    @if (issuer.storage) {
                      <span class="sp-pill sp-pill--info ml-1">{{ 'studio_identity.tokens.reach_storage' | translate }}</span>
                    }
                  }
                </td>
                <td>
                  <mat-slide-toggle
                    [checked]="issuer.enabled"
                    [disabled]="busy() !== null"
                    [attr.data-testid]="'issuer-toggle-' + issuer.id"
                    [attr.aria-label]="'studio_identity.tokens.toggle_named' | translate: { name: issuer.name }"
                    (change)="toggle(issuer, $event.checked)" />
                </td>
                <td class="whitespace-nowrap text-right">
                  <button mat-button type="button" [attr.data-testid]="'issuer-edit-' + issuer.id" [disabled]="busy() !== null" (click)="open(issuer)">
                    {{ 'studio_ops.common.edit' | translate }}
                  </button>
                  <button mat-button color="warn" type="button" [attr.data-testid]="'issuer-delete-' + issuer.id" [disabled]="busy() !== null" (click)="remove(issuer)">
                    {{ 'studio_ops.common.delete' | translate }}
                  </button>
                </td>
              </tr>
            }
          </tbody>
        </table>
      </div>
    }

    @if (meta(); as info) {
      <p class="sp-muted sp-small" data-testid="issuers-rules">
        {{ 'studio_identity.tokens.rules' | translate: { algorithms: info.algorithms.join(', '), roles: info.forbidden_roles.join(', ') } }}
      </p>
    }
  `
})
export class ThirdPartyIssuersComponent implements OnInit {
  private readonly api = inject(IdentityProvidersService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly issuers = signal<ThirdPartyIssuer[]>([]);
  readonly meta = signal<ThirdPartyIssuersMeta | null>(null);
  readonly loading = signal(false);
  /** Id of the issuer a write is running for (`new` for a creation). */
  readonly busy = signal<string | null>(null);
  readonly error = signal<string | null>(null);
  readonly formError = signal<string | null>(null);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  /** The issuer the form edits: its id, `new`, or null when the form is closed. */
  readonly editing = signal<string | null>(null);

  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.minLength(2), Validators.maxLength(120)] }),
    issuer: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(2048)] }),
    jwks_url: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(2048)] }),
    audiences: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
    claim_sub: new FormControl('sub', { nonNullable: true, validators: [Validators.maxLength(100)] }),
    claim_email: new FormControl('email', { nonNullable: true, validators: [Validators.maxLength(100)] }),
    claim_role: new FormControl('', { nonNullable: true, validators: [Validators.maxLength(100)] }),
    allowed_roles: new FormControl('', { nonNullable: true }),
    tables: new FormControl('', { nonNullable: true }),
    storage: new FormControl(false, { nonNullable: true }),
    enabled: new FormControl(true, { nonNullable: true })
  });

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error ? 'studio_identity.tokens.errors.load' : null);
    if (data) {
      this.issuers.set(data.issuers);
      this.meta.set(data.meta);
    }
  }

  /** Opens the form: empty to declare an issuer, filled to change one. */
  open(issuer?: ThirdPartyIssuer): void {
    this.formError.set(null);
    this.fieldErrors.set({});
    this.form.reset({
      name: issuer?.name ?? '',
      issuer: issuer?.issuer ?? '',
      jwks_url: issuer?.jwks_url ?? '',
      audiences: issuer?.audiences.join(', ') ?? '',
      claim_sub: issuer?.claims.sub ?? 'sub',
      claim_email: issuer?.claims.email ?? 'email',
      claim_role: issuer?.claims.role ?? '',
      allowed_roles: issuer?.allowed_roles.join(', ') ?? '',
      tables: issuer?.tables.join(', ') ?? '',
      storage: issuer?.storage ?? false,
      enabled: issuer?.enabled ?? true
    });
    this.editing.set(issuer?.id ?? 'new');
  }

  close(): void {
    this.editing.set(null);
  }

  async submit(): Promise<void> {
    const target = this.editing();
    const value = this.form.getRawValue();
    const audiences = splitValues(value.audiences);
    if (target === null || this.busy() !== null) {
      return;
    }
    if (this.form.invalid || audiences.length === 0) {
      this.form.markAllAsTouched();
      this.formError.set('studio_identity.tokens.errors.invalid');
      return;
    }

    const input = {
      name: value.name.trim(),
      issuer: value.issuer.trim(),
      jwks_url: value.jwks_url.trim(),
      audiences,
      claims: { sub: value.claim_sub.trim() || 'sub', email: value.claim_email.trim() || null, role: value.claim_role.trim() || null },
      allowed_roles: splitValues(value.allowed_roles),
      tables: splitValues(value.tables),
      storage: value.storage,
      enabled: value.enabled
    };

    this.busy.set(target);
    this.formError.set(null);
    this.fieldErrors.set({});
    const { error } = target === 'new' ? await this.api.create(input) : await this.api.update(target, input);
    this.busy.set(null);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(this.messageKey(error));
      return;
    }
    this.close();
    this.snackbar.open(this.translate.instant('studio_identity.tokens.saved'), undefined, { duration: 4000 });
    await this.load();
  }

  async toggle(issuer: ThirdPartyIssuer, enabled: boolean): Promise<void> {
    this.busy.set(issuer.id);
    const { data, error } = await this.api.update(issuer.id, issuerInput(issuer, enabled));
    this.busy.set(null);
    if (error) {
      this.error.set(this.messageKey(error));
    }
    // On failure the row is written back as it was, so the switch snaps back.
    const next = data ?? { ...issuer };
    this.issuers.update((rows) => rows.map((row) => (row.id === next.id ? next : row)));
  }

  async remove(issuer: ThirdPartyIssuer): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_identity.tokens.confirm_delete', { name: issuer.name }) }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(issuer.id);
    const { error } = await this.api.remove(issuer.id);
    this.busy.set(null);
    if (error) {
      this.error.set(this.messageKey(error));
      return;
    }
    this.snackbar.open(this.translate.instant('studio_identity.tokens.deleted'), undefined, { duration: 4000 });
    await this.load();
  }

  /** First message of the API for a field (`audiences.0`, `claims.sub`…). */
  protected errorOf(key: string): string | null {
    const errors = this.fieldErrors();
    const first = Object.keys(errors).find((name) => name === key || name.startsWith(`${key}.`));
    return first ? (errors[first]?.[0] ?? null) : null;
  }

  private messageKey(error: OpsError): string {
    if (error.code === 'reauthentication_required') {
      return 'studio_identity.tokens.errors.reauthentication_required';
    }
    return error.status === 422 ? 'studio_identity.tokens.errors.invalid' : 'studio_identity.tokens.errors.generic';
  }
}
