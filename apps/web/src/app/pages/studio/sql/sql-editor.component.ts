import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, runOps } from '../ops/ops-http';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { AiAssistantButtonComponent } from '../ai-assistant/ai-assistant-button.component';
import { AiProposal } from '../ai-assistant/ai-assistant.service';

/** Answer of POST /api/studio/sql. */
export interface SqlResult {
  columns: string[];
  rows: unknown[][];
  row_count: number;
  truncated: boolean;
  /** Rows changed by a statement without a result set. */
  affected: number | null;
  read_only: boolean;
  duration_ms: number;
}

const HISTORY_KEY = 'studio_sql_last_query';

/**
 * Studio › SQL (`/index/studio/sql`, administrators): one statement at a
 * time, read only unless the API allows writes and the switch is on. The
 * API enforces the rules (read-only transaction, timeout, row cap, masked
 * secrets, audit); this screen only sends the text and shows the answer.
 */
@Component({
  selector: 'vex-sql-editor',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    BranchSwitcherComponent,
    AiAssistantButtonComponent,
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  templateUrl: './sql-editor.component.html'
})
export class SqlEditorComponent {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/studio/sql`;

  protected readonly query = new FormControl(this.remembered(), { nonNullable: true });
  protected readonly write = new FormControl(false, { nonNullable: true });
  protected readonly running = signal(false);
  protected readonly result = signal<SqlResult | null>(null);
  protected readonly failure = signal<string | null>(null);

  protected async run(): Promise<void> {
    const query = this.query.value.trim();
    if (query === '' || this.running()) {
      return;
    }
    this.running.set(true);
    this.failure.set(null);

    const { data, error } = await runOps(
      this.http.post<{ data: SqlResult }>(this.url, { query, write: this.write.value }),
      (body) => body.data
    );

    this.running.set(false);
    this.result.set(data);
    this.failure.set(error?.message ?? null);
    this.remember(query);
  }

  /** Puts a proposal of the assistant in the editor, read only: the administrator reviews it and runs it. */
  protected adopt(proposal: AiProposal): void {
    this.query.setValue(proposal.text);
    this.write.setValue(false);
    this.result.set(null);
    this.failure.set(null);
  }

  /** Ctrl + Enter (or ⌘ + Enter) runs the statement. */
  protected onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
      event.preventDefault();
      void this.run();
    }
  }

  protected cell(value: unknown): string {
    if (value === null || value === undefined) {
      return 'NULL';
    }
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
  }

  private remembered(): string {
    try {
      return localStorage.getItem(HISTORY_KEY) ?? 'select now();';
    } catch {
      return 'select now();';
    }
  }

  private remember(query: string): void {
    try {
      localStorage.setItem(HISTORY_KEY, query);
    } catch {
      // Private window: the last query is simply not kept.
    }
  }
}
