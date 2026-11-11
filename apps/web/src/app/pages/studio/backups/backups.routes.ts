import { Routes } from '@angular/router';

/**
 * Studio › backups (`/index/studio/backups`): archives of the backup disk,
 * run now, schedule and retention. The parent route in `app.routes.ts`
 * carries the admin guard.
 */
export const backupsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./backups.component').then((m) => m.BackupsComponent)
  }
];

export default backupsRoutes;
