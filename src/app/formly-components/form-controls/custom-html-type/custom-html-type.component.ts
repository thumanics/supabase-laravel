import { Component } from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { CommonModule } from '@angular/common';
import { DomSanitizer, SafeHtml } from '@angular/platform-browser';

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
  constructor(private sanitizer: DomSanitizer) {
    super();
  }

  getSafeHtml(): SafeHtml {
    const content = this.props['content'] || '';
    return this.sanitizer.bypassSecurityTrustHtml(content);
  }
}
