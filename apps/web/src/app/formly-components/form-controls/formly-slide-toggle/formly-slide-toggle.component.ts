import { Component, ChangeDetectionStrategy } from '@angular/core';

import { ReactiveFormsModule } from '@angular/forms';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatFormFieldModule } from '@angular/material/form-field';
import { FieldType, FieldTypeConfig, FormlyModule } from '@ngx-formly/core';
import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'app-formly-slide-toggle',
  imports: [
    ReactiveFormsModule,
    MatSlideToggleModule,
    MatFormFieldModule,
    FormlyModule,
    TranslateModule
  ],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <mat-slide-toggle
      [formControl]="formControl"
      [formlyAttributes]="field"
      [color]="props['color'] || 'primary'"
      class="self-start sm:self-center">
      {{ props.label || '' | translate }}
    </mat-slide-toggle>
  `
})
export class FormlySlideToggleComponent extends FieldType<FieldTypeConfig> {}
