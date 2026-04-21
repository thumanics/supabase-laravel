// src/app/pages/managemenu/roles.resolver.ts
import { inject } from '@angular/core';
import { ResolveFn } from '@angular/router';
import { of } from 'rxjs';
import { catchError, map } from 'rxjs/operators';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { Roles } from 'src/app/interfaces/Roles';
import { GenericApiService } from 'src/app/services/generic-api.service';

/**
 * Resolver for roles data
 * Loads all roles before route activation
 */
export const rolesResolver: ResolveFn<ResponseGenericApi<Roles[]> | null> = () => {
  const genericApi = inject(GenericApiService);
  // Load all roles (use high per_page to get all)
  return genericApi.getAll<Roles>('roles', 1, 100).pipe(
    map((response) => {
      return response;
    }),
    catchError((_error) => {
      return of({ data: [], meta: { total: 0, page: 1, per_page: 100 } } as ResponseGenericApi<Roles[]>);
    })
  );
};