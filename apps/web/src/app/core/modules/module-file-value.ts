import type { StorageObjectRef } from 'src/app/formly-components/file-upload/formly-field-file.component';
import { ModuleField } from './module.model';

/** The bucket the `file` fields of the runtime modules upload to (migration `create_module_files_bucket`). */
export const MODULE_FILES_BUCKET = 'module-files';

/** Folder of the objects of a module file field, inside the bucket. */
export const MODULE_FILES_FOLDER = 'modules';

/**
 * A `file` field of a module holds TEXT in the record (`<bucket>/<object name>`, what the API validates as a string):
 * the form works with the reference of the storage mode (`StorageObjectRef`). This is the only place that turns one
 * into the other, with the form model on one side and the payload of a record (online or queued) on the other.
 */
export function fileValueOf(value: unknown): unknown {
  if (isRef(value)) {
    return `${value.bucket}/${value.path}`;
  }
  return value;
}

/** The reference the form shows for the text a record holds; anything else is left as it is. */
export function fileRefOf(value: unknown): unknown {
  if (typeof value !== 'string') {
    return value;
  }
  const slash = value.indexOf('/');
  if (slash <= 0 || slash === value.length - 1) {
    return value;
  }
  const bucket = value.slice(0, slash);
  const path = value.slice(slash + 1);
  const last = path.split('/').pop() ?? path;
  // Objects of the form are named `<uuid>-<file name>`: the person knows the file by the name after it.
  const name = last.replace(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}-/i, '') || last;
  return { bucket, path, name, size: 0, type: '' } satisfies StorageObjectRef;
}

/** The values of a model with its `file` fields written as text. */
export function withFileText(model: Record<string, unknown>, fields: ModuleField[]): Record<string, unknown> {
  const next = { ...model };
  for (const field of fields ?? []) {
    if (field.type === 'file' && field.key in next) {
      next[field.key] = fileValueOf(next[field.key]);
    }
  }
  return next;
}

function isRef(value: unknown): value is StorageObjectRef {
  return typeof value === 'object' && value !== null && typeof (value as StorageObjectRef).bucket === 'string' && typeof (value as StorageObjectRef).path === 'string';
}
