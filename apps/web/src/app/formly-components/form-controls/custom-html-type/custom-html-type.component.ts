import { Component, SecurityContext } from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { CommonModule } from '@angular/common';
import { DomSanitizer } from '@angular/platform-browser';

@Component({
  selector: 'formly-custom-html-type',
  standalone: true,
  imports: [CommonModule],
  template: `
    <div [innerHTML]="getSafeHtml()"></div>
  `,
  styles: []
})
export class CustomHtmlTypeComponent extends FieldType<FieldTypeConfig> {
  constructor(private readonly sanitizer: DomSanitizer) {
    super();
  }

  getSafeHtml(): string {
    const content = (this.props['content'] as string | undefined) ?? '';
    return this.sanitizer.sanitize(SecurityContext.HTML, content) ?? '';
  }
}
