import { Routes, UrlMatchResult, UrlSegment } from '@angular/router';

/**
 * `` and `bucket/:bucket` are ONE route, so the explorer is kept (and its
 * buckets are listed once) when it opens the first bucket on arrival.
 */
export function explorerMatcher(segments: UrlSegment[]): UrlMatchResult | null {
  if (segments.length === 0) {
    return { consumed: [] };
  }
  if (segments.length === 2 && segments[0].path === 'bucket') {
    return { consumed: segments, posParams: { bucket: segments[1] } };
  }

  return null;
}

/**
 * Studio › file explorer (`/index/studio/storage`), on top of
 * `core/storage-client`: one three-column view (buckets, objects of a bucket
 * with the prefix in `?prefix=`, detail of a file), the bucket settings table
 * (`buckets`), the read-only RLS policies view and the access keys of the
 * S3 compatible endpoint (`s3`).
 */
export const storageRoutes: Routes = [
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
    path: 's3',
    loadComponent: () =>
      import('./storage-s3/storage-s3.component').then(
        (m) => m.StorageS3Component
      )
  },
  {
    matcher: explorerMatcher,
    loadComponent: () =>
      import('./storage-explorer/storage-explorer.component').then(
        (m) => m.StorageExplorerComponent
      )
  }
];

export default storageRoutes;
