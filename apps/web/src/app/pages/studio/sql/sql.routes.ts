import { Routes } from '@angular/router';

/**
 * Studio › SQL (`/index/studio/sql`): the SQL editor. The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const sqlRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./sql-editor.component').then((m) => m.SqlEditorComponent)
  }
];

export default sqlRoutes;
