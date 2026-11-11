import { Routes } from '@angular/router';

/**
 * Studio › realtime (`/index/studio/realtime`): published tables, outbox
 * and open rooms. The parent route in `app.routes.ts` carries the admin guard.
 */
export const realtimeRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./realtime.component').then((m) => m.RealtimeComponent)
  }
];

export default realtimeRoutes;
