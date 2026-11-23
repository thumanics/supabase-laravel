import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, FormRecord, ReactiveFormsModule } from '@angular/forms';
import { MatAutocompleteModule } from '@angular/material/autocomplete';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { Subject, debounceTime, map, switchMap } from 'rxjs';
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
  ForeignKeyOption,
  ForeignKeyTarget,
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
 *
 * A foreign key column whose target is exposed gets a selector: typing
 * searches the rows of the target (through /rest/v1, so under the caller's
 * policies) and picking one writes its key. A bare id can still be typed.
 */
@Component({
  selector: 'vex-studio-row-editor-dialog',
  imports: [
    ReactiveFormsModule,
    MatAutocompleteModule,
    MatDialogModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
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

  /** Foreign key columns of the table that get the selector, by column name. */
  readonly foreignKeys = signal<Record<string, ForeignKeyTarget>>({});
  /** Rows proposed for each foreign key column. */
  readonly foreignOptions = signal<Record<string, ForeignKeyOption[]>>({});
  private readonly foreignSearch$ = new Subject<{ column: string; target: ForeignKeyTarget; term: string }>();

  constructor() {
    this.service
      .foreignKeys(this.data.table)
      .pipe(takeUntilDestroyed())
      .subscribe((targets) => this.foreignKeys.set(targets));

    this.foreignSearch$
      .pipe(
        debounceTime(250),
        switchMap((search) =>
          this.service.lookup(search.target, search.term).pipe(map((options) => ({ column: search.column, options })))
        ),
        takeUntilDestroyed()
      )
      .subscribe(({ column, options }) => this.foreignOptions.update((all) => ({ ...all, [column]: options })));
  }

  /** Asks for the rows of the target that match what is typed (all of them when empty). */
  searchForeign(column: string, target: ForeignKeyTarget, term: string): void {
    this.foreignSearch$.next({ column, target, term });
  }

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
