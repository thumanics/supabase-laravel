import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { OPS_API_URL } from '../ops/ops-http';
import { VAULT_NAME, VaultOverview, VaultService } from './vault.service';
import { VaultComponent } from './vault.component';

@Component({ selector: 'vex-page-toolbar', template: '<ng-content />' })
class PageToolbarStub {
  readonly title = input<string>();
  readonly trail = input<string[]>();
}

const overview = (): VaultOverview => ({
  secrets: [
    {
      name: 'platform.captcha_secret',
      description: 'Captcha',
      used_by: ['platform_settings:captcha_secret'],
      version: 2,
      versions: [{ version: 1, created_at: '2026-11-20T10:00:00Z' }],
      created_at: null,
      updated_at: null,
      last_accessed_at: null
    },
    { name: 'free.one', description: null, used_by: [], version: 1, versions: [], created_at: null, updated_at: null, last_accessed_at: null }
  ],
  key: { id: 'abcd', source: 'app_key', stale: 2 },
  reveal_seconds: 30
});

describe('VaultService', () => {
  const setup = (): { http: HttpTestingController; service: VaultService } => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(VaultService) };
  };

  it('talks to the vault endpoints with encoded names', async () => {
    const { http, service } = setup();

    const list = service.overview();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/vault' }).flush({ data: overview() });
    expect((await list).data?.secrets.length).toBe(2);

    const reveal = service.reveal('a:b.c');
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/vault/a%3Ab.c/reveal' }).flush({ data: { name: 'a:b.c', value: 'x', expires_in: 30 } });
    expect((await reveal).data?.value).toBe('x');

    const rollback = service.rollback('free.one', 1);
    const request = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/vault/free.one/rollback' });
    expect(request.request.body).toEqual({ version: 1 });
    request.flush({ data: overview().secrets[1] });
    expect((await rollback).data?.name).toBe('free.one');
    http.verify();
  });

  it('validates names like the API', () => {
    expect(VAULT_NAME.test('stripe.api_key')).toBeTrue();
    expect(VAULT_NAME.test('a')).toBeFalse();
    expect(VAULT_NAME.test('bad name')).toBeFalse();
  });
});

describe('VaultComponent', () => {
  const setup = () => {
    TestBed.configureTestingModule({
      imports: [VaultComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), { provide: VaultService, useValue: { overview: () => Promise.resolve({ data: overview(), error: null }), remove: () => Promise.resolve({ data: { deleted: true }, error: null }) } }]
    });
    TestBed.overrideComponent(VaultComponent, { remove: { imports: [PageToolbarComponent] }, add: { imports: [PageToolbarStub] } });
    const fixture = TestBed.createComponent(VaultComponent);
    fixture.detectChanges();
    return fixture;
  };

  it('lists the secrets without any value and blocks the deletion of a used one', async () => {
    const fixture = setup();
    await fixture.whenStable();
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    expect(root.querySelector('[data-testid="vault-row-free.one"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="vault-stale"]')).not.toBeNull();
    expect((root.querySelector('[data-testid="vault-delete-platform.captcha_secret"]') as HTMLButtonElement).disabled).toBeTrue();
    expect((root.querySelector('[data-testid="vault-delete-free.one"]') as HTMLButtonElement).disabled).toBeFalse();
    expect(root.textContent).not.toContain('value');
  });

  it('opens the creation dialog', async () => {
    const fixture = setup();
    const dialog = TestBed.inject(MatDialog);
    const open = spyOn(dialog, 'open').and.returnValue({ afterClosed: () => of(undefined) } as never);
    await fixture.whenStable();

    await fixture.componentInstance.open('create');

    expect(open).toHaveBeenCalled();
  });
});
