import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, runOps } from '../ops/ops-http';
import {
  OWNER_COLUMN_CANDIDATES,
  OWNER_COMMANDS,
  POLICY_TEMPLATES,
  PolicyTemplate,
  TEAM_COLUMN_CANDIDATES,
  buildPolicyDraft,
  guessColumn
} from './policy-templates';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { AiAssistantButtonComponent } from '../ai-assistant/ai-assistant-button.component';
import { AiPolicyDraft, AiProposal } from '../ai-assistant/ai-assistant.service';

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
  columns?: { name: string; type: string }[];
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
    BranchSwitcherComponent,
    AiAssistantButtonComponent,
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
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
  protected readonly templates = POLICY_TEMPLATES;
  protected readonly ownerCommands = OWNER_COMMANDS;
  /** The template whose pickers are open (null: none). */
  protected readonly template = signal<PolicyTemplate | null>(null);
  protected readonly templateError = signal<string | null>(null);
  protected readonly templateForm = new FormGroup({
    owner: new FormControl('', { nonNullable: true }),
    command: new FormControl('select', { nonNullable: true }),
    teamColumn: new FormControl('', { nonNullable: true }),
    membershipTable: new FormControl('', { nonNullable: true }),
    membershipTeamColumn: new FormControl('', { nonNullable: true }),
    membershipUserColumn: new FormControl('', { nonNullable: true })
  });
  private readonly membershipTableName = signal('');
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

  protected readonly currentColumns = computed(() => (this.current()?.columns ?? []).map((column) => column.name));
  protected readonly membershipColumns = computed(() => this.columnsOf(this.membershipTableName()));

  constructor() {
    this.search.valueChanges.subscribe((value) => this.term.set(value));
    this.templateForm.controls.membershipTable.valueChanges.subscribe((value) => {
      this.membershipTableName.set(value);
      const columns = this.columnsOf(value);
      this.templateForm.patchValue({
        membershipTeamColumn: guessColumn(columns, TEAM_COLUMN_CANDIDATES),
        membershipUserColumn: guessColumn(columns, ['user_id'])
      });
    });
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

  private columnsOf(table: string): string[] {
    return (this.tables().find((entry) => entry.table === table)?.columns ?? []).map((column) => column.name);
  }

  /** A template without pickers fills the editor at once; the others open their pickers first. */
  protected chooseTemplate(template: PolicyTemplate): void {
    this.templateError.set(null);
    const columns = this.currentColumns();
    this.templateForm.reset({
      owner: guessColumn(columns, OWNER_COLUMN_CANDIDATES),
      command: 'select',
      teamColumn: guessColumn(columns, TEAM_COLUMN_CANDIDATES),
      membershipTable: '',
      membershipTeamColumn: '',
      membershipUserColumn: ''
    });
    this.template.set(template);
    if (template.needs.length === 0) {
      this.applyTemplate();
      return;
    }
    this.adding.set(true);
  }

  /** Fills the editor from the chosen template; the administrator reviews and saves. */
  protected applyTemplate(): void {
    const template = this.template();
    const table = this.current();
    if (!template || !table) {
      return;
    }
    try {
      const entries = this.tables().map((entry) => ({ table: entry.table, columns: (entry.columns ?? []).map((column) => column.name) }));
      const draft = buildPolicyDraft(template.id, { table: table.table, columns: this.currentColumns() }, this.templateForm.getRawValue(), entries);
      const roles = draft.roles.filter((role) => this.roles().includes(role));
      this.form.reset({ name: draft.name, command: draft.command, roles: roles.length > 0 ? roles : draft.roles, using: draft.using, check: draft.check });
      this.templateError.set(null);
      this.template.set(null);
      this.adding.set(true);
    } catch {
      this.templateError.set('studio_policies.tpl_invalid');
    }
  }

  /** Fills the editor from a proposal of the assistant; the administrator reviews and saves. */
  protected adopt(proposal: AiProposal): void {
    const draft = proposal.draft as AiPolicyDraft | null;
    if (proposal.action !== 'policy' || !draft || draft.table !== this.selected()) {
      return;
    }
    this.form.reset({ name: draft.name, command: draft.command, roles: draft.roles, using: draft.using ?? '', check: draft.check ?? '' });
    this.template.set(null);
    this.templateError.set(null);
    this.adding.set(true);
  }

  protected pick(table: string): void {
    this.template.set(null);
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
