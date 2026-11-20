import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { TranslateService } from '@ngx-translate/core';
import { OPS_API_URL, OpsError, OpsResult, runOps } from '../ops/ops-http';

export type EntryStatus = 'draft' | 'validated';
export type ReportId = 'journal' | 'ledger' | 'balance' | 'entries';
export type ExportFormat = 'csv' | 'pdf';

export const REPORTS: readonly ReportId[] = ['journal', 'ledger', 'balance', 'entries'];

export interface PaymentsMapping {
  enabled: boolean;
  journal: string;
  credit_account: string;
  fee_account: string;
  treasury: Record<string, string>;
}

export interface AccountingSettings {
  fiscal_start_month: number;
  default_currency: string;
  csv_separator: string;
  csv_decimal: string;
  csv_date_format: string;
  payments: PaymentsMapping;
}

export interface AccountingJournal {
  id: number;
  code: string;
  label: string;
  type: string;
  active: boolean;
}

export interface AccountingAccount {
  id: number;
  number: string;
  label: string;
  label_en: string | null;
  label_pt: string | null;
  class: number;
  type: string;
  active: boolean;
}

export interface AccountingMeta {
  settings: AccountingSettings;
  /** Decimals per currency (XOF 0). */
  currencies: Record<string, number>;
  journals: AccountingJournal[];
  journal_types: string[];
  account_types: string[];
  providers: string[];
  separators: string[];
  decimals: string[];
  date_formats: string[];
}

export interface EntryRow {
  id: number;
  reference: string | null;
  number: number | null;
  journal: { code: string; label: string };
  entry_date: string;
  label: string;
  piece_ref: string | null;
  currency: string;
  status: EntryStatus;
  source_type: string | null;
  source_id: string | null;
  source_kind: string | null;
  reverses_entry_id: number | null;
  /** Total of the debits, minor units. */
  total: number | null;
}

export interface EntryLineRow {
  line_no: number;
  account: string;
  account_label: string;
  label: string | null;
  debit: number;
  credit: number;
  currency: string;
  third_party: string | null;
}

export interface EntryDetail extends EntryRow {
  reversed_by: number | null;
  lines: EntryLineRow[];
}

export interface EntriesPage {
  items: EntryRow[];
  meta: { page: number; last_page: number; total: number; per_page: number };
}

export interface EntryFilters {
  status: EntryStatus | '';
  journal: string;
  from: string;
  to: string;
  q: string;
  account: string;
  page: number;
}

export const EMPTY_ENTRY_FILTERS: EntryFilters = { status: '', journal: '', from: '', to: '', q: '', account: '', page: 1 };

export interface AccountFilters {
  class: string;
  q: string;
  active: '' | '0' | '1';
}

export interface PeriodRow {
  id: number;
  number: number;
  starts_on: string;
  ends_on: string;
  closed: boolean;
  closed_at: string | null;
  drafts: number;
}

export interface FiscalYearRow {
  id: number;
  year: number;
  starts_on: string;
  ends_on: string;
  periods: PeriodRow[];
}

export interface ModuleInfo {
  id: number;
  slug: string;
  label: string;
  fields: { key: string; label: string; type: string }[];
}

export interface AccountSpec {
  account?: string;
  field?: string;
}

export interface ModuleRuleConfig {
  journal: string;
  currency: string;
  date_field: string;
  amount_field: string;
  label_template: string;
  piece_field?: string | null;
  debit: AccountSpec;
  credit: AccountSpec;
  condition?: { field: string; value: string };
}

export interface ModuleRuleRow {
  id: number;
  module_id: number;
  name: string;
  active: boolean;
  config: ModuleRuleConfig;
}

export interface RulesOverview {
  settings: AccountingSettings;
  modules: ModuleInfo[];
  module_rules: ModuleRuleRow[];
}

export interface PreviewRow {
  record_id: number;
  date: string;
  label: string;
  piece_ref: string | null;
  amount: number | null;
  debit_account: string | null;
  credit_account: string | null;
  status: 'new' | 'existing' | 'created' | 'error';
  error: string | null;
  entry_id: number | null;
}

