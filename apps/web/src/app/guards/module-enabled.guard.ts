import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { Observable } from 'rxjs';
import { map } from 'rxjs/operators';

import { ModuleRegistryService } from 'src/app/core/modules/module-registry.service';

/**
 * Guards `/index/m/:slug`, the runtime (database-driven) module screens.
 *
 * The manifest returned by `GET /api/modules-manifest` is already filtered by
 * the backend to the modules the caller may see, so after a successful load a
 * slug that is absent — or present but disabled — is simply not navigable and
 * the user goes back to the dashboard.
 */
export const moduleGuard: CanActivateFn = (
  route
): Observable<boolean | UrlTree> => {
  const router = inject(Router);
  const registry = inject(ModuleRegistryService);
  const slug = route.paramMap.get('slug') ?? '';

  return registry.load().pipe(
    map(() => {
      const module = slug ? registry.getBySlug(slug) : undefined;

      if (module && module.isEnabled) {
        return true;
      }

      return router.createUrlTree(['/index']);
    })
  );
};
