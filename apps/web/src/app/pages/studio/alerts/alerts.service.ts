import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type AlertComparator = '>' | '>=' | '<' | '<=';
export type AlertSeverity = 'info' | 'warning' | 'critical';
export type AlertChannelType = 'email' | 'webhook' | 'sms' | 'in_app';
export type WebhookPreset = 'generic' | 'slack' | 'teams' | 'discord';
export type AlertDisplayState = 'ok' | 'pending' | 'firing' | 'unknown' | 'na' | 'disabled';
export type AlertEventType = 'fired' | 'resolved' | 'notified' | 'notify_failed';

export const ALERT_COMPARATORS: readonly AlertComparator[] = ['>', '>=', '<', '<='];
export const ALERT_SEVERITIES: readonly AlertSeverity[] = ['info', 'warning', 'critical'];
export const CHANNEL_TYPES: readonly AlertChannelType[] = ['email', 'webhook', 'sms', 'in_app'];
export const WEBHOOK_PRESETS: readonly WebhookPreset[] = ['generic', 'slack', 'teams', 'discord'];
export const EVENT_TYPES: readonly AlertEventType[] = ['fired', 'resolved', 'notified', 'notify_failed'];

export interface AlertMetric {
  key: string;
  unit: string;
  windowed: boolean;
  group: string;
}

export interface AlertRuleStatus {
  display: AlertDisplayState;
  state: 'ok' | 'pending' | 'firing';
  reading: 'value' | 'unknown' | 'na';
  since: string | null;
  last_value: number | null;
  last_evaluated_at: string | null;
  last_notified_at: string | null;
}

export interface AlertRule {
  id: number;
  name: string;
  enabled: boolean;
  metric: string;
  unit: string;
  comparator: AlertComparator;
  threshold: number;
  window_minutes: number;
  for_minutes: number;
  severity: AlertSeverity;
  channels: number[];
  repeat_minutes: number;
  notes: string | null;
  silenced: boolean;
  status: AlertRuleStatus;
}

/** Body of a rule; on an update every field is optional. */
export interface AlertRuleInput {
  name: string;
  enabled: boolean;
  metric: string;
  comparator: AlertComparator;
  threshold: number;
  window_minutes: number;
  for_minutes: number;
  severity: AlertSeverity;
  channels: number[];
  repeat_minutes: number;
  notes: string | null;
}

export interface AlertChannelSettings {
  recipients?: string[];
  phones?: string[];
  preset?: WebhookPreset;
  header_name?: string;
  /** Host of the webhook: the rest of its address is a secret. */
  host?: string;
}

export interface AlertChannel {
  id: number;
  name: string;
  type: AlertChannelType;
  enabled: boolean;
  settings: AlertChannelSettings;
  /** Names of the secrets that are set: the values are never sent by the API. */
  secrets_configured: string[];
  last_test_at: string | null;
  last_test_ok: boolean | null;
  last_error: string | null;
}

export interface AlertChannelInput {
  name: string;
  type: AlertChannelType;
  enabled: boolean;
  settings: AlertChannelSettings;
  /** Only the secrets typed: an empty one keeps the stored value. */
  secrets: Record<string, string>;
}

export type AlertChannelChanges = Partial<Omit<AlertChannelInput, 'type'>> & { clear_secrets?: string[] };

export interface AlertSilence {
  id: number;
  rule_id: number | null;
  until: string;
  reason: string;
  created_at: string | null;
}

export interface AlertSilenceInput {
  rule_id: number | null;
  until: string;
  reason: string;
}

export interface AlertsMeta {
  enabled: boolean;
  last_run_at: string | null;
  firing: number;
  metrics: AlertMetric[];
  comparators: AlertComparator[];
  severities: AlertSeverity[];
  channel_types: AlertChannelType[];
  presets: WebhookPreset[];
  retention_days: number;
}

export interface AlertsOverview {
  rules: AlertRule[];
  channels: AlertChannel[];
  silences: AlertSilence[];
  meta: AlertsMeta;
}

export interface MetricValue {
  key: string;
  unit: string;
  status: 'value' | 'unknown' | 'na';
  value: number | null;
}

export interface AlertEvent {
  id: number;
  rule_id: number | null;
  rule_name: string;
  type: AlertEventType;
  severity: AlertSeverity;
  metric: string;
  value: number | null;
  threshold: number | null;
  channel_id: number | null;
  channel_name: string | null;
  detail: string | null;
  created_at: string;
}

