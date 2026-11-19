import { Routes } from '@angular/router';

/**
 * Studio › Connections (`/index/studio/connections`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const connectionsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./connections.component').then((m) => m.ConnectionsComponent)
  }
];

export default connectionsRoutes;
