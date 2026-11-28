import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ActivatedRouteSnapshot, RouterStateSnapshot } from '@angular/router';
import { Observable, firstValueFrom, of, throwError } from 'rxjs';
import { Setting } from '../interfaces/setting';
import { settingsResolver } from './SettingsResolver';
import { SettingsService } from './settings.service';

describe('settingsResolver', () => {
  let service: { getSettings: jasmine.Spy; loadFailed: ReturnType<typeof signal<boolean>>; setting: Setting | null };

  const resolve = (): Promise<unknown> =>
    firstValueFrom(
      TestBed.runInInjectionContext(() => settingsResolver(new ActivatedRouteSnapshot(), {} as RouterStateSnapshot)) as Observable<unknown>
    );

  beforeEach(() => {
    service = { getSettings: jasmine.createSpy('getSettings'), loadFailed: signal(false), setting: null };
    TestBed.configureTestingModule({ providers: [{ provide: SettingsService, useValue: service }] });
  });

  it('keeps the settings it read', async () => {
    const setting = { site_name: 'Acme' } as Setting;
    service.getSettings.and.returnValue(of(setting));

    expect(await resolve()).toBe(setting);
    expect(service.setting).toBe(setting);
    expect(service.loadFailed()).toBeFalse();
  });

  it('lets the application render when the read fails, but logs and flags it', async () => {
    const log = spyOn(console, 'error');
    service.getSettings.and.returnValue(throwError(() => new Error('500')));

    expect(await resolve()).toEqual({ data: [] });
    expect(service.setting).toBeNull();
    expect(service.loadFailed()).toBeTrue();
    expect(log).toHaveBeenCalled();
  });

  it('clears the flag as soon as a read succeeds again', async () => {
    spyOn(console, 'error');
    service.getSettings.and.returnValue(throwError(() => new Error('500')));
    await resolve();

    service.getSettings.and.returnValue(of({ site_name: 'Acme' } as Setting));
    await resolve();

    expect(service.loadFailed()).toBeFalse();
  });
});
