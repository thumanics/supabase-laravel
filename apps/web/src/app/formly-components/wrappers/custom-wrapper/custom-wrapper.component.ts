import { Component, ChangeDetectionStrategy } from '@angular/core';
import { FieldWrapper } from '@ngx-formly/core';

import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'formly-wrapper-custom',
  imports: [TranslateModule],
  template: `
    <div
      class="flex items-center justify-between gap-4 p-4 sm:p-6 bg-gray-50 rounded-lg">
      <div class="flex-1">
        @if (shouldShowLabel()) {
          <h3 class="text-lg sm:text-xl font-semibold">
            @if (props['translate'] && props['label']) {
              {{ props['label']! | translate }}
            }
            @if (!props['translate'] && props['label']) {
              {{ props['label'] }}
            }
          </h3>
        }
        <p class="text-sm text-gray-600 mt-1">
          @if (props['translate']) {
            {{ getDescriptionKey() | translate }}
          }
          @if (!props['translate']) {
            {{ getDescriptionKey() }}
          }
        </p>
      </div>
      <div>
        <ng-container #fieldComponent></ng-container>
      </div>
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.Eager,
  styles: []
})
export class CustomWrapperComponent extends FieldWrapper {
  getDescriptionKey(): string {
    const isActive = this.formControl?.value;
    if (this.props['description'] && this.props['descriptionInactive']) {
      return isActive
        ? this.props['description']
        : this.props['descriptionInactive'];
    }
    return '';
  }

  shouldShowLabel(): boolean {
    const label = this.props['label'];
    if (!label) return false;
    return !this.isTranslationNotFound(label);
  }

  isTranslationNotFound(text: string | undefined): boolean {
    if (!text) return false;
    return text.includes('translation-not-found');
  }
}
