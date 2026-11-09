import {
  Component,
  SecurityContext,
  inject,
  ChangeDetectionStrategy
} from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';

import { DomSanitizer } from '@angular/platform-browser';

@Component({
  selector: 'formly-custom-html-type',
  imports: [],
  template: ` <div [innerHTML]="getSafeHtml()"></div> `,
  changeDetection: ChangeDetectionStrategy.Eager,
  styles: []
})
export class CustomHtmlTypeComponent extends FieldType<FieldTypeConfig> {
  private readonly sanitizer = inject(DomSanitizer);

  getSafeHtml(): string {
    const content = (this.props['content'] as string | undefined) ?? '';
    return this.sanitizer.sanitize(SecurityContext.HTML, content) ?? '';
  }
}
