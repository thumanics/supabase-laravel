import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { ApiKeysComponent } from './api-keys.component';
import { ApiKeysOverview, ApiKeysService, ProjectApiKey } from './api-keys.service';

const key = (overrides: Partial<ProjectApiKey> = {}): ProjectApiKey => ({
  id: 1,
  name: 'Web app',
  kind: 'publishable',
  prefix: 'sl_pk_AAAAAAAA',
  status: 'active',
  expires_at: null,
  revoked_at: null,
  last_used_at: null,
  created_at: '2026-11-28T10:00:00+00:00',
  ...overrides
});

const meta = { available: true, reason: null, project: { ref: 'a'.repeat(20), name: 'A' }, api_url: 'https://api.test', rest_url: 'https://api.test/rest/v1', jwks_url: 'https://api.test/auth/v1/.well-known/jwks.json', key_required: false };

const overview = (): ApiKeysOverview => ({ keys: [key(), key({ id: 2, name: 'Old', status: 'revoked', kind: 'secret' })], meta });

async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('ApiKeysService', () => {
  it('lists, creates and revokes through /api/studio/api-keys, behind the re-authentication', async () => {
    const reauth = { run: jasmine.createSpy('run').and.callFake((call: () => Promise<unknown>) => call()) };
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }, { provide: ReauthService, useValue: reauth }]
    });
    const service = TestBed.inject(ApiKeysService);
    const http = TestBed.inject(HttpTestingController);

    const listed = service.overview();
    http.expectOne('http://api.test/api/studio/api-keys').flush({ data: overview() });
    expect((await listed).data?.keys.length).toBe(2);
    expect(reauth.run).not.toHaveBeenCalled();

    const created = service.create({ name: 'srv', kind: 'secret', expires_at: null });
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/api-keys' });
    expect(post.request.body).toEqual({ name: 'srv', kind: 'secret', expires_at: null });
    post.flush({ data: { ...key({ id: 3 }), key: 'sl_sk_x' } });
    expect((await created).data?.key).toBe('sl_sk_x');

    const revoked = service.revoke(3);
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/api-keys/3' }).flush({ data: key({ id: 3, status: 'revoked' }) });
    expect((await revoked).data?.status).toBe('revoked');
    expect(reauth.run).toHaveBeenCalledTimes(2);
    http.verify();
  });
});

describe('ApiKeysComponent', () => {
  const setup = (api: Partial<Record<'create' | 'revoke', jasmine.Spy>> = {}, data: ApiKeysOverview = overview()) => {
    TestBed.configureTestingModule({
      imports: [ApiKeysComponent, TranslateModule.forRoot()],
      providers: [
        provideNoopAnimations(),
        provideRouter([]),
        ...providePageToolbarTesting(),
        { provide: ApiKeysService, useValue: { overview: () => Promise.resolve({ data, error: null }), ...api } },
        { provide: MatDialog, useValue: { open: () => ({ afterClosed: () => of(true) }) } }
      ]
    });
    const fixture = TestBed.createComponent(ApiKeysComponent);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('shows the URLs and the keys; a revoked key cannot be revoked again', async () => {
    const fixture = setup();
    await settle(fixture);

    expect(el(fixture, 'keys-api-url')?.textContent).toContain('https://api.test');
    expect(el(fixture, 'keys-jwks-url')?.textContent).toContain('/auth/v1/.well-known/jwks.json');
    expect(el(fixture, 'keys-active-count')?.textContent).toContain('1 / 2');
    expect(el(fixture, 'keys-key-1')?.textContent).toContain('sl_pk_AAAAAAAA');
    expect(el(fixture, 'keys-revoke-1')).not.toBeNull();
    expect(el(fixture, 'keys-revoke-2')).toBeNull();
    expect(el(fixture, 'keys-unavailable')).toBeNull();
  });

  it('explains why there is nothing to manage without a project', async () => {
    const fixture = setup({}, { keys: [], meta: { ...meta, available: false, reason: 'single_mode', project: null } });
    await settle(fixture);

    expect(el(fixture, 'keys-unavailable')).not.toBeNull();
    expect(el(fixture, 'keys-create')).toBeNull();
    expect(el(fixture, 'keys-jwks-url')?.textContent).toContain('jwks.json');
  });

  it('creates a key, shows it once and forgets it when the screen is left', async () => {
    const create = jasmine.createSpy('create').and.resolveTo({ data: { ...key({ id: 3, name: 'srv', kind: 'secret' }), key: 'sl_sk_shown-once' }, error: null });
    const fixture = setup({ create });
    await settle(fixture);
    const component = fixture.componentInstance;

    await component.create();
    expect(create).not.toHaveBeenCalled();
    expect(component.formError()).toBe('studio_api_keys.errors.invalid');

    component.form.setValue({ name: ' srv ', kind: 'secret', expires_at: '' });
    await component.create();
    await settle(fixture);

    expect(create).toHaveBeenCalledOnceWith({ name: 'srv', kind: 'secret', expires_at: null });
    expect(el(fixture, 'keys-secret-value')?.textContent).toContain('sl_sk_shown-once');
    expect(el(fixture, 'keys-key-3')?.textContent).not.toContain('shown-once');
    expect(component.keys().some((item) => 'key' in item)).toBeFalse();

    fixture.destroy();
    expect(component.created()).toBeNull();
  });

  it('revokes after a confirmation and says why a creation was refused', async () => {
    const revoke = jasmine.createSpy('revoke').and.resolveTo({ data: key({ status: 'revoked' }), error: null });
    const create = jasmine.createSpy('create').and.resolveTo({ data: null, error: new OpsError('refused', 422, 'validation_failed', { name: ['The name is invalid.'] }) });
    const fixture = setup({ revoke, create });
    await settle(fixture);
    const component = fixture.componentInstance;

    await component.revoke(component.keys()[0]);
    await settle(fixture);
    expect(revoke).toHaveBeenCalledOnceWith(1);
    expect(el(fixture, 'keys-revoke-1')).toBeNull();
    expect(el(fixture, 'keys-active-count')?.textContent).toContain('0 / 2');

    component.form.patchValue({ name: 'x' });
    await component.create();
    expect(component.formError()).toBe('The name is invalid.');
  });
});
