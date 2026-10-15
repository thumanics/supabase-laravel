import { InjectionToken } from '@angular/core';
import { environment } from 'src/environments/environment';

/**
 * Base URL of the Laravel storage API (".../storage/v1"). Defaults to the
 * API host taken from `environment.apiUrl` (".../api" -> ".../storage/v1").
 * Override with `{ provide: STORAGE_URL, useValue: 'https://host/storage/v1' }`.
 */
export const STORAGE_URL = new InjectionToken<string>('STORAGE_URL', {
  providedIn: 'root',
  factory: () => environment.apiUrl.replace(/\/api\/?$/, '') + '/storage/v1'
});
