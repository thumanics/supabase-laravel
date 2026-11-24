import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { formatDate } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ChangeDetectorRef,
  computed,
  LOCALE_ID,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatChipsModule } from '@angular/material/chips';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatPaginatorModule, PageEvent } from '@angular/material/paginator';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatSortModule, Sort } from '@angular/material/sort';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { ActivatedRoute, Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Subject, debounceTime, switchMap } from 'rxjs';
import { ConfirmDialogComponent } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { columnKind, formatCell, toCsv } from './column-kind';
import { PoliciesDialogComponent } from './policies-dialog/policies-dialog.component';
import { ErrorMessage, restErrorMessage } from './rest-error-message';
import {
  RowEditorDialogComponent,
  RowEditorDialogData
} from './row-editor-dialog/row-editor-dialog.component';
import {
  ColumnKind,
  ExposedColumn,
  ExposedTable,
  GRID_FILTER_OPERATORS,
  GridFilter,
  GridFilterOperator,
  GridQuery,
  GridRow
} from './studio-tables.model';
import { StudioTablesService } from './studio-tables.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { PageTab, PageTabsComponent } from '../../../shared/page-tabs/page-tabs.component';
import { tabQuery } from '../../../shared/tab-query/tab-query';
import { SchemaDiagramComponent } from './schema/schema-diagram.component';

interface GridColumn {
  column: ExposedColumn;
  kind: ColumnKind;
}

const ACTIONS_COLUMN = '__actions';
const DEFAULT_PAGE_SIZE = 25;

/**
 * Studio table editor: a generic grid over every table exposed by
 * /rest/v1, the counterpart of Supabase Studio's Table Editor
 * (https://supabase.com/docs/guides/database/tables).
 *
 * The shared `vex-dynamic-data-table` is not reused: it is driven by Formly
 * fields and translated labels and special-cases the application's own
 * resources, while this grid takes its columns from the database catalogue
 * and types its cells from the PostgreSQL type.
 */
