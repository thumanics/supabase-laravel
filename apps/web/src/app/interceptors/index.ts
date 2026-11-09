import { HttpInterceptorFn } from '@angular/common/http';
import { jwtInterceptor } from './jwt.interceptor';
import { errorInterceptor } from './error.interceptor';

/**
 * Functional interceptors, in order, for `provideHttpClient(withInterceptors(...))`:
 * the request is stamped by `jwtInterceptor`, the response errors are routed
 * by `errorInterceptor`.
 */
export const httpInterceptors: HttpInterceptorFn[] = [jwtInterceptor, errorInterceptor];
