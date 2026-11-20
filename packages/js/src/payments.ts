import { PaymentError } from './errors.js';
import { Transport, attempt, joinUrl } from './http.js';

export type PaymentResult<T> = { data: T; error: null } | { data: null; error: PaymentError };

export interface Payment {
  id: string;
  provider: string;
  status: 'pending' | 'succeeded' | 'failed' | 'cancelled' | 'refunded' | (string & {});
  /** Smallest currency unit, integer. */
  amount: number;
  currency: string;
  amount_display: string;
  description: string | null;
  metadata: Record<string, unknown>;
  reference: string | null;
  /** Masked. */
  phone: string | null;
  next_action: { type: 'redirect' | 'approve_on_phone'; url: string | null } | null;
  failure_reason: string | null;
  created_at: string | null;
  paid_at: string | null;
}

export interface CreatePayment {
  provider: string;
  amount: number;
  currency: string;
  phone?: string;
  description?: string;
  metadata?: Record<string, unknown>;
}

export interface CreatePaymentOptions {
  /** 8 to 128 characters of `A-Za-z0-9._:-`. A random one is generated if absent: pass your own to retry safely. */
  idempotencyKey?: string;
}

export interface PaymentPage {
  data: Payment[];
  meta: { page: number; last_page: number; total: number; per_page: number };
}

function newIdempotencyKey(): string {
  const crypto = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
  return crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

/** `client.payments`: /api/payments (brick `payments`). */
export class PaymentsClient {
  constructor(
    private readonly url: string,
    private readonly transport: Transport<PaymentError>
  ) {}

  /**
   * Creates a payment. Retrying with the same `idempotencyKey` returns the
   * first payment (`replayed: true`) instead of charging twice; the same key
   * with other parameters is a `idempotency_conflict` error (409).
   */
  create(payment: CreatePayment, options: CreatePaymentOptions = {}): Promise<PaymentResult<{ payment: Payment; replayed: boolean; idempotencyKey: string }>> {
    const idempotencyKey = options.idempotencyKey ?? newIdempotencyKey();
    return attempt(PaymentError, async () => {
      const response = await this.transport.raw(this.url, { method: 'POST', json: payment, headers: { 'Idempotency-Key': idempotencyKey } });
      const body = (await response.json()) as { data: Payment };
      return { payment: body.data, replayed: response.headers.get('Idempotent-Replayed') === 'true', idempotencyKey };
    });
  }

  get(id: string): Promise<PaymentResult<Payment>> {
    return attempt(PaymentError, async () => (await this.transport.json<{ data: Payment }>(joinUrl(this.url, encodeURIComponent(id)))).data);
  }

  /** Asks the provider for the current status of a pending payment. */
  refresh(id: string): Promise<PaymentResult<Payment>> {
    return attempt(PaymentError, async () => (await this.transport.json<{ data: Payment }>(joinUrl(this.url, `${encodeURIComponent(id)}/refresh`), { method: 'POST', json: {} })).data);
  }

  list(): Promise<PaymentResult<PaymentPage>> {
    return attempt(PaymentError, () => this.transport.json<PaymentPage>(this.url));
  }

  /** Polls `refresh()` until the payment leaves `pending` (or `timeoutMs`, default 2 minutes). */
  async waitForCompletion(id: string, options: { intervalMs?: number; timeoutMs?: number; signal?: AbortSignal } = {}): Promise<PaymentResult<Payment>> {
    const interval = options.intervalMs ?? 3000;
    const deadline = Date.now() + (options.timeoutMs ?? 120_000);
    for (;;) {
      const result = await this.refresh(id);
      if (result.error || result.data.status !== 'pending') {
        return result;
      }
      if (options.signal?.aborted || Date.now() + interval > deadline) {
        return result;
      }
      await new Promise((resolve) => setTimeout(resolve, interval));
    }
  }
}