@Component({
  selector: 'vex-studio-tables',
  imports: [
    BranchSwitcherComponent,
    PageToolbarComponent,
    PageTabsComponent,
    SchemaDiagramComponent,
    FormsModule,
    MatButtonModule,
    MatChipsModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    MatPaginatorModule,
    MatSelectModule,
    MatSortModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './studio-tables.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class StudioTablesComponent {
  private readonly service = inject(StudioTablesService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly locale = inject(LOCALE_ID);

  /** `?tab=data` (the grid, by default) or `?tab=schema` (the diagram of the tables and their relations). */
  readonly tabs = tabQuery(() => ['data', 'schema']);
  readonly pageTabs: PageTab[] = [
    { key: 'data', label: 'studio_tables.tabs.data', blank: true },
    { key: 'schema', label: 'studio_tables.tabs.schema' }
  ];

  readonly operators = GRID_FILTER_OPERATORS;
  private readonly allPageSizes = [10, 25, 50, 100];
  /**
   * Largest page the API returns for the current table, once observed: a
   * resource controller may cap it (20 rows for `users`). The grid then
   * pages by that size, otherwise the rows past the cap would be skipped.
   */
  readonly serverCap = signal<number | null>(null);
  readonly pageSizes = computed(() => {
    const cap = this.serverCap();
    return cap === null ? this.allPageSizes : [...this.allPageSizes.filter((size) => size < cap), cap];
  });
  /** Page size the user asked for, restored when another table opens. */
  private preferredPageSize = DEFAULT_PAGE_SIZE;
  private readonly searchTyped$ = new Subject<void>();
  readonly actionsColumn = ACTIONS_COLUMN;

  readonly tables = signal<ExposedTable[]>([]);
  readonly catalogueLoading = signal(true);
  readonly catalogueError = signal<string | null>(null);

  readonly table = signal<ExposedTable | null>(null);
  readonly rows = signal<GridRow[]>([]);
  readonly count = signal<number | null>(null);
  readonly loading = signal(false);
  readonly error = signal<ErrorMessage | null>(null);
  readonly query = signal<GridQuery>(emptyQuery());

  /** Text typed above the table list: narrows the list, nothing is fetched. */
  readonly tableFilter = signal('');
  readonly visibleTables = computed(() => {
    const needle = this.tableFilter().trim().toLowerCase();
    return needle
      ? this.tables().filter((table) => table.name.toLowerCase().includes(needle))
      : this.tables();
  });
  /** The "add a filter" row stays folded until asked for. */
  readonly filtersOpen = signal(false);

  readonly columns = computed<GridColumn[]>(() =>
    (this.table()?.columns ?? []).map((column) => ({
      column,
      kind: columnKind(column)
    }))
  );
  readonly filterableColumns = computed(() =>
    (this.table()?.columns ?? []).filter((column) => column.filterable)
  );
  /** Rows can only be targeted through a primary key the grid can read. */
  readonly editable = computed(() => {
    const table = this.table();
    return (
      !!table &&
      table.primary_key.length > 0 &&
      table.primary_key.every((name) =>
        table.columns.some((column) => column.name === name)
      )
    );
  });
  readonly displayedColumns = computed(() => [
    ...this.columns().map((entry) => entry.column.name),
    ...(this.editable() ? [ACTIONS_COLUMN] : [])
  ]);

  // Draft of the "add a filter" row and of the search box.
  filterColumn = '';
  filterOperator: GridFilterOperator = 'eq';
  filterValue = '';
  searchText = '';

  /** Each emission loads a page; a newer one cancels the request in flight. */
  private readonly reload$ = new Subject<void>();

  constructor() {
    this.reload$
      .pipe(
        switchMap(() => {
          this.loading.set(true);
          this.error.set(null);
          return this.service.rows(this.table() as ExposedTable, this.query());
        }),
        takeUntilDestroyed()
      )
      .subscribe((response) => {
        this.loading.set(false);
        if (response.status === 416 && this.query().page > 0) {
          // The page no longer exists (rows deleted since): step back
          // instead of leaving a grid the paginator cannot leave.
          this.query.update((query) => ({ ...query, page: query.page - 1 }));
          this.reload$.next();
          return;
        }
        if (response.error) {
          this.rows.set([]);
          this.count.set(null);
          this.error.set(restErrorMessage(response.error, response.status));
        } else {
          const rows = response.data ?? [];
          const { page, pageSize } = this.query();
          const total = response.count;
          if (
            response.status === 206 &&
            rows.length > 0 &&
            rows.length < pageSize &&
            total !== null &&
            page * pageSize + rows.length < total
          ) {
            // Partial content (206) with fewer rows than asked although more
            // remain: the API caps the page. Page by that size from now on, at the same offset.
            const cap = rows.length;
            this.serverCap.set(cap);
            this.query.update((query) => ({ ...query, pageSize: cap, page: Math.floor((page * pageSize) / cap) }));
          }
          this.rows.set(rows);
          this.count.set(total);
        }
      });

    this.searchTyped$.pipe(debounceTime(350), takeUntilDestroyed()).subscribe(() => this.applySearch());


    this.service
      .tables()
      .pipe(takeUntilDestroyed())
      .subscribe({
        next: (tables) => {
          this.tables.set(tables);
          this.catalogueLoading.set(false);
          const wanted = this.route.snapshot.queryParamMap.get('table');
          const initial = tables.find((table) => table.name === wanted) ?? tables[0];
          if (initial) {
            this.selectTable(initial.name);
          }
        },
        error: (error: HttpErrorResponse) => {
          this.catalogueLoading.set(false);
          this.catalogueError.set(
            error.status === 403
              ? 'studio_tables.errors.admin_only'
              : 'studio_tables.errors.catalogue'
          );
        }
      });
  }

  selectTable(name: string): void {
    const table = this.tables().find((candidate) => candidate.name === name);
    if (!table) {
      return;
    }
    this.table.set(table);
    this.rows.set([]);
    this.count.set(null);
    this.serverCap.set(null);
    this.query.set(emptyQuery(this.preferredPageSize));
    this.searchText = '';
    this.resetFilterDraft();
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { table: table.name },
      queryParamsHandling: 'merge',
      replaceUrl: true
    });
    this.refresh();
  }

  /**
   * The schema designer changed a table: the catalogue of the grid is read
   * again (a column added to an exposed table shows up without a reload).
   */
  onSchemaChanged(): void {
    this.service.relations(true);
    this.service
      .tables(true)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (tables) => {
          this.tables.set(tables);
          const current = tables.find((table) => table.name === this.table()?.name);
          if (current) {
            this.table.set(current);
          }
        },
        // The diagram already shows the change; the grid keeps what it had.
        error: () => undefined
      });
  }

  refresh(): void {
    if (this.table()) {
      this.reload$.next();
    }
  }

  onPage(event: PageEvent): void {
    if (event.pageSize !== this.query().pageSize) {
      this.preferredPageSize = event.pageSize;
    }
    this.patch({ page: event.pageIndex, pageSize: event.pageSize });
  }

  onSort(sort: Sort): void {
    this.patch({
      page: 0,
      sort: sort.direction ? { column: sort.active, direction: sort.direction } : null
    });
  }

  /** "Sort" menu: same cycle as a click on the column header. */
  sortBy(column: string): void {
    const current = this.query().sort;
    const direction =
      current?.column !== column ? 'asc' : current.direction === 'asc' ? 'desc' : '';
    this.onSort({ active: column, direction });
  }

  /**
   * A date cell in the reader's locale. The value is an ISO date, or what a
   * resource controller formatted itself ("20/05/2020" for `users.birthday`):
   * a text the date pipe cannot read is shown as it is instead of throwing,
   * which used to stop the rendering of the whole grid.
   */
  dateCell(value: unknown, type: string): string {
    if (value === null || value === undefined || value === '') {
      return '';
    }
    const text = String(value);
    const dayFirst = /^(\d{2})\/(\d{2})\/(\d{4})(.*)$/.exec(text);
    const readable = dayFirst ? `${dayFirst[3]}-${dayFirst[2]}-${dayFirst[1]}${dayFirst[4].replace(' ', 'T')}` : text;
    const date = new Date(readable);
    if (Number.isNaN(date.getTime())) {
      return text;
    }
    return formatDate(dayFirst && !dayFirst[4] ? readable : date, type === 'date' ? 'mediumDate' : 'medium', this.locale);
  }

  /** Typing in the search box filters after a short pause (Enter: at once). */
  searchChanged(): void {
    this.searchTyped$.next();
  }

  applySearch(): void {
    if (this.searchText.trim() === this.query().search) {
      return;
    }
    this.patch({ page: 0, search: this.searchText.trim() });
  }

  needsValue(operator: GridFilterOperator): boolean {
    return operator !== 'is_null' && operator !== 'is_not_null';
  }

  canAddFilter(): boolean {
    return (
      this.filterColumn !== '' &&
      (!this.needsValue(this.filterOperator) || this.filterValue !== '')
    );
  }

  addFilter(): void {
    if (!this.canAddFilter()) {
      return;
    }
    const filter: GridFilter = {
      column: this.filterColumn,
      operator: this.filterOperator,
      value: this.needsValue(this.filterOperator) ? this.filterValue : ''
    };
    this.patch({ page: 0, filters: [...this.query().filters, filter] });
    this.resetFilterDraft();
  }

  removeFilter(index: number): void {
    this.patch({
      page: 0,
      filters: this.query().filters.filter((_, position) => position !== index)
    });
  }

  cell(row: GridRow, entry: GridColumn): string {
    return formatCell(row[entry.column.name], entry.kind);
  }

  isNull(row: GridRow, entry: GridColumn): boolean {
    const value = row[entry.column.name];
    return value === null || value === undefined;
  }

  openEditor(row: GridRow | null): void {
    const table = this.table();
    if (!table) {
      return;
    }
    this.dialog
      .open<RowEditorDialogComponent, RowEditorDialogData, boolean>(
        RowEditorDialogComponent,
        { data: { table, row }, width: '560px', maxWidth: '95vw' }
      )
      .afterClosed()
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe((saved) => {
        if (saved) {
          this.notify(row ? 'studio_tables.messages.updated' : 'studio_tables.messages.inserted');
          this.refresh();
        }
      });
  }

  confirmDelete(row: GridRow): void {
    const table = this.table();
    if (!table) {
      return;
    }
    this.dialog
      .open(ConfirmDialogComponent, {
        data: {
          title: this.translate.instant('studio_tables.delete.title'),
          message: this.translate.instant('studio_tables.delete.message', {
            table: table.name,
            key: table.primary_key.map((name) => `${name} = ${String(row[name])}`).join(', ')
          })
        }
      })
      .afterClosed()
      .pipe(
        switchMap((confirmed) => (confirmed ? this.service.delete(table, row) : [])),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe({
        next: (response) => {
          if (response.error) {
            this.error.set(restErrorMessage(response.error, response.status));
          } else if ((response.data ?? []).length === 0) {
            // 200 with no row: a policy hides the row from this role's DELETE.
            this.error.set({ key: 'studio_tables.errors.no_row_affected' });
          } else {
            this.notify('studio_tables.messages.deleted');
            if (this.rows().length === 1 && this.query().page > 0) {
              // Last row of the page: the page itself is gone.
              this.query.update((query) => ({ ...query, page: query.page - 1 }));
            }
            this.refresh();
          }
        },
        // The row could not be targeted (no readable key value).
        error: () => this.error.set({ key: 'studio_tables.errors.generic' })
      });
  }

  openPolicies(): void {
    const table = this.table();
    if (table) {
      this.dialog.open(PoliciesDialogComponent, {
        data: table,
        width: '640px',
        maxWidth: '95vw'
      });
    }
  }

  /** CSV of the rows on screen (current page, current filters). */
  exportCsv(): void {
    const table = this.table();
    if (!table) {
      return;
    }
    const csv = toCsv(
      this.rows(),
      this.columns().map((entry) => ({ name: entry.column.name, kind: entry.kind }))
    );
    // BOM: spreadsheets read the file as UTF-8.
    const url = URL.createObjectURL(
      new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' })
    );
    const link = document.createElement('a');
    link.href = url;
    link.download = `${table.name}-page-${this.query().page + 1}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

  private patch(change: Partial<GridQuery>): void {
    this.query.update((query) => ({ ...query, ...change }));
    this.refresh();
  }

  private resetFilterDraft(): void {
    this.filterColumn = '';
    this.filterOperator = 'eq';
    this.filterValue = '';
  }

  private notify(key: string): void {
    this.snackBar.open(this.translate.instant(key), undefined, { duration: 3000 });
  }
}

function emptyQuery(pageSize = DEFAULT_PAGE_SIZE): GridQuery {
  return { page: 0, pageSize, sort: null, filters: [], search: '' };
}
