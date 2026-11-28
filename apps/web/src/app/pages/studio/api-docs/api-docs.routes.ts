import { Routes } from '@angular/router';

/**
 * Studio › API docs (`/index/studio/api-docs`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const apiDocsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./api-docs.component').then((m) => m.ApiDocsComponent)
  }
];

export default apiDocsRoutes;
