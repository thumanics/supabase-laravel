import { toFormlyFields } from './module-field.mapper';
import { MODULE_FILES_BUCKET, fileRefOf, fileValueOf, withFileText } from './module-file-value';
import { toFormModel, toRecordPayload } from './module-record.mapper';
import { toColumns } from './module-local-query';
import { ModuleField } from './module.model';

const field = (key: string, type: ModuleField['type']): ModuleField => ({ key, label: key, type, required: false, order: 0 }) as ModuleField;

describe('the file field of a module', () => {
  const fields = [field('title', 'text'), field('photo', 'file')];
  const ref = { bucket: MODULE_FILES_BUCKET, path: 'modules/9b2f6a3e-aaaa-4bbb-8ccc-0123456789ab-photo.png', name: 'photo.png', size: 3, type: 'image/png' };
  const text = `${MODULE_FILES_BUCKET}/${ref.path}`;

  it('uploads through the storage client (so it can wait for the network)', () => {
    const config = toFormlyFields(fields).find((item) => item.key === 'photo');

    expect(config?.type).toBe('file');
    expect(config?.props?.['storage']).toEqual({ bucket: MODULE_FILES_BUCKET, folder: 'modules' });
  });

  it('writes the reference as text in the payload of a record, online or queued', () => {
    expect(toRecordPayload({ title: 'a', photo: ref }, fields).data['photo']).toBe(text);
    expect(toColumns({ title: 'a', photo: ref }, fields)['data__photo']).toBe(text);
    expect(toRecordPayload({ title: 'a', photo: null }, fields).data['photo']).toBeNull();
  });

  it('shows the text of a record as a reference, named after the file', () => {
    const model = toFormModel({ title: 'a', photo: text }, fields);

    expect(model['photo']).toEqual({ bucket: MODULE_FILES_BUCKET, path: ref.path, name: 'photo.png', size: 0, type: '' });
    expect(fileValueOf(model['photo'])).toBe(text);
  });

  it('leaves anything that is not a reference as it is', () => {
    expect(fileRefOf('plain')).toBe('plain');
    expect(fileRefOf(null)).toBeNull();
    expect(fileValueOf('plain')).toBe('plain');
    expect(withFileText({ photo: ref, other: ref }, fields)).toEqual({ photo: text, other: ref });
  });
});
