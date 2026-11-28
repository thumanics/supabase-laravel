import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { tap } from 'rxjs';
import { environment } from 'src/environments/environment';
import { StudioBranchService } from '../core/branches/studio-branch.service';

export const STUDIO_BRANCH_HEADER = 'X-Branch';

/** The only endpoints that may work on a branch (relative to the API base). */
const BRANCH_AWARE = /^\/studio\/(sql|schema|policies|extensions|functions|triggers)(\/|$)/;

/** Is the URL one of the Studio endpoints that follow the selected branch? */
export function followsStudioBranch(url: string): boolean {
  const base = environment.apiUrl.replace(/\/+$/, '');
  if (!url.startsWith(base)) {
    return false;
  }
  return BRANCH_AWARE.test(url.slice(base.length).split('?')[0] ?? '');
}

/**
 * Sends the selected database branch as `X-Branch` to the SQL editor, the
 * schema designer and the row policies, and to nothing else: the Data API,
 * the accounts and every other screen always talk to the main database.
 * When the API no longer knows the branch (deleted, expired), the Studio
 * goes back to the main database.
 */
export const studioBranchInterceptor: HttpInterceptorFn = (request, next) => {
  const branches = inject(StudioBranchService);
  const branch = branches.current();

  if (branch === null || !followsStudioBranch(request.url)) {
    return next(request);
  }

  return next(request.clone({ setHeaders: { [STUDIO_BRANCH_HEADER]: branch } })).pipe(
    tap({
      error: (error: unknown) => {
        const code = error instanceof HttpErrorResponse ? (error.error as { code?: unknown } | null)?.code : null;
        if (code === 'branch_not_found' && branches.current() === branch) {
          branches.select(null);
        }
      }
    })
  );
};
