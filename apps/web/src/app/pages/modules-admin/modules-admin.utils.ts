import { FormlyFieldConfig } from '@ngx-formly/core';

import {
  DEFAULT_MODULE_ACTIONS,
  ModuleDefinition,
  ModuleDefinitionInput,
  ModuleField,
  ModuleFieldType,
  MODULE_FIELD_TYPES
} from 'src/app/core/modules/module.model';

/** Default number of records per page proposed for a new module. */
export const DEFAULT_MODULE_PAGE_SIZE = 15;

/** Fallback colour of a new module (tailwind blue-600). */
export const DEFAULT_MODULE_COLOR = '#2563eb';

/** Fallback icon of a new module. */
export const DEFAULT_MODULE_ICON = 'widgets';

/**
 * Turn any label into the kebab-case slug shape the backend enforces
 * (`MODULE_SLUG_PATTERN`). Accents are stripped, everything else collapses
 * into single dashes.
 */
export function slugify(value: string): string {
  return stripDiacritics(value)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .replace(/-{2,}/g, '-')
    .replace(/^([0-9])/, 'm$1');
}

/**
 * Turn any label into the snake_case key shape the backend enforces
 * (`MODULE_FIELD_KEY_PATTERN`).
 */
export function toFieldKey(value: string): string {
  return stripDiacritics(value)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .replace(/_{2,}/g, '_')
    .replace(/^([0-9])/, 'f$1');
}

/** True when the given type needs a non-empty option list. */
export function typeHasOptions(type: ModuleFieldType | null | undefined): boolean {
  return MODULE_FIELD_TYPES.some((t) => t.value === type && t.hasOptions);
}

/** A blank field row, ready to be pushed into the builder. */
export function createEmptyField(order: number): ModuleField {
  return {
    key: '',
    label: '',
    type: 'text',
    required: false,
    unique: false,
    defaultValue: null,
    options: [],
    min: null,
    max: null,
    helpText: null,
    placeholder: null,
    showInTable: true,
    order
  };
}

/** A blank definition, used by the dialog in create mode. */
export function createEmptyModuleInput(): ModuleDefinitionInput {
  return {
    slug: '',
    label: '',
    labelSingular: '',
    description: null,
    icon: DEFAULT_MODULE_ICON,
    color: DEFAULT_MODULE_COLOR,
    dataSource: 'managed',
    resource: null,
    fields: [],
    actions: { ...DEFAULT_MODULE_ACTIONS },
    roles: [],
    categoryId: null,
    menuOrder: 0,
    isEnabled: true,
    pageSize: DEFAULT_MODULE_PAGE_SIZE
  };
}

/** Strip server-managed keys so a definition can be fed back as an input. */
export function toModuleInput(
  definition: ModuleDefinition
): ModuleDefinitionInput {
  const { id, createdAt, updatedAt, ...input } = definition;
  return {
    ...createEmptyModuleInput(),
    ...input,
    actions: { ...DEFAULT_MODULE_ACTIONS, ...(input.actions ?? {}) },
    roles: Array.isArray(input.roles) ? [...input.roles] : [],
    fields: (input.fields ?? []).map((field, index) => ({
      ...createEmptyField(index),
      ...field,
      options: (field.options ?? []).map((option) => ({ ...option })),
      order: index
    }))
  };
}

/**
 * The input of the composer for a module proposed by the AI assistant: an
 * untrusted, possibly partial definition laid over a blank one, always a
 * disabled draft with managed records. The API validates it again on save.
 */
export function toDraftInput(
  draft: Partial<ModuleDefinitionInput>
): ModuleDefinitionInput {
  const blank = createEmptyModuleInput();
  const text = (value: unknown, fallback: string): string =>
    typeof value === 'string' && value.trim() !== '' ? value : fallback;
  const label = text(draft.label, '');
  return {
    ...blank,
    slug: slugify(text(draft.slug, label)),
    label,
    labelSingular: text(draft.labelSingular, label),
    description: typeof draft.description === 'string' ? draft.description : null,
    icon: text(draft.icon, blank.icon),
    color: text(draft.color, blank.color),
    isEnabled: false,
    fields: (Array.isArray(draft.fields) ? draft.fields : []).map(
      (field, index) => ({
        ...createEmptyField(index),
        ...field,
        options: (field.options ?? []).map((option) => ({ ...option })),
        order: index
      })
    )
  };
}

/**
 * Build the "-copy" variant used by the duplicate action. The slug must stay
 * unique, so it gets the suffix; the id is dropped by `toModuleInput`.
 */
export function toDuplicateInput(
  definition: ModuleDefinition
): ModuleDefinitionInput {
  const input = toModuleInput(definition);
  return {
    ...input,
    slug: slugify(`${input.slug}-copy`),
    label: `${input.label} (copy)`
  };
}

/**
 * Map the builder's field list onto a Formly config so the admin can see the
 * form they are composing. Deliberately local to the admin screen: the runtime
 * engine owns its own mapper and the two must be free to diverge.
 */
export function buildPreviewFields(
  fields: ModuleField[]
): FormlyFieldConfig[] {
  return [...fields]
    .sort((a, b) => a.order - b.order)
    .filter((field) => !!field.key)
    .map((field) => toPreviewField(field));
}

function toPreviewField(field: ModuleField): FormlyFieldConfig {
  const props: Record<string, unknown> = {
    label: field.label || field.key,
    placeholder: field.placeholder ?? '',
    description: field.helpText ?? '',
    required: field.required,
    disabled: true
  };

  if (field.min !== null && field.min !== undefined) {
    props['min'] = field.min;
    props['minLength'] = field.min;
  }
  if (field.max !== null && field.max !== undefined) {
    props['max'] = field.max;
    props['maxLength'] = field.max;
  }

  const options = (field.options ?? []).map((option) => ({
    value: option.value,
    label: option.label
  }));

  let type = 'input';

  switch (field.type) {
    case 'textarea':
    case 'richtext':
      type = 'textarea';
      props['rows'] = field.type === 'richtext' ? 5 : 3;
      break;
    case 'number':
      props['type'] = 'number';
      break;
    case 'boolean':
      type = 'checkbox';
      break;
    case 'date':
      props['type'] = 'date';
      break;
    case 'datetime':
      props['type'] = 'datetime-local';
      break;
    case 'select':
      type = 'select';
      props['options'] = options;
      break;
    case 'multiselect':
      type = 'select';
      props['multiple'] = true;
      props['options'] = options;
      break;
    case 'email':
      props['type'] = 'email';
      break;
    case 'url':
      props['type'] = 'url';
      break;
    case 'phone':
      props['type'] = 'tel';
      break;
    case 'file':
      props['type'] = 'file';
      break;
    default:
      props['type'] = 'text';
      break;
  }

  return {
    key: field.key,
    type,
    props,
    className: 'block w-full'
  };
}

function stripDiacritics(value: string): string {
  return (value ?? '')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '');
}
