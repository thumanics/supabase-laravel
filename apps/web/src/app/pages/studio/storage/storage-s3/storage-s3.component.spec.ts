import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideHttpClient } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL, OpsError } from '../../ops/ops-http';
import { StorageS3Component } from './storage-s3.component';
import { S3AccessKey, S3AccessOverview, StorageS3Service } from './storage-s3.service';

const key = (overrides: Partial<S3AccessKey> = {}): S3AccessKey => ({
  id: 1,
  name: 'Nightly backup',
  access_key_id: 'SLAAAAAAAAAAAAAAAAAA',
  buckets: ['docs'],
  read_only: true,
  status: 'active',
  expires_at: null,
  revoked_at: null,
  last_used_at: null,
  created_at: '2026-11-23T10:00:00+00:00',
  ...overrides
});

const overview = (): S3AccessOverview => ({
  keys: [key(), key({ id: 2, name: 'Old tool', access_key_id: 'SLBBBBBBBBBBBBBBBBBB', status: 'revoked', revoked_at: '2026-11-20T10:00:00+00:00', read_only: false })],
  meta: { enabled: true, endpoint: 'https://api.test/storage/v1/s3', region: 'us-east-1', buckets: ['docs', 'media'] }
});

/** Lets the promises of the component settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('StorageS3Service', () => {
  it('lists, creates and revokes through /api/studio/storage/s3-keys, behind the re-authentication', async () => {
    const reauth = { run: jasmine.createSpy('run').and.callFake((call: () => Promise<unknown>) => call()) };
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }, { provide: ReauthService, useValue: reauth }]
    });
    const service = TestBed.inject(StorageS3Service);
    const http = TestBed.inject(HttpTestingController);

    const listed = service.overview();
    http.expectOne('http://api.test/api/studio/storage/s3-keys').flush({ data: overview() });
    expect((await listed).data?.keys.length).toBe(2);
    expect(reauth.run).not.toHaveBeenCalled();

    const created = service.create({ name: 'rclone', buckets: ['docs'], read_only: false, expires_at: null });
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/storage/s3-keys' });
    expect(post.request.body).toEqual({ name: 'rclone', buckets: ['docs'], read_only: false, expires_at: null });
    post.flush({ data: { ...key({ id: 3 }), secret_access_key: 's3cr3t' } });
    expect((await created).data?.secret_access_key).toBe('s3cr3t');

    const revoked = service.revoke(3);
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/storage/s3-keys/3' }).flush({ data: key({ id: 3, status: 'revoked' }) });
    expect((await revoked).data?.status).toBe('revoked');
    expect(reauth.run).toHaveBeenCalledTimes(2);
    http.verify();
  });
});

describe('StorageS3Component', () => {
  const setup = (api: Partial<Record<'create' | 'revoke', jasmine.Spy>> = {}, confirmed = true) => {
    TestBed.configureTestingModule({
      imports: [StorageS3Component, TranslateModule.forRoot()],
      providers: [
        provideNoopAnimations(),
        provideRouter([]),
        ...providePageToolbarTesting(),
        { provide: StorageS3Service, useValue: { overview: () => Promise.resolve({ data: overview(), error: null }), ...api } },
        { provide: MatDialog, useValue: { open: () => ({ afterClosed: () => of(confirmed) }) } }
      ]
    });
    const fixture = TestBed.createComponent(StorageS3Component);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('shows the endpoint, the region and the keys; a revoked key cannot be revoked again', async () => {
    const fixture = setup();
    await settle(fixture);

    expect(el(fixture, 's3-endpoint')?.textContent).toContain('https://api.test/storage/v1/s3');
    expect(el(fixture, 's3-region')?.textContent).toContain('us-east-1');
    expect(el(fixture, 's3-active-count')?.textContent).toContain('1 / 2');
    expect(el(fixture, 's3-key-1')?.textContent).toContain('SLAAAAAAAAAAAAAAAAAA');
    expect(el(fixture, 's3-revoke-1')).not.toBeNull();
    expect(el(fixture, 's3-revoke-2')).toBeNull();
    expect(el(fixture, 's3-usage')?.textContent).toContain('force_path_style = true');
    expect(el(fixture, 's3-secret')).toBeNull();
  });

  it('creates a key, shows its secret once and forgets it when the screen is left', async () => {
    const create = jasmine.createSpy('create').and.resolveTo({ data: { ...key({ id: 3, name: 'rclone', buckets: ['docs', 'media'], read_only: false }), secret_access_key: 'shown-once' }, error: null });
    const fixture = setup({ create });
    await settle(fixture);
    const component = fixture.componentInstance;

    // Nothing is sent without a name and a bucket.
    await component.create();
    expect(create).not.toHaveBeenCalled();
    expect(component.formError()).toBe('studio_storage.s3.errors.invalid');

    component.form.setValue({ name: ' rclone ', buckets: ['docs', 'media'], read_only: false, expires_at: '' });
    await component.create();
    await settle(fixture);

    expect(create).toHaveBeenCalledOnceWith({ name: 'rclone', buckets: ['docs', 'media'], read_only: false, expires_at: null });
    expect(el(fixture, 's3-secret-value')?.textContent).toContain('shown-once');
    expect(el(fixture, 's3-key-3')?.textContent).not.toContain('shown-once');
    expect(component.keys().some((item) => 'secret_access_key' in item)).toBeFalse();
    expect(component.form.controls.name.value).toBe('');

    fixture.destroy();
    expect(component.created()).toBeNull();
  });

  it('revokes a key after a confirmation and says why a creation was refused', async () => {
    const revoke = jasmine.createSpy('revoke').and.resolveTo({ data: key({ status: 'revoked', revoked_at: '2026-11-23T11:00:00+00:00' }), error: null });
    const create = jasmine.createSpy('create').and.resolveTo({ data: null, error: new OpsError('refused', 422, 'validation_error', { buckets: ['The selected bucket is invalid.'] }) });
    const fixture = setup({ revoke, create });
    await settle(fixture);
    const component = fixture.componentInstance;

    await component.revoke(component.keys()[0]);
    await settle(fixture);
    expect(revoke).toHaveBeenCalledOnceWith(1);
    expect(el(fixture, 's3-revoke-1')).toBeNull();
    expect(el(fixture, 's3-active-count')?.textContent).toContain('0 / 2');

    component.form.setValue({ name: 'x', buckets: ['gone'], read_only: true, expires_at: '2027-01-31' });
    await component.create();
    await settle(fixture);
    expect(create.calls.mostRecent().args[0].expires_at).toContain('2027-');
    expect(el(fixture, 's3-form-error')?.textContent).toContain('The selected bucket is invalid.');
  });

  it('does not revoke when the confirmation is declined', async () => {
    const revoke = jasmine.createSpy('revoke');
    const fixture = setup({ revoke }, false);
    await settle(fixture);

    await fixture.componentInstance.revoke(fixture.componentInstance.keys()[0]);
    expect(revoke).not.toHaveBeenCalled();
  });
});
