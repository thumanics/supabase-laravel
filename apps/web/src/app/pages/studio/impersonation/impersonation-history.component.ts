import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, effect, inject, input, signal, untracked } from '@angular/core';
import { TranslateModule } from '@ngx-translate/core';
import { ImpersonationRecord, ImpersonationService } from './impersonation.service';

/**
 * Small history card of the user detail: who viewed the application as this account, why, when.
 * Read only (`GET /api/studio/impersonation?user_id=`).
 */
@Component({
  selector: 'vex-impersonation-history',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, TranslateModule],
  template: `
    <section class="flex flex-col gap-2" aria-labelledby="impersonation-history-title" data-testid="impersonation-history">
      <h3 id="impersonation-history-title" class="sp-heading">{{ 'impersonation.history.title' | translate }}</h3>
      @if (rows().length === 0) {
        <p class="sp-muted m-0" data-testid="impersonation-history-empty">
          {{ (failed() ? 'impersonation.history.failed' : 'impersonation.history.empty') | translate }}
        </p>
      }
      @for (row of rows(); track row.id) {
        <div class="sp-box" data-testid="impersonation-history-row">
          <div class="min-w-0 flex-1">
            <div>{{ row.admin?.name || row.admin?.email || '—' }}</div>
            <div class="sp-muted sp-small">{{ row.started_at | date: 'short' }} → {{ (row.ended_at ?? row.expires_at) | date: 'shortTime' }}</div>
            <div class="sp-muted sp-small">{{ row.reason }}</div>
          </div>
          @if (row.ended_at === null && !expired(row)) {
            <span class="sp-pill sp-pill--danger">{{ 'impersonation.history.running' | translate }}</span>
          }
        </div>
      }
    </section>
  `
})
export class ImpersonationHistoryComponent {
  private readonly service = inject(ImpersonationService);

  readonly userId = input.required<number>();
  protected readonly rows = signal<ImpersonationRecord[]>([]);
  protected readonly failed = signal(false);

  constructor() {
    effect(() => {
      const id = this.userId();
      untracked(() => void this.load(id));
    });
  }

  protected expired(row: ImpersonationRecord): boolean {
    return new Date(row.expires_at).getTime() <= Date.now();
  }

  private async load(id: number): Promise<void> {
    const { data, error } = await this.service.history(id);
    this.failed.set(error !== null);
    this.rows.set(data ?? []);
  }
}
