import { VexRoutes } from '@vex/interfaces/vex-route.interface';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';

/**
 * /index/studio/tables: the table editor, administrators only (same guard
 * as `users`, `jobs` or `log`). `?table=name` selects the table.
 */
const studioTablesRoutes: VexRoutes = [
  {
    path: '',
    canActivate: [permissionGuard],
    data: {
      permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
    },
    loadComponent: () =>
      import('./studio-tables.component').then((m) => m.StudioTablesComponent)
  }
];

export default studioTablesRoutes;
