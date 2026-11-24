import { Routes } from '@angular/router';
import { consoleAuthGuard } from './console.guard';

/**
 * Console of the platform administrators (`/console`, console host only: the
 * parent route in `app.routes.ts` carries `consoleHostGuard`). Outside the
 * application shell: nothing here calls the API of a project.
 */
export const consoleRoutes: Routes = [
  {
    path: 'login',
    loadComponent: () => import('./console-login.component').then((m) => m.ConsoleLoginComponent)
  },
  {
    path: '',
    pathMatch: 'full',
    canActivate: [consoleAuthGuard],
    loadComponent: () => import('./console-projects.component').then((m) => m.ConsoleProjectsComponent)
  },
  {
    path: 'projects/:ref',
    canActivate: [consoleAuthGuard],
    loadComponent: () => import('./console-project.component').then((m) => m.ConsoleProjectComponent)
  }
];

export default consoleRoutes;
