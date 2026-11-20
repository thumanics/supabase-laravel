import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, runOps } from '../ops/ops-http';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

export interface RowPolicy {
  name: string;
  command: string;
  permissive: boolean;
  roles: string[];
  using: string | null;
  check: string | null;
}

export interface PolicyTable {
  table: string;
  rls: boolean;
  forced: boolean;
  policies: RowPolicy[];
}

interface PoliciesBody {
  data: PolicyTable[];
  meta: { writable: boolean; roles: string[]; commands: string[] };
}

/**
 * Studio › Row policies (`/index/studio/policies`, administrators): the row
 * level security of each table of the `public` schema. Reading is always
 * possible; creating or dropping a policy and switching RLS need the API
 * to allow it (STUDIO_POLICY_WRITES), which the screen learns from `meta`.
 * The API validates and runs the statement; nothing is decided here.
 */
@Component({
  selector: 'vex-studio-policies',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    MatSelectModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './policies.component.html'
})
export class PoliciesComponent implements OnInit {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/studio/policies`;

  protected readonly tables = signal<PolicyTable[]>([]);
  protected readonly writable = signal(false);
  protected readonly roles = signal<string[]>([]);
  protected readonly commands = signal<string[]>([]);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly selected = signal<string | null>(null);
  protected readonly adding = signal(false);
  protected readonly search = new FormControl('', { nonNullable: true });
  private readonly term = signal('');

  protected readonly shown = computed(() => {
    const needle = this.term().trim().toLowerCase();
    return this.tables().filter((entry) => needle === '' || entry.table.includes(needle));
  });
  protected readonly current = computed(() => this.tables().find((entry) => entry.table === this.selected()) ?? null);

  protected readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.pattern(/^[a-z_][a-z0-9_]{0,62}$/)] }),
    command: new FormControl('select', { nonNullable: true }),
    roles: new FormControl<string[]>(['authenticated'], { nonNullable: true, validators: [Validators.required] }),
    using: new FormControl('', { nonNullable: true }),
    check: new FormControl('', { nonNullable: true })
  });

  constructor() {
    this.search.valueChanges.subscribe((value) => this.term.set(value));
  }

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await runOps(this.http.get<PoliciesBody>(this.url));
    this.loading.set(false);
    this.failure.set(error?.message ?? null);
    if (!data) {
      return;
    }
    this.tables.set(data.data);
    this.writable.set(data.meta.writable);
    this.roles.set(data.meta.roles);
    this.commands.set(data.meta.commands);
    if (this.selected() === null || !data.data.some((entry) => entry.table === this.selected())) {
      this.selected.set(data.data[0]?.table ?? null);
    }
  }

  protected pick(table: string): void {
    this.selected.set(table);
    this.adding.set(false);
    this.failure.set(null);
  }

  /** `using` reads existing rows, `check` validates written ones: which fields a command takes. */
  protected takesUsing(): boolean {
    return this.form.controls.command.value !== 'insert';
  }

  protected takesCheck(): boolean {
    return !['select', 'delete'].includes(this.form.controls.command.value);
  }

  protected async create(): Promise<void> {
    const table = this.selected();
    if (!table || this.form.invalid || this.saving()) {
      return;
    }
    const { name, command, roles, using, check } = this.form.getRawValue();
    await this.write(
      this.http.post(this.url, {
        table,
        name,
        command,
        roles,
        using: this.takesUsing() && using.trim() !== '' ? using : null,
        check: this.takesCheck() && check.trim() !== '' ? check : null
      })
    );
    if (this.failure() === null) {
      this.adding.set(false);
      this.form.reset({ name: '', command: 'select', roles: ['authenticated'], using: '', check: '' });
    }
  }

  protected async drop(policy: RowPolicy): Promise<void> {
    const table = this.selected();
    if (table) {
      await this.write(this.http.delete(`${this.url}/${table}/${policy.name}`));
    }
  }

  protected async setRls(enabled: boolean): Promise<void> {
    const table = this.selected();
    if (table) {
      await this.write(this.http.put(`${this.url}/${table}/rls`, { enabled }));
    }
  }

  private async write(request: ReturnType<HttpClient['post']>): Promise<void> {
    this.saving.set(true);
    const { error } = await runOps(request);
    this.saving.set(false);
    this.failure.set(error?.message ?? null);
    await this.reload();
  }

  /** Reloads without losing the message of a refused change. */
  private async reload(): Promise<void> {
    const message = this.failure();
    await this.load();
    if (message !== null) {
      this.failure.set(message);
    }
  }
}
