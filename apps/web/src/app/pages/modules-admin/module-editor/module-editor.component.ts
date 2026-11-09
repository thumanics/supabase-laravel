import { CommonModule } from '@angular/common';
import { ChangeDetectorRef, Component, inject, OnInit } from '@angular/core';
import {
  AbstractControl,
  FormArray,
  FormBuilder,
  FormGroup,
  ReactiveFormsModule,
  ValidationErrors,
  Validators
} from '@angular/forms';
import {
  CdkDrag,
  CdkDragDrop,
  CdkDropList,
  CdkDragHandle,
  moveItemInArray
} from '@angular/cdk/drag-drop';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTabsModule } from '@angular/material/tabs';
import { MatTooltipModule } from '@angular/material/tooltip';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMatCheckboxModule } from '@ngx-formly/material/checkbox';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { FormlyMatSelectModule } from '@ngx-formly/material/select';
import { FormlyMatTextAreaModule } from '@ngx-formly/material/textarea';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Inject } from '@angular/core';
import { forkJoin, of } from 'rxjs';
import { catchError, map } from 'rxjs/operators';

import {
  DEFAULT_MODULE_ACTIONS,
  ModuleActions,
  ModuleDefinition,
  ModuleDefinitionInput,
  ModuleField,
  ModuleFieldType,
  MODULE_FIELD_KEY_PATTERN,
  MODULE_FIELD_TYPES,
  MODULE_SLUG_PATTERN
} from 'src/app/core/modules/module.model';
import { Category } from 'src/app/interfaces/Category';
import { Role } from 'src/app/models/role.model';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { ModulesAdminService } from '../modules-admin.service';
import {
  buildPreviewFields,
  createEmptyField,
  createEmptyModuleInput,
  slugify,
  toFieldKey,
  typeHasOptions
} from '../modules-admin.utils';

export type ModuleEditorMode = 'create' | 'edit' | 'duplicate';

export interface ModuleEditorData {
  mode: ModuleEditorMode;
  /** Existing definition (edit) or the prefilled copy (duplicate). */
  module?: ModuleDefinition;
  /** Prefilled payload, used by the duplicate action. */
  input?: ModuleDefinitionInput;
}

/** Key of every toggle of {@link ModuleActions}, in display order. */
const ACTION_KEYS: Array<keyof ModuleActions> = [
  'create',
  'edit',
  'delete',
  'deleteAll',
  'show',
  'search',
  'export'
];

@Component({
    selector: 'vex-module-editor',
    templateUrl: './module-editor.component.html',
    styleUrl: './module-editor.component.scss',
    imports: [
        CommonModule,
        ReactiveFormsModule,
        CdkDropList,
        CdkDrag,
        CdkDragHandle,
        MatButtonModule,
        MatCheckboxModule,
        MatDialogModule,
        MatDividerModule,
        MatFormFieldModule,
        MatIconModule,
        MatInputModule,
        MatProgressSpinnerModule,
        MatSelectModule,
        MatSlideToggleModule,
        MatTabsModule,
        MatTooltipModule,
        FormlyModule,
        FormlyMatInputModule,
        FormlyMatSelectModule,
        FormlyMatCheckboxModule,
        FormlyMatTextAreaModule,
        TranslateModule
    ]
})
export class ModuleEditorComponent implements OnInit {
  private readonly fb = inject(FormBuilder);
  private readonly genericApi = inject(GenericApiService);
  private readonly modulesService = inject(ModulesAdminService);
  private readonly translate = inject(TranslateService);
  private readonly cdr = inject(ChangeDetectorRef);

  readonly fieldTypes = MODULE_FIELD_TYPES;
  readonly actionKeys = ACTION_KEYS;

  mode: ModuleEditorMode = 'create';
  selectedTab = 0;
  loading = true;
  saving = false;

  /** (a) Identity — Formly, so the icon/colour pickers of the app are reused. */
  identityForm: FormGroup = new FormGroup({});
  identityModel: Record<string, unknown> = {};
  identityFields: FormlyFieldConfig[] = [];

  /** (b) Fields — hand-built so rows can be dragged, duplicated and removed. */
  fieldsForm: FormGroup = this.fb.group({ rows: this.fb.array([]) });

  /** (c) Actions. */
  actionsForm: FormGroup = this.fb.group({});

