import { toFormlyFields, toTableColumns } from './module-field.mapper';
import { ModuleField } from './module.model';

function field(partial: Partial<ModuleField> & { key: string }): ModuleField {
  return {
    label: partial.key,
    type: 'text',
    required: false,
    showInTable: true,
    order: 0,
    ...partial
  } as ModuleField;
}

describe('ModuleFieldMapper', () => {
  describe('toFormlyFields', () => {
    it('sorts by order and keeps the field key', () => {
      const fields = toFormlyFields([
        field({ key: 'b', order: 2 }),
        field({ key: 'a', order: 1 })
      ]);

      expect(fields.map((f) => f.key)).toEqual(['a', 'b']);
    });

    it('maps every module type to a registered Formly type', () => {
      const expected: Record<string, string> = {
        text: 'input',
        textarea: 'textarea',
        number: 'input',
        boolean: 'slide-toggle',
        date: 'datepick',
        datetime: 'datepick',
        select: 'select',
        multiselect: 'select',
        email: 'input',
        url: 'input',
        phone: 'input',
        richtext: 'quill-editor',
        file: 'filepond'
      };

      Object.entries(expected).forEach(([moduleType, formlyType]) => {
        const [config] = toFormlyFields([
          field({ key: 'k', type: moduleType as ModuleField['type'] })
        ]);
        expect(config.type).toBe(formlyType);
      });
    });

    it('treats min/max as lengths for text and as bounds for numbers', () => {
      const [text] = toFormlyFields([
        field({ key: 't', type: 'text', min: 2, max: 8 })
      ]);
      expect(text.props?.['minLength']).toBe(2);
      expect(text.props?.['maxLength']).toBe(8);
      expect(text.props?.['min']).toBeUndefined();

      const [num] = toFormlyFields([
        field({ key: 'n', type: 'number', min: 2, max: 8 })
      ]);
      expect(num.props?.['min']).toBe(2);
      expect(num.props?.['max']).toBe(8);
      expect(num.props?.['maxLength']).toBeUndefined();
    });

    it('carries required, placeholder, helpText, defaultValue and options', () => {
      const [config] = toFormlyFields([
        field({
          key: 'status',
          type: 'multiselect',
          required: true,
          placeholder: 'Pick one',
          helpText: 'Helper',
          defaultValue: 'draft',
          options: [{ value: 'draft', label: 'Draft' }]
        })
      ]);

      expect(config.props?.required).toBe(true);
      expect(config.props?.placeholder).toBe('Pick one');
      expect(config.props?.description).toBe('Helper');
      expect(config.props?.['multiple']).toBe(true);
      expect(config.props?.options).toEqual([
        { value: 'draft', label: 'Draft' }
      ]);
      expect(config.defaultValue).toBe('draft');
    });
  });

  describe('toTableColumns', () => {
    it('keeps only showInTable fields, in order, plus an actions column', () => {
      const columns = toTableColumns([
        field({ key: 'hidden', showInTable: false, order: 0 }),
        field({ key: 'second', order: 2 }),
        field({ key: 'first', order: 1 })
      ]);

      expect(columns.map((c) => c.property)).toEqual([
        'first',
        'second',
        'actions'
      ]);
    });

    it('adds the leading checkbox column only when selectable', () => {
      const withSelection = toTableColumns([field({ key: 'a' })], {
        selectable: true
      });
      expect(withSelection[0].property).toBe('checkbox');

      const withoutSelection = toTableColumns([field({ key: 'a' })]);
      expect(withoutSelection[0].property).toBe('a');
    });

    it('renders select values through their option label', () => {
      const [column] = toTableColumns([
        field({
          key: 'status',
          type: 'select',
          options: [{ value: 'draft', label: 'Draft' }]
        })
      ]);

      expect(column.formatter?.('draft')).toBe('Draft');
      expect(column.formatter?.('unknown')).toBe('unknown');
    });

    it('maps date fields to the date column type', () => {
      const [column] = toTableColumns([field({ key: 'due', type: 'date' })]);
      expect(column.type).toBe('date');
    });
  });
});
