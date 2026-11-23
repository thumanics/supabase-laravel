import { Routes } from '@angular/router';

/**
 * Studio › Applications OAuth (`/index/studio/oauth`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const oauthClientsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./oauth-clients.component').then((m) => m.OAuthClientsComponent)
  }
];

export default oauthClientsRoutes;