export interface AlertEventsPage {
  items: AlertEvent[];
  meta: { page: number; last_page: number; total: number; per_page: number };
}

export interface AlertEventFilters {
  type?: AlertEventType | '';
  severity?: AlertSeverity | '';
  rule_id?: number | null;
  page?: number;
}

export interface TestResult {
  ok: boolean;
  message: string;
}

/** Tone of the state pill. */
export function stateTone(state: AlertDisplayState): string {
  switch (state) {
    case 'firing':
      return 'sp-pill--danger';
    case 'ok':
      return 'sp-pill--ok';
    default:
      return '';
  }
}

/** The condition of a rule as a sentence fragment: `> 5 %`. */
export function conditionText(rule: Pick<AlertRule, 'comparator' | 'threshold' | 'unit'>): string {
  return `${rule.comparator} ${rule.threshold}${rule.unit ? ' ' + rule.unit : ''}`;
}

/**
 * `/api/studio/alerts` (administrators): rules, channels, history and
 * silences. The writes and the channel test need a recent authentication:
 * when the API answers `reauthentication_required` the password is asked
 * once and the call is retried (ReauthService).
 */
@Injectable({ providedIn: 'root' })
export class AlertsService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly base = `${inject(OPS_API_URL)}/studio/alerts`;

  overview(): Promise<OpsResult<AlertsOverview>> {
    return runOps(this.http.get<{ data: AlertsOverview }>(this.base), (body) => body.data);
  }

  metrics(window = 5): Promise<OpsResult<MetricValue[]>> {
    return runOps(
      this.http.get<{ data: MetricValue[] }>(`${this.base}/metrics`, { params: new HttpParams().set('window', window) }),
      (body) => body.data
    );
  }

  events(filters: AlertEventFilters = {}): Promise<OpsResult<AlertEventsPage>> {
    let params = new HttpParams();
    if (filters.type) {
      params = params.set('type', filters.type);
    }
    if (filters.severity) {
      params = params.set('severity', filters.severity);
    }
    if (filters.rule_id) {
      params = params.set('rule_id', filters.rule_id);
    }
    if (filters.page && filters.page > 1) {
      params = params.set('page', filters.page);
    }
    return runOps(this.http.get<{ data: AlertEventsPage }>(`${this.base}/events`, { params }), (body) => body.data);
  }

  createRule(input: AlertRuleInput): Promise<OpsResult<AlertRule>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: AlertRule }>(`${this.base}/rules`, input), (body) => body.data));
  }

  updateRule(id: number, changes: Partial<AlertRuleInput>): Promise<OpsResult<AlertRule>> {
    return this.reauth.run(() => runOps(this.http.put<{ data: AlertRule }>(`${this.base}/rules/${id}`, changes), (body) => body.data));
  }

  removeRule(id: number): Promise<OpsResult<null>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/rules/${id}`), () => null));
  }

  createChannel(input: AlertChannelInput): Promise<OpsResult<AlertChannel>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: AlertChannel }>(`${this.base}/channels`, input), (body) => body.data));
  }

  updateChannel(id: number, changes: AlertChannelChanges): Promise<OpsResult<AlertChannel>> {
    return this.reauth.run(() =>
      runOps(this.http.put<{ data: AlertChannel }>(`${this.base}/channels/${id}`, changes), (body) => body.data)
    );
  }

  removeChannel(id: number): Promise<OpsResult<null>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/channels/${id}`), () => null));
  }

  /** Sends one test message to the stored channel. */
  testChannel(id: number): Promise<OpsResult<TestResult>> {
    return this.reauth.run(() =>
      runOps(this.http.post<{ data: TestResult }>(`${this.base}/channels/${id}/test`, {}), (body) => body.data)
    );
  }

  createSilence(input: AlertSilenceInput): Promise<OpsResult<AlertSilence>> {
    return this.reauth.run(() => runOps(this.http.post<{ data: AlertSilence }>(`${this.base}/silences`, input), (body) => body.data));
  }

  removeSilence(id: number): Promise<OpsResult<null>> {
    return this.reauth.run(() => runOps(this.http.delete<null>(`${this.base}/silences/${id}`), () => null));
  }
}
