import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { OPS_API_URL } from '../ops/ops-http';
import { IMPERSONATION_RELOAD, ImpersonationService, NO_IMPERSONATION } from './impersonation.service';

describe('ImpersonationService', () => {
  let service: ImpersonationService;
  let http: HttpTestingController;
  let reload: jasmine.Spy;

  beforeEach(() => {
    reload = jasmine.createSpy('reload');
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: '/api' }, { provide: IMPERSONATION_RELOAD, useValue: reload }]
    });
    service = TestBed.inject(ImpersonationService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the state from /authenticate', async () => {
    const pending = service.refresh();
    http.expectOne('/api/authenticate').flush({
      status: true,
      impersonation: { active: true, user: { id: 3, first_name: 'A', last_name: 'B', email: 'a@b.test' }, expires_at: '2030-01-01T00:00:00Z', started_at: null }
    });

    expect((await pending).active).toBeTrue();
    expect(service.state().user?.id).toBe(3);
  });

  it('treats an answer without impersonation as inactive', async () => {
    const pending = service.refresh();
    http.expectOne('/api/authenticate').flush({ status: true });

    expect(await pending).toEqual(NO_IMPERSONATION);
  });

  it('starts a session and reloads the application as the account', async () => {
    const pending = service.start(5, 'Reproduire le ticket 12', 20);
    const request = http.expectOne({ method: 'POST', url: '/api/studio/impersonation' });
    expect(request.request.body).toEqual({ user_id: 5, reason: 'Reproduire le ticket 12', minutes: 20 });
    request.flush({ data: { id: 1 } }, { status: 201, statusText: 'Created' });
    await pending;

    expect(reload).toHaveBeenCalledWith('/index');
  });

  it('does not reload when the API refuses', async () => {
    const pending = service.start(5, 'Reproduire le ticket 12', 20);
    http.expectOne('/api/studio/impersonation').flush({ message: 'no' }, { status: 403, statusText: 'Forbidden' });

    expect((await pending).error?.status).toBe(403);
    expect(reload).not.toHaveBeenCalled();
  });

  it('ends the session and goes back to the users', async () => {
    const pending = service.end();
    http.expectOne({ method: 'DELETE', url: '/api/studio/impersonation' }).flush({ data: { ended: true } });
    await pending;

    expect(reload).toHaveBeenCalledWith('/index/users');
  });
});
