import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type EmailLocale = 'fr' | 'en' | 'pt';
export type EmailTemplateGroup = 'auth' | 'account' | 'ops';

export const EMAIL_LOCALES: readonly EmailLocale[] = ['fr', 'en', 'pt'];

export interface EmailLocaleState {
  custom: boolean;
  updated_at: string | null;
}

export interface EmailTemplateItem {
  key: string;
  locales: Record<EmailLocale, EmailLocaleState>;
}

export interface EmailLayout {
  accent_color: string;
  show_logo: boolean;
  footer_text: Record<EmailLocale, string>;
}

/** `GET /api/studio/email-templates`: the templates by group and the options of the shared layout. */
export interface EmailTemplatesOverview {
  groups: { key: EmailTemplateGroup; templates: EmailTemplateItem[] }[];
  locales: EmailLocale[];
  layout: EmailLayout;
}

export interface EmailTemplateVariable {
  name: string;
  /** `url` variables can also be used raw (`{{{ name }}}`) and in a button. */
  type: 'text' | 'url';
  sample: string;
}

/** The fields the administrator edits (and the preview / test send render). */
export interface EmailTemplateDraft {
  subject: string;
  preheader: string;
  body: string;
}

export interface EmailTemplateDetail extends EmailTemplateDraft {
  key: string;
  locale: EmailLocale;
  custom: boolean;
  default: EmailTemplateDraft;
  updated_at: string | null;
  variables: EmailTemplateVariable[];
}

export interface EmailPreview {
  subject: string;
  html: string;
  text: string;
}

export interface EmailTestResult {
  ok: boolean;
  error: string | null;
}

export function isEmailLocale(value: unknown): value is EmailLocale {
  return typeof value === 'string' && (EMAIL_LOCALES as readonly string[]).includes(value);
}

/** The i18n key of a template (`auth.magic_link` → `auth_magic_link`). */
export function templateI18nKey(key: string): string {
  return key.replace(/\./g, '_');
}

/** Insertion of a variable in the template language: `{{ name }}`. */
export function variableTag(variable: EmailTemplateVariable): string {
  return `{{ ${variable.name} }}`;
}

/**
 * `/api/studio/email-templates` (administrators). Writes, the layout and the
 * test send need a recent authentication: the password is asked once and the
 * call retried (ReauthService). The preview never stores anything.
 */
@Injectable({ providedIn: 'root' })
export class EmailTemplatesService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/email-templates`;

  overview(): Promise<OpsResult<EmailTemplatesOverview>> {
    return runOps(this.http.get<{ data: EmailTemplatesOverview }>(this.base), (body) => body.data);
  }

  detail(key: string, locale: EmailLocale): Promise<OpsResult<EmailTemplateDetail>> {
    return runOps(this.http.get<{ data: EmailTemplateDetail }>(`${this.base}/${key}/${locale}`), (body) => body.data);
  }

  save(key: string, locale: EmailLocale, draft: EmailTemplateDraft): Promise<OpsResult<EmailTemplateDetail>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: EmailTemplateDetail }>(`${this.base}/${key}/${locale}`, draft), (body) => body.data));
  }

  reset(key: string, locale: EmailLocale): Promise<OpsResult<EmailTemplateDetail>> {
    return this.reauth.run(() => runOps(this.http.delete<{ data: EmailTemplateDetail }>(`${this.base}/${key}/${locale}`), (body) => body.data));
  }

  preview(key: string, locale: EmailLocale, draft: EmailTemplateDraft): Promise<OpsResult<EmailPreview>> {
    return runOps(this.http.post<{ data: EmailPreview }>(`${this.base}/${key}/${locale}/preview`, draft), (body) => body.data);
  }

  sendTest(key: string, locale: EmailLocale, draft: EmailTemplateDraft, to: string): Promise<OpsResult<EmailTestResult>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: EmailTestResult }>(`${this.base}/${key}/${locale}/test`, { ...draft, to }), (body) => body.data)
    );
  }

  saveLayout(layout: EmailLayout): Promise<OpsResult<EmailLayout>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: { layout: EmailLayout } }>(`${this.base}/layout`, layout), (body) => body.data.layout));
  }
}
