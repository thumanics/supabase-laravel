import { inject } from '@angular/core';
import { ActivatedRouteSnapshot, ResolveFn } from '@angular/router';
import { ResponseGlobalServer } from 'src/app/interfaces/Response-globalServer';
import { catchError, map, of } from 'rxjs';
import { SettingsService } from './settings.service';
import { Setting } from '../interfaces/setting';

export const settingsResolver: ResolveFn<ResponseGlobalServer> = (
    route: ActivatedRouteSnapshot,
) => {
  const settingsService = inject(SettingsService);
  return settingsService.getSettings().pipe(
    map((response: Setting) => {
      settingsService.loadFailed.set(false);
      if (response) {
        settingsService.setting = response;
      }
        return response;
    }),
    catchError(error => {
      // The application still renders (with its default name, logo and
      // theme), but the failure is no longer silent: it is logged and
      // flagged on the service for whoever shows the settings.
      console.error('Error loading settings:', error);
      settingsService.loadFailed.set(true);
      return of({ data: [] } as ResponseGlobalServer);
    })
  );
};
