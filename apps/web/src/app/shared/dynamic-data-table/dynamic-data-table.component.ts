import {
  Component,
  Input,
  ViewChild,
  OnChanges,
  SimpleChanges,
  inject,
  ChangeDetectionStrategy,
  input,
  output
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatTableDataSource, MatTableModule } from '@angular/material/table';
import {
  MatPaginator,
  MatPaginatorModule,
  PageEvent
} from '@angular/material/paginator';
import { MatSort, MatSortModule, Sort } from '@angular/material/sort';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatMenuModule } from '@angular/material/menu';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { SelectionModel } from '@angular/cdk/collections';
import { TableColumn } from '@vex/interfaces/table-column.interface';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger40ms } from '@vex/animations/stagger.animation';
import { TranslateModule } from '@ngx-translate/core';
import { LoadingSpinnerComponent } from 'src/app/auth/components/loading-spinner/loading-spinner.component';
import {
  ActionEvent,
  PaginationConfig,
  RowAction
} from './Dynamic-Table-Interface';
import { FormlyFieldConfig } from '@ngx-formly/core';
import { FormatFileIcon } from 'src/app/classes/format-document-icon';
import { Document, DocumentFileInfo } from 'src/app/interfaces/Document';
import { User } from 'src/app/interfaces/User';
import { Roles } from 'src/app/interfaces/Roles';
import { Permissions } from 'src/app/interfaces/Permissions';
import { UploadStatusIndicatorComponent } from 'src/app/pages/document/upload-status-indicator/upload-status-indicator.component';
import { UploadStatusService } from 'src/app/services/upload-status.service';
import { environment } from 'src/environments/environment';

@Component({
  selector: 'vex-dynamic-data-table',
  imports: [
    CommonModule,
    MatTableModule,
    MatPaginatorModule,
    MatSortModule,
    MatCheckboxModule,
    MatProgressSpinnerModule,
    MatIconModule,
    MatButtonModule,
    MatMenuModule,
    MatTooltipModule,
    MatSlideToggleModule,
    TranslateModule,
    LoadingSpinnerComponent,
    UploadStatusIndicatorComponent
  ],
  templateUrl: './dynamic-data-table.component.html',
  styleUrl: './dynamic-data-table.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  animations: [fadeInUp400ms, stagger40ms]
})
export class DynamicDataTableComponent<T> implements OnChanges {
  private uploadStatusService = inject(UploadStatusService);

  // --- INPUTS ---
  readonly type = input.required<string>();
  readonly data = input.required<T[]>();
  @Input() columns: TableColumn<T>[] = [];
  readonly dynamicFormlyFields = input<FormlyFieldConfig[]>([]);
  readonly externalFilters = input<{
    [key: string]: string | number | boolean | null;
  }>({});
  readonly pagination = input.required<PaginationConfig>();
  @Input() isLoading: boolean = false;
  @Input() selection?: SelectionModel<T>; // Optionnel, pour les tables avec sélection
  readonly noDataMessage = input<string>('Aucune donnée disponible.');
  readonly disableEdit = input<boolean>(false);
  readonly disableDelete = input<boolean>(false);
  /** Read-only columns a screen adds after those derived from the form fields. */
  readonly extraColumns = input<TableColumn<T>[]>([]);
  /** Entries a screen adds to the default row menu. */
  readonly extraRowActions = input<RowAction[]>([]);

  // --- OUTPUTS ---
  readonly pageChange = output<PageEvent>();
  readonly sortChange = output<Sort>();
  readonly action = output<ActionEvent<T>>();

  // --- INTERNALS ---
  dataSource = new MatTableDataSource<T>();
  visibleColumns: string[] = [];

  // On utilise une propriété privée pour stocker la référence
  private _paginator!: MatPaginator;
  private _sort!: MatSort;

  // Le setter pour Paginator
  @ViewChild(MatPaginator) set paginator(paginator: MatPaginator) {
    if (paginator) {
      this._paginator = paginator;
    }
  }