export interface RulePreview {
  rows: PreviewRow[];
  totals: { records: number; new: number; created: number; existing: number; errors: number; amount: number };
  truncated: boolean;
}

export interface ExportRequest {
  report: ReportId;
  format: ExportFormat;
  from: string;
  to: string;
  journal: string;
  currency: string;
  include_drafts: boolean;
}

/** Decimals of a currency, as the API sends them (XOF and XAF have none). */
export function exponentOf(currency: string, table: Record<string, number> | undefined): number {
  return table?.[currency] ?? 2;
}

/** An amount in minor units as text: "1 250 000" for XOF, "1 250,50" for EUR. Integer arithmetic only. */
export function formatMinor(minor: number, currency: string, table: Record<string, number> | undefined): string {
  const exponent = exponentOf(currency, table);
  const sign = minor < 0 ? '-' : '';
  const abs = Math.abs(minor);
  const divisor = 10 ** exponent;
  const whole = Math.floor(abs / divisor)
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  return exponent === 0 ? `${sign}${whole}` : `${sign}${whole},${String(abs % divisor).padStart(exponent, '0')}`;
}

/** The refusal of the engine in words: `studio_accounting.errors.<code>`, else the message of the API. */
export function describeError(translate: TranslateService, error: OpsError): string {
  const key = `studio_accounting.errors.${error.code}`;
  const text = translate.instant(key);
  return text === key ? error.message : text;
}

/** Tone of the entry status pill. */
export function entryTone(status: EntryStatus): string {
  return status === 'validated' ? 'sp-pill--ok' : 'sp-pill--warn';
}