  /** (d) Preview. */
  previewForm: FormGroup = new FormGroup({});
  previewModel: Record<string, unknown> = {};
  previewFields: FormlyFieldConfig[] = [];

  /** Server-side validation feedback. */
  serverMessage = '';
  identityServerErrors: Record<string, string[]> = {};
  fieldServerErrors: Record<number, Record<string, string[]>> = {};
  globalServerErrors: string[] = [];

  private slugTouchedByUser = false;

  /** Header helpers — the model is an index signature, keep the template typed. */
  get headerColor(): string {
    return String(this.identityModel['color'] ?? '') || '#2563eb';
  }

  get headerIcon(): string {
    return String(this.identityModel['icon'] ?? '') || 'widgets';
  }

  get headerLabel(): string {
    return String(this.identityModel['label'] ?? '');
  }

  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: ModuleEditorData,
    private readonly dialogRef: MatDialogRef<ModuleEditorComponent>
  ) {}

  // ------------------------------------------------------------------ set-up

  ngOnInit(): void {
    this.mode = this.data?.mode ?? 'create';

    const source: ModuleDefinitionInput =
      this.data?.input ?? createEmptyModuleInput();

    this.identityModel = {
      label: source.label,
      labelSingular: source.labelSingular,
      slug: source.slug,
      description: source.description ?? '',
      icon: source.icon,
      color: source.color,
      dataSource: source.dataSource,
      resource: source.resource ?? '',
      roles: source.roles ?? [],
      categoryId: source.categoryId ?? null,
      menuOrder: source.menuOrder ?? 0,
      pageSize: source.pageSize ?? 15,
      isEnabled: source.isEnabled
    };

    this.slugTouchedByUser = !!source.slug;

    this.actionsForm = this.fb.group(
      ACTION_KEYS.reduce<Record<string, unknown>>((acc, key) => {
        acc[key] = [
          source.actions?.[key] ?? DEFAULT_MODULE_ACTIONS[key]
        ];
        return acc;
      }, {})
    );

    this.fieldsForm = this.fb.group({
      rows: this.fb.array(
        (source.fields ?? []).map((field) => this.buildFieldGroup(field))
      )
    });

    this.loadReferenceData();
  }

  /** Roles and categories feed the identity step's selects. */
  private loadReferenceData(): void {
    forkJoin({
      roles: this.genericApi
        .getAlls<Role>('roles')
        .pipe(catchError(() => of(null))),
      categories: this.genericApi
        .getAlls<Category>('categories')
        .pipe(catchError(() => of(null)))
    })
      .pipe(
        map((res) => ({
          roles: this.asArray<Role>(res.roles?.data),
          categories: this.asArray<Category>(res.categories?.data)
        }))
      )
      .subscribe(({ roles, categories }) => {
        this.identityFields = this.buildIdentityFields(roles, categories);
        this.loading = false;
        this.cdr.detectChanges();
      });
  }

  private asArray<T>(value: unknown): T[] {
    return Array.isArray(value) ? (value as T[]) : [];
  }

  // ------------------------------------------------------- (a) identity step

  private buildIdentityFields(
    roles: Role[],
    categories: Category[]
  ): FormlyFieldConfig[] {
    const slugLocked = this.mode === 'edit';

    return [
      {
        fieldGroupClassName: 'grid grid-cols-1 md:grid-cols-2 gap-4',
        fieldGroup: [
          {
            key: 'label',
            type: 'input',
            props: {
              label: this.translate.instant('modules.label.label'),
              placeholder: this.translate.instant('modules.placeholder.label'),
              required: true,
              maxLength: 60
            },
            validation: {
              messages: {
                required: () =>
                  this.translate.instant('modules.validation.label_required')
              }
            },
            hooks: {
              onInit: (field) => {
                field.formControl?.valueChanges.subscribe((value) => {
                  this.onLabelChanged(String(value ?? ''));
                });
              }
            }
          },
          {
            key: 'labelSingular',
            type: 'input',
            props: {
              label: this.translate.instant('modules.label.label_singular'),
              placeholder: this.translate.instant(
                'modules.placeholder.label_singular'
              ),
              required: true,
              maxLength: 60
            },
            validation: {
              messages: {
                required: () =>
                  this.translate.instant(
                    'modules.validation.label_singular_required'
                  )
              }
            }
          },
          {
            key: 'slug',
            type: 'input',
            props: {
              label: this.translate.instant('modules.label.slug'),
              placeholder: this.translate.instant('modules.placeholder.slug'),
              required: true,
              disabled: slugLocked,
              description: slugLocked
                ? this.translate.instant('modules.hint.slug_locked')
                : this.translate.instant('modules.hint.slug')
            },
            validators: {
              slugPattern: {
                expression: (control: AbstractControl) =>
                  !control.value || MODULE_SLUG_PATTERN.test(control.value),
                message: () =>
                  this.translate.instant('modules.validation.slug_pattern')
              }
            },
            validation: {
              messages: {
                required: () =>
                  this.translate.instant('modules.validation.slug_required')
              }
            },
            hooks: {
              onInit: (field) => {
                field.formControl?.valueChanges.subscribe(() => {
                  if (field.formControl?.dirty) {
                    this.slugTouchedByUser = true;
                  }
                });
              }
            }
          },
          {
            key: 'icon',
            type: 'material-icon-select',
            props: {
              label: this.translate.instant('modules.label.icon'),
              required: true
            }
          },
          {
            key: 'color',
            type: 'tailwind-color-select',
            props: {
              label: this.translate.instant('modules.label.color'),
              required: true
            }
          },
          {
            key: 'categoryId',
            type: 'select',
            props: {
              label: this.translate.instant('modules.label.category'),
              placeholder: this.translate.instant(
                'modules.placeholder.category'
              ),
              options: [
                { value: null, label: this.translate.instant('modules.none') },
                ...categories.map((category) => ({
                  value: category.id,
                  label: category.name
                }))
              ]
            }
          },
          {
            key: 'roles',
            type: 'select',
            props: {
              label: this.translate.instant('modules.label.roles'),
              placeholder: this.translate.instant('modules.placeholder.roles'),
              multiple: true,
              description: this.translate.instant('modules.hint.roles'),
              options: roles.map((role) => ({
                value: role.name,
                label: role.display_name || role.name
              }))
            }
          },
          {
            key: 'menuOrder',
            type: 'input',
            props: {
              type: 'number',
              label: this.translate.instant('modules.label.menu_order'),
              min: 0
            },
            parsers: [(value: unknown) => this.toNumber(value, 0)]
          },
          {
            key: 'pageSize',
            type: 'input',
            props: {
              type: 'number',
              label: this.translate.instant('modules.label.page_size'),
              min: 1,
              max: 200
            },
            parsers: [(value: unknown) => this.toNumber(value, 15)]
          },
          {
            key: 'dataSource',
            type: 'select',
            props: {
              label: this.translate.instant('modules.label.data_source'),
              required: true,
              options: [
                {
                  value: 'managed',
                  label: this.translate.instant('modules.data_sources.managed')
                },
                {
                  value: 'resource',
                  label: this.translate.instant('modules.data_sources.resource')
                }
              ]
            }
          },
          {
            key: 'resource',
            type: 'input',
            props: {
              label: this.translate.instant('modules.label.resource'),
              placeholder: this.translate.instant(
                'modules.placeholder.resource'
              ),
              description: this.translate.instant('modules.hint.resource')
            },
            expressions: {
              hide: 'model.dataSource !== "resource"',
              'props.required': 'model.dataSource === "resource"'
            }
          }
        ]
      },
      {
        key: 'description',
        type: 'textarea',
        props: {
          label: this.translate.instant('modules.label.description'),
          placeholder: this.translate.instant('modules.placeholder.description'),
          rows: 3
        }
      },
      {
        key: 'isEnabled',
        type: 'checkbox',
        props: {
          label: this.translate.instant('modules.label.is_enabled'),
          description: this.translate.instant('modules.hint.is_enabled')
        }
      }
    ];
  }

  private onLabelChanged(label: string): void {
    if (this.mode === 'edit' || this.slugTouchedByUser) {
      return;
    }
    const slugControl = this.identityForm.get('slug');
    if (!slugControl) {
      return;
    }
    slugControl.setValue(slugify(label), { emitEvent: false });
    this.identityModel['slug'] = slugify(label);
  }

  private toNumber(value: unknown, fallback: number): number {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : fallback;
  }

  // --------------------------------------------------------- (b) fields step

  get rows(): FormArray {
    return this.fieldsForm.get('rows') as FormArray;
  }

  get rowGroups(): FormGroup[] {
    return this.rows.controls as FormGroup[];
  }

  optionsOf(row: AbstractControl): FormArray {
    return row.get('options') as FormArray;
  }

  optionGroups(row: AbstractControl): FormGroup[] {
    return this.optionsOf(row).controls as FormGroup[];
  }

  private buildFieldGroup(field: ModuleField): FormGroup {
    const group = this.fb.group(
      {
        key: [
          field.key,
          [
            Validators.required,
            Validators.pattern(MODULE_FIELD_KEY_PATTERN),
            (control: AbstractControl) => this.uniqueKeyValidator(control)
          ]
        ],
        label: [field.label, [Validators.required]],
        type: [field.type, [Validators.required]],
        required: [!!field.required],
        unique: [!!field.unique],
        showInTable: [field.showInTable !== false],
        min: [field.min ?? null],
        max: [field.max ?? null],
        placeholder: [field.placeholder ?? ''],
        helpText: [field.helpText ?? ''],
        defaultValue: [
          field.defaultValue === null || field.defaultValue === undefined
            ? ''
            : String(field.defaultValue)
        ],
        options: this.fb.array(
          (field.options ?? []).map((option) =>
            this.fb.group({
              value: [String(option.value ?? ''), [Validators.required]],
              label: [option.label ?? '', [Validators.required]]
            })
          )
        ),
        keyTouched: [!!field.key]
      },
      { validators: [(group: AbstractControl) => this.optionsValidator(group)] }
    );

    return group;
  }

  private uniqueKeyValidator(control: AbstractControl): ValidationErrors | null {
    const group = control.parent as FormGroup | null;
    const array = group?.parent as FormArray | null;
    if (!array || !control.value) {
      return null;
    }
    const value = String(control.value);
    const occurrences = array.controls.filter(
      (row) => String(row.get('key')?.value ?? '') === value
    ).length;
    return occurrences > 1 ? { duplicateKey: true } : null;
  }

  private optionsValidator(group: AbstractControl): ValidationErrors | null {
    const type = group.get('type')?.value as ModuleFieldType | null;
    const options = group.get('options') as FormArray | null;
    if (!typeHasOptions(type)) {
      return null;
    }
    return !options || options.length === 0 ? { optionsRequired: true } : null;
  }

  /** Re-run the uniqueness check on every row after any key edit. */
  private revalidateKeys(): void {
    this.rows.controls.forEach((row) => {
      row.get('key')?.updateValueAndValidity({ emitEvent: false });
    });
  }

  addField(): void {
    this.rows.push(this.buildFieldGroup(createEmptyField(this.rows.length)));
    this.clearServerErrors();
  }

  duplicateField(index: number): void {
    const source = this.rowGroups[index];
    const copy = this.rowToField(source, this.rows.length);
    copy.key = this.uniqueKeyFrom(`${copy.key}_copy`);
    copy.label = `${copy.label} (copy)`;
    this.rows.insert(index + 1, this.buildFieldGroup(copy));
    this.revalidateKeys();
    this.clearServerErrors();
  }

  removeField(index: number): void {
    this.rows.removeAt(index);
    this.revalidateKeys();
    this.clearServerErrors();
  }

  dropField(event: CdkDragDrop<unknown[]>): void {
    if (event.previousIndex === event.currentIndex) {
      return;
    }
    const controls = this.rows.controls;
    moveItemInArray(controls, event.previousIndex, event.currentIndex);
    this.rows.updateValueAndValidity();
    this.clearServerErrors();
  }

  /** Auto-derive the key from the label until the admin edits it by hand. */
  onFieldLabelInput(index: number): void {
    const row = this.rowGroups[index];
    if (row.get('keyTouched')?.value) {
      return;
    }
    const label = String(row.get('label')?.value ?? '');
    row.get('key')?.setValue(toFieldKey(label));
    this.revalidateKeys();
  }

  onFieldKeyInput(index: number): void {
    this.rowGroups[index].get('keyTouched')?.setValue(true);
    this.revalidateKeys();
  }

  onFieldTypeChange(index: number): void {
    const row = this.rowGroups[index];
    const type = row.get('type')?.value as ModuleFieldType;
    const options = this.optionsOf(row);
    if (typeHasOptions(type) && options.length === 0) {
      this.addOption(index);
    }
    row.updateValueAndValidity();
  }

  rowHasOptions(row: AbstractControl): boolean {
    return typeHasOptions(row.get('type')?.value as ModuleFieldType);
  }

  addOption(index: number): void {
    this.optionsOf(this.rowGroups[index]).push(
      this.fb.group({
        value: ['', [Validators.required]],
        label: ['', [Validators.required]]
      })
    );
    this.rowGroups[index].updateValueAndValidity();
  }

  removeOption(index: number, optionIndex: number): void {
    this.optionsOf(this.rowGroups[index]).removeAt(optionIndex);
    this.rowGroups[index].updateValueAndValidity();
  }

  private uniqueKeyFrom(candidate: string): string {
    const base = toFieldKey(candidate) || 'field';
    const existing = new Set(
      this.rows.controls.map((row) => String(row.get('key')?.value ?? ''))
    );
    if (!existing.has(base)) {
      return base;
    }
    let index = 2;
    while (existing.has(`${base}_${index}`)) {
      index++;
    }
    return `${base}_${index}`;
  }

  // ---------------------------------------------------------- (d) preview

  onTabChange(index: number): void {
    this.selectedTab = index;
    if (index === 3) {
      this.refreshPreview();
    }
  }

  refreshPreview(): void {
    this.previewForm = new FormGroup({});
    this.previewModel = {};
    this.previewFields = buildPreviewFields(this.collectFields());
    this.cdr.detectChanges();
  }

  // ------------------------------------------------------------------ submit

  private rowToField(row: FormGroup, order: number): ModuleField {
    const raw = row.getRawValue() as Record<string, unknown>;
    const type = raw['type'] as ModuleFieldType;
    const rawDefault = String(raw['defaultValue'] ?? '');

    return {
      key: String(raw['key'] ?? ''),
      label: String(raw['label'] ?? ''),
      type,
      required: !!raw['required'],
      unique: !!raw['unique'],
      showInTable: !!raw['showInTable'],
      min: this.nullableNumber(raw['min']),
      max: this.nullableNumber(raw['max']),
      placeholder: this.nullableString(raw['placeholder']),
      helpText: this.nullableString(raw['helpText']),
      defaultValue: rawDefault === '' ? null : rawDefault,
      options: typeHasOptions(type)
        ? (raw['options'] as Array<{ value: string; label: string }>).map(
            (option) => ({
              value: option.value,
              label: option.label
            })
          )
        : [],
      order
    };
  }

  private nullableNumber(value: unknown): number | null {
    if (value === null || value === undefined || value === '') {
      return null;
    }
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
  }

  private nullableString(value: unknown): string | null {
    const text = String(value ?? '').trim();
    return text === '' ? null : text;
  }

  /** `order` is always derived from the row position — never asked for. */
  private collectFields(): ModuleField[] {
    return this.rowGroups.map((row, index) => this.rowToField(row, index));
  }

  buildInput(): ModuleDefinitionInput {
    const identity = {
      ...this.identityModel,
      ...(this.identityForm.getRawValue() as Record<string, unknown>)
    };

    const actions = this.actionsForm.getRawValue() as Record<string, boolean>;

    return {
      slug: String(identity['slug'] ?? ''),
      label: String(identity['label'] ?? ''),
      labelSingular: String(identity['labelSingular'] ?? ''),
      description: this.nullableString(identity['description']),
      icon: String(identity['icon'] ?? ''),
      color: String(identity['color'] ?? ''),
      dataSource:
        identity['dataSource'] === 'resource' ? 'resource' : 'managed',
      resource:
        identity['dataSource'] === 'resource'
          ? this.nullableString(identity['resource'])
          : null,
      fields: this.collectFields(),
      actions: ACTION_KEYS.reduce<ModuleActions>(
        (acc, key) => {
          acc[key] = !!actions[key];
          return acc;
        },
        { ...DEFAULT_MODULE_ACTIONS }
      ),
      roles: Array.isArray(identity['roles'])
        ? (identity['roles'] as string[])
        : [],
      categoryId:
        identity['categoryId'] === null || identity['categoryId'] === undefined
          ? null
          : Number(identity['categoryId']),
      menuOrder: this.toNumber(identity['menuOrder'], 0),
      isEnabled: !!identity['isEnabled'],
      pageSize: this.toNumber(identity['pageSize'], 15)
    };
  }

  get canSubmit(): boolean {
    return !this.saving && !this.loading;
  }

  submit(): void {
    this.clearServerErrors();

    this.identityForm.markAllAsTouched();
    this.fieldsForm.markAllAsTouched();
    this.revalidateKeys();

    if (this.identityForm.invalid) {
      this.selectedTab = 0;
      return;
    }
    if (this.rows.length === 0) {
      this.selectedTab = 1;
      this.globalServerErrors = [
        this.translate.instant('modules.validation.fields_required')
      ];
      return;
    }
    if (this.fieldsForm.invalid) {
      this.selectedTab = 1;
      return;
    }

    const payload = this.buildInput();
    this.saving = true;

    const request =
      this.mode === 'edit' && this.data?.module?.id
        ? this.modulesService.update(this.data.module.id, payload)
        : this.modulesService.create(payload);

    request.subscribe({
      next: (saved) => {
        this.saving = false;
        this.dialogRef.close({ mode: this.mode, module: saved, input: payload });
      },
      error: (error: unknown) => {
        this.saving = false;
        this.applyServerErrors(error);
        this.cdr.detectChanges();
      }
    });
  }

  cancel(): void {
    this.dialogRef.close(null);
  }

  // -------------------------------------------------- server error reporting

  private clearServerErrors(): void {
    this.serverMessage = '';
    this.identityServerErrors = {};
    this.fieldServerErrors = {};
    this.globalServerErrors = [];
  }

  /**
   * Map Laravel's `{message, errors:{'fields.0.key': [...]}}` back onto the
   * offending row so the builder stays usable when the server refuses a schema.
   */
  private applyServerErrors(error: unknown): void {
    const parsed = ModulesAdminService.toValidationError(error);
    this.serverMessage = parsed.message;

    let firstErrorTab: number | null = null;

    for (const attribute of Object.keys(parsed.errors)) {
      const messages = parsed.errors[attribute];
      const match = /^fields\.(\d+)(?:\.(.+))?$/.exec(attribute);

      if (match) {
        const index = Number(match[1]);
        const property = match[2] ?? '_';
        this.fieldServerErrors[index] = this.fieldServerErrors[index] ?? {};
        this.fieldServerErrors[index][property] = messages;

        const control = this.rowGroups[index]?.get(property);
        control?.setErrors({ ...(control.errors ?? {}), server: messages[0] });

        firstErrorTab = firstErrorTab ?? 1;
        continue;
      }

      if (attribute === 'fields' || attribute === 'actions') {
        this.globalServerErrors.push(...messages);
        firstErrorTab = firstErrorTab ?? (attribute === 'fields' ? 1 : 2);
        continue;
      }

      this.identityServerErrors[attribute] = messages;
      const control = this.identityForm.get(attribute);
      control?.setErrors({ ...(control.errors ?? {}), server: messages[0] });
      firstErrorTab = firstErrorTab ?? 0;
    }

    if (
      firstErrorTab === null &&
      (this.serverMessage || Object.keys(parsed.errors).length === 0)
    ) {
      this.globalServerErrors.push(
        this.serverMessage ||
          this.translate.instant('modules.messages.save_error')
      );
    }

    this.selectedTab = firstErrorTab ?? this.selectedTab;
  }

  fieldErrorsFor(index: number): Array<{ property: string; message: string }> {
    const errors = this.fieldServerErrors[index];
    if (!errors) {
      return [];
    }
    return Object.keys(errors).flatMap((property) =>
      errors[property].map((message) => ({ property, message }))
    );
  }

  identityErrorList(): Array<{ attribute: string; message: string }> {
    return Object.keys(this.identityServerErrors).flatMap((attribute) =>
      this.identityServerErrors[attribute].map((message) => ({
        attribute,
        message
      }))
    );
  }

  hasServerFeedback(): boolean {
    return (
      !!this.serverMessage ||
      this.globalServerErrors.length > 0 ||
      Object.keys(this.identityServerErrors).length > 0 ||
      Object.keys(this.fieldServerErrors).length > 0
    );
  }

  /** Label key of a field type, used by the row selects. */
  typeLabel(type: ModuleFieldType): string {
    return (
      MODULE_FIELD_TYPES.find((entry) => entry.value === type)?.labelKey ?? type
    );
  }

  trackByIndex(index: number): number {
    return index;
  }
}