  @ViewChild(MatSort) set sort(sort: MatSort) {
    if (sort) {
      this._sort = sort;
      if (!this.dataSource.sort) {
        this.dataSource.sort = this._sort;
        this._sort.sortChange.subscribe((s) => this.sortChange.emit(s));
      }
    }
  }

  ngOnChanges(changes: SimpleChanges): void {
    // Générer les colonnes depuis les champs Formly si les champs changent ou si aucune colonne n'est fournie explicitement
    const dynamicFormlyFields = this.dynamicFormlyFields();
    const shouldGenerateColumns =
      changes['dynamicFormlyFields'] ||
      (dynamicFormlyFields &&
        dynamicFormlyFields.length > 0 &&
        (!this.columns || this.columns.length === 0));

    const dynamicFormlyFieldsValue = this.dynamicFormlyFields();
    if (
      shouldGenerateColumns &&
      dynamicFormlyFieldsValue &&
      dynamicFormlyFieldsValue.length > 0
    ) {
      this.columns = this.generateColumnsFromFields(dynamicFormlyFieldsValue);
    }

    this.updateVisibleColumns();

    if (changes['data']) {
      this.dataSource.data = this.data();
    }
    if (changes['externalFilters']) {
      this.updateVisibleColumns();
    }
  }

  private updateVisibleColumns(): void {
    const externalFilters = this.externalFilters();
    const hasRoleFilter = externalFilters && externalFilters['roles'];
    const externalFiltersValue = this.externalFilters();
    const hasCategoryFilter =
      externalFiltersValue && externalFiltersValue['category_id'];

    const properties = this.columns
      .filter((col) => {
        // Cacher la colonne roles si un filtre de rôle est actif
        if (col.property === 'roles' && hasRoleFilter) {
          return false;
        }
        // Cacher la colonne category_id dans le tableau managemenu
        if (
          (col.property === 'category_id' || col.property === 'category') &&
          this.type() === 'menus'
        ) {
          return false;
        }
        return col.visible;
      })
      .map((col) => col.property);

    this.visibleColumns = properties;
  }

  private flattenFormlyFields(
    fields: FormlyFieldConfig[]
  ): FormlyFieldConfig[] {
    const flattened: FormlyFieldConfig[] = [];
    fields.forEach((field) => {
      if (field.fieldGroup) {
        flattened.push(...this.flattenFormlyFields(field.fieldGroup));
      } else if (field.key) {
        flattened.push(field);
      }
    });
    return flattened;
  }

