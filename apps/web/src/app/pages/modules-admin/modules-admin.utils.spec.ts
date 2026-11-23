import { ModuleDefinitionInput } from 'src/app/core/modules/module.model';
import { toDraftInput } from './modules-admin.utils';

describe('toDraftInput', () => {
  it('turns a proposal of the AI assistant into a disabled draft of the composer', () => {
    const input = toDraftInput({
      slug: 'Suppliers List',
      label: 'Suppliers',
      isEnabled: true,
      fields: [
        { key: 'name', label: 'Name', type: 'text', required: true, showInTable: true, order: 7 },
        { key: 'kind', label: 'Kind', type: 'select', required: false, showInTable: false, order: 9, options: [{ value: 'a', label: 'A' }] }
      ]
    } as Partial<ModuleDefinitionInput>);

    expect(input.slug).toBe('suppliers-list');
    expect(input.labelSingular).toBe('Suppliers');
    expect(input.isEnabled).toBeFalse();
    expect(input.dataSource).toBe('managed');
    expect(input.resource).toBeNull();
    expect(input.actions.create).toBeTrue();
    expect(input.fields.map((field) => [field.key, field.order, field.unique])).toEqual([
      ['name', 0, false],
      ['kind', 1, false]
    ]);
    expect(input.fields[0].options).toEqual([]);
    expect(input.fields[1].options).toEqual([{ value: 'a', label: 'A' }]);
  });

  it('survives a partial proposal', () => {
    const input = toDraftInput({});

    expect(input.label).toBe('');
    expect(input.fields).toEqual([]);
    expect(input.isEnabled).toBeFalse();
  });
});
