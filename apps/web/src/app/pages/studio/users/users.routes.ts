import { Routes } from '@angular/router';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { usersResolver } from 'src/app/pages/users/users.resolver';
import { Authority } from 'src/static-data/authority.constants';

/**
 * Studio "users" (/index/studio/users): the list itself is the existing
 * /index/users page (invitation form, account state). `:slug` opens that
 * list with the administration of one account (sessions, MFA reset, ban)
 * in its right panel.
 */
export const studioUsersRoutes: Routes = [
  { path: '', pathMatch: 'full', redirectTo: '/index/users' },
  {
    path: ':slug',
    canActivate: [permissionGuard],
    data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } },
    resolve: { usersData: usersResolver },
    loadComponent: () => import('src/app/pages/users/users.component').then((m) => m.UsersComponent)
  }
];
