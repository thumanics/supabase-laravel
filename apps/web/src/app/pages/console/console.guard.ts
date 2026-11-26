import { inject } from '@angular/core';
import { CanActivateFn, Router, UrlTree } from '@angular/router';
import { LEAVE_CONSOLE, PLATFORM_CONSOLE } from 'src/app/core/platform-console';
import { ConsoleService } from './console.service';

/**
 * `/console` exists on the console host only: anywhere else the platform API
 * answers 404 and the visitor is sent back to the application, as if the
 * address did not exist. No menu ever points here.
 */
export const consoleHostGuard: CanActivateFn = async () => {
  const leave = leaveConsole();
  const state = await inject(ConsoleService).probe();
  return state === 'elsewhere' ? leave() : true;
};

/** The screens of the console need a signed-in platform administrator. */
export const consoleAuthGuard: CanActivateFn = async () => {
  const router = inject(Router);
  const leave = leaveConsole();
  const state = await inject(ConsoleService).probe();
  if (state === 'signed-in') {
    return true;
  }
  return state === 'anonymous' ? router.createUrlTree(['/console/login']) : leave();
};

/**
 * The way back to the application when this host is not the console. A page
 * that was opened on `/console` started nothing of the project
 * (`PLATFORM_CONSOLE`): it is loaded again at `/`, so the application starts
 * as usual. Reached from inside the application, a plain redirect is enough.
 */
function leaveConsole(): () => UrlTree | false {
  const router = inject(Router);
  const openedOnConsole = inject(PLATFORM_CONSOLE);
  const reload = inject(LEAVE_CONSOLE);
  return () => {
    if (!openedOnConsole) {
      return router.createUrlTree(['/']);
    }
    reload();
    return false;
  };
}
