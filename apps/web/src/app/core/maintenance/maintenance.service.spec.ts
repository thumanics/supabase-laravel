import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { BehaviorSubject } from 'rxjs';
import { Setting } from 'src/app/interfaces/setting';
import { AuthService } from 'src/app/services/auth-service';
import { SettingsService } from 'src/app/services/settings.service';
import { MaintenanceService, NO_MAINTENANCE, isMaintenanceRefusal } from './maintenance.service';

describe('isMaintenanceRefusal', () => {
  it('only recognises the 503 of the maintenance, not a gateway that is down', () => {
    expect(isMaintenanceRefusal(503, { maintenance: true, message: 'x', until: null })).toBeTrue();
    expect(isMaintenanceRefusal(503, { message: 'Service Unavailable' })).toBeFalse();
    expect(isMaintenanceRefusal(503, null)).toBeFalse();
    expect(isMaintenanceRefusal(502, { maintenance: true })).toBeFalse();
    expect(isMaintenanceRefusal(403, { maintenance: true })).toBeFalse();
  });
});

describe('MaintenanceService', () => {
  let service: MaintenanceService;
  let http: HttpTestingController;
  let navigate: jasmine.Spy;
  let navigateByUrl: jasmine.Spy;
  let router: { url: string; navigate: jasmine.Spy; navigateByUrl: jasmine.Spy };
  let user: { id: number; roles: { name: string }[] } | null;
  let settings$: BehaviorSubject<Setting | null>;

  const setup = (): void => {
    navigate = jasmine.createSpy('navigate').and.resolveTo(true);
    navigateByUrl = jasmine.createSpy('navigateByUrl').and.resolveTo(true);
    router = { url: '/index/users', navigate, navigateByUrl };
    settings$ = new BehaviorSubject<Setting | null>(null);

    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: Router, useValue: router },
        { provide: AuthService, useValue: { get user() { return user; } } },
        { provide: SettingsService, useValue: { settings$: settings$.asObservable() } }
      ]
    });
    service = TestBed.inject(MaintenanceService);
    http = TestBed.inject(HttpTestingController);
  };

  beforeEach(() => {
    user = { id: 1, roles: [{ name: 'user' }] };
  });

  afterEach(() => http.verify());

  it('starts with no maintenance', () => {
    setup();
    expect(service.state()).toEqual(NO_MAINTENANCE);
    expect(service.active()).toBeFalse();
    expect(service.announced()).toBeFalse();
  });

  it('sends a signed-in user to the maintenance screen on a 503, remembering where they were', () => {
    setup();

    service.enter({ maintenance: true, message: 'Back soon', until: '2026-11-20T10:00:00+00:00' });

    expect(service.state()).toEqual(jasmine.objectContaining({ active: true, message: 'Back soon', until: '2026-11-20T10:00:00+00:00' }));
    expect(navigate).toHaveBeenCalledOnceWith(['/maintenance']);
    expect(service.returnUrl).toBe('/index/users');
  });

  it('never moves an administrator, and never leaves the sign-in, second-factor or maintenance routes', () => {
    user = { id: 1, roles: [{ name: 'admin' }] };
    setup();
    service.enter({ maintenance: true });
    expect(navigate).not.toHaveBeenCalled();

    user = null;
    for (const url of ['/admin/login', '/otp', '/mfa', '/maintenance']) {
      router.url = url;
      service.enter({ maintenance: true });
    }
    expect(navigate).not.toHaveBeenCalled();

    router.url = '/login';
    service.enter({ maintenance: true });
    expect(navigate).toHaveBeenCalledOnceWith(['/maintenance']);
  });

  it('follows the settings: a signed-in non-administrator is sent away when a maintenance is on, an announcement only shows', () => {
    setup();

    settings$.next({ maintenance: { active: false, message: 'Planned', until: null, scheduled_at: '2026-11-20T10:00:00+00:00' } } as Setting);
    expect(service.announced()).toBeTrue();
    expect(navigate).not.toHaveBeenCalled();

    settings$.next({ maintenance: { active: true, message: 'Now', until: null, scheduled_at: null } } as Setting);
    expect(service.active()).toBeTrue();
    expect(navigate).toHaveBeenCalledOnceWith(['/maintenance']);
  });

  it('does not send a visitor whose account is not known yet (an administrator reloading the page)', () => {
    user = null;
    setup();

    settings$.next({ maintenance: { active: true, message: 'Now', until: null, scheduled_at: null } } as Setting);

    expect(service.active()).toBeTrue();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('reads the public settings again and goes back where the person was when it is over', async () => {
    setup();
    service.enter({ maintenance: true });
    router.url = '/maintenance';

    const pending = service.refresh();
    http.expectOne((request) => request.url.endsWith('/settings')).flush({ maintenance: { active: false, message: null, until: null, scheduled_at: null } });
    expect((await pending).active).toBeFalse();

    await service.leave();
    expect(navigateByUrl).toHaveBeenCalledOnceWith('/index/users');
    expect(service.returnUrl).toBeNull();

    await service.leave();
    expect(navigateByUrl).toHaveBeenCalledWith('/index');
  });

  it('keeps its state when the settings cannot be read', async () => {
    setup();
    service.enter({ maintenance: true, message: 'x' });

    const pending = service.refresh();
    http.expectOne((request) => request.url.endsWith('/settings')).error(new ProgressEvent('error'));

    expect((await pending).active).toBeTrue();
  });
});
