import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { BRANCH_NAME_PATTERN, StudioBranchService } from 'src/app/core/branches/studio-branch.service';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { OpsError } from '../ops/ops-http';
import { Branch, BranchDiff, BranchesMeta, BranchesService, branchTone, changeLabel } from './branches.service';

/** Refusals whose cause only the API knows: its message is shown after the translated one. */
const DETAILED_ERRORS: readonly string[] = ['create_failed', 'merge_failed', 'delete_failed', 'backup_failed', 'branch_unreachable'];

/**
 * Studio › Branches: copies of the database to try a schema change on.
 * Lists the branches, creates one (schema only by default: no personal data
 * is copied), switches the Studio to one, shows what it changed as a
 * readable list and as the SQL of a merge, merges it into the main database
 * (after typing its name; a moved source, a destructive change, code the
 * main database would run and a weakened access rule must each be accepted
 * explicitly; the merge names the diff that was shown) and deletes it. The API decides everything: the
 * screen shows its refusals.
 */
@Component({
  selector: 'vex-studio-branches',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatCheckboxModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSlideToggleModule,
    MatTooltipModule,
    PageToolbarComponent,
    ReactiveFormsModule,
    TranslateModule
  ],
  templateUrl: './branches.component.html',
  styles: `
    .br-mono {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
    }

    .br-sql {
      margin: 0;
      max-height: 320px;
      overflow: auto;
      white-space: pre-wrap;
    }

    .br-actions {
      display: flex;
      flex-wrap: wrap;
      gap: 4px;
      justify-content: flex-end;
    }

    .br-form {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 16px;
    }
  `
})
export class BranchesComponent implements OnInit {
  private readonly api = inject(BranchesService);
  private readonly selection = inject(StudioBranchService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly branches = signal<Branch[]>([]);
  readonly meta = signal<BranchesMeta | null>(null);
  readonly error = signal<OpsError | null>(null);
  readonly loading = signal(false);
  /** Something is being created, merged or deleted. */
  readonly busy = signal(false);
  /** The branch whose deletion waits for a confirmation. */
  readonly deleting = signal<string | null>(null);
  readonly diff = signal<BranchDiff | null>(null);

  readonly current = this.selection.current;
  readonly creatable = computed(() => {
    const meta = this.meta();
    return meta !== null && meta.missing.length === 0 && this.branches().length < meta.max;
  });

  readonly name = new FormControl('', {
    nonNullable: true,
    validators: [Validators.required, Validators.pattern(BRANCH_NAME_PATTERN)]
  });
  readonly withData = new FormControl(false, { nonNullable: true });

  readonly confirmName = new FormControl('', { nonNullable: true });
  readonly acceptSourceChanges = new FormControl(false, { nonNullable: true });
  readonly allowDestructive = new FormControl(false, { nonNullable: true });
  readonly allowCode = new FormControl(false, { nonNullable: true });
  readonly allowSecurity = new FormControl(false, { nonNullable: true });

  protected readonly tone = branchTone;
  protected readonly label = changeLabel;

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list();
    this.error.set(error);
    if (data) {
      this.branches.set(data.branches);
      this.meta.set(data.meta);
      // A branch that is gone is no longer the one the Studio works on.
      const selected = this.current();
      if (selected !== null && !data.branches.some((branch) => branch.name === selected && branch.status === 'ready' && !branch.expired)) {
        this.selection.select(null);
      }
    }
    this.loading.set(false);
  }

  async create(): Promise<void> {
    if (this.name.invalid || this.busy()) {
      this.name.markAsTouched();
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.create(this.name.value, this.withData.value);
    this.busy.set(false);
    if (error) {
      this.fail(error);
    } else if (data) {
      this.name.reset('');
      this.withData.reset(false);
      this.notify('studio_branches.created', { name: data.name });
    }
    await this.load();
  }

  /** Makes the SQL editor, the schema designer and the row policies work on this branch (null: the main database). */
  use(name: string | null): void {
    this.selection.select(name);
    this.notify(name === null ? 'studio_branches.switched_main' : 'studio_branches.switched', { name: name ?? '' });
  }

  async compare(branch: Branch): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.diff(branch.name);
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.confirmName.reset('');
    this.acceptSourceChanges.reset(false);
    this.allowDestructive.reset(false);
    this.allowCode.reset(false);
    this.allowSecurity.reset(false);
    this.diff.set(data);
  }

  closeDiff(): void {
    this.diff.set(null);
  }

  /** May the merge be sent: the name typed again, and every warning accepted. */
  mergeReady(diff: BranchDiff): boolean {
    return (
      diff.changes.length > 0 &&
      this.confirmName.value === diff.branch.name &&
      (!diff.source_changed || this.acceptSourceChanges.value) &&
      (diff.destructive === 0 || this.allowDestructive.value) &&
      (diff.code === 0 || this.allowCode.value) &&
      (diff.security === 0 || this.allowSecurity.value)
    );
  }

  async merge(diff: BranchDiff): Promise<void> {
    if (!this.mergeReady(diff) || this.busy()) {
      return;
    }
    this.busy.set(true);
    const { data, error } = await this.api.merge(diff.branch.name, {
      confirm: this.confirmName.value,
      // The diff on the screen: the API merges that one, or answers that the branch changed.
      expected: diff.fingerprint,
      accept_source_changes: this.acceptSourceChanges.value,
      allow_destructive: this.allowDestructive.value,
      allow_code: this.allowCode.value,
      allow_security_changes: this.allowSecurity.value
    });
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.diff.set(null);
    this.notify('studio_branches.merged', { name: diff.branch.name, count: data?.statements.length ?? 0 });
    await this.load();
  }

  askDelete(branch: Branch): void {
    this.deleting.set(branch.name);
  }

  cancelDelete(): void {
    this.deleting.set(null);
  }

  async remove(branch: Branch): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    const { error } = await this.api.remove(branch.name);
    this.busy.set(false);
    this.deleting.set(null);
    if (error) {
      this.fail(error);
    } else {
      if (this.diff()?.branch.name === branch.name) {
        this.diff.set(null);
      }
      this.notify('studio_branches.deleted', { name: branch.name });
    }
    await this.load();
  }

  private notify(key: string, params: Record<string, string | number>): void {
    this.snackbar.open(this.translate.instant(key, params), undefined, { duration: 4000 });
  }

  private fail(error: OpsError): void {
    this.snackbar.open(this.describe(error), undefined, { duration: 8000 });
  }

  /** The refusal in the language of the screen; the detail of the API follows a failure. */
  private describe(error: OpsError): string {
    if (error.code === 'reauthentication_required') {
      return this.translate.instant('studio_database.errors.reauthentication_required');
    }
    const key = `studio_branches.errors.${error.code}`;
    const known: string = this.translate.instant(key);
    if (known === key) {
      return `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
    }
    return DETAILED_ERRORS.includes(error.code) ? `${known} ${error.message}` : known;
  }
}
