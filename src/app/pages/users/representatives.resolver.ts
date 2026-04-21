import { inject } from '@angular/core';
import { ResolveFn } from '@angular/router';
import { Observable } from 'rxjs';
import { map, catchError, of } from 'rxjs';
import { UsersService } from './users.service';

export interface Representative {
  id: number;
  name: string;
}

/**
 * Resolver for representatives data
 * Loads representatives before route activation to avoid loading delays in components
 */
export const representativesResolver: ResolveFn<Representative[]> = (): Observable<Representative[]> => {
  const usersService = inject(UsersService);

  return usersService.getRepresentants().pipe(
    map((res: any) => {
      const data = res.data || [];
      return data.map((user: any) => ({
        id: user.id,
        name: `${user.first_name || ''} ${user.last_name || ''} (${user.email || ''})`.trim()
      }));
    }),
    catchError((_error) => {
      console.error('Error loading representatives:', _error);
      // Return empty array on error
      return of([]);
    })
  );
};
