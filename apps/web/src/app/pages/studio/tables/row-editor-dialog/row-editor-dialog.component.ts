import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  signal
} from '@angular/core';
import { FormControl, FormRecord, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import {
  CellInputError,
  columnKind,
  parseCellInput,
  toCellInput
} from '../column-kind';
import { ErrorMessage, restErrorMessage } from '../rest-error-message';
import {
  ColumnKind,
  ExposedColumn,
  ExposedTable,
  GridRow
} from '../studio-tables.model';
import { StudioTablesService } from '../studio-tables.service';

export interface RowEditorDialogData {
  table: ExposedTable;
  /** The row to update; null to insert. */
  row: GridRow | null;
}

type Widget = 'bool' | 'enum' | 'textarea' | 'date' | 'input';

interface EditorField {
  column: ExposedColumn;
  kind: ColumnKind;
  widget: Widget;
  control: FormControl<string>;
}

/**
 * Insert or update one row of an exposed table, one input per column the
 * Data API accepts (`writable`, minus the keys that only serve upserts).
 * Only the inputs the user touched are sent: an untouched column keeps its
 * value (update) or takes its database default (insert). The request goes
 * through `StudioTablesService`, i.e. /rest/v1 under the caller's RLS role;
 * a refusal stays in the dialog with its message.
 */
@Component({
  selector: 'vex-studio-row-editor-dialog',
  imports: [
    ReactiveFormsModule,
    MatDialogModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatProgressBarModule,
    TranslateModule
  ],
  templateUrl: './row-editor-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class RowEditorDialogComponent {
  private readonly dialogRef =
    inject<MatDialogRef<RowEditorDialogComponent, boolean>>(MatDialogRef);
  private readonly service = inject(StudioTablesService);
  readonly data = inject<RowEditorDialogData>(MAT_DIALOG_DATA);

  readonly isUpdate = this.data.row !== null;
  readonly fields: EditorField[] = this.data.table.columns
    .filter((column) => column.writable && !column.upsert_only && !column.generated)
    .map((column) => this.field(column));
  readonly form = new FormRecord<FormControl<string>>(
    Object.fromEntries(this.fields.map((field) => [field.column.name, field.control]))
  );
  /** Key of the edited row, shown read-only. */
  readonly keyLabel = this.data.table.primary_key
    .map((name) => `${name} = ${String(this.data.row?.[name] ?? '')}`)
    .join(', ');

  readonly saving = signal(false);
  readonly error = signal<ErrorMessage | null>(null);
  readonly invalid = signal<Record<string, string>>({});
  readonly hasInvalid = computed(() => Object.keys(this.invalid()).length > 0);

  save(): void {
    const values: GridRow = {};
    const invalid: Record<string, string> = {};
    for (const field of this.fields) {
      if (!field.control.dirty) {
        continue;
      }
      try {
        values[field.column.name] = parseCellInput(
          field.control.value,
          field.kind,
          field.column
        );
      } catch (error) {
        invalid[field.column.name] =
          error instanceof CellInputError ? error.reason : 'json';
      }
    }
    this.invalid.set(invalid);
    this.error.set(null);
    if (Object.keys(invalid).length > 0) {
      return;
    }
    if (Object.keys(values).length === 0) {
      if (this.isUpdate) {
        this.dialogRef.close(false);
      } else {
        this.error.set({ key: 'studio_tables.editor.errors.empty' });
      }
      return;
    }

    let request: ReturnType<StudioTablesService['insert']>;
    try {
      request = this.data.row
        ? this.service.update(this.data.table, this.data.row, values)
        : this.service.insert(this.data.table, values);
    } catch {
      // The row could not be targeted (no readable key value).
      this.error.set({ key: 'studio_tables.errors.generic' });
      return;
    }
    this.saving.set(true);
    request.subscribe((response) => {
      this.saving.set(false);
      if (response.error) {
        this.error.set(restErrorMessage(response.error, response.status));
      } else if (this.isUpdate && (response.data ?? []).length === 0) {
        // 200 with no row: a policy hides the row from this role's UPDATE.
        this.error.set({ key: 'studio_tables.errors.no_row_affected' });
      } else {
        this.dialogRef.close(true);
      }
    });
  }

  cancel(): void {
    this.dialogRef.close(false);
  }

  private field(column: ExposedColumn): EditorField {
    const kind = columnKind(column);
    const initial = this.data.row
      ? toCellInput(this.data.row[column.name], kind)
      : '';
    return {
      column,
      kind,
      widget: widget(column, kind),
      control: new FormControl(initial, { nonNullable: true })
    };
  }
}

function widget(column: ExposedColumn, kind: ColumnKind): Widget {
  if (kind === 'bool') {
    return 'bool';
  }
  if (kind === 'json' || column.type === 'text') {
    return 'textarea';
  }
  if (kind === 'text' && column.enum_values.length > 0) {
    return 'enum';
  }
  if (column.type === 'date') {
    return 'date';
  }
  return 'input';
}