  private generateColumnsFromFields(
    fields: FormlyFieldConfig[]
  ): TableColumn<T>[] {
    const staticStartColumns: TableColumn<T>[] = [];

    // Ajouter la colonne checkbox seulement si selection est défini
    const type = this.type();
    if (this.selection) {
      staticStartColumns.push({
        label: 'Checkbox',
        property: 'checkbox',
        type: 'checkbox',
        visible: type !== 'roles' && type !== 'permissions'
      });
    }

    const flattenedFields = this.flattenFormlyFields(fields);

    // Trouver le champ image (s'il existe) et l'enlever de flattenedFields
    const imageFieldIndex = flattenedFields.findIndex(
      (f) => f.type === 'fileimage'
    );
    let imageField: FormlyFieldConfig | null = null;

    if (imageFieldIndex !== -1) {
      imageField = flattenedFields.splice(imageFieldIndex, 1)[0]; // On enlève le champ image
    }
    // For path-based types like 'users/actifs', use the full path for translations
    // Only apply singular conversion for simple types like 'users' -> 'user'
    const singularType = type.includes('/')
      ? type
      : type.endsWith('s')
        ? type.slice(0, -1)
        : type;

    const imageColumn: TableColumn<T>[] = imageField
      ? [
          {
            label: `${singularType}.label.${imageField.key as string}`,
            property: imageField.key as string,
            type: 'image',
            visible: true,
            sortable: false
          }
        ]
      : [];

    // NOUVEAU: Vérifier si un filtre de rôle est actif
    const externalFilters = this.externalFilters();
    const hasRoleFilter = externalFilters && externalFilters['roles'];

    // Génération des colonnes dynamiques
    const dynamicColumns = flattenedFields.map((field) => {
      let columnType: 'image' | 'text' | 'icon' | 'color' | 'disable' = 'text';
      let formatter:
        | ((
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => string | number | boolean)
        | undefined;
      const key = field.key as string;
      let columnProperty: string = key; // Initialize columnProperty with the field key

      // NOUVEAU: Cacher la colonne roles si un filtre de rôle est actif
      if (key === 'roles' && hasRoleFilter) {
        return {
          label: `${singularType}.label.${key}`,
          property: columnProperty,
          type: columnType,
          visible: false, // ← Colonne cachée
          sortable: true,
          formatter: formatter
        };
      }

      // NOUVEAU: Traitement spécial pour les champs de type file-upload
      const typeValue = this.type();
      if (field.type === 'file-upload') {
        columnType = 'icon';
        columnProperty = 'media'; // Les fichiers sont stockés dans la propriété 'media' par Spatie Media Library
      } else if (key === 'color') {
        columnType = 'color';
        formatter = (
          value: string | number | boolean | string[] | object | null
        ) => {
          return typeof value === 'string' ? value : '';
        };
      } else if (
        key === 'disable' ||
        key === 'is_blocked' ||
        field.type === 'slide-toggle'
      ) {
        columnType = 'disable';
        formatter = (
          value: string | number | boolean | string[] | object | null
        ) => {
          return Boolean(value);
        };
        columnProperty = key; // Use the field key as the property name
      } else if (key === 'files') {
        columnType = 'icon';
        formatter = (
          value: string | number | boolean | string[] | object | null
        ) => {
          if (Array.isArray(value) && value.length > 0) {
            const fileInfo = value[0] as DocumentFileInfo;
            const mimeType = fileInfo?.mime_type || '';
            return FormatFileIcon.getIcon(mimeType);
          }
          return '';
        };
        columnProperty = 'files_info'; // Set the correct property for the data object
      } else if (key === 'size') {
        formatter = (
          value: string | number | boolean | string[] | object | null,
          row?: T
        ) => {
          if (!row) return '0 Bytes'; // Handle undefined row
          const documentRow = row as unknown as Document;
          if (documentRow.files_info && documentRow.files_info.length > 0) {
            const totalSize = documentRow.files_info.reduce(
              (sum, file) => sum + file.size,
              0
            );
            return this._formatBytes(totalSize);
          }
          return '0 Bytes';
        };
        columnProperty = key; // Use the field key as the property name
      } else if (
        typeValue === 'users' ||
        typeValue === 'users/actifs' ||
        typeValue === 'users/trashed' ||
        typeValue === 'users/bloques'
      ) {
        if (key === 'roles') {
          // Use roles_display string from backend if available
          columnProperty = 'roles_display';
          formatter = (
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => {
            const userRow = row as unknown as User;
            // First try the roles_display string from backend
            if (userRow?.roles_display) {
              return userRow.roles_display;
            }
            // Fallback to formatting roles array
            if (Array.isArray(value)) {
              return (value as Roles[])
                .map((role) => role.display_name || role.name)
                .join(', ');
            }
            return '-';
          };
        } else if (key === 'permissions') {
          // Use permissions_display string from backend if available
          columnProperty = 'permissions_display';
          formatter = (
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => {
            const userRow = row as unknown as User;
            // First try the permissions_display string from backend
            if (userRow?.permissions_display) {
              return userRow.permissions_display;
            }
            // Fallback to formatting permissions array
            if (Array.isArray(value)) {
              return (value as Permissions[])
                .map((p) => p.display_name || p.name)
                .join(', ');
            }
            return '-';
          };
        }
      } else if (typeValue === 'menus') {
        if (key === 'roles') {
          // Use roles_display string from backend for menus
          columnProperty = 'roles_display';
          formatter = (
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => {
            const menuRow = row as unknown as any;
            // First try the roles_display string from backend
            if (menuRow?.roles_display) {
              return menuRow.roles_display;
            }
            // Fallback to formatting roles array
            if (Array.isArray(menuRow?.roles)) {
              return menuRow.roles.join(', ');
            }
            return '-';
          };
        } else if (key === 'category_id') {
          // Pour category_id, utiliser la relation category pour afficher le nom
          formatter = (
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => {
            const menuRow = row as unknown as any;
            return (
              menuRow?.category?.display_name || menuRow?.category?.name || ''
            );
          };
          columnProperty = 'category'; // Pointer vers la relation category
        } else if (field.props?.['isDescriptionField']) {
          // Handle nested description fields (description.fr, description.en, description.pt)
          const lang = field.props?.['descriptionLang'] as string;
          formatter = (
            value: string | number | boolean | string[] | object | null,
            row?: T
          ) => {
            const menuRow = row as unknown as any;
            const description = menuRow?.description;
            if (description && typeof description === 'object') {
              return description[lang] || '';
            }
            return '';
          };
          columnProperty = `description_${lang}`; // Virtual property for display
        }
      } else if (typeValue === 'roles' || typeValue === 'permissions') {
        formatter = (
          value: string | number | boolean | string[] | object | null
        ) => {
          if (typeof value === 'string') return value;
          if (value && typeof value === 'object' && !Array.isArray(value)) {
            return (
              (value as Roles | Permissions)?.display_name ||
              (value as Roles | Permissions)?.name ||
              ''
            );
          }
          return '';
        };
      }
      // Use label from formly props if available (for translated labels), otherwise generate default
      const label =
        field.props?.['label'] ||
        `${singularType}.label.${field.key as string}`;

      // Determine final column type based on formly field props
      let finalType: string = columnType;
      if (field.props?.['isDate']) {
        finalType = 'date';
      }
      if (field.props?.['isActions']) {
        finalType = 'button';
      }

      return {
        label: label,
        property: columnProperty, // Use the determined columnProperty
        type: finalType as any, // Cast to any to allow dynamic types like 'date' and 'button'
        visible: true,
        sortable: !field.props?.['isActions'], // Actions column should not be sortable
        formatter: formatter
      };
    });

    // Ajout de la colonne pour le nombre de fichiers si le type est 'documents'
    if (type === 'documents') {
      const fileCountColumn = {
        label: 'document.label.file_count',
        property: 'file_count',
        type: 'text' as const, // 'as const' aide TypeScript à inférer le type le plus strict possible ('text')
        visible: true,
        sortable: true,
        formatter: (
          value: string | number | boolean | string[] | object | null,
          row?: T
        ) => {
          // Spécifier le type du 'row' ici est une bonne pratique
          const doc = row as unknown as Document;
          return doc.files_info ? doc.files_info.length : 0;
        }
      };

      // Insère la nouvelle colonne après la colonne 'size' pour un agencement logique
      const sizeColumnIndex = dynamicColumns.findIndex(
        (c) => c.property === 'size'
      );
      if (sizeColumnIndex > -1) {
        // On insère l'objet directement, sans assertion 'as ...'
        dynamicColumns.splice(sizeColumnIndex + 1, 0, fileCountColumn);
      } else {
        dynamicColumns.push(fileCountColumn);
      }
    }

    // Check if dynamicColumns already contains an 'actions' column (from formly field with isActions: true)
    const hasActionsColumn = dynamicColumns.some(
      (col) => col.property === 'actions'
    );

    const staticEndColumns: TableColumn<T>[] = hasActionsColumn
      ? []
      : [
          {
            label: 'table.actions',
            property: 'actions',
            type: 'button',
            visible: type !== 'roles' && type !== 'permissions',
            sortable: false
          }
        ];

    return [
      ...staticStartColumns,
      ...imageColumn,
      ...dynamicColumns,
      ...this.extraColumns(),
      ...staticEndColumns
    ];
  }

  trackByProperty(index: number, item: T): any {
    return item;
  }

  isAllSelected(): boolean {
    if (!this.selection) return false;
    const numSelected = this.selection.selected.length;
    const numRows = this.dataSource.data.length;
    return numSelected === numRows;
  }

  masterToggle(): void {
    if (!this.selection) return;
    if (this.isAllSelected()) {
      this.selection.clear();
    } else {
      this.dataSource.data.forEach((row) => this.selection!.select(row));
    }
  }

  emitAction(action: string, row: T): void {
    this.action.emit({ action, row });
  }

  getFileColor(mimeType: string): string {
    if (!mimeType) return '';

    if (mimeType === 'application/pdf') {
      return 'red';
    } else if (
      mimeType === 'application/msword' ||
      mimeType ===
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    ) {
      return 'blue';
    } else if (
      mimeType === 'application/vnd.ms-excel' ||
      mimeType ===
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    ) {
      return 'green';
    }
    return ''; // Default no color
  }

  private _formatBytes(bytes: number, decimals = 2): string {
    if (bytes === 0) return '0 Bytes';

    const k = 1024;
    const dm = decimals < 0 ? 0 : decimals;
    const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];

    const i = Math.floor(Math.log(bytes) / Math.log(k));

    return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
  }
  // Méthode pour vérifier si un document est en cours d'upload
  isDocumentUploading(documentId: number | undefined): boolean {
    if (!documentId) return false;
    return this.uploadStatusService.isUploadInProgress(`doc-${documentId}`);
  }

  isImageFile(mimeType: string): boolean {
    return mimeType?.startsWith('image/') || false;
  }

  getImageUrl(url: string | undefined): string {
    if (!url) return '';
    // Si l'URL commence déjà par http:// ou https://, la retourner telle quelle
    if (url.startsWith('http://') || url.startsWith('https://')) {
      return url;
    }
    // Sinon, concaténer avec apiUrl
    // Enlever '/api' de apiUrl et ajouter l'url relative
    const baseUrl = environment.apiUrl.replace('/api', '');
    return `${baseUrl}${url.startsWith('/') ? url : '/' + url}`;
  }

  getFileIcon(mimeType: string): string {
    return FormatFileIcon.getIconDocument(mimeType);
  }

  /**
   * Get actions defined in Formly configuration for the actions column
   */
  getActionsFromFormly(): any[] {
    const dynamicFormlyFields = this.dynamicFormlyFields();
    if (!dynamicFormlyFields || dynamicFormlyFields.length === 0) {
      return [];
    }

    const actionsField = dynamicFormlyFields.find(
      (field) => field.props?.['isActions'] === true
    );

    return actionsField?.props?.['actions'] || [];
  }

  /**
   * The users page lists its tabs through 'users/actifs' and 'users/bloques'
   * (not 'users'), so the block switch must be matched on those types too;
   * deleted users ('users/trashed') keep the read-only icon.
   */
  isBlockToggleColumn(property: string | number | symbol): boolean {
    return (
      property === 'is_blocked' &&
      ['users', 'users/actifs', 'users/bloques'].includes(this.type())
    );
  }

  /**
   * Tailwind classes of a `badge` cell. The column carries the mapping, so the
   * shared table stays ignorant of any screen's domain states.
   */
  badgeClasses(column: TableColumn<T>, row: any): string {
    return column.badgeClasses?.[this.badgeValue(column, row)] ?? '';
  }

  /**
   * Value a `badge` cell stands for: the raw cell, or what the column's
   * `formatter` derives from the row (a state made of several fields).
   * Empty: no pill.
   */
  badgeValue(column: TableColumn<T>, row: any): string {
    const raw = row?.[column.property];

    return String((column.formatter ? column.formatter(raw, row) : raw) ?? '');
  }

  /** Translation key of a `badge` cell, or the raw value when none is mapped. */
  badgeLabel(column: TableColumn<T>, row: any): string {
    const value = this.badgeValue(column, row);

    return column.badgeLabels?.[value] ?? value;
  }
}
