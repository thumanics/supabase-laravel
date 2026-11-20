import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { VectorAdminService, VectorMatch, VectorStatus, VectorTable, coverage } from './vector-admin.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** At most this many columns of a result are shown, similarity apart. */
const RESULT_COLUMNS = 5;

/**
 * Studio › vectors (https://supabase.com/docs/guides/ai): pgvector,
 * embedding provider and the tables of config/vector.php (read-only),
 * re-indexing of a table through the queue and a semantic search try-out.
 */
@Component({
  selector: 'vex-studio-vector',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './vector.component.html'
})
export class VectorComponent implements OnInit {
  private readonly vector = inject(VectorAdminService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly fb = inject(FormBuilder);

  protected readonly coverage = coverage;

  readonly status = signal<VectorStatus | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** Table a re-indexing is being queued for. */
  readonly busy = signal<string | null>(null);

  readonly searching = signal(false);
  readonly searchError = signal<string | null>(null);
  /** null until a search ran. */
  readonly results = signal<VectorMatch[] | null>(null);

  readonly searchable = computed(() => (this.status()?.tables ?? []).filter((table) => table.searchable));
  /** Re-indexing needs the extension and the package enabled. */
  readonly canReindex = computed(() => {
    const status = this.status();
    return status !== null && status.enabled && status.extension.installed;
  });
  readonly resultColumns = computed(() => {
    const first = this.results()?.[0];
    if (!first) {
      return [];
    }
    const hidden = new Set<string>(['similarity']);
    for (const table of this.status()?.tables ?? []) {
      hidden.add(table.column);
      hidden.add(table.hash_column);
    }
    return Object.keys(first)
      .filter((key) => !hidden.has(key))
      .slice(0, RESULT_COLUMNS);
  });

  readonly search = this.fb.nonNullable.group({
    table: ['', Validators.required],
    query: ['', [Validators.required, Validators.maxLength(2000)]],
    count: [5, [Validators.required, Validators.min(1), Validators.max(50)]]
  });

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.vector.status();
    this.error.set(error);
    this.status.set(data);
    this.loading.set(false);

    const tables = this.searchable();
    if (tables.length > 0 && this.search.controls.table.value === '') {
      this.search.controls.table.setValue(tables[0].table);
    }
  }

  async reindex(table: VectorTable): Promise<void> {
    if (!this.canReindex() || !table.column_exists) {
      return;
    }
    this.busy.set(table.table);
    const { data, error } = await this.vector.reindex(table.table, true);
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', {}, error);
      return;
    }
    this.notify('studio_vector.reindex_queued', { count: data?.queued ?? 0, table: table.table });
  }

  async runSearch(): Promise<void> {
    if (this.search.invalid) {
      this.search.markAllAsTouched();
      return;
    }
    const { table, query, count } = this.search.getRawValue();
    this.searching.set(true);
    this.searchError.set(null);
    const { data, error } = await this.vector.match(table, query.trim(), count);
    this.searching.set(false);
    this.searchError.set(error?.message ?? null);
    this.results.set(error ? null : (data ?? []));
  }

  cell(row: VectorMatch, key: string): string {
    const value = row[key];
    if (value === null || value === undefined) {
      return '—';
    }
    const text = typeof value === 'object' ? JSON.stringify(value) : String(value);
    return text.length > 120 ? `${text.slice(0, 120)}…` : text;
  }

  similarity(row: VectorMatch): string {
    return typeof row.similarity === 'number' ? row.similarity.toFixed(3) : '—';
  }

  private notify(key: string, params: Record<string, unknown> = {}, error?: OpsError): void {
    const message = this.translate.instant(key, params);
    this.snackbar.open(error ? `${message} ${error.message}` : message, undefined, { duration: 4000 });
  }
}
