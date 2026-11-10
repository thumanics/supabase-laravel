import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { LaravelPage, OPS_API_URL, OpsPage, OpsResult, runOps, toPage, toParams } from '../ops-http';

export const WEBHOOK_EVENTS = ['insert', 'update', 'delete'] as const;
export type WebhookEvent = (typeof WEBHOOK_EVENTS)[number];

export const DELIVERY_STATUSES = ['pending', 'succeeded', 'failed'] as const;
export type DeliveryStatus = (typeof DELIVERY_STATUSES)[number];

/** A database webhook (`SupabaseLaravel\Webhooks\Http\Resources\WebhookResource`). */
export interface Webhook {
  id: number;
  name: string;
  table: string;
  events: WebhookEvent[];
  url: string;
  enabled: boolean;
  headers: Record<string, string> | null;
  timeout_seconds: number | null;
  /** Only in the answer of the request that set it (creation, rotation). */
  secret?: string;
  created_at: string | null;
  updated_at: string | null;
}

export interface WebhookInput {
  name: string;
  table: string;
  events: WebhookEvent[];
  url: string;
  enabled?: boolean;
  headers?: Record<string, string> | null;
  timeout_seconds?: number | null;
  /** Sent only to rotate the secret (16 characters at least). */
  secret?: string;
}

/** A table a webhook can listen to (published in config/realtime.php). */
export interface WebhookTable {
  table: string;
  events: WebhookEvent[];
}

export interface WebhookDelivery {
  id: number;
  webhook_id: number;
  event_id: string;
  attempt: number;
  manual: boolean;
  type: string;
  table: string;
  status: DeliveryStatus;
  response_status: number | null;
  error: string | null;
  duration_ms: number | null;
  scheduled_at: string;
  completed_at: string | null;
  created_at: string;
  /** Only on a single delivery (show, replay, test). */
  payload?: Record<string, unknown>;
  response_body?: string | null;
}

export interface DeliveryFilters {
  status?: DeliveryStatus | null;
  from?: string | null;
  to?: string | null;
  page?: number;
  per_page?: number;
}

/**
 * /api/webhooks (packages/webhooks, the Database Webhooks of Supabase,
 * https://supabase.com/docs/guides/database/webhooks): CRUD, published
 * tables, delivery history, replay and test delivery. Administrators only.
 */
@Injectable({ providedIn: 'root' })
export class WebhooksService {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(OPS_API_URL)}/webhooks`;

  list(): Promise<OpsResult<Webhook[]>> {
    return runOps(this.http.get<{ data: Webhook[] }>(this.url), (body) => body.data);
  }

  tables(): Promise<OpsResult<WebhookTable[]>> {
    return runOps(this.http.get<{ data: WebhookTable[] }>(`${this.url}/tables`), (body) => body.data);
  }

  /** The answer carries the signing secret, once. */
  create(input: WebhookInput): Promise<OpsResult<Webhook>> {
    return runOps(this.http.post<{ data: Webhook }>(this.url, input), (body) => body.data);
  }

  /** The answer carries the secret only when `input.secret` rotated it. */
  update(id: number, input: Partial<WebhookInput>): Promise<OpsResult<Webhook>> {
    return runOps(this.http.put<{ data: Webhook }>(`${this.url}/${id}`, input), (body) => body.data);
  }

  remove(id: number): Promise<OpsResult<true>> {
    return runOps(this.http.delete<unknown>(`${this.url}/${id}`), () => true as const);
  }

  deliveries(id: number, filters: DeliveryFilters = {}): Promise<OpsResult<OpsPage<WebhookDelivery>>> {
    return runOps(
      this.http.get<LaravelPage<WebhookDelivery>>(`${this.url}/${id}/deliveries`, {
        params: toParams({ ...filters })
      }),
      toPage
    );
  }

  delivery(id: number, deliveryId: number): Promise<OpsResult<WebhookDelivery>> {
    return runOps(
      this.http.get<{ data: WebhookDelivery }>(`${this.url}/${id}/deliveries/${deliveryId}`),
      (body) => body.data
    );
  }

  /** Sends the same event again, as a new manual attempt. */
  replay(id: number, deliveryId: number): Promise<OpsResult<WebhookDelivery>> {
    return runOps(
      this.http.post<{ data: WebhookDelivery }>(`${this.url}/${id}/deliveries/${deliveryId}/replay`, {}),
      (body) => body.data
    );
  }

  /** Sends a sample payload now (recorded as a manual delivery). */
  test(id: number): Promise<OpsResult<WebhookDelivery>> {
    return runOps(this.http.post<{ data: WebhookDelivery }>(`${this.url}/${id}/test`, {}), (body) => body.data);
  }
}
