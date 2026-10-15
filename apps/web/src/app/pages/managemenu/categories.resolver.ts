// src/app/pages/managemenu/categories.resolver.ts
import { inject } from '@angular/core';
import { ResolveFn } from '@angular/router';
import { of } from 'rxjs';
import { catchError, map } from 'rxjs/operators';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { Category } from 'src/app/interfaces/Category';
import { GenericApiService } from 'src/app/services/generic-api.service';

/**
 * Resolver for categories data
 * Loads all categories before route activation
 */
export const categoriesResolver: ResolveFn<ResponseGenericApi<Category[]> | null> = () => {
  const genericApi = inject(GenericApiService);
  // Load all categories (use high per_page to get all)
  return genericApi.getAll<Category>('categories', 1, 100).pipe(
    map((response) => {
      return response;
    }),
    catchError((_error) => {
      return of({ data: [], meta: { total: 0, page: 1, per_page: 100 } } as ResponseGenericApi<Category[]>);
    })
  );
};