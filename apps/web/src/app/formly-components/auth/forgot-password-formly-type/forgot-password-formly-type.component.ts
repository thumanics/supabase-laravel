import { Component, ChangeDetectionStrategy } from '@angular/core';
import { RouterLink } from '@angular/router';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';

@Component({
  selector: 'vex-forgot-password-formly-type',
  imports: [RouterLink],
  templateUrl: './forgot-password-formly-type.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styles: ``
})
export class ForgotPasswordFormlyTypeComponent extends FieldType<FieldTypeConfig> {}
