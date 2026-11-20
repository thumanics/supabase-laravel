import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, HostListener, computed, inject, signal, viewChild } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { DomSanitizer, SafeHtml } from '@angular/platform-browser';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { OpsError } from '../ops/ops-http';
import {
  EMAIL_LOCALES,
  EmailLocale,
  EmailTemplateDetail,
  EmailTemplateDraft,
  EmailTemplateVariable,
  EmailTemplatesService,
  isEmailLocale,
  templateI18nKey,
  variableTag
} from './email-templates.service';
import { HasUnsavedChanges } from './unsaved-changes.guard';

export const EMAIL_ADDRESS = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export type PreviewWidth = 'desktop' | 'mobile';
export type PreviewScheme = 'light' | 'dark';

/**
 * The preview is the page the API drew. Its dark rules sit under
 * `prefers-color-scheme: dark`, which an iframe cannot be told about: the
 * condition is made always true (dark) or never true (light) so the toggle
 * shows both.
 */
export function withScheme(html: string, scheme: PreviewScheme): string {
  return html.replace('(prefers-color-scheme: dark)', scheme === 'dark' ? 'all' : 'not all');
}

type Field = 'subject' | 'preheader' | 'body';

/**
 * Studio › Modèles d'e-mails › editor of one template in one language: the
 * subject, the preheader and the body (limited Markdown + the `{{ }}` /
 * `{% %}` tags), a panel of the variables the template may use (a click
 * inserts one), a live preview drawn by the API with sample data (desktop /
 * mobile width, light / dark), a test send, and the way back to the default.
 * Nothing is rendered here: the preview is the HTML of the API, shown in a
 * sandboxed iframe without scripts.
 */
