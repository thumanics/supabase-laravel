import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { OpsResult } from '../../ops/ops-http';
import {
  ColumnDefault,
  ColumnDraft,
  IDENTIFIER,
  SchemaColumn,
  SchemaSnapshot,
  SchemaTable,
  compatibleTypes,
  relationsOf
} from './schema.model';
import { SchemaChange, StudioSchemaService } from './studio-schema.service';

export type SchemaEditMode = 'table' | 'column' | 'rename' | 'relation';

export interface SchemaEditDialogData {
  mode: SchemaEditMode;
  snapshot: SchemaSnapshot;
  /** The table changed (every mode but `table`). */
  table?: SchemaTable;
  /** The column renamed (`rename`), or preselected (`relation`). */
  column?: string;
}

/** One column being typed: `defaultKind` is `none`, `literal` or the key of an expression. */
interface ColumnForm {
  name: string;
  type: string;
  nullable: boolean;
  defaultKind: string;
  defaultValue: string;
}

/**
 * The forms of the schema designer, one dialog per change: a new table, a
 * new column, a new name for a column, a new foreign key (the selector:
 * target table, then target column, then what a deletion does). Nothing is
 * typed as SQL. A refusal of the API stays in the dialog with its message;
 * the dialog closes with `true` once the change ran.
 */
