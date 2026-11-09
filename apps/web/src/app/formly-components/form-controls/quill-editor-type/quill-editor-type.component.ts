import {
  Component,
  OnInit,
  AfterViewInit,
  ChangeDetectorRef,
  inject,
  ChangeDetectionStrategy
} from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';

import { ReactiveFormsModule } from '@angular/forms';
import { QuillModule } from 'ngx-quill';
import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'formly-quill-editor-type',
  imports: [ReactiveFormsModule, QuillModule, TranslateModule],
  template: `
    <div class="w-full">
      @if (props['label']) {
        <label class="block text-sm font-medium text-gray-700 mb-2">
          @if (props['translate']) {
            {{ props['label'] | translate }}
          }
          @if (!props['translate']) {
            {{ props['label'] }}
          }
        </label>
      }
      <quill-editor
        [placeholder]="getPlaceholder()"
        [modules]="props['modules'] || defaultModules"
        (onEditorCreated)="onEditorCreated($event)"
        (onContentChanged)="onContentChanged($event)"
        class="bg-white w-full">
      </quill-editor>
      @if (props['hint']) {
        <p class="text-xs text-gray-500 mt-2">
          @if (props['translate']) {
            {{ props['hint'] | translate }}
          }
          @if (!props['translate']) {
            {{ props['hint'] }}
          }
        </p>
      }
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.Eager,
  styles: [
    `
      :host ::ng-deep quill-editor {
        display: block;
        width: 100%;
      }

      :host ::ng-deep .ql-toolbar {
        border: 1px solid #e5e7eb;
        border-top-left-radius: 0.375rem;
        border-top-right-radius: 0.375rem;
        background-color: #f9fafb;
        padding: 0.5rem;
      }

      :host ::ng-deep .ql-container {
        border: 1px solid #e5e7eb;
        border-top: none;
        border-bottom-left-radius: 0.375rem;
        border-bottom-right-radius: 0.375rem;
        min-height: 200px;
        font-size: 14px;
        width: 100%;
      }

      :host ::ng-deep .ql-editor {
        min-height: 200px;
        padding: 1rem;
      }

      :host ::ng-deep .ql-editor.ql-blank::before {
        color: #9ca3af;
        font-style: normal;
        left: 1rem;
        right: 1rem;
      }

      :host ::ng-deep quill-editor[disabled] .ql-toolbar {
        background-color: #f3f4f6;
        opacity: 0.6;
        pointer-events: none;
      }

      :host ::ng-deep quill-editor[disabled] .ql-container {
        background-color: #f9fafb;
        opacity: 0.6;
      }

      :host ::ng-deep quill-editor[disabled] .ql-editor {
        cursor: not-allowed;
      }

      :host ::ng-deep .ql-toolbar button {
        width: 28px;
        height: 28px;
      }

      :host ::ng-deep .ql-toolbar .ql-stroke {
        stroke: #374151;
      }

      :host ::ng-deep .ql-toolbar .ql-fill {
        fill: #374151;
      }

      :host ::ng-deep .ql-toolbar button:hover .ql-stroke,
      :host ::ng-deep .ql-toolbar button:focus .ql-stroke {
        stroke: #1f2937;
      }

      :host ::ng-deep .ql-toolbar button:hover .ql-fill,
      :host ::ng-deep .ql-toolbar button:focus .ql-fill {
        fill: #1f2937;
      }

      :host ::ng-deep .ql-toolbar button.ql-active .ql-stroke {
        stroke: #3b82f6;
      }

      :host ::ng-deep .ql-toolbar button.ql-active .ql-fill {
        fill: #3b82f6;
      }

      @media (max-width: 640px) {
        :host ::ng-deep .ql-toolbar {
          padding: 0.375rem;
        }

        :host ::ng-deep .ql-toolbar .ql-formats {
          margin-right: 0.25rem !important;
        }

        :host ::ng-deep .ql-container {
          min-height: 150px;
          font-size: 13px;
        }

        :host ::ng-deep .ql-editor {
          min-height: 150px;
          padding: 0.75rem;
        }

        :host ::ng-deep .ql-editor.ql-blank::before {
          left: 0.75rem;
          right: 0.75rem;
        }

        :host ::ng-deep .ql-toolbar button {
          width: 24px;
          height: 24px;
        }
      }
    `
  ]
})
export class QuillEditorTypeComponent
  extends FieldType<FieldTypeConfig>
  implements OnInit, AfterViewInit
{
  private cdr = inject(ChangeDetectorRef);

  defaultModules = {
    toolbar: [
      ['bold', 'italic', 'underline', 'strike'],
      ['blockquote', 'code-block'],
      [{ list: 'ordered' }, { list: 'bullet' }],
      [{ header: [1, 2, 3, 4, 5, 6, false] }],
      [{ color: [] }, { background: [] }],
      ['clean'],
      ['link']
    ]
  };

  private quillEditor: any;
  private isInitializing = false;

  ngOnInit(): void {
    // Subscribe to formControl value changes to update Quill editor
    if (this.formControl) {
      this.formControl.valueChanges.subscribe((value) => {
        if (this.quillEditor && !this.isInitializing) {
          const currentContent = this.quillEditor.root.innerHTML;
          // Only update if the value is different from current content
          if (value !== currentContent) {
            this.isInitializing = true;
            try {
              // Save current selection
              const selection = this.quillEditor.getSelection();

              // Update content
              this.quillEditor.clipboard.dangerouslyPasteHTML(
                value || '',
                'silent'
              );

              // Restore selection if it was valid
              if (selection && selection.index !== null) {
                try {
                  this.quillEditor.setSelection(
                    selection.index,
                    selection.length
                  );
                } catch {
                  // Ignore selection errors - content was updated successfully
                  this.quillEditor.blur();
                }
              } else {
                this.quillEditor.blur();
              }
            } catch (error) {
              console.error('Error updating Quill content:', error);
            }
            setTimeout(() => {
              this.isInitializing = false;
            }, 100);
          }
        }
      });
    }
  }

  ngAfterViewInit(): void {
    this.cdr.detectChanges();
  }

  getPlaceholder(): string {
    return this.props['placeholder'] || '';
  }

  onEditorCreated(quill: any): void {
    this.quillEditor = quill;
    this.isInitializing = true;

    // Set initial content from formControl
    if (this.formControl && this.formControl.value) {
      const content = this.formControl.value;

      try {
        // Use dangerouslyPasteHTML for direct HTML insertion
        quill.clipboard.dangerouslyPasteHTML(content, 'silent');

        // Remove focus to prevent range errors
        quill.blur();
      } catch (error) {
        console.error('Error setting initial content:', error);
      }
    }

    // Mark initialization as complete after a delay
    setTimeout(() => {
      this.isInitializing = false;
      this.formControl?.markAsPristine();
    }, 300);

    // Listen to text changes and update the form control
    quill.on('text-change', (_delta: any, _oldDelta: any, source: string) => {
      if (source === 'user' && !this.isInitializing) {
        const html = quill.root.innerHTML;
        // Use setValue to ensure the value is properly updated
        this.formControl?.setValue(html);
        // Mark as dirty so Formly knows the value has changed
        this.formControl?.markAsDirty();
      }
    });
  }

  onContentChanged(_event: any): void {
    // This is called by ngx-quill, but we handle changes via quill.on('text-change') instead
  }
}
