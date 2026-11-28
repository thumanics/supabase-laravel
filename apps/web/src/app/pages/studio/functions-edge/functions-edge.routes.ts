import { Routes } from '@angular/router';

/**
 * Studio › Edge Functions (`/index/studio/functions-edge`). The parent route
 * in `app.routes.ts` carries the admin guard. Not Studio › Functions
 * (`studio/functions`), the SQL functions of the database.
 */
export const functionsEdgeRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./functions-edge.component').then((m) => m.FunctionsEdgeComponent)
  }
];

export default functionsEdgeRoutes;
