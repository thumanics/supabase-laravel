import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL } from '../../studio/ops/ops-http';
import { AccessToken, AccessTokensService, splitList } from './access-tokens.service';
import { AccessTokensSettingsComponent } from './access-tokens-settings.component';

const token = (overrides: Partial<AccessToken> = {}): AccessToken => ({
  id: '11111111-1111-4111-8111-111111111111',
  name: 'Backup script',
  prefix: 'sl_pat_abcde',
  scopes: ['rest:read'],
  tables: ['categories'],
  buckets: null,
  ip_allowlist: null,
  status: 'active',
  expires_at: '2027-01-01T00:00:00Z',
  last_used_at: null,
  last_used_ip: null,
  revoked_at: null,
  created_at: null,
  ...overrides
});

describe('splitList', () => {
  it('splits, trims and removes duplicates', () => {
    expect(splitList('a, b;c  a\nd')).toEqual(['a', 'b', 'c', 'd']);
    expect(splitList('  ')).toEqual([]);
  });
});

describe('AccessTokensService', () => {
  it('uses the own and the administrator endpoints and returns the token on creation', async () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(AccessTokensService);

    const own = service.list();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/access-tokens' }).flush({ data: [token()] });
    expect((await own).data?.length).toBe(1);

    const created = service.create({ name: 'x1', expires_at: '2027-01-01T00:00:00Z', scopes: ['rest:read'] });
    http.expectOne({ method: 'POST', url: 'http://api.test/api/access-tokens' }).flush({ data: { ...token(), token: 'sl_pat_secret' } });
    expect((await created).data?.token).toBe('sl_pat_secret');

    const theirs = service.revokeForUser('jane', token().id);
    http.expectOne({ method: 'DELETE', url: `http://api.test/api/users/jane/access-tokens/${token().id}` }).flush({ data: token({ status: 'revoked' }) });
    expect((await theirs).data?.status).toBe('revoked');
    http.verify();
  });
});

describe('AccessTokensSettingsComponent', () => {
  const setup = (slug: string | null) => {
    TestBed.configureTestingModule({
      imports: [AccessTokensSettingsComponent, TranslateModule.forRoot()],
      providers: [
        provideNoopAnimations(),
        {
          provide: AccessTokensService,
          useValue: {
            list: () => Promise.resolve({ data: [token(), token({ id: '22222222-2222-4222-8222-222222222222', status: 'revoked' })], error: null }),
            listForUser: () => Promise.resolve({ data: [token()], error: null })
          }
        }
      ]
    });
    const fixture = TestBed.createComponent(AccessTokensSettingsComponent);
    fixture.componentRef.setInput('slug', slug);
    fixture.detectChanges();
    return fixture;
  };

  it('lists the tokens (only an active one can be revoked) and offers creation to the owner', async () => {
    const fixture = setup(null);
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    expect(root.querySelectorAll('[data-testid="pat"]').length).toBe(2);
    expect(root.querySelectorAll('[data-testid^="pat-revoke-"]').length).toBe(1);
    expect(root.querySelector('[data-testid="pat-create"]')).not.toBeNull();
  });

  it('shows no creation to an administrator looking at another account', async () => {
    const fixture = setup('jane');
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="pat-create"]')).toBeNull();
    expect((fixture.nativeElement as HTMLElement).querySelectorAll('[data-testid="pat"]').length).toBe(1);
  });
});
