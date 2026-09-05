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
    // Declared BEFORE `:slug` is not necessary — Angular matches the whole
    // path, not a prefix — but keeping the deeper routes together makes the
    // portfolio's three screens obvious as a set.
    path: ':slug/performance',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import(
        './portfolios/portfolio-performance/portfolio-performance.component'
      ).then((m) => m.PortfolioPerformanceComponent)
  },
  {
    path: ':slug/reports',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./portfolios/portfolio-reports/portfolio-reports.component').then(
        (m) => m.PortfolioReportsComponent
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

/**
 * The alert inbox is deliberately NOT nested under a portfolio: a fund manager
 * opens it to find what is broken anywhere, and only then narrows down.
 */
export const alertsRoutes: VexRoutes = [
  {
    path: '',
    canActivate: [permissionGuard],
    data: READ_ACCESS,
    loadComponent: () =>
      import('./alerts/alerts-list.component').then(
        (m) => m.AlertsListComponent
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
