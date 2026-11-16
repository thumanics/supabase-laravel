import { Injectable, inject } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import { ReauthDialogComponent } from 'src/app/pages/studio/users/reauth-dialog/reauth-dialog.component';

/** Any `{ data, error }` result whose error carries a machine code (AuthResult, OpsResult). */
interface CodedResult {
  error: { code: string } | null;
}

/**
 * Recent authentication for the actions guarded by `auth.reauth`
 * (packages/auth): when the API answers `reauthentication_required`, the
 * password is asked once (the dialog of the studio "users" screens) and
 * the action is retried.
 *
 *   const { error } = await reauth.run(() => auth.passkeys.remove(id));
 */
@Injectable({ providedIn: 'root' })
export class ReauthService {
  private readonly dialog = inject(MatDialog);

  async run<R extends CodedResult>(action: () => Promise<R>): Promise<R> {
    const first = await action();
    if (first.error?.code !== 'reauthentication_required') {
      return first;
    }
    const ref = this.dialog.open<ReauthDialogComponent, void, boolean>(ReauthDialogComponent, {
      width: '420px',
      maxWidth: '95vw'
    });
    if ((await firstValueFrom(ref.afterClosed())) !== true) {
      return first;
    }
    return action();
  }
}
