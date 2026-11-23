import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { SsoProvider, SsoProvidersService } from '../ops/sso-providers/sso-providers.service';
import { IdentityProvidersComponent } from './identity-providers.component';
import { IdentityProvidersService } from './identity-providers.service';

const provider = (overrides: Partial<SsoProvider> = {}): SsoProvider => ({
  id: 'p1',
  type: 'oidc',
  name: 'Okta',
  domains: ['corp.example'],
  enabled: true,
  config: { show_on_login: true },
  service_provider: {},
  created_at: null,
  updated_at: null,
  ...overrides
});

/** Lets the promises of the components settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 4; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('IdentityProvidersComponent', () => {
  const setup = (tab: string | null) => {
    const query = convertToParamMap(tab ? { tab } : {});
    TestBed.configureTestingModule({
      imports: [IdentityProvidersComponent, TranslateModule.forRoot()],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        ...providePageToolbarTesting(),
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: query }, queryParamMap: of(query) } },
        {
          provide: SsoProvidersService,
          useValue: {
            list: () =>
              Promise.resolve({
                data: [provider(), provider({ id: 'p2', name: 'Entra', config: { show_on_login: false } }), provider({ id: 'p3', name: 'Off', enabled: false })],
                error: null
              })
          }
        },
        {
          provide: IdentityProvidersService,
          useValue: {
            overview: () =>
              Promise.resolve({
                data: {
                  issuers: [
                    {
                      id: 'i1',
                      name: 'Firebase',
                      issuer: 'https://securetoken.google.com/p',
                      jwks_url: 'https://keys.example.com/jwks',
                      audiences: ['p'],
                      claims: { sub: 'sub', email: 'email', role: null },
                      allowed_roles: [],
                      tables: ['notes'],
                      storage: false,
                      enabled: true,
                      created_at: null,
                      updated_at: null
                    }
                  ],
                  meta: { enabled: true, surfaces: ['rest', 'storage'], algorithms: ['RS256', 'ES256'], forbidden_roles: ['admin'], tables: ['notes'] }
                },
                error: null
              })
          }
        }
      ]
    });
    const fixture = TestBed.createComponent(IdentityProvidersComponent);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('opens on the OIDC sign-in tab and counts what is enabled in both lists', async () => {
    const fixture = setup(null);
    await settle(fixture);

    expect(el(fixture, 'identity-tab-oidc')?.hidden).toBeFalse();
    expect(el(fixture, 'identity-tab-tokens')?.hidden).toBeTrue();
    expect(el(fixture, 'identity-new-provider')).not.toBeNull();
    expect(el(fixture, 'identity-providers-count')?.textContent).toContain('2');
    expect(el(fixture, 'identity-buttons-count')?.textContent).toContain('1');
    expect(el(fixture, 'identity-issuers-count')?.textContent).toContain('1');
    // The embedded list has no page header of its own.
    expect(el(fixture, 'sso-new')).toBeNull();
  });

  it('shows the third-party tokens tab from the URL, with its own action', async () => {
    const fixture = setup('tokens');
    await settle(fixture);

    expect(el(fixture, 'identity-tab-oidc')?.hidden).toBeTrue();
    expect(el(fixture, 'identity-tab-tokens')?.hidden).toBeFalse();
    expect(el(fixture, 'identity-new-provider')).toBeNull();

    el(fixture, 'identity-new-issuer')?.click();
    fixture.detectChanges();
    expect(el(fixture, 'issuer-form')).not.toBeNull();
  });
});