@Component({
  selector: 'vex-studio-schema-edit-dialog',
  imports: [
    FormsModule,
    MatButtonModule,
    MatCheckboxModule,
    MatDialogModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    TranslateModule
  ],
  templateUrl: './schema-edit-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class SchemaEditDialogComponent {
  private readonly dialogRef = inject<MatDialogRef<SchemaEditDialogComponent, boolean>>(MatDialogRef);
  private readonly service = inject(StudioSchemaService);
  readonly data = inject<SchemaEditDialogData>(MAT_DIALOG_DATA);

  readonly mode = this.data.mode;
  readonly meta = this.data.snapshot.meta;
  readonly saving = signal(false);
  readonly error = signal<string | null>(null);

  // New table.
  readonly tableName = signal('');
  readonly primaryKey = signal(this.meta.primary_keys[0] ?? 'bigint');
  readonly createdAt = signal(true);
  /** The columns typed: the ones of a new table, or the single one of `column`. */
  readonly columns = signal<ColumnForm[]>(this.mode === 'column' ? [this.blankColumn()] : []);

  // Rename.
  readonly newName = signal(this.data.column ?? '');
  /** The foreign keys the renamed column takes part in: the change must be confirmed. */
  readonly renameRelations = relationsOf(
    this.data.snapshot.relations,
    this.data.table?.name ?? '',
    this.data.column ?? ''
  );
  readonly cascade = signal(false);

  // Foreign key selector.
  readonly sourceColumn = signal(this.data.column ?? '');
  readonly targetTable = signal('');
  readonly targetColumn = signal('');
  readonly onDelete = signal('restrict');
  readonly targetTables = this.data.snapshot.tables;
  /** Only a primary key or a unique column can be referenced. */
  readonly targetColumns = computed<SchemaColumn[]>(() =>
    (this.targetTables.find((table) => table.name === this.targetTable())?.columns ?? []).filter(
      (column) => column.primary_key || column.unique
    )
  );
  readonly source = computed(() => this.data.table?.columns.find((column) => column.name === this.sourceColumn()));
  readonly target = computed(() => this.targetColumns().find((column) => column.name === this.targetColumn()));
  /** Both ends chosen and of different types: the API would refuse it. */
  readonly typeMismatch = computed(() => {
    const source = this.source();
    const target = this.target();
    return !!source && !!target && !compatibleTypes(source.type, target.type);
  });
  /** "Set null" on a column that refuses null. */
  readonly setNullRefused = computed(() => this.onDelete() === 'set_null' && this.source()?.nullable === false);

  readonly valid = computed(() => {
    switch (this.mode) {
      case 'table':
        return IDENTIFIER.test(this.tableName()) && this.columns().every((column) => this.columnValid(column));
      case 'column':
        return this.columns().every((column) => this.columnValid(column));
      case 'rename':
        return (
          IDENTIFIER.test(this.newName()) &&
          this.newName() !== this.data.column &&
          (this.renameRelations.length === 0 || this.cascade())
        );
      case 'relation':
        return !!this.source() && !!this.target() && !this.typeMismatch() && !this.setNullRefused();
    }
  });

  /** The default expressions that suit a type. */
  expressionsFor(type: string): string[] {
    return Object.entries(this.meta.default_expressions)
      .filter(([, types]) => types.includes(type))
      .map(([key]) => key);
  }

  addColumn(): void {
    this.columns.update((columns) => [...columns, this.blankColumn()]);
  }

  removeColumn(index: number): void {
    this.columns.update((columns) => columns.filter((_, position) => position !== index));
  }

  patchColumn(index: number, change: Partial<ColumnForm>): void {
    this.columns.update((columns) =>
      columns.map((column, position) => {
        if (position !== index) {
          return column;
        }
        const next = { ...column, ...change };
        // A default chosen for another type does not follow the column to its new type.
        if (change.type !== undefined && next.defaultKind !== 'none' && next.defaultKind !== 'literal') {
          next.defaultKind = this.expressionsFor(next.type).includes(next.defaultKind) ? next.defaultKind : 'none';
        }
        return next;
      })
    );
  }

  selectTargetTable(name: string): void {
    this.targetTable.set(name);
    // The primary key is what a foreign key points at nearly every time.
    const candidates = this.targetColumns();
    this.targetColumn.set((candidates.find((column) => column.primary_key) ?? candidates[0])?.name ?? '');
    // A platform table (users...) is only referenced by its primary key, with
    // `cascade` or `set null` (the API refuses `restrict`): start from cascade.
    if (this.targetTables.find((table) => table.name === name)?.protected && !['cascade', 'set_null'].includes(this.onDelete())) {
      this.onDelete.set('cascade');
    }
  }

  async save(): Promise<void> {
    if (!this.valid() || this.saving()) {
      return;
    }
    this.saving.set(true);
    this.error.set(null);
    const { error } = await this.send();
    this.saving.set(false);
    if (error) {
      this.error.set(error.message);
      return;
    }
    this.dialogRef.close(true);
  }

  cancel(): void {
    this.dialogRef.close(false);
  }

  private send(): Promise<OpsResult<SchemaChange>> {
    const table = this.data.table?.name ?? '';
    switch (this.mode) {
      case 'table':
        return this.service.createTable({
          name: this.tableName(),
          primary_key: this.primaryKey(),
          created_at: this.createdAt(),
          columns: this.columns().map((column) => this.draft(column))
        });
      case 'column':
        return this.service.addColumn(table, this.draft(this.columns()[0]));
      case 'rename':
        return this.service.renameColumn(table, this.data.column ?? '', this.newName(), this.cascade());
      case 'relation':
        return this.service.addRelation(table, {
          column: this.sourceColumn(),
          foreign_table: this.targetTable(),
          foreign_column: this.targetColumn(),
          on_delete: this.onDelete()
        });
    }
  }

  private blankColumn(): ColumnForm {
    return { name: '', type: 'text', nullable: true, defaultKind: 'none', defaultValue: '' };
  }

  private columnValid(column: ColumnForm): boolean {
    return IDENTIFIER.test(column.name) && (column.defaultKind !== 'literal' || column.defaultValue !== '');
  }

  private draft(column: ColumnForm): ColumnDraft {
    let value: ColumnDefault = null;
    if (column.defaultKind === 'literal') {
      value = { kind: 'literal', value: column.defaultValue };
    } else if (column.defaultKind !== 'none') {
      value = { kind: 'expression', value: column.defaultKind };
    }
    return { name: column.name, type: column.type, nullable: column.nullable, default: value };
  }
}
