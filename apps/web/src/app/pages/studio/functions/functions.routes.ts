import { Routes } from '@angular/router';

/**
 * Studio › Database › Functions (`/index/studio/functions`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const functionsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./functions.component').then((m) => m.FunctionsComponent)
  }
];

export default functionsRoutes;
