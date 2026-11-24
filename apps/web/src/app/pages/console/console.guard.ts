import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { ConsoleService } from './console.service';

/**
 * `/console` exists on the console host only: anywhere else the platform API
 * answers 404 and the visitor is sent back to the application, as if the
 * address did not exist. No menu ever points here.
 */
export const consoleHostGuard: CanActivateFn = async () => {
  const router = inject(Router);
  const state = await inject(ConsoleService).probe();
  return state === 'elsewhere' ? router.createUrlTree(['/']) : true;
};

/** The screens of the console need a signed-in platform administrator. */
export const consoleAuthGuard: CanActivateFn = async () => {
  const router = inject(Router);
  const state = await inject(ConsoleService).probe();
  if (state === 'signed-in') {
    return true;
  }
  return router.createUrlTree(state === 'anonymous' ? ['/console/login'] : ['/']);
};
