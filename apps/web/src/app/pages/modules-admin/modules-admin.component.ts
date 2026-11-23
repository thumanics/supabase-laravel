import {
  Component,
  inject,
  ChangeDetectionStrategy,
  viewChild
} from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';

import { TableColumn } from '@vex/interfaces/table-column.interface';
import {
  ModuleDefinition,
  ModuleDefinitionInput,
  MODULE_ROUTE_PREFIX
} from 'src/app/core/modules/module.model';
import { ActionEvent } from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';

import { AiAssistantButtonComponent } from '../studio/ai-assistant/ai-assistant-button.component';
import {
  AiAssistantService,
  AiProposal
} from '../studio/ai-assistant/ai-assistant.service';
import { ModuleDeleteConfirmComponent } from './module-delete-confirm/module-delete-confirm.component';
import {
  ModuleEditorComponent,
  ModuleEditorData
} from './module-editor/module-editor.component';
import {
  ModuleRowAction,
  ModuleRowActionsComponent
} from './module-row-actions/module-row-actions.component';
import { ModulesAdminService } from './modules-admin.service';
import {
  toDraftInput,
  toDuplicateInput,
  toModuleInput
} from './modules-admin.utils';

const SNACKBAR_DURATION = 4000;
const EDITOR_WIDTH = '900px';

/**
 * Administration screen of the runtime modules.
 *
 * Mirrors the other admin lists of the app (roles, categories): a standalone
 * component around `<vex-generic-resource-list>`, a data service built on
 * `GenericApiService`, and `MatDialog` for every write.
 */
