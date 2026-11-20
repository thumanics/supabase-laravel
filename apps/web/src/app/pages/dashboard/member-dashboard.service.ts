import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { map } from 'rxjs/operators';
import { environment } from 'src/environments/environment';

/** One of the caller's own payments, as `GET /api/payments` lists it (the owner only, by row policy). */
export interface MemberPayment {
  id: string;
  provider: string;
  status: string;
  amount: number;
  currency: string;
  amount_display: string;
  description: string | null;
  created_at: string | null;
}

/**
 * The reads of the home page of an account that is not an administrator:
 * its own payments only. Never an admin endpoint.
 */
@Injectable({ providedIn: 'root' })
export class MemberDashboardService {
  private readonly http = inject(HttpClient);
  private readonly base = environment.apiUrl.replace(/\/+$/, '');

  recentPayments(limit = 5): Observable<MemberPayment[]> {
    return this.http
      .get<{ data: MemberPayment[] }>(`${this.base}/payments`)
      .pipe(map((response) => (response.data ?? []).slice(0, limit)));
  }
}
