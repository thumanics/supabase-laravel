import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { IdentityProvidersService, ThirdPartyIssuer, ThirdPartyIssuersOverview, splitValues } from './identity-providers.service';
import { ThirdPartyIssuersComponent } from './third-party-issuers.component';

const issuer = (overrides: Partial<ThirdPartyIssuer> = {}): ThirdPartyIssuer => ({
  id: '11111111-1111-4111-8111-111111111111',
  name: 'Firebase',
  issuer: 'https://securetoken.google.com/project-1',
  jwks_url: 'https://keys.example.com/jwks.json',
  audiences: ['project-1'],
  claims: { sub: 'sub', email: 'email', role: null },
  allowed_roles: [],
  tables: [],
  storage: false,
  enabled: true,
  created_at: null,
  updated_at: null,
  ...overrides
});

const overview = (): ThirdPartyIssuersOverview => ({
  issuers: [issuer()],
  meta: { enabled: true, surfaces: ['rest', 'storage'], algorithms: ['RS256', 'ES256'], forbidden_roles: ['admin'], tables: ['notes', 'orders'] }
});

/** Lets the promises of the component settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('ThirdPartyIssuersComponent', () => {
  const setup = (api: Partial<Record<'create' | 'update' | 'remove', jasmine.Spy>> = {}) => {
    TestBed.configureTestingModule({
      imports: [ThirdPartyIssuersComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), { provide: IdentityProvidersService, useValue: { overview: () => Promise.resolve({ data: overview(), error: null }), ...api } }]
    });
    const fixture = TestBed.createComponent(ThirdPartyIssuersComponent);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('lists the trusted issuers and says what a token can never be', async () => {
    const fixture = setup();
    await settle(fixture);

    expect(el(fixture, 'issuer-row-11111111-1111-4111-8111-111111111111')?.textContent).toContain('https://securetoken.google.com/project-1');
    // Opened to nothing until an administrator says so.
    expect(el(fixture, 'issuer-reach-11111111-1111-4111-8111-111111111111')?.textContent).toContain('studio_identity.tokens.reach_nothing');
    expect(el(fixture, 'issuers-rules')).not.toBeNull();
    expect(el(fixture, 'issuers-disabled')).toBeNull();
    expect(el(fixture, 'issuer-form')).toBeNull();
  });

  it('declares an issuer with its audiences, claims and allowed roles', async () => {
    const create = jasmine.createSpy('create').and.resolveTo({ data: issuer({ id: 'new-id' }), error: null });
    const fixture = setup({ create });
    await settle(fixture);
    const component = fixture.componentInstance;

    component.open();
    fixture.detectChanges();
    expect(el(fixture, 'issuer-form')).not.toBeNull();

    component.form.patchValue({
      name: ' Auth0 ',
      issuer: 'https://tenant.auth0.com/',
      jwks_url: 'https://tenant.auth0.com/.well-known/jwks.json',
      audiences: 'https://api.example.com, mobile',
      claim_role: 'https://example.com/roles',
      allowed_roles: 'editor; viewer',
      tables: 'notes, orders',
      storage: true
    });
    await component.submit();

    expect(create).toHaveBeenCalledOnceWith({
      name: 'Auth0',
      issuer: 'https://tenant.auth0.com/',
      jwks_url: 'https://tenant.auth0.com/.well-known/jwks.json',
      audiences: ['https://api.example.com', 'mobile'],
      claims: { sub: 'sub', email: 'email', role: 'https://example.com/roles' },
      allowed_roles: ['editor', 'viewer'],
      tables: ['notes', 'orders'],
      storage: true,
      enabled: true
    });
    expect(component.editing()).toBeNull();
  });

  it('keeps the form open with the reasons the server gives, and refuses an incomplete one itself', async () => {
    const create = jasmine.createSpy('create').and.resolveTo({ data: null, error: new OpsError('Invalid', 422, 'validation', { 'allowed_roles.0': ['Never an administrator role.'] }) });
    const fixture = setup({ create });
    await settle(fixture);
    const component = fixture.componentInstance;

    component.open();
    await component.submit();
    expect(create).not.toHaveBeenCalled();
    expect(component.formError()).toBe('studio_identity.tokens.errors.invalid');

    component.form.patchValue({ name: 'Auth0', issuer: 'https://t.example.com/', jwks_url: 'https://t.example.com/jwks', audiences: 'api', allowed_roles: 'admin' });
    await component.submit();
    fixture.detectChanges();

    expect(component.editing()).toBe('new');
    expect(el(fixture, 'issuer-form')?.textContent).toContain('Never an administrator role.');
  });

  it('turns an issuer off with its settings unchanged', async () => {
    const update = jasmine.createSpy('update').and.resolveTo({ data: issuer({ enabled: false }), error: null });
    const fixture = setup({ update });
    await settle(fixture);
    const component = fixture.componentInstance;

    await component.toggle(component.issuers()[0], false);

    expect(update).toHaveBeenCalledOnceWith('11111111-1111-4111-8111-111111111111', jasmine.objectContaining({ issuer: 'https://securetoken.google.com/project-1', audiences: ['project-1'], enabled: false }));
    expect(component.issuers()[0].enabled).toBeFalse();
  });

  it('splits what is typed in a list field', () => {
    expect(splitValues(' a, b;\nc ,, a ')).toEqual(['a', 'b', 'c']);
    expect(splitValues('  ')).toEqual([]);
  });
});