/** `/api/studio/accounting` (administrators). Validate, reverse and close need a recent authentication. */
@Injectable({ providedIn: 'root' })
export class AccountingService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/accounting`;

  meta(): Promise<OpsResult<AccountingMeta>> {
    return runOps(this.http.get<{ data: AccountingMeta }>(`${this.base}/meta`), (body) => body.data);
  }

  entries(filters: EntryFilters): Promise<OpsResult<EntriesPage>> {
    let params = new HttpParams();
    for (const key of ['status', 'journal', 'from', 'to', 'q', 'account'] as const) {
      if (filters[key]) {
        params = params.set(key, filters[key]);
      }
    }
    if (filters.page > 1) {
      params = params.set('page', filters.page);
    }
    return runOps(this.http.get<{ data: EntriesPage }>(`${this.base}/entries`, { params }), (body) => body.data);
  }

  entry(id: number): Promise<OpsResult<EntryDetail>> {
    return runOps(this.http.get<{ data: EntryDetail }>(`${this.base}/entries/${id}`), (body) => body.data);
  }

  deleteEntry(id: number): Promise<OpsResult<{ id: number }>> {
    return runOps(this.http.delete<{ data: { id: number } }>(`${this.base}/entries/${id}`), (body) => body.data);
  }

  validate(id: number): Promise<OpsResult<EntryDetail>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: EntryDetail }>(`${this.base}/entries/${id}/validate`, {}), (body) => body.data));
  }

  reverse(id: number, entryDate: string): Promise<OpsResult<EntryDetail>> {
    const body = entryDate ? { entry_date: entryDate } : {};
    return this.reauth.run(() => runOps(this.http.post<{ data: EntryDetail }>(`${this.base}/entries/${id}/reverse`, body), (res) => res.data));
  }

  accounts(filters: AccountFilters): Promise<OpsResult<AccountingAccount[]>> {
    let params = new HttpParams();
    if (filters.class) {
      params = params.set('class', filters.class);
    }
    if (filters.q.trim()) {
      params = params.set('q', filters.q.trim());
    }
    if (filters.active) {
      params = params.set('active', filters.active);
    }
    return runOps(this.http.get<{ data: { items: AccountingAccount[] } }>(`${this.base}/accounts`, { params }), (body) => body.data.items);
  }

  createAccount(input: { number: string; label: string; label_en: string | null; label_pt: string | null }): Promise<OpsResult<AccountingAccount>> {
    return runOps(this.http.post<{ data: AccountingAccount }>(`${this.base}/accounts`, input), (body) => body.data);
  }

  updateAccount(id: number, input: Partial<Pick<AccountingAccount, 'label' | 'label_en' | 'label_pt' | 'active'>>): Promise<OpsResult<AccountingAccount>> {
    return runOps(this.http.put<{ data: AccountingAccount }>(`${this.base}/accounts/${id}`, input), (body) => body.data);
  }

  journals(): Promise<OpsResult<AccountingJournal[]>> {
    return runOps(this.http.get<{ data: { items: AccountingJournal[] } }>(`${this.base}/journals`), (body) => body.data.items);
  }

  createJournal(input: { code: string; label: string; type: string }): Promise<OpsResult<AccountingJournal>> {
    return runOps(this.http.post<{ data: AccountingJournal }>(`${this.base}/journals`, input), (body) => body.data);
  }

  updateJournal(id: number, input: Partial<Pick<AccountingJournal, 'label' | 'type' | 'active'>>): Promise<OpsResult<AccountingJournal>> {
    return runOps(this.http.put<{ data: AccountingJournal }>(`${this.base}/journals/${id}`, input), (body) => body.data);
  }

  rules(): Promise<OpsResult<RulesOverview>> {
    return runOps(this.http.get<{ data: RulesOverview }>(`${this.base}/rules`), (body) => body.data);
  }

  saveSettings(input: Partial<Omit<AccountingSettings, 'payments'>> & { payments?: Partial<PaymentsMapping> }): Promise<OpsResult<AccountingSettings>> {
    return runOps(this.http.put<{ data: { settings: AccountingSettings } }>(`${this.base}/settings`, input), (body) => body.data.settings);
  }

  saveModuleRule(rule: { id: number | null; module_id: number; name: string; active: boolean; config: ModuleRuleConfig }): Promise<OpsResult<ModuleRuleRow>> {
    const { id, ...body } = rule;
    const request = id === null
      ? this.http.post<{ data: ModuleRuleRow }>(`${this.base}/rules/modules`, body)
      : this.http.put<{ data: ModuleRuleRow }>(`${this.base}/rules/modules/${id}`, body);
    return runOps(request, (res) => res.data);
  }

  deleteModuleRule(id: number): Promise<OpsResult<{ id: number }>> {
    return runOps(this.http.delete<{ data: { id: number } }>(`${this.base}/rules/modules/${id}`), (body) => body.data);
  }

  previewRule(id: number, from: string, to: string): Promise<OpsResult<RulePreview>> {
    return runOps(this.http.post<{ data: RulePreview }>(`${this.base}/rules/modules/${id}/preview`, { from, to }), (body) => body.data);
  }

  generateRule(id: number, from: string, to: string): Promise<OpsResult<RulePreview>> {
    return runOps(this.http.post<{ data: RulePreview }>(`${this.base}/rules/modules/${id}/generate`, { from, to }), (body) => body.data);
  }

  periods(): Promise<OpsResult<FiscalYearRow[]>> {
    return runOps(this.http.get<{ data: { years: FiscalYearRow[] } }>(`${this.base}/periods`), (body) => body.data.years);
  }

  closePeriod(id: number): Promise<OpsResult<{ id: number; closed: boolean; validated: number }>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: { id: number; closed: boolean; validated: number } }>(`${this.base}/periods/${id}/close`, {}), (body) => body.data));
  }

  /** A signed link (one minute, one use): open it at once, never store it. */
  exportLink(request: ExportRequest): Promise<OpsResult<{ url: string; expires_at: string }>> {
    const body: Record<string, unknown> = { report: request.report, format: request.format, include_drafts: request.include_drafts };
    for (const key of ['from', 'to', 'journal', 'currency'] as const) {
      if (request[key]) {
        body[key] = request[key];
      }
    }
    return runOps(this.http.post<{ data: { url: string; expires_at: string } }>(`${this.base}/exports/link`, body), (res) => res.data);
  }
}
