import { Component, ChangeDetectionStrategy } from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';

import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'formly-info-box-type',
  imports: [TranslateModule],
  template: `
    <div [class]="props['className'] || 'bg-blue-50 rounded-lg p-4 sm:p-6'">
      @if (props['title']) {
        <h4 class="font-semibold mb-3 text-base sm:text-lg">
          @if (props['translate']) {
            {{ props['title'] | translate }}
          }
          @if (!props['translate']) {
            {{ props['title'] }}
          }
        </h4>
      }
      @if (props['items'] && props['items'].length > 0) {
        <ul class="list-disc list-inside text-sm sm:text-base space-y-2">
          @for (item of props['items']; track item) {
            <li>
              @if (props['translate']) {
                {{ item | translate }}
              }
              @if (!props['translate']) {
                {{ item }}
              }
            </li>
          }
        </ul>
      }
      @if (props['content']) {
        <div>
          @if (props['translate']) {
            {{ props['content'] | translate }}
          }
          @if (!props['translate']) {
            {{ props['content'] }}
          }
        </div>
      }
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.Eager,
  styles: []
})
export class InfoBoxTypeComponent extends FieldType<FieldTypeConfig> {
  // Ce composant est utilisé uniquement pour l'affichage, pas de logique FormControl nécessaire
}
