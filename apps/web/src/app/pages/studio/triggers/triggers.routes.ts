import { Routes } from '@angular/router';

/**
 * Studio › Database › Triggers (`/index/studio/triggers`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const triggersRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./triggers.component').then((m) => m.TriggersComponent)
  }
];

export default triggersRoutes;
