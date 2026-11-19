import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { TranslateModule } from '@ngx-translate/core';
import { ConnectionAction, ConnectionItem, shortQuery } from './connections.service';

export interface ConnectionKillDialogData {
  action: ConnectionAction;
  item: ConnectionItem;
}

/**
 * Confirmation before a query is cancelled or a connection terminated: who
 * it is, what it runs (the first 200 characters, as text) and what happens.
 * Closes with `true` only when confirmed; the page then calls the API.
 */
@Component({
  selector: 'vex-connection-kill-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatDialogModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'studio_connections.confirm.title_' + data.action | translate }}</h2>
    <mat-dialog-content class="flex flex-col gap-3">
      <p class="m-0 font-medium" data-testid="kill-confirm-who">
        {{
          'studio_connections.confirm.who'
            | translate: { pid: data.item.pid, user: data.item.user ?? '—', application: data.item.application_name || '—' }
        }}
      </p>
      @if (query) {
        <pre class="m-0 text-xs whitespace-pre-wrap break-all" data-testid="kill-confirm-query">{{ query }}</pre>
      }
      <p class="m-0 text-sm" role="alert" data-testid="kill-confirm-effect">
        {{ 'studio_connections.confirm.effect_' + data.action | translate }}
      </p>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" mat-dialog-close data-testid="kill-confirm-cancel">
        {{ 'studio_ops.common.cancel' | translate }}
      </button>
      <button mat-flat-button color="warn" type="button" data-testid="kill-confirm" [mat-dialog-close]="true" cdkFocusInitial>
        {{ 'studio_connections.confirm.submit_' + data.action | translate }}
      </button>
    </mat-dialog-actions>
  `
})
export class ConnectionKillDialogComponent {
  protected readonly data = inject<ConnectionKillDialogData>(MAT_DIALOG_DATA);
  protected readonly query = shortQuery(this.data.item.query, 200);
}
