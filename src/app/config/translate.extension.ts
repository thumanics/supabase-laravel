import { FormlyExtension, FormlyFieldConfig } from '@ngx-formly/core';
import { TranslateService } from '@ngx-translate/core';
import { map } from 'rxjs/operators';

export class TranslateExtension implements FormlyExtension {
  constructor(private translate: TranslateService) {}

  prePopulate(field: FormlyFieldConfig) {
    const props = field.props || {};
    const validation = field.validation || {};
    const messages = validation.messages || {};

    // Check if should translate
    if (!props['translate'] || props['_translated']) {
      return;
    }

    // Mark as translated
    props['_translated'] = true;

    // Setup translations
    const expressions: Record<string, any> = {
      ...(field.expressions || {})
    };

    // Translate label if exists
    if (props.label) {
      expressions['props.label'] = this.translate.stream(props.label);
    }

    // Translate placeholder if exists
    if (props.placeholder) {
      expressions['props.placeholder'] = this.translate.stream(props.placeholder);
    }

    // Translate description if exists
    if (props.description) {
      expressions['props.description'] = this.translate.stream(props.description);
    }

    // Translate options if exists (for select, radio, checkbox fields)
    if (props.options && Array.isArray(props.options)) {
      // Store original options with translation keys
      const originalOptions = [...props.options];

      // Create expression that watches language changes and translates options
      expressions['props.options'] = this.translate.onLangChange.pipe(
        map(() => originalOptions.map((option: any) => {
          if (typeof option === 'object' && option.label) {
            return {
              ...option,
              label: this.translate.instant(option.label)
            };
          }
          return option;
        }))
      );

      // Immediately translate options for initial render
      props.options = originalOptions.map((option: any) => {
        if (typeof option === 'object' && option.label) {
          return {
            ...option,
            label: this.translate.instant(option.label)
          };
        }
        return option;
      });
    }

    // Translate validation messages if exists
    Object.entries(messages).forEach(([key, message]) => {
      if (typeof message === 'string') {
        expressions[`validation.messages.${key}`] = this.translate.stream(message);
      }
    });

    if (Object.keys(expressions).length > 0) {
      field.expressions = expressions;
    }
  }
}

export function registerTranslateExtension(translate: TranslateService) {
  return {
    extensions: [
      {
        name: 'translate',
        extension: new TranslateExtension(translate),
      },
    ],
  };
}