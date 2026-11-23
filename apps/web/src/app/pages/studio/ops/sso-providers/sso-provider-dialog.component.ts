import { Clipboard } from '@angular/cdk/clipboard';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { AbstractControl, FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import {
  OIDC_EMAIL_CLAIMS,
  SAML_NAME_ID_FORMATS,
  SsoProvider,
  SsoProviderInput,
  SsoProviderType,
  SsoProvidersService,
  parseCertificates,
  parseDomains
} from './sso-providers.service';

export interface SsoProviderDialogData {
  /** The provider to edit; absent to create one. */
  provider?: SsoProvider;
  /** `urls`: only what the identity provider must be given, no form. */
  view: 'form' | 'urls';
}

/** One address the administrator copies to the identity provider. */
interface ServiceProviderUrl {
  key: string;
  value: string;
}

type SamlSource = 'metadata' | 'manual';

/**
 * Create / edit an identity provider of the single sign-on. The fields
 * follow the protocol (OpenID Connect or SAML; it cannot change once the
 * provider exists). The client secret is only ever written: an existing
 * provider keeps its secret when the field is left empty, unless the
 * issuer changes (the API then asks for it again).
 *
 * Once a provider is created, the dialog shows the addresses the identity
 * provider must be configured with (`service_provider`), each with a copy
 * button; the list opens the same step for an existing provider.
 */
@Component({
  selector: 'vex-sso-provider-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatDialogModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  templateUrl: './sso-provider-dialog.component.html'
})
export class SsoProviderDialogComponent {
  private readonly providers = inject(SsoProvidersService);
  private readonly dialogRef = inject<MatDialogRef<SsoProviderDialogComponent, SsoProvider>>(MatDialogRef);
  private readonly clipboard = inject(Clipboard);
  private readonly fb = inject(FormBuilder);
  protected readonly data = inject<SsoProviderDialogData>(MAT_DIALOG_DATA);

  protected readonly emailClaims = OIDC_EMAIL_CLAIMS;
  protected readonly nameIdFormats = SAML_NAME_ID_FORMATS;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);
  /** The provider whose addresses are shown: just created, or opened from the list. */
  readonly revealed = signal<SsoProvider | null>(this.data.view === 'urls' ? (this.data.provider ?? null) : null);
  /** Key of the address copied last. */
  readonly copied = signal<string | null>(null);

  private readonly existing = this.data.provider;
  private readonly config = this.existing?.config ?? {};
  /** The stored provider has a client secret: an empty field keeps it. */
  protected readonly hasSecret = this.config.has_client_secret === true;

  readonly form = this.fb.nonNullable.group({
    type: [{ value: (this.existing?.type ?? 'oidc') as SsoProviderType, disabled: !!this.existing }],
    name: [this.existing?.name ?? '', [Validators.required, Validators.maxLength(120)]],
    domains: [this.existing?.domains.join(', ') ?? '', [Validators.required]],
    enabled: [this.existing?.enabled ?? true],
    auto_provision: [this.config.auto_provision ?? false],
    show_on_login: [this.config.show_on_login ?? false],
    default_role: [this.config.default_role ?? '', [Validators.maxLength(64)]],
    // OpenID Connect
    issuer: [this.config.issuer ?? '', [Validators.maxLength(2048)]],
    client_id: [this.config.client_id ?? '', [Validators.maxLength(255)]],
    client_secret: ['', [Validators.maxLength(2048)]],
    scopes: [this.config.scopes ?? 'openid email profile', [Validators.maxLength(255)]],
    require_verified_email: [this.config.require_verified_email ?? true],
    email_claim: [this.config.email_claim ?? 'email'],
    claim_first_name: [this.config.claims?.first_name ?? 'given_name', [Validators.maxLength(100)]],
    claim_last_name: [this.config.claims?.last_name ?? 'family_name', [Validators.maxLength(100)]],
    // SAML
    saml_source: [(this.existing && !this.config.metadata_url ? 'manual' : 'metadata') as SamlSource],
    metadata_url: [this.config.metadata_url ?? '', [Validators.maxLength(2048)]],
    idp_entity_id: [this.config.idp_entity_id ?? '', [Validators.maxLength(1024)]],
    idp_sso_url: [this.config.idp_sso_url ?? '', [Validators.maxLength(2048)]],
    idp_certificates: [(this.config.idp_certificates ?? []).join('\n')],
    email_attribute: [this.config.email_attribute ?? '', [Validators.maxLength(255)]],
    name_id_format: [this.config.name_id_format ?? SAML_NAME_ID_FORMATS[0]]
  });

  private readonly values = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });

  readonly type = computed<SsoProviderType>(() => {
    this.values();
    return this.form.controls.type.value;
  });
  readonly samlSource = computed<SamlSource>(() => {
    this.values();
    return this.form.controls.saml_source.value;
  });
  /** The secret must be typed: a new provider, none stored, or another issuer. */
  readonly secretRequired = computed(() => {
    this.values();
    return !this.hasSecret || this.form.controls.issuer.value.trim() !== (this.config.issuer ?? '');
  });

  /** What the identity provider must be given, in the order it is usually asked. */
  readonly urls = computed<ServiceProviderUrl[]>(() => {
    const sp = this.revealed()?.service_provider ?? {};
    const candidates: [string, string | undefined][] = [
      ['redirect_uri', sp.redirect_uri],
      ['entity_id', sp.entity_id],
      ['acs_url', sp.acs_url],
      ['metadata_url', sp.metadata_url]
    ];
    return candidates.flatMap(([key, value]) => (value ? [{ key, value }] : []));
  });

  async save(): Promise<void> {
    const input = this.input();
    if (input === null || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const { data, error } = this.existing
      ? await this.providers.update(this.existing.id, input)
      : await this.providers.create(input);
    this.saving.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(
        error.code === 'reauthentication_required' ? 'studio_sso.errors.reauthentication_required' : error.details ? 'studio_sso.errors.invalid' : error.message
      );
      return;
    }
    if (!data) {
      return;
    }
    // The secret typed leaves the page with the form.
    this.form.controls.client_secret.reset('');
    if (this.existing) {
      this.dialogRef.close(data);
    } else {
      this.revealed.set(data);
    }
  }

  copy(url: ServiceProviderUrl): void {
    this.copied.set(this.clipboard.copy(url.value) ? url.key : null);
  }

  /** Leaves the step of the addresses. */
  done(): void {
    // Opened from the list, nothing was saved: the list has nothing to reload.
    this.dialogRef.close(this.data.view === 'urls' ? undefined : (this.revealed() ?? undefined));
  }

  /** First message of the API for a field (`config.issuer`, `domains.0`…). */
  protected errorOf(key: string): string | null {
    const errors = this.fieldErrors();
    const first = Object.keys(errors).find((name) => name === key || name.startsWith(`${key}.`));
    return first ? (errors[first]?.[0] ?? null) : null;
  }

  /** The body of the request, or null when a field the protocol needs is empty. */
  private input(): SsoProviderInput | null {
    const controls = this.form.controls;
    const value = this.form.getRawValue();
    const domains = parseDomains(value.domains);
    const certificates = parseCertificates(value.idp_certificates);

    const required: AbstractControl[] = [controls.name, controls.domains];
    if (value.type === 'oidc') {
      required.push(controls.issuer, controls.client_id);
      if (this.secretRequired()) {
        required.push(controls.client_secret);
      }
    } else if (value.saml_source === 'metadata') {
      required.push(controls.metadata_url);
    } else {
      required.push(controls.idp_entity_id, controls.idp_sso_url, controls.idp_certificates);
    }

    let complete = true;
    for (const control of required) {
      if (String(control.value ?? '').trim() === '') {
        control.setErrors({ required: true });
        complete = false;
      }
    }
    if (!complete || this.form.invalid || domains.length === 0) {
      return null;
    }

    const config: Record<string, unknown> = { auto_provision: value.auto_provision, show_on_login: value.show_on_login };
    if (value.default_role.trim() !== '') {
      config['default_role'] = value.default_role.trim();
    }
    if (value.type === 'oidc') {
      config['claims'] = {
        first_name: value.claim_first_name.trim() || 'given_name',
        last_name: value.claim_last_name.trim() || 'family_name'
      };
      config['issuer'] = value.issuer.trim();
      config['client_id'] = value.client_id.trim();
      if (value.client_secret !== '') {
        config['client_secret'] = value.client_secret;
      }
      config['scopes'] = value.scopes.trim().replace(/\s+/g, ' ') || 'openid email profile';
      config['require_verified_email'] = value.require_verified_email;
      config['email_claim'] = value.email_claim;
    } else {
      if (value.saml_source === 'metadata') {
        config['metadata_url'] = value.metadata_url.trim();
      } else {
        config['idp_entity_id'] = value.idp_entity_id.trim();
        config['idp_sso_url'] = value.idp_sso_url.trim();
        config['idp_certificates'] = certificates;
      }
      if (value.email_attribute.trim() !== '') {
        config['email_attribute'] = value.email_attribute.trim();
      }
      config['name_id_format'] = value.name_id_format;
    }

    const input: SsoProviderInput = { name: value.name.trim(), domains, enabled: value.enabled, config };
    if (!this.existing) {
      input.type = value.type;
    }
    return input;
  }
}
