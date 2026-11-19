import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { FeatureFlagsService } from '../core/features/feature-flags.service';

/**
 * A route that belongs to a platform brick (`data: { feature: 'chat' }`) is
 * only reachable while an administrator keeps that brick on; otherwise the
 * visitor goes back to the dashboard (the API answers 404 for it anyway).
 */
export const featureGuard: CanActivateFn = (route) => {
  const feature = route.data['feature'];
  if (typeof feature !== 'string' || inject(FeatureFlagsService).isEnabled(feature)) {
    return true;
  }
  return inject(Router).createUrlTree(['/index']);
};
