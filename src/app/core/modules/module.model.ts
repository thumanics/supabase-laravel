/**
 * Runtime module contract — shared by the module engine and the admin UI.
 *
 * A "module" is a CRUD screen described by data, not by generated code: an
 * administrator composes it in the UI, the backend stores the definition, and
 * the Angular engine renders it at runtime under `/index/m/:slug`.
 *
 * This file mirrors, field for field, the `modules` table and the payload of
 * `GET /api/modules-manifest` in smart-back. Change one side, change the other.
 */

/** Field types an administrator can pick. Each maps to a registered Formly type. */
export type ModuleFieldType =
  | 'text'
  | 'textarea'
  | 'number'
  | 'boolean'
  | 'date'
  | 'datetime'
  | 'select'
  | 'multiselect'
  | 'email'
  | 'url'
  | 'phone'
  | 'richtext'
  | 'file';

/** Where a module's records live. */
export type ModuleDataSource =
  /** Records are stored generically by the backend (`module_records`). */
  | 'managed'
  /** The module is a UI over an existing, allow-listed API resource. */
  | 'resource';

export interface ModuleFieldOption {
  value: string | number;
  label: string;
}

export interface ModuleField {
  /** snake_case key, unique inside the module; also the JSON key of the record. */
  key: string;
  label: string;
  type: ModuleFieldType;
  required: boolean;
  /** Enforced by the backend with a per-module uniqueness check. */
  unique?: boolean;
  defaultValue?: string | number | boolean | null;
  /** SELECT / MULTISELECT only. */
  options?: ModuleFieldOption[];
  /** NUMBER: value bounds. TEXT/TEXTAREA: length bounds. */
  min?: number | null;
  max?: number | null;
  helpText?: string | null;
  placeholder?: string | null;
  /** Show this field as a column of the list. */
  showInTable: boolean;
  /** Display order in the form and in the table. */
  order: number;
}

export interface ModuleActions {
  create: boolean;
  edit: boolean;
  delete: boolean;
  deleteAll: boolean;
  show: boolean;
  search: boolean;
  export: boolean;
}

export interface ModuleDefinition {
  id: number;
  slug: string;
  label: string;
  labelSingular: string;
  description?: string | null;
  /** Material icon name without the `mat:` prefix. */
  icon: string;
  /** Hex colour used by the menu entry. */
  color: string;
  dataSource: ModuleDataSource;
  /** Set when `dataSource === 'resource'`: the allow-listed API resource key. */
  resource?: string | null;
  fields: ModuleField[];
  actions: ModuleActions;
  /** Roles allowed to open the module. Empty means "every authenticated role". */
  roles: string[];
  categoryId?: number | null;
  menuOrder: number;
  isEnabled: boolean;
  pageSize: number;
  createdAt?: string;
  updatedAt?: string;
}

/** A record of a `managed` module: identity plus the schema-driven payload. */
export interface ModuleRecord {
  id: number;
  data: Record<string, unknown>;
  created_at?: string;
  updated_at?: string;
}

/** Payload accepted by the admin UI when creating or updating a definition. */
export type ModuleDefinitionInput = Omit<
  ModuleDefinition,
  'id' | 'createdAt' | 'updatedAt'
>;

/** Default action set for a freshly created module. */
export const DEFAULT_MODULE_ACTIONS: ModuleActions = {
  create: true,
  edit: true,
  delete: true,
  deleteAll: false,
  show: true,
  search: true,
  export: false
};

/** Field types offered in the builder, with the label shown to administrators. */
export const MODULE_FIELD_TYPES: ReadonlyArray<{
  value: ModuleFieldType;
  labelKey: string;
  /** True when the type needs an option list. */
  hasOptions: boolean;
}> = [
  { value: 'text', labelKey: 'modules.field_types.text', hasOptions: false },
  { value: 'textarea', labelKey: 'modules.field_types.textarea', hasOptions: false },
  { value: 'number', labelKey: 'modules.field_types.number', hasOptions: false },
  { value: 'boolean', labelKey: 'modules.field_types.boolean', hasOptions: false },
  { value: 'date', labelKey: 'modules.field_types.date', hasOptions: false },
  { value: 'datetime', labelKey: 'modules.field_types.datetime', hasOptions: false },
  { value: 'select', labelKey: 'modules.field_types.select', hasOptions: true },
  { value: 'multiselect', labelKey: 'modules.field_types.multiselect', hasOptions: true },
  { value: 'email', labelKey: 'modules.field_types.email', hasOptions: false },
  { value: 'url', labelKey: 'modules.field_types.url', hasOptions: false },
  { value: 'phone', labelKey: 'modules.field_types.phone', hasOptions: false },
  { value: 'richtext', labelKey: 'modules.field_types.richtext', hasOptions: false },
  { value: 'file', labelKey: 'modules.field_types.file', hasOptions: false }
];

/** Slug and field-key shape enforced on both sides. */
export const MODULE_SLUG_PATTERN = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;
export const MODULE_FIELD_KEY_PATTERN = /^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/;

/** Base path of the runtime module screens. */
export const MODULE_ROUTE_PREFIX = 'm';

/** API resource path holding the records of a managed module. */
export function moduleRecordsResource(slug: string): string {
  return `modules/${slug}/records`;
}
