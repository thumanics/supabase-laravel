import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { TranslateModule } from '@ngx-translate/core';

export interface OpsDetailRow {
  /** Translation key. */
  label: string;
  value: string | number | null | undefined;
}

export interface OpsDetailBlock {
  /** Translation key. */
  label: string;
  /** Text shown as is, anything else as indented JSON. */
  content: unknown;
}

export interface OpsDetailData {
  title: string;
  rows: OpsDetailRow[];
  /** Long contents (error, output, payload), each in its own block. */
  blocks?: OpsDetailBlock[];
}

/** Text of a detail block: a string as is, anything else as indented JSON. */
export function blockText(content: unknown): string {
  if (typeof content === 'string') {
    return content;
  }
  try {
    return JSON.stringify(content, null, 2) ?? '';
  } catch {
    return String(content);
  }
}

/**
 * Read-only detail of a journal line, a job, a run or a delivery: a
 * definition list and the long contents in scrollable blocks.
 */
@Component({
  selector: 'vex-ops-detail-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatDialogModule, MatButtonModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ data.title }}</h2>
    <mat-dialog-content>
      <dl class="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
        @for (row of data.rows; track row.label) {
          <dt class="text-secondary">{{ row.label | translate }}</dt>
          <dd class="m-0 break-all">{{ row.value ?? '—' }}</dd>
        }
      </dl>
      @for (block of blocks; track block.label) {
        <h3 class="text-sm font-medium mt-4 mb-1">{{ block.label | translate }}</h3>
        <pre class="text-xs bg-app-bar rounded p-3 overflow-auto max-h-64 whitespace-pre-wrap">{{ block.text }}</pre>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button mat-dialog-close type="button">{{ 'studio_ops.common.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class OpsDetailDialogComponent {
  protected readonly data = inject<OpsDetailData>(MAT_DIALOG_DATA);

  /** Empty blocks (no error, no output) are not shown. */
  protected readonly blocks = (this.data.blocks ?? [])
    .filter((block) => block.content !== null && block.content !== undefined && block.content !== '')
    .map((block) => ({ label: block.label, text: blockText(block.content) }));
}