@Component({
  selector: 'vex-modules-admin',
  templateUrl: './modules-admin.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [
    AiAssistantButtonComponent,
    GenericResourceListComponent,
    TranslateModule
  ]
})
export class ModulesAdminComponent {
  private readonly modulesService = inject(ModulesAdminService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly router = inject(Router);

  /** The AI assistant brick is on: its button gets a bar above the list. */
  readonly assistant = inject(AiAssistantService).available();

  readonly type = 'modules';
  readonly dataService: ResourceService<ModuleDefinition>;
  readonly columns: TableColumn<ModuleDefinition>[];

  readonly resourceList = viewChild.required(GenericResourceListComponent);

  constructor() {
    this.dataService = this.modulesService.createDataService();
    this.columns = this.buildColumns();
  }

  // ------------------------------------------------------------------ columns

  private buildColumns(): TableColumn<ModuleDefinition>[] {
    return [
      {
        label: 'Checkbox',
        property: 'checkbox',
        type: 'checkbox',
        visible: true
      },
      {
        label: 'modules.columns.label',
        property: 'label',
        type: 'text',
        visible: true,
        sortable: true
      },
      {
        label: 'modules.columns.slug',
        property: 'slug',
        type: 'text',
        visible: true,
        sortable: true
      },
      {
        label: 'modules.columns.icon',
        property: 'icon',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) => (value ? String(value) : '—')
      },
      {
        // Rendered by the shared table as a coloured dot next to its value.
        label: 'modules.columns.color',
        property: 'color',
        type: 'color',
        visible: true,
        sortable: false
      },
      {
        label: 'modules.columns.field_count',
        property: 'fields',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) => (Array.isArray(value) ? value.length : 0)
      },
      {
        label: 'modules.columns.roles',
        property: 'roles',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) =>
          Array.isArray(value) && value.length > 0
            ? value.join(', ')
            : this.translate.instant('modules.all_roles')
      },
      {
        label: 'modules.columns.enabled',
        property: 'isEnabled',
        type: 'text',
        visible: true,
        sortable: true,
        formatter: (value) =>
          this.translate.instant(
            value ? 'modules.state.enabled' : 'modules.state.disabled'
          )
      },
      {
        label: 'table.actions',
        property: 'actions',
        type: 'button',
        visible: true,
        sortable: false
      }
    ];
  }

  // ------------------------------------------------------------------ actions

  handleAction(event: ActionEvent<ModuleDefinition>): void {
    switch (event.action) {
      case 'create':
        this.openEditor({ mode: 'create' });
        break;
      case 'edit':
        if (event.row) {
          this.openEditor({
            mode: 'edit',
            module: event.row,
            input: toModuleInput(event.row)
          });
        }
        break;
      case 'show':
        if (event.row) {
          this.openRowActions(event.row);
        }
        break;
      case 'delete':
        if (event.row) {
          this.confirmDelete(event.row);
        }
        break;
      case 'deleteAll':
        if (event.rows?.length) {
          this.confirmDeleteAll(event.rows);
        }
        break;
    }
  }

  /**
   * A module proposed by the AI assistant opens in the composer as a disabled
   * draft: nothing exists until the administrator reviews it and saves, through
   * the same endpoint and validation as any other module.
   */
  openDraft(proposal: AiProposal): void {
    if (proposal.action !== 'module' || !proposal.draft) {
      return;
    }
    this.openEditor({
      mode: 'create',
      input: toDraftInput(proposal.draft as Partial<ModuleDefinitionInput>)
    });
  }

  /** Create / edit / duplicate all go through the same dialog. */
  private openEditor(data: ModuleEditorData): void {
    this.dialog
      .open(ModuleEditorComponent, {
        data,
        width: EDITOR_WIDTH,
        maxWidth: '95vw'
      })
      .afterClosed()
      .subscribe((result) => {
        if (!result) {
          return;
        }
        this.notify(
          data.mode === 'edit'
            ? 'modules.messages.updated'
            : 'modules.messages.created'
        );
        this.resourceList().refresh();
      });
  }

  /**
   * The shared table only offers show/edit/delete; `show` opens the module's
   * detail panel, from which duplicate and enable/disable are reachable.
   */
  private openRowActions(module: ModuleDefinition): void {
    this.dialog
      .open(ModuleRowActionsComponent, { data: module, width: '520px' })
      .afterClosed()
      .subscribe((action: ModuleRowAction | null) => {
        switch (action) {
          case 'edit':
            this.openEditor({
              mode: 'edit',
              module,
              input: toModuleInput(module)
            });
            break;
          case 'duplicate':
            this.openEditor({
              mode: 'duplicate',
              input: toDuplicateInput(module)
            });
            break;
          case 'toggle':
            this.toggleEnabled(module);
            break;
          case 'open':
            this.router.navigate(['/index', MODULE_ROUTE_PREFIX, module.slug]);
            break;
        }
      });
  }

  private toggleEnabled(module: ModuleDefinition): void {
    const next = !module.isEnabled;
    this.modulesService.setEnabled(module.id, next).subscribe({
      next: () => {
        this.notify(
          next ? 'modules.messages.enabled' : 'modules.messages.disabled'
        );
        this.resourceList().refresh();
      },
      error: (error: unknown) => this.notifyError(error)
    });
  }

  private confirmDelete(module: ModuleDefinition): void {
    this.dialog
      .open(ModuleDeleteConfirmComponent, { data: module, width: '520px' })
      .afterClosed()
      .subscribe((confirmed) => {
        if (!confirmed) {
          return;
        }
        this.modulesService.remove(module.id).subscribe({
          next: () => {
            this.notify('modules.messages.deleted');
            this.resourceList().refresh();
          },
          error: (error: unknown) => this.notifyError(error)
        });
      });
  }

  private confirmDeleteAll(modules: ModuleDefinition[]): void {
    this.dialog
      .open(ModuleDeleteConfirmComponent, { data: modules, width: '520px' })
      .afterClosed()
      .subscribe((confirmed) => {
        if (!confirmed) {
          return;
        }
        this.modulesService
          .removeMany(modules.map((module) => module.id))
          .subscribe({
            next: () => {
              this.notify('modules.messages.deleted_many');
              const resourceList = this.resourceList();
              resourceList.clearSelection();
              resourceList.refresh();
            },
            error: (error: unknown) => this.notifyError(error)
          });
      });
  }

  // ----------------------------------------------------------------- feedback

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), 'OK', {
      duration: SNACKBAR_DURATION
    });
  }

  /** Surface the server's own message (including 422 details) verbatim. */
  private notifyError(error: unknown): void {
    const parsed = ModulesAdminService.toValidationError(error);
    const details = Object.keys(parsed.errors)
      .map((key) => `${key}: ${parsed.errors[key].join(' ')}`)
      .join(' — ');

    const message =
      [parsed.message, details].filter(Boolean).join(' — ') ||
      this.translate.instant('modules.messages.save_error');

    this.snackbar.open(message, 'OK', { duration: 8000 });
  }
}
