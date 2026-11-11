import { ChangeDetectionStrategy, Component, Type } from '@angular/core';
import { FieldWrapper, FormlyFieldConfig } from '@ngx-formly/core';

/** Formly types rendered as a switch on a full-width row. */
const SWITCH_TYPES = ['checkbox', 'toggle', 'slide-toggle'];
/** Formly types that take the whole width of the form grid. */
const FULL_WIDTH_TYPES = ['textarea', 'file', 'quill-editor'];

/**
 * Formly wrapper of the switches of the settings page: one full-width
 * `sp-row`, the label and its help on the left, the switch on the right.
 * The label is read from `props.rowLabel` (see `toSettingFields`), so the
 * control does not repeat it. Text fields are NOT wrapped: they keep the
 * Material rendering of the template (floating label inside the field).
 */
@Component({
  selector: 'vex-setting-row',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="sp-row">
      <div class="sp-row__text">
        <label [attr.for]="id">{{ props['rowLabel'] }}</label>
        @if (props['rowHelp']) {
          <div class="sp-row__help">{{ props['rowHelp'] }}</div>
        }
      </div>
      <div class="sp-row__control">
        <ng-container #fieldComponent></ng-container>
      </div>
    </div>
  `
})
export class SettingRowWrapperComponent extends FieldWrapper {}

/**
 * Flattens Formly groups into the cells of the settings form grid
 * (`sp-fields`: 1 column, 2 from 768px, 3 from 1280px). A text field keeps
 * its standard Material rendering; a boolean becomes a switch on a
 * full-width row (`SettingRowWrapperComponent`); a textarea or an upload
 * takes the whole width. Every cell carries the class `setting-<key>`.
 * Returns new field objects: the input is not mutated.
 */
export function toSettingFields(
  fields: FormlyFieldConfig[],
  wrapper: Type<FieldWrapper> = SettingRowWrapperComponent
): FormlyFieldConfig[] {
  return fields
    .flatMap((field) => (field.key === undefined && field.fieldGroup ? field.fieldGroup : [field]))
    .map((field) => {
      const type = typeof field.type === 'string' ? field.type : '';
      const cell = `sp-field setting-${String(field.key)}`;

      if (SWITCH_TYPES.includes(type)) {
        return {
          ...field,
          type: 'slide-toggle',
          className: `${cell} sp-field--full`,
          wrappers: [wrapper],
          props: {
            ...field.props,
            label: undefined,
            rowLabel: field.props?.label,
            rowHelp: field.props?.description,
            description: undefined
          }
        };
      }

      return {
        ...field,
        className: FULL_WIDTH_TYPES.includes(type) ? `${cell} sp-field--full` : cell
      };
    });
}
