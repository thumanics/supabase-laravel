import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { failureText } from '../database-objects/database-objects.http';
import {
  PgTrigger,
  TRIGGER_EVENTS,
  TRIGGER_TIMINGS,
  TriggerEvent,
  TriggerInput,
  TriggerTiming,
  TriggersMeta,
  TriggersService
} from './triggers.service';

/**
 * Studio › Database › Triggers (`/index/studio/triggers`, administrators):
 * the triggers of the tables that are not the platform's. Enabling,
 * disabling, creating (table, events, timing and function are picked from
 * what the API lists) and dropping need the API to allow it
 * (STUDIO_TRIGGER_WRITES), which the screen learns from `meta.writable`.
 */
@Component({
  selector: 'vex-studio-triggers',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    BranchSwitcherComponent,
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './triggers.component.html'
})
export class TriggersComponent implements OnInit {
  private readonly api = inject(TriggersService);
  private readonly translate = inject(TranslateService);

  protected readonly triggers = signal<PgTrigger[]>([]);
  protected readonly meta = signal<TriggersMeta>({ tables: [], functions: [] });
  protected readonly writable = signal(false);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly adding = signal(false);
  protected readonly confirming = signal<number | null>(null);
  protected readonly timings = TRIGGER_TIMINGS;
  protected readonly events = TRIGGER_EVENTS;
  protected readonly search = new FormControl('', { nonNullable: true });
  private readonly term = signal('');

  protected readonly shown = computed(() => {
    const needle = this.term().trim().toLowerCase();
    return this.triggers().filter((entry) => needle === '' || `${entry.table} ${entry.name}`.toLowerCase().includes(needle));
  });

  protected readonly form = new FormGroup({
    table: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.pattern(/^[a-z_][a-z0-9_]{0,62}$/)] }),
    timing: new FormControl<TriggerTiming>('before', { nonNullable: true }),
    events: new FormControl<TriggerEvent[]>(['insert'], { nonNullable: true, validators: [Validators.required] }),
    orientation: new FormControl<'row' | 'statement'>('row', { nonNullable: true }),
    function: new FormControl('', { nonNullable: true, validators: [Validators.required] })
  });

  constructor() {
    this.search.valueChanges.subscribe((value) => this.term.set(value));
  }

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list();
    this.loading.set(false);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    if (data) {
      this.triggers.set(data.data);
      this.meta.set({ tables: data.meta.tables, functions: data.meta.functions });
      this.writable.set(data.meta.writable);
    }
  }

  protected startAdd(): void {
    this.form.reset({ table: '', name: '', timing: 'before', events: ['insert'], orientation: 'row', function: '' });
    this.adding.set(!this.adding());
  }

  protected async create(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      return;
    }
    const value = this.form.getRawValue();
    const [schema, table] = value.table.split('.', 2);
    const [functionSchema, functionName] = value.function.split('.', 2);
    const input: TriggerInput = {
      schema: schema ?? '',
      table: table ?? '',
      name: value.name,
      timing: value.timing,
      events: value.events,
      orientation: value.orientation,
      function_schema: functionSchema ?? '',
      function: functionName ?? ''
    };
    const message = await this.write(this.api.create(input));
    if (message === null) {
      this.adding.set(false);
    }
  }

  protected async toggle(entry: PgTrigger): Promise<void> {
    await this.write(this.api.setEnabled(entry.id, !entry.enabled));
  }

  protected async drop(entry: PgTrigger): Promise<void> {
    if (this.confirming() !== entry.id) {
      this.confirming.set(entry.id);
      return;
    }
    this.confirming.set(null);
    await this.write(this.api.drop(entry.id));
  }

  /** Runs a change, reloads, and keeps the message of a refusal on screen: null when it went through. */
  private async write(request: ReturnType<TriggersService['drop']>): Promise<string | null> {
    this.saving.set(true);
    const { error } = await request;
    this.saving.set(false);
    const message = error ? failureText(error, (key) => this.translate.instant(key)) : null;
    await this.load();
    this.failure.set(message);
    return message;
  }
}
