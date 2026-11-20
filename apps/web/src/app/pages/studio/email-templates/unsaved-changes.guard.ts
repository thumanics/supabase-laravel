import { inject } from '@angular/core';
import { CanDeactivateFn } from '@angular/router';
import { MatDialog } from '@angular/material/dialog';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';

/** A screen that knows whether it holds changes that were not saved. */
export interface HasUnsavedChanges {
  hasUnsavedChanges(): boolean;
}

/**
 * Asks before leaving a screen with unsaved changes (route change, language
 * tab). A reload or a closed tab is covered by the screen's `beforeunload`.
 */
export const unsavedChangesGuard: CanDeactivateFn<HasUnsavedChanges> = async (component) => {
  if (!component.hasUnsavedChanges()) {
    return true;
  }
  const translate = inject(TranslateService);
  const confirmed = await firstValueFrom(
    inject(MatDialog)
      .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
        data: { message: translate.instant('studio_email_templates.unsaved') }
      })
      .afterClosed()
  );
  return confirmed === true;
};
