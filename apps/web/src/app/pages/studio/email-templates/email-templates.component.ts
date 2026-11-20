import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageTab, PageTabsComponent } from 'src/app/shared/page-tabs/page-tabs.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { OpsError } from '../ops/ops-http';
import { EMAIL_LOCALES, EmailLayout, EmailLocale, EmailTemplatesOverview, EmailTemplatesService, templateI18nKey } from './email-templates.service';

export const HEX_COLOUR = /^#[0-9a-fA-F]{6}$/;

/**
 * Studio › Modèles d'e-mails: the templates by group with the state of each
 * language (default or customised), a link to the editor of each, and the
 * options of the shared layout (accent colour, logo, footer text per language).
 */
@Component({
  selector: 'vex-studio-email-templates',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatProgressBarModule,
    MatSlideToggleModule,
    PageTabsComponent,
    PageToolbarComponent,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './email-templates.component.html',
  styles: `
    .et-card {
      background: var(--vex-background-card);
      border: 1px solid var(--vex-foreground-divider);
      border-radius: var(--vex-border-radius, 8px);
      box-shadow: var(--vex-card-shadow, none);
      margin-bottom: 16px;
    }

    .et-card__title {
      margin: 0;
      padding: 14px 24px 0;
    }

    .et-colour {
      align-items: center;
      display: flex;
      gap: 12px;

      input[type='color'] {
        background: none;
        border: 1px solid var(--vex-foreground-divider);
        border-radius: 6px;
        cursor: pointer;
        height: 36px;
        padding: 2px;
        width: 48px;
      }
    }

    .et-footer-fields {
      display: grid;
      gap: 12px;
      grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    }
  `
})
export class EmailTemplatesComponent implements OnInit {
  private readonly api = inject(EmailTemplatesService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly locales = EMAIL_LOCALES;
  protected readonly i18nKey = templateI18nKey;

  readonly tabs = tabQuery(() => ['templates', 'layout']);
  protected readonly pageTabs: PageTab[] = [
    { key: 'templates', label: 'studio_email_templates.tabs.templates' },
    { key: 'layout', label: 'studio_email_templates.tabs.layout' }
  ];

  readonly overview = signal<EmailTemplatesOverview | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);

  readonly layout = signal<EmailLayout | null>(null);
  readonly saving = signal(false);
  readonly colourValid = computed(() => HEX_COLOUR.test(this.layout()?.accent_color ?? ''));

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error);
    if (data) {
      this.overview.set(data);
      this.layout.set({ ...data.layout, footer_text: { ...data.layout.footer_text } });
    }
  }

  setColour(value: string): void {
    this.layout.update((layout) => (layout ? { ...layout, accent_color: value } : layout));
  }

  setLogo(value: boolean): void {
    this.layout.update((layout) => (layout ? { ...layout, show_logo: value } : layout));
  }

  setFooter(locale: EmailLocale, event: Event): void {
    const value = (event.target as HTMLTextAreaElement).value;
    this.layout.update((layout) => (layout ? { ...layout, footer_text: { ...layout.footer_text, [locale]: value } } : layout));
  }

  async saveLayout(): Promise<void> {
    const layout = this.layout();
    if (!layout || !this.colourValid() || this.saving()) {
      return;
    }
    this.saving.set(true);
    const { data, error } = await this.api.saveLayout(layout);
    this.saving.set(false);
    if (error) {
      this.snackbar.open(this.errorMessage(error), undefined, { duration: 6000 });
      return;
    }
    if (data) {
      this.layout.set({ ...data, footer_text: { ...data.footer_text } });
    }
    this.snackbar.open(this.translate.instant('studio_email_templates.layout.saved'), undefined, { duration: 4000 });
  }

  private errorMessage(error: OpsError): string {
    if (error.code === 'reauthentication_required') {
      return this.translate.instant('studio_database.errors.reauthentication_required');
    }
    return `${this.translate.instant('studio_ops.common.error')} ${error.message}`;
  }
}
