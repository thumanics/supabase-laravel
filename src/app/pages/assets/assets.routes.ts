import { VexRoutes } from '@vex/interfaces/vex-route.interface';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';

/**
 * Reads are open to any authenticated user; the create/edit/delete controls are
 * hidden for non-admins inside the components themselves.
 */
const READ_ACCESS = {
  permissions: {
    only: [Authority.ADMIN, Authority.USER],
    redirectTo: '/access-denied'
  }
};

export const portfoliosRoutes: VexRoutes = [
  {
    path: '',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./portfolios/portfolios.component').then(
        (m) => m.PortfoliosComponent
      )
  },
  {
    path: ':slug',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./portfolios/portfolio-detail/portfolio-detail.component').then(
        (m) => m.PortfolioDetailComponent
      )
  }
];

export const assetsRoutes: VexRoutes = [
  {
    path: '',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./assets-list/assets-list.component').then(
        (m) => m.AssetsListComponent
      )
  },
  {
    path: ':id',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./asset-detail/asset-detail.component').then(
        (m) => m.AssetDetailComponent
      )
  }
];
