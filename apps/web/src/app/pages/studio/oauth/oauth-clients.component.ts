import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { splitList } from '../../settings/access-tokens/access-tokens.service';
import { OpsError } from '../ops/ops-http';
import { OAuthClient, OAuthClientsService } from './oauth-clients.service';

/**
 * Studio › Applications OAuth: the clients allowed to ask for access on behalf
 * of users (dynamically registered ones included), creation of a client (the
 * secret of a confidential client is shown once, then forgotten) and
 * revocation (the client and every token it was given).
 */
@Component({
  selector: 'vex-studio-oauth-clients',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, ReactiveFormsModule, MatButtonModule, MatCheckboxModule, MatFormFieldModule, MatInputModule, PageToolbarComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_oauth.title' | translate">
        <button mat-flat-button color="primary" type="button" data-testid="oauth-create" (click)="creating.set(!creating())">
          {{ 'studio_oauth.create' | translate }}
        </button>
      </vex-page-toolbar>

      @if (error(); as key) {
        <p role="alert" class="sp-alert" data-testid="oauth-error">{{ key | translate }}</p>
      }

      <div class="sp-tabpanel">
        <p class="sp-note">{{ 'studio_oauth.lead' | translate }}</p>

        @if (secret(); as shown) {
          <section class="sp-section" data-testid="oauth-secret">
            <p class="m-0">{{ 'studio_oauth.secret_intro' | translate: { name: shown.name } }}</p>
            <pre class="sp-mono m-0 p-3 border rounded break-all whitespace-pre-wrap" data-testid="oauth-secret-value">{{ shown.value }}</pre>
            <button mat-button type="button" (click)="secret.set(null)">{{ 'studio_oauth.secret_done' | translate }}</button>
          </section>
        }

        @if (creating()) {
          <form class="sp-section" [formGroup]="form" (ngSubmit)="submit()" data-testid="oauth-form">
            <mat-form-field appearance="outline" class="w-full">
              <mat-label>{{ 'studio_oauth.fields.name' | translate }}</mat-label>
              <input matInput formControlName="name" maxlength="120" autocomplete="off" data-testid="oauth-name" />
            </mat-form-field>
            <mat-form-field appearance="outline" class="w-full">
              <mat-label>{{ 'studio_oauth.fields.redirects' | translate }}</mat-label>
              <textarea matInput formControlName="redirects" rows="3" data-testid="oauth-redirects"></textarea>
              <mat-hint>{{ 'studio_oauth.fields.redirects_hint' | translate }}</mat-hint>
            </mat-form-field>
            <fieldset class="border rounded p-3 mb-3">
              <legend class="px-1">{{ 'studio_oauth.fields.scopes' | translate }}</legend>
              <div class="grid grid-cols-1 sm:grid-cols-2">
                @for (scope of scopes(); track scope) {
                  <mat-checkbox [checked]="selected().includes(scope)" [attr.data-testid]="'oauth-scope-' + scope" (change)="toggle(scope, $event.checked)">
                    <span class="sp-mono">{{ scope }}</span>
                  </mat-checkbox>
                }
              </div>
            </fieldset>
            <mat-checkbox formControlName="confidential" data-testid="oauth-confidential">{{ 'studio_oauth.fields.confidential' | translate }}</mat-checkbox>
            @if (formError(); as key) {
              <p class="text-red-600 text-sm" role="alert" data-testid="oauth-form-error">{{ key | translate }}</p>
            }
            <div class="flex gap-2 mt-3">
              <button mat-flat-button color="primary" type="submit" data-testid="oauth-submit" [disabled]="busy()">{{ 'studio_oauth.submit' | translate }}</button>
              <button mat-button type="button" (click)="creating.set(false)">{{ 'studio_oauth.cancel' | translate }}</button>
            </div>
          </form>
        }

        @if (clients().length === 0 && !loading()) {
          <p class="sp-muted" data-testid="oauth-empty">{{ 'studio_oauth.empty' | translate }}</p>
        } @else {
          <div class="sp-scroll">
            <table class="sp-table" [attr.aria-label]="'studio_oauth.title' | translate">
              <thead>
                <tr>
                  <th>{{ 'studio_oauth.columns.name' | translate }}</th>
                  <th>{{ 'studio_oauth.columns.type' | translate }}</th>
                  <th>{{ 'studio_oauth.columns.scopes' | translate }}</th>
                  <th>{{ 'studio_oauth.columns.tokens' | translate }}</th>
                  <th>{{ 'studio_oauth.columns.created' | translate }}</th>
                  <th><span class="sr-only">{{ 'studio_oauth.columns.actions' | translate }}</span></th>
                </tr>
              </thead>
              <tbody>
                @for (client of clients(); track client.id) {
                  <tr [attr.data-testid]="'oauth-row-' + client.id">
                    <td>
                      <div class="font-medium">{{ client.name }}</div>
                      <div class="sp-muted sp-small sp-mono">{{ client.id }}</div>
                      <div class="sp-muted sp-small">{{ client.redirect_uris.join(', ') }}</div>
                    </td>
                    <td>
                      <span class="sp-pill">{{ 'studio_oauth.type_' + client.type | translate }}</span>
                      @if (client.dynamic) {
                        <span class="sp-pill sp-pill--warn ml-1">{{ 'studio_oauth.dynamic' | translate }}</span>
                      }
                    </td>
                    <td class="sp-small">{{ client.allowed_scopes.join(', ') }}</td>
                    <td>{{ client.active_tokens }}</td>
                    <td>{{ client.created_at | date: 'mediumDate' }}</td>
                    <td class="whitespace-nowrap">
                      @if (client.revoked) {
                        <span class="sp-pill" [attr.data-testid]="'oauth-revoked-' + client.id">{{ 'studio_oauth.revoked' | translate }}</span>
                      } @else {
                        <button mat-button color="warn" type="button" [attr.data-testid]="'oauth-revoke-' + client.id" [disabled]="busy()" (click)="revoke(client)">
                          {{ 'studio_oauth.revoke' | translate }}
                        </button>
                      }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        }
      </div>
    </div>
  `
})
export class OAuthClientsComponent implements OnInit, OnDestroy {
  private readonly api = inject(OAuthClientsService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly clients = signal<OAuthClient[]>([]);
  readonly scopes = signal<string[]>([]);
  readonly selected = signal<string[]>(['mcp']);
  readonly creating = signal(false);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly formError = signal<string | null>(null);
  readonly secret = signal<{ name: string; value: string } | null>(null);

  readonly hasSelection = computed(() => this.selected().length > 0);

  readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.minLength(2), Validators.maxLength(120)] }),
    redirects: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
    confidential: new FormControl(true, { nonNullable: true })
  });

  ngOnInit(): void {
    void this.load();
  }

  /** The secret is never kept once the screen is left. */
  ngOnDestroy(): void {
    this.secret.set(null);
  }

  toggle(scope: string, checked: boolean): void {
    this.selected.update((list) => (checked ? [...new Set([...list, scope])] : list.filter((item) => item !== scope)));
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error ? 'studio_oauth.errors.load' : null);
    if (data) {
      this.clients.set(data.clients);
      this.scopes.set(data.scopes);
    }
  }

  async submit(): Promise<void> {
    if (this.form.invalid || !this.hasSelection() || this.busy()) {
      this.form.markAllAsTouched();
      this.formError.set('studio_oauth.errors.invalid');
      return;
    }
    const value = this.form.getRawValue();
    this.busy.set(true);
    this.formError.set(null);
    const { data, error } = await this.api.create({
      name: value.name.trim(),
      type: value.confidential ? 'confidential' : 'public',
      redirect_uris: splitList(value.redirects),
      allowed_scopes: this.selected()
    });
    this.busy.set(false);
    if (error || !data) {
      this.formError.set(this.messageKey(error));
      return;
    }
    if (data.client_secret) {
      this.secret.set({ name: data.name, value: data.client_secret });
    }
    this.creating.set(false);
    this.form.reset({ name: '', redirects: '', confidential: true });
    this.selected.set(['mcp']);
    await this.load();
  }

  async revoke(client: OAuthClient): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_oauth.confirm_revoke', { name: client.name }) }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    this.busy.set(true);
    const { error } = await this.api.revoke(client.id);
    this.busy.set(false);
    if (error) {
      this.error.set('studio_oauth.errors.generic');
      return;
    }
    this.snackbar.open(this.translate.instant('studio_oauth.revoked_done'), undefined, { duration: 4000 });
    await this.load();
  }

  private messageKey(error: OpsError | null): string {
    if (error?.code === 'reauthentication_required') {
      return 'studio_oauth.errors.reauthentication_required';
    }
    return error?.status === 422 ? 'studio_oauth.errors.invalid' : 'studio_oauth.errors.generic';
  }
}
