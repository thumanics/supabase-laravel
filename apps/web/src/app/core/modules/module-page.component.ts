import {
  Component,
  DestroyRef,
  OnInit,
  effect,
  inject,
  signal,
  untracked,
  ChangeDetectionStrategy,
  viewChild
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { ActivatedRoute, Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { distinctUntilChanged, map, switchMap } from 'rxjs/operators';

import { TableColumn } from '@vex/interfaces/table-column.interface';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { ActionEvent } from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';

import { toTableColumns } from './module-field.mapper';
import {
  ModuleRecordDeleteDialogComponent,
  ModuleRecordDeleteDialogData
} from './module-record-delete-dialog.component';
import {
  ModuleRecordDialogComponent,
  ModuleRecordDialogData
} from './module-record-dialog.component';
import {
  ModuleRow,
  createModuleRecordDataService,
  toRecordPayload
} from './module-record.mapper';
import { RefreshGate } from './module-refresh-gate';
import { ModuleRecordsOffline } from './module-records-offline.service';
import { ModuleRegistryService } from './module-registry.service';
import { ModuleDefinition, moduleRecordsResource } from './module.model';

/** Everything the shared list needs for one module, rebuilt on every slug. */
interface ModuleView {
  slug: string;
  module: ModuleDefinition;
  columns: TableColumn<ModuleRow>[];
  dataService: ResourceService<ModuleRow>;
  selectable: boolean;
}

/**
 * Runtime CRUD screen of a database-driven module (`/index/m/:slug`).
 *
 * The router reuses this component instance when navigating from one module to
 * another, so the slug is read as a stream and the whole view model is rebuilt
 * (and the shared list re-created, via the `trackBy` on the slug) each time.
 */
@Component({
  selector: 'vex-module-page',
  imports: [GenericResourceListComponent, TranslateModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  templateUrl: './module-page.component.html'
})
export class ModulePageComponent implements OnInit {
  /** Single-element list: `*ngFor` + `trackBy` re-creates the list on change. */
  readonly views = signal<ModuleView[]>([]);
  readonly notFound = signal(false);

  readonly resourceList = viewChild(GenericResourceListComponent);

  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly registry = inject(ModuleRegistryService);
  private readonly genericApi = inject(GenericApiService);
  private readonly offline = inject(ModuleRecordsOffline);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

  /** One reload of the open page for a burst of settles / pulls / reconnections; none while a dialog is open. */
  private readonly gate = new RefreshGate(() => this.resourceList()?.refresh());

  constructor() {
    let seen = this.offline.changes();
    effect(() => {
      const changes = this.offline.changes();
      untracked(() => {
        if (changes !== seen) {
          seen = changes;
          this.gate.request();
        }
      });
    });
    this.destroyRef.onDestroy(() => this.gate.destroy());
  }

  ngOnInit(): void {
    this.route.paramMap
      .pipe(
        map((params) => params.get('slug') ?? ''),
        distinctUntilChanged(),
        switchMap((slug) => this.registry.load().pipe(map(() => slug))),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe((slug) => this.applyModule(slug));

    // The shared list resolves `global.types.<type>` and `menu.<type>`; a
    // runtime module has no static i18n entry, so register its own labels.
    this.translate.onLangChange
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.registerLabels(this.views()[0]?.module));
  }

  trackBySlug(_index: number, view: ModuleView): string {
    return view.slug;
  }

  handleAction(event: ActionEvent<ModuleRow>): void {
    const view = this.views()[0];
    if (!view) {
      return;
    }

    switch (event.action) {
      case 'create':
        if (view.module.actions.create) {
          this.openRecordDialog(view, 'create');
        }
        break;

      case 'edit':
        if (view.module.actions.edit && event.row) {
          this.openRecordDialog(view, 'update', event.row);
        }
        break;

      case 'show':
        if (view.module.actions.show && event.row) {
          this.openRecordDialog(view, 'show', event.row);
        }
        break;

      case 'delete':
        if (view.module.actions.delete && event.row) {
          this.confirmDelete(view, [event.row]);
        }
        break;

      case 'deleteAll':
        if (view.module.actions.deleteAll && event.rows?.length) {
          this.confirmDelete(view, event.rows);
        }
        break;
    }
  }

  // ---------------------------------------------------------------- internals

  private applyModule(slug: string): void {
    const module = slug ? this.registry.getBySlug(slug) : undefined;

    if (!module || !module.isEnabled) {
      this.views.set([]);
      this.notFound.set(true);
      // The guard normally catches this; a manifest reload can still remove a
      // module while the user is standing on it.
      void this.router.navigate(['/index']);
      return;
    }

    this.notFound.set(false);
    this.registerLabels(module);

    const selectable =
      module.actions.delete === true || module.actions.deleteAll === true;

    this.views.set([
      {
        slug: module.slug,
        module,
        selectable,
        columns: toTableColumns<ModuleRow>(module.fields, { selectable }),
        dataService: createModuleRecordDataService(module.slug, this.genericApi, {
          module,
          records: this.offline
        })
      }
    ]);
  }

  private registerLabels(module: ModuleDefinition | undefined): void {
    // Labels are published centrally by ModuleRegistryService into the label
    // store that MissingTranslationHandlerImpl reads, so there is nothing to do
    // per page. Kept as a no-op hook: a module opened through a stale manifest
    // still resolves, because the guard reloads the registry before activation.
    void module;
  }

  private openRecordDialog(
    view: ModuleView,
    mode: ModuleRecordDialogData['mode'],
    row?: ModuleRow
  ): void {
    const data: ModuleRecordDialogData = {
      mode,
      module: view.module,
      row: row ?? null
    };

    // A reload while the form is open would drop what is typed: held until it closes.
    this.gate.hold();
    this.dialog
      .open(ModuleRecordDialogComponent, { data, width: '650px' })
      .afterClosed()
      .subscribe((result) => {
        this.gate.release();
        if (!result?.model) {
          return;
        }
        if (mode === 'create') {
          this.createRecord(view, result.model);
        } else if (mode === 'update' && row) {
          this.updateRecord(view, row, result.model);
        }
      });
  }

  private createRecord(view: ModuleView, model: Record<string, unknown>): void {
    this.resourceList()?.isLoading.set(true);
    this.offline
      .create(view.module, model, () =>
        this.genericApi.createJson(
          moduleRecordsResource(view.slug),
          toRecordPayload(model, view.module.fields)
        )
      )
      .subscribe({
        next: (res) => {
          this.showMessage(res?.message);
          this.resourceList()?.refresh();
        },
        error: (err) => {
          this.resourceList()?.isLoading.set(false);
          this.showMessage(err?.error?.message);
        }
      });
  }

  private updateRecord(
    view: ModuleView,
    row: ModuleRow,
    model: Record<string, unknown>
  ): void {
    this.resourceList()?.isLoading.set(true);
    this.offline
      .update(view.module, row, model, () =>
        this.genericApi.patchJson(
          moduleRecordsResource(view.slug),
          String(row.id),
          toRecordPayload(model, view.module.fields)
        )
      )
      .subscribe({
        next: (res) => {
          this.showMessage(res?.message);
          this.resourceList()?.refresh();
        },
        error: (err) => {
          this.resourceList()?.isLoading.set(false);
          this.showMessage(err?.error?.message);
        }
      });
  }

  private confirmDelete(view: ModuleView, rows: ModuleRow[]): void {
    const data: ModuleRecordDeleteDialogData = {
      item: view.module.labelSingular || view.module.label,
      count: rows.length
    };

    this.gate.hold();
    this.dialog
      .open(ModuleRecordDeleteDialogComponent, { data, width: '600px' })
      .afterClosed()
      .subscribe((confirmed) => {
        this.gate.release();
        if (confirmed) {
          this.deleteRecords(view, rows);
        }
      });
  }

  private deleteRecords(view: ModuleView, rows: ModuleRow[]): void {
    const resource = moduleRecordsResource(view.slug);
    const ids = rows.map((row) => String(row.id));

    this.resourceList()?.isLoading.set(true);

    const request$ = this.offline.remove(ids, () =>
      ids.length > 1
        ? this.genericApi.deleteAll(resource, ids)
        : this.genericApi.delete(resource, ids[0])
    );

    request$.subscribe({
      next: (res) => {
        this.showMessage(res?.message);
        const resourceList = this.resourceList();
        resourceList?.clearSelection();
        resourceList?.refresh();
      },
      error: (err) => {
        this.resourceList()?.isLoading.set(false);
        this.showMessage(err?.error?.message);
      }
    });
  }

  private showMessage(message: string | undefined): void {
    if (message) {
      this.snackbar.open(message, this.translate.instant('global.close'), {
        duration: 5000
      });
    }
  }
}
