import { HttpInterceptorFn } from '@angular/common/http';
import { jwtInterceptor } from './jwt.interceptor';
import { errorInterceptor } from './error.interceptor';
import { connectivityInterceptor } from '../core/offline/connectivity.interceptor';

/**
 * Functional interceptors, in order, for `provideHttpClient(withInterceptors(...))`:
 * the outcome of every API call is reported to the ConnectivityService (`connectivityInterceptor`),
 * the request is stamped by `jwtInterceptor`, the response errors are routed
 * by `errorInterceptor`.
 */
export const httpInterceptors: HttpInterceptorFn[] = [connectivityInterceptor, jwtInterceptor, errorInterceptor];
