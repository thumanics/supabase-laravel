import { Routes } from '@angular/router';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';

/**
 * Studio "users" (/index/studio/users): the list itself is the existing
 * /index/users page (invitation form, invited / banned status); this zone
 * holds the administration of one account (sessions, MFA reset, ban).
 */
export const studioUsersRoutes: Routes = [
  { path: '', pathMatch: 'full', redirectTo: '/index/users' },
  {
    path: ':slug',
    canActivate: [permissionGuard],
    data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } },
    loadComponent: () => import('./studio-user/studio-user.component').then((m) => m.StudioUserComponent)
  }
];
