import { FormlyFieldConfig } from '@ngx-formly/core';
import { TableColumn } from '@vex/interfaces/table-column.interface';

import { MODULE_FILES_BUCKET, MODULE_FILES_FOLDER } from './module-file-value';
import { ModuleField, ModuleFieldOption, ModuleFieldType } from './module.model';

/**
 * Translates a stored `ModuleField` into the two view descriptions the app
 * already knows how to render: a Formly field (create / edit dialog) and a
 * `TableColumn` (list).
 *
 * Every Formly type produced here is registered in
 * `src/app/interfaces/ValidationFormly.ts` or shipped by `FormlyMaterialModule`
 * — nothing is invented:
 *
 * | ModuleFieldType | Formly type    | props                          |
 * | --------------- | -------------- | ------------------------------ |
 * | text            | input          | type: 'text', min/maxLength    |
 * | textarea        | textarea       | rows: 4, min/maxLength         |
 * | number          | input          | type: 'number', min/max        |
 * | boolean         | slide-toggle   | -                              |
 * | date            | datepick       | -                              |
 * | datetime        | datepick       | -                              |
 * | select          | select         | options                        |
 * | multiselect     | select         | options, multiple: true        |
 * | email           | input          | type: 'email', pattern         |
 * | url             | input          | type: 'url'                    |
 * | phone           | input          | type: 'tel'                    |
 * | richtext        | quill-editor   | -                              |
 * | file            | file           | -                              |
 */

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** Length-bounded types: `min`/`max` mean characters, not value bounds. */
const TEXT_LENGTH_TYPES: ReadonlyArray<ModuleFieldType> = ['text', 'textarea'];

interface FormlyTypeSpec {
  type: string;
  props?: Record<string, unknown>;
}

function formlyTypeFor(field: ModuleField): FormlyTypeSpec {
  switch (field.type) {
    case 'textarea':
      return { type: 'textarea', props: { rows: 4 } };
    case 'number':
      return { type: 'input', props: { type: 'number' } };
    case 'boolean':
      return { type: 'slide-toggle' };
    case 'date':
    case 'datetime':
      return { type: 'datepick' };
    case 'select':
      return { type: 'select' };
    case 'multiselect':
      return { type: 'select', props: { multiple: true } };
    case 'email':
      return { type: 'input', props: { type: 'email', pattern: EMAIL_PATTERN } };
    case 'url':
      return { type: 'input', props: { type: 'url' } };
    case 'phone':
      return { type: 'input', props: { type: 'tel' } };
    case 'richtext':
      return { type: 'quill-editor' };
    case 'file':
      // Through the storage client: sent at once, or kept on the device until the network is back.
      return { type: 'file', props: { storage: { bucket: MODULE_FILES_BUCKET, folder: MODULE_FILES_FOLDER } } };
    case 'text':
    default:
      return { type: 'input', props: { type: 'text' } };
  }
}

/** Ascending `order`, stable for equal orders. */
export function sortByOrder(fields: ModuleField[]): ModuleField[] {
  return [...(fields ?? [])].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
}

/** Builds the Formly form of a module, in declared order. */
export function toFormlyFields(fields: ModuleField[]): FormlyFieldConfig[] {
  return sortByOrder(fields).map((field) => {
    const spec = formlyTypeFor(field);

    const props: Record<string, unknown> = {
      label: field.label,
      required: field.required === true,
      ...(spec.props ?? {})
    };

    if (field.placeholder) {
      props['placeholder'] = field.placeholder;
    }
    if (field.helpText) {
      props['description'] = field.helpText;
    }

    if (TEXT_LENGTH_TYPES.includes(field.type)) {
      if (isNumber(field.min)) {
        props['minLength'] = field.min;
      }
      if (isNumber(field.max)) {
        props['maxLength'] = field.max;
      }
    } else if (field.type === 'number') {
      if (isNumber(field.min)) {
        props['min'] = field.min;
      }
      if (isNumber(field.max)) {
        props['max'] = field.max;
      }
    }

    if (field.type === 'select' || field.type === 'multiselect') {
      props['options'] = (field.options ?? []).map((option) => ({
        value: option.value,
        label: option.label
      }));
    }

    const config: FormlyFieldConfig = {
      key: field.key,
      type: spec.type,
      props
    };

    if (field.defaultValue !== undefined && field.defaultValue !== null) {
      config.defaultValue = field.defaultValue;
    }

    return config;
  });
}

/**
 * Builds the list columns of a module.
 *
 * `GenericResourceListComponent` forwards `columns` straight to
 * `DynamicDataTableComponent`, which only auto-generates the leading checkbox
 * and trailing actions columns when it derives the columns itself — so both are
 * added here.
 */
export function toTableColumns<T = any>(
  fields: ModuleField[],
  options: { selectable?: boolean } = {}
): TableColumn<T>[] {
  const columns: TableColumn<T>[] = [];

  if (options.selectable) {
    columns.push({
      label: 'Checkbox',
      property: 'checkbox',
      type: 'checkbox',
      visible: true
    });
  }

  sortByOrder(fields)
    .filter((field) => field.showInTable !== false)
    .forEach((field) => columns.push(toTableColumn<T>(field)));

  columns.push({
    label: 'table.actions',
    property: 'actions',
    type: 'button',
    visible: true,
    sortable: false
  });

  return columns;
}

function toTableColumn<T>(field: ModuleField): TableColumn<T> {
  const base = {
    label: field.label,
    property: field.key,
    visible: true,
    sortable: true
  };

  switch (field.type) {
    case 'date':
    case 'datetime':
      return { ...base, type: 'date' };

    case 'boolean':
      return {
        ...base,
        type: 'text',
        formatter: (value) => (value ? '✔' : '✘')
      };

    case 'select':
      return {
        ...base,
        type: 'text',
        formatter: (value) => optionLabel(field.options, value)
      };

    case 'multiselect':
      return {
        ...base,
        type: 'text',
        formatter: (value) =>
          (Array.isArray(value) ? value : value == null ? [] : [value])
            .map((entry) => optionLabel(field.options, entry))
            .filter((label) => label !== '')
            .join(', ')
      };

    case 'richtext':
      return {
        ...base,
        type: 'text',
        sortable: false,
        formatter: (value) => truncate(stripHtml(value), 80)
      };

    case 'file':
      return {
        ...base,
        type: 'text',
        sortable: false,
        formatter: (value) => fileLabel(value)
      };

    default:
      return { ...base, type: 'text' };
  }
}

function optionLabel(
  options: ModuleFieldOption[] | undefined,
  value: unknown
): string {
  if (value === null || value === undefined || value === '') {
    return '';
  }
  const match = (options ?? []).find(
    (option) => String(option.value) === String(value)
  );
  return match ? match.label : String(value);
}

function stripHtml(value: unknown): string {
  return typeof value === 'string' ? value.replace(/<[^>]*>/g, ' ').trim() : '';
}

function truncate(value: string, max: number): string {
  return value.length > max ? `${value.slice(0, max)}…` : value;
}

function fileLabel(value: unknown): string {
  if (Array.isArray(value)) {
    return String(value.length);
  }
  if (typeof value === 'string' && value !== '') {
    const parts = value.split('/');
    return parts[parts.length - 1];
  }
  return '';
}

function isNumber(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value);
}
