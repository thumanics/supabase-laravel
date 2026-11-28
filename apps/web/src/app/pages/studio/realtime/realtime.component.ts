import { Clipboard } from '@angular/cdk/clipboard';
import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import {
  OutboxStats,
  REALTIME_EVENTS,
  RealtimeAdminService,
  RealtimeEvent,
  RealtimeKey,
  RealtimePublication,
  RealtimeVisibility,
  parseColumns
} from './realtime-admin.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › realtime (https://supabase.com/docs/guides/realtime/postgres-changes):
 * the published tables (those of config/realtime.php are read-only, the
 * others are added and removed here), the outbox, the subscribers per
 * table and the open rooms.
 */
@Component({
  selector: 'vex-studio-realtime',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    ReactiveFormsModule,
    MatButtonModule,
    MatCheckboxModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './realtime.component.html'
})
export class RealtimeComponent implements OnInit {
  private readonly realtime = inject(RealtimeAdminService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly fb = inject(FormBuilder);
  private readonly clipboard = inject(Clipboard);

  protected readonly events = REALTIME_EVENTS;

  readonly publications = signal<RealtimePublication[]>([]);
  readonly publishable = signal<string[]>([]);
  readonly rooms = signal<string[]>([]);
  readonly enabled = signal(true);
  readonly outbox = signal<OutboxStats | null>(null);
  /** Anon key of the tenant for supabase-js; null until read or when the read failed. */
  readonly realtimeKey = signal<RealtimeKey | null>(null);
  readonly keyRevealed = signal(false);
  readonly keyError = signal<OpsError | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  readonly saving = signal(false);
  /** Messages of the API for the add form, one per line. */
  readonly formErrors = signal<string[]>([]);
  /** Table an unpublication is running on. */
  readonly busy = signal<string | null>(null);

  readonly maskedKey = computed(() => {
    const key = this.realtimeKey()?.anon_key ?? '';
    return key === '' ? '' : `${key.slice(0, 8)}${'•'.repeat(24)}`;
  });

  /** The few lines that connect a stock supabase-js client to this project (the key is masked until revealed). */
  readonly snippet = computed(() => {
    const key = this.realtimeKey();
    return [
      "import { createClient } from '@supabase/supabase-js';",
      '',
      `const supabase = createClient('${key?.api_url ?? ''}', '${this.keyRevealed() ? (key?.anon_key ?? '') : '<anon key>'}');`,
      "supabase.channel('room').subscribe();",
      `// ${key?.websocket_url ?? ''}`
    ].join('\n');
  });

  readonly subscribers = computed(() => this.publications().reduce((sum, row) => sum + row.subscribers, 0));

  readonly form = this.fb.nonNullable.group({
    table: '',
    insert: true,
    update: true,
    delete: true,
    visibility: 'row' as RealtimeVisibility,
    hidden: ''
  });

  private request = 0;

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    const request = ++this.request;
    this.loading.set(true);
    const [publications, outbox, key] = await Promise.all([
      this.realtime.publications(),
      this.realtime.outbox(),
      this.realtime.key()
    ]);
    if (request !== this.request) {
      return;
    }
    this.error.set(publications.error ?? outbox.error);
    if (publications.data) {
      this.publications.set(publications.data.items);
      this.publishable.set(publications.data.publishable);
      this.rooms.set(publications.data.rooms);
      this.enabled.set(publications.data.enabled);
    }
    this.outbox.set(outbox.data);
    this.realtimeKey.set(key.data);
    this.keyError.set(key.error);
    this.loading.set(false);
  }

  selectedEvents(): RealtimeEvent[] {
    const value = this.form.getRawValue();
    return REALTIME_EVENTS.filter((event) => value[event]);
  }

  canPublish(): boolean {
    return this.form.controls.table.value !== '' && this.selectedEvents().length > 0 && !this.saving();
  }

  async publish(): Promise<void> {
    if (!this.canPublish()) {
      return;
    }
    const { table, visibility, hidden } = this.form.getRawValue();
    this.saving.set(true);
    this.formErrors.set([]);
    const { error } = await this.realtime.publish({
      table,
      events: this.selectedEvents(),
      visibility,
      hidden: parseColumns(hidden)
    });
    this.saving.set(false);
    if (error) {
      this.formErrors.set(error.details ? Object.values(error.details).flat() : [error.message]);
      return;
    }
    this.form.reset();
    this.notify('studio_realtime.published', { table });
    await this.load();
  }

  async unpublish(row: RealtimePublication): Promise<void> {
    if (row.read_only) {
      return;
    }
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_realtime.unpublish_confirm', { table: row.table }) }
        })
        .afterClosed()
    );
    if (!confirmed) {
      return;
    }
    this.busy.set(row.table);
    const { error } = await this.realtime.unpublish(row.table);
    this.busy.set(null);
    if (error) {
      this.notify('studio_ops.common.error', {}, error);
      return;
    }
    this.notify('studio_realtime.unpublished', { table: row.table });
    await this.load();
  }

  toggleKey(): void {
    this.keyRevealed.update((revealed) => !revealed);
  }

  /** Copies the full key, the websocket URL or the full snippet, whatever is masked on screen. */
  copy(what: 'anon_key' | 'websocket_url' | 'snippet'): void {
    const key = this.realtimeKey();
    const value =
      what === 'snippet' ? this.snippet().replace('<anon key>', key?.anon_key ?? '<anon key>') : (key?.[what] ?? '');
    const copied = value !== '' && this.clipboard.copy(value);
    this.notify(copied ? 'studio_realtime.key.copied' : 'studio_realtime.key.copy_failed');
  }

  /** The trigger captures exactly the declared events. */
  inSync(row: RealtimePublication): boolean {
    return row.trigger_events !== null && row.trigger_events.join() === row.events.join();
  }

  private notify(key: string, params: Record<string, unknown> = {}, error?: OpsError): void {
    const message = this.translate.instant(key, params);
    this.snackbar.open(error ? `${message} ${error.message}` : message, undefined, { duration: 4000 });
  }
}
