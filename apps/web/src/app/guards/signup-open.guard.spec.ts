import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, Router, RouterStateSnapshot, UrlTree } from '@angular/router';
import { Observable, firstValueFrom, isObservable, of, throwError } from 'rxjs';
import { Setting } from '../interfaces/setting';
import { SettingsService } from '../services/settings.service';
import { signupOpenGuard } from './signup-open.guard';

describe('signupOpenGuard', () => {
  let settings: { setting: Setting | null; getSettings: jasmine.Spy };
  let router: Router;

  const run = async (): Promise<boolean | UrlTree> => {
    const result = TestBed.runInInjectionContext(() =>
      signupOpenGuard({} as ActivatedRouteSnapshot, {} as RouterStateSnapshot)
    );
    return isObservable(result)
      ? firstValueFrom(result as Observable<boolean | UrlTree>)
      : (result as boolean | UrlTree);
  };

  beforeEach(() => {
    settings = { setting: null, getSettings: jasmine.createSpy('getSettings') };
    TestBed.configureTestingModule({
      providers: [{ provide: SettingsService, useValue: settings }]
    });
    router = TestBed.inject(Router);
  });

  it('opens the page when the sign-ups are open', async () => {
    settings.getSettings.and.returnValue(of({ signup_enabled: true } as Setting));
    expect(await run()).toBeTrue();
  });

  it('sends the visitor to the login page when the sign-ups are closed', async () => {
    settings.getSettings.and.returnValue(of({ signup_enabled: false } as Setting));
    const result = await run();
    expect(result instanceof UrlTree).toBeTrue();
    expect(router.serializeUrl(result as UrlTree)).toBe('/login');
  });

  it('reads the settings again even when some are in memory, and refreshes them', async () => {
    settings.setting = { signup_enabled: true } as Setting;
    settings.getSettings.and.returnValue(of({ signup_enabled: false } as Setting));
    const result = await run();
    expect(settings.getSettings).toHaveBeenCalled();
    expect(result instanceof UrlTree).toBeTrue();
    expect(settings.setting?.signup_enabled).toBeFalse();
  });

  it('falls back to the settings in memory when the API is unreachable', async () => {
    settings.setting = { signup_enabled: false } as Setting;
    settings.getSettings.and.returnValue(throwError(() => new Error('offline')));
    expect((await run()) instanceof UrlTree).toBeTrue();
  });

  it('opens the page when the API is older or unreachable', async () => {
    settings.getSettings.and.returnValue(of({} as Setting));
    expect(await run()).toBeTrue();
    settings.getSettings.and.returnValue(throwError(() => new Error('offline')));
    expect(await run()).toBeTrue();
  });
});
