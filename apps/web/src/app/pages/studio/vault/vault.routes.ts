import { Routes } from '@angular/router';

/**
 * Studio › Coffre de secrets (`/index/studio/vault`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const vaultRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./vault.component').then((m) => m.VaultComponent)
  }
];

export default vaultRoutes;
