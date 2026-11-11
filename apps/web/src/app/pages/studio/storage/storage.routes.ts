import { Routes } from '@angular/router';

/**
 * Studio › file explorer (`/index/studio/storage`), on top of
 * `core/storage-client`: one three-column view (buckets, objects of a bucket
 * with the prefix in `?prefix=`, detail of a file), the bucket settings table
 * (`buckets`) and the read-only RLS policies view.
 */
export const storageRoutes: Routes = [
  {
    path: '',
    pathMatch: 'full',
    loadComponent: () =>
      import('./storage-explorer/storage-explorer.component').then(
        (m) => m.StorageExplorerComponent
      )
  },
  {
    path: 'buckets',
    loadComponent: () =>
      import('./storage-buckets/storage-buckets.component').then(
        (m) => m.StorageBucketsComponent
      )
  },
  {
    path: 'policies',
    loadComponent: () =>
      import('./storage-policies/storage-policies.component').then(
        (m) => m.StoragePoliciesComponent
      )
  },
  {
    path: 'bucket/:bucket',
    loadComponent: () =>
      import('./storage-explorer/storage-explorer.component').then(
        (m) => m.StorageExplorerComponent
      )
  }
];

export default storageRoutes;
