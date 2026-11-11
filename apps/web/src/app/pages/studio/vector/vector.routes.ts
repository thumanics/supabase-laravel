import { Routes } from '@angular/router';

/**
 * Studio › vectors (`/index/studio/vector`): pgvector, embedding provider,
 * embedded tables and a semantic search try-out. The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const vectorRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./vector.component').then((m) => m.VectorComponent)
  }
];

export default vectorRoutes;
