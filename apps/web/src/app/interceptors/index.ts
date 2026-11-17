import { HttpInterceptorFn } from '@angular/common/http';
import { jwtInterceptor } from './jwt.interceptor';
import { errorInterceptor } from './error.interceptor';
import { connectivityInterceptor } from '../core/offline/connectivity.interceptor';
import { offlineHttpCacheInterceptor } from '../core/offline/offline-http-cache.interceptor';

/**
 * Functional interceptors, in order, for `provideHttpClient(withInterceptors(...))`:
 * the HTTP read cache (`offlineHttpCacheInterceptor`) is the OUTERMOST: it must wrap the
 * CSRF priming of `jwtInterceptor` (which fails offline too) and still let
 * `connectivityInterceptor` see the real network failure before a stored answer replaces it;
 * the outcome of every API call is reported to the ConnectivityService (`connectivityInterceptor`),
 * the request is stamped by `jwtInterceptor`, the response errors are routed
 * by `errorInterceptor`.
 */
export const httpInterceptors: HttpInterceptorFn[] = [
  offlineHttpCacheInterceptor,
  connectivityInterceptor,
  jwtInterceptor,
  errorInterceptor
];