@Component({
  selector: 'vex-studio-email-template-editor',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MatButtonModule,
    MatButtonToggleModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressBarModule,
    PageToolbarComponent,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './email-template-editor.component.html',
  styles: `
    .et-grid {
      display: grid;
      gap: 16px;
      grid-template-columns: minmax(0, 1fr);
      padding: 0 24px 24px;
    }

    @media (min-width: 1280px) {
      .et-grid {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
      }
    }

    .et-card {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      box-shadow: var(--vex-card-shadow, none);
      display: flex;
      flex-direction: column;
      gap: 12px;
      padding: 16px;
    }

    .et-locales,
    .et-tools,
    .et-vars {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .et-body textarea {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      min-height: 320px;
    }

    .et-var {
      background: transparent;
      border: 1px solid var(--vex-foreground-divider);
      border-radius: 6px;
      color: inherit;
      cursor: pointer;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 12px;
      padding: 2px 8px;
    }

    .et-var:hover {
      border-color: var(--vex-color-primary-500, #4f46e5);
    }

    .et-var-list {
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .et-var-row {
      align-items: center;
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .et-stage {
      background: var(--vex-background-hover, #f4f4f5);
      border-radius: 8px;
      display: flex;
      justify-content: center;
      overflow: auto;
      padding: 12px;
    }

    .et-frame {
      background: #fff;
      border: 0;
      border-radius: 6px;
      height: 640px;
      max-width: 100%;
      transition: width 0.15s ease;
    }
  `
})
export class EmailTemplateEditorComponent implements HasUnsavedChanges {
  private readonly api = inject(EmailTemplatesService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly sanitizer = inject(DomSanitizer);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly locales = EMAIL_LOCALES;
  protected readonly i18nKey = templateI18nKey;
  protected readonly variableTag = variableTag;

  readonly bodyField = viewChild<ElementRef<HTMLTextAreaElement>>('bodyField');

  readonly key = signal('');
  readonly locale = signal<EmailLocale>('fr');
  readonly detail = signal<EmailTemplateDetail | null>(null);
  readonly loading = signal(false);
  readonly loadError = signal<OpsError | null>(null);

  readonly subject = signal('');
  readonly preheader = signal('');
  readonly body = signal('');
  readonly fieldErrors = signal<Partial<Record<Field, string[]>>>({});

  readonly saving = signal(false);
  readonly width = signal<PreviewWidth>('desktop');
  readonly scheme = signal<PreviewScheme>('light');
  readonly previewHtml = signal('');
  readonly previewSubject = signal('');
  readonly previewError = signal<string[]>([]);

  readonly testAddress = signal('');
  readonly testing = signal(false);
  readonly testResult = signal<'sent' | 'failed' | null>(null);

  readonly draft = computed<EmailTemplateDraft>(() => ({ subject: this.subject(), preheader: this.preheader(), body: this.body() }));
  readonly dirty = computed(() => {
    const saved = this.detail();
    const draft = this.draft();
    return saved !== null && (draft.subject !== saved.subject || draft.preheader !== saved.preheader || draft.body !== saved.body);
  });
  readonly canSave = computed(() => this.dirty() && this.subject().trim() !== '' && this.body().trim() !== '' && !this.saving());
  readonly addressValid = computed(() => EMAIL_ADDRESS.test(this.testAddress().trim()));
  readonly isDefaultText = computed(() => {
    const saved = this.detail();
    return saved !== null && !saved.custom;
  });

  /** The iframe content: the API page, with the colour scheme the toggle asks for. */
  readonly frame = computed<SafeHtml>(() =>
    // The HTML comes from our API (allowlist sanitizer on the server) and is shown in a sandbox without scripts.
    this.sanitizer.bypassSecurityTrustHtml(withScheme(this.previewHtml(), this.scheme()))
  );

  private timer: ReturnType<typeof setTimeout> | null = null;
  private previewSequence = 0;

  constructor() {
    this.route.paramMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((params) => {
      const locale = params.get('locale');
      this.key.set(params.get('key') ?? '');
      this.locale.set(isEmailLocale(locale) ? locale : 'fr');
      void this.load();
    });
    this.destroyRef.onDestroy(() => this.timer !== null && clearTimeout(this.timer));
  }

  hasUnsavedChanges(): boolean {
    return this.dirty();
  }

  @HostListener('window:beforeunload', ['$event'])
  protected warnBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.dirty()) {
      event.preventDefault();
    }
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.detail(this.key(), this.locale());
    this.loading.set(false);
    this.loadError.set(error);
    if (data) {
      this.apply(data);
      void this.refreshPreview();
    }
  }

  setField(field: Field, event: Event): void {
    const value = (event.target as HTMLInputElement | HTMLTextAreaElement).value;
    this[field].set(value);
    this.fieldErrors.update((errors) => ({ ...errors, [field]: undefined }));
    this.schedulePreview();
  }

  /** Puts `text` at the cursor of the body (replacing the selection, which `wrap` keeps between `text`'s two halves). */
  insert(before: string, after = ''): void {
    const field = this.bodyField()?.nativeElement;
    const value = this.body();
    const start = field?.selectionStart ?? value.length;
    const end = field?.selectionEnd ?? value.length;
    const selected = value.slice(start, end);
    const next = value.slice(0, start) + before + selected + after + value.slice(end);

    this.body.set(next);
    this.schedulePreview();
    if (field) {
      field.value = next;
      field.focus();
      const cursor = selected === '' ? start + before.length : start + before.length + selected.length + after.length;
      field.setSelectionRange(cursor, cursor);
    }
  }

  insertVariable(variable: EmailTemplateVariable): void {
    this.insert(variableTag(variable));
  }

  insertLink(variable: EmailTemplateVariable): void {
    this.insert('[', `]({{{ ${variable.name} }}})`);
  }

  insertButton(): void {
    const url = this.detail()?.variables.find((variable) => variable.type === 'url' && variable.name !== 'site.url');
    this.insert(`\n\n{% button ${url?.name ?? 'action_url'} "${this.translate.instant('studio_email_templates.editor.button_label')}" %}\n\n`);
  }

  setWidth(width: PreviewWidth): void {
    this.width.set(width);
  }

  setScheme(scheme: PreviewScheme): void {
    this.scheme.set(scheme);
  }

  schedulePreview(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
    }
    this.timer = setTimeout(() => void this.refreshPreview(), 500);
  }

  async refreshPreview(): Promise<void> {
    const sequence = ++this.previewSequence;
    const { data, error } = await this.api.preview(this.key(), this.locale(), this.draft());
    if (sequence !== this.previewSequence) {
      return;
    }
    if (data) {
      this.previewHtml.set(data.html);
      this.previewSubject.set(data.subject);
      this.previewError.set([]);
      return;
    }
    this.previewError.set(this.messagesOf(error));
  }

  async save(): Promise<void> {
    if (!this.canSave()) {
      return;
    }
    this.saving.set(true);
    const { data, error } = await this.api.save(this.key(), this.locale(), this.draft());
    this.saving.set(false);
    if (error) {
      this.fieldErrors.set(this.fieldsOf(error));
      this.snackbar.open(this.errorMessage(error), undefined, { duration: 6000 });
      return;
    }
    this.fieldErrors.set({});
    if (data) {
      this.apply(data);
    }
    this.snackbar.open(this.translate.instant('studio_email_templates.editor.saved'), undefined, { duration: 4000 });
  }

  async resetToDefault(): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant('studio_email_templates.editor.confirm_reset') }
        })
        .afterClosed()
    );
    if (confirmed !== true) {
      return;
    }
    const { data, error } = await this.api.reset(this.key(), this.locale());
    if (error) {
      this.snackbar.open(this.errorMessage(error), undefined, { duration: 6000 });
      return;
    }
    if (data) {
      this.apply(data);
      this.fieldErrors.set({});
      void this.refreshPreview();
    }
    this.snackbar.open(this.translate.instant('studio_email_templates.editor.reset_done'), undefined, { duration: 4000 });
  }

  async sendTest(): Promise<void> {
    if (!this.addressValid() || this.testing()) {
      return;
    }
    this.testing.set(true);
    this.testResult.set(null);
    const { data, error } = await this.api.sendTest(this.key(), this.locale(), this.draft(), this.testAddress().trim());
    this.testing.set(false);
    if (error) {
      this.fieldErrors.set(this.fieldsOf(error));
      this.snackbar.open(error.status === 429 ? this.translate.instant('studio_email_templates.errors.throttled') : this.errorMessage(error), undefined, {
        duration: 6000
      });
      return;
    }
    this.testResult.set(data?.ok ? 'sent' : 'failed');
  }

  setAddress(event: Event): void {
    this.testAddress.set((event.target as HTMLInputElement).value);
  }

  openLocale(locale: EmailLocale): void {
    void this.router.navigate(['/index/studio/email-templates', this.key(), locale]);
  }

  private apply(detail: EmailTemplateDetail): void {
    this.detail.set(detail);
    this.subject.set(detail.subject);
    this.preheader.set(detail.preheader);
    this.body.set(detail.body);
  }

  private fieldsOf(error: OpsError): Partial<Record<Field, string[]>> {
    const out: Partial<Record<Field, string[]>> = {};
    for (const field of ['subject', 'preheader', 'body'] as const) {
      const messages = error.details?.[field];
      if (messages?.length) {
        out[field] = messages;
      }
    }
    return out;
  }

  private messagesOf(error: OpsError | null): string[] {
    if (!error) {
      return [];
    }
    const all = Object.values(error.details ?? {}).flat();
    return all.length > 0 ? all : [error.message];
  }

  private errorMessage(error: OpsError): string {
    if (error.code === 'reauthentication_required') {
      return this.translate.instant('studio_database.errors.reauthentication_required');
    }
    return `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
  }
}
