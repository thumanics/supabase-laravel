import { ChangeDetectionStrategy, Component, Type } from '@angular/core';
import { FieldWrapper, FormlyConfig, FormlyFieldConfig } from '@ngx-formly/core';

/**
 * Formly wrapper of the settings page: one `sp-row` per field, the label and
 * its help on the left, the control on the right. The label is read from
 * `props.rowLabel` (see `toSettingRows`), so the control does not repeat it.
 */
@Component({
  selector: 'vex-setting-row',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="sp-row" [attr.data-testid]="'setting-' + key">
      <div class="sp-row__text">
        <label [attr.for]="id">
          {{ props['rowLabel'] }}
          @if (props.required) {
            <span aria-hidden="true">*</span>
          }
        </label>
        @if (props['rowHelp']) {
          <div class="sp-row__help">{{ props['rowHelp'] }}</div>
        }
      </div>
      <div class="w-full flex-none sm:w-80">
        <ng-container #fieldComponent></ng-container>
      </div>
    </div>
  `
})
export class SettingRowWrapperComponent extends FieldWrapper {}

/**
 * Flattens Formly groups into one field per row, each wrapped in
 * `SettingRowWrapperComponent` (in front of the wrappers the field or its
 * type already has). Returns new field objects: the input is not mutated.
 */
export function toSettingRows(
  fields: FormlyFieldConfig[],
  config: FormlyConfig,
  wrapper: Type<FieldWrapper> = SettingRowWrapperComponent
): FormlyFieldConfig[] {
  return fields
    .flatMap((field) => (field.key === undefined && field.fieldGroup ? field.fieldGroup : [field]))
    .map((field) => {
      const typeWrappers =
        typeof field.type === 'string' ? (config.getType(field.type, false)?.wrappers ?? []) : [];

      return {
        ...field,
        className: undefined,
        wrappers: [wrapper, ...(field.wrappers ?? typeWrappers)],
        props: {
          ...field.props,
          label: undefined,
          rowLabel: field.props?.label,
          rowHelp: field.props?.description ?? field.props?.placeholder,
          description: undefined
        }
      };
    });
}
