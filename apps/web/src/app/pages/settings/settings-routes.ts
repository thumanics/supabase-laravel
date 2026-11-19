import { VexRoutes } from '@vex/interfaces/vex-route.interface';
import { usersResolver } from '../users/users.resolver';
import { permissionGuard } from '../../guards/permission.guard';
import { featureGuard } from '../../guards/feature.guard';
import { Authority } from 'src/static-data/authority.constants';

const settingsRoute: VexRoutes = [
  {
    path: '',
    redirectTo: 'show',
    pathMatch: 'full'
  },
  {
    path: 'show',
    loadComponent: () =>
      import('./show-settings/show-settings.component').then(
        (m) => m.ShowSettingsComponent
      ),
    resolve: {
      usersData: usersResolver
    }
  },
  {
    // What the local copy (offline reading) holds. Open to every signed-in user:
    // the copy is that user's own.
    path: 'sync',
    canActivate: [featureGuard],
    data: { feature: 'sync' },
    loadComponent: () =>
      import('./sync/sync-settings.component').then((m) => m.SyncSettingsComponent)
  },
  {
    // The maintenance mode (moved here from Studio › Modules de la plateforme).
    path: 'maintenance',
    canActivate: [permissionGuard],
    data: {
      permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
    },
    loadComponent: () =>
      import('./maintenance/maintenance-settings.component').then(
        (m) => m.MaintenanceSettingsComponent
      )
  },
  {
    // Administration of the runtime modules. The parent `settings` route is
    // open to every authenticated user (regular users manage their language,
    // password and 2FA there), so this child guards itself for ADMIN only.
    path: 'modules',
    canActivate: [permissionGuard],
    data: {
      permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
    },
    loadComponent: () =>
      import('../modules-admin/modules-admin.component').then(
        (m) => m.ModulesAdminComponent
      )
  }
];

export default settingsRoute;
