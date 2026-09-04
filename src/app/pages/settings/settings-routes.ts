import { VexRoutes } from '@vex/interfaces/vex-route.interface';
import { usersResolver } from '../users/users.resolver';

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
    // Administration of the runtime modules. The parent `settings` route in
    // app.routes.ts is already guarded by `permissionGuard` for ADMIN only,
    // so the child inherits the same protection as the other settings screens.
    path: 'modules',
    loadComponent: () =>
      import('../modules-admin/modules-admin.component').then(
        (m) => m.ModulesAdminComponent
      )
  }
];

export default settingsRoute;
