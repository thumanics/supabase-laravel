import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  signal
} from '@angular/core';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatSelectModule } from '@angular/material/select';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { ApexOptions, VexChartComponent } from '@vex/components/vex-chart/vex-chart.component';
import { PageToolbarComponent } from '../../shared/page-toolbar/page-toolbar.component';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { ChatApiService } from '../chat/chat-api.service';
import { formatBytes } from '../studio/storage/file-size.pipe';
import { MemberDashboardService, MemberPayment } from './member-dashboard.service';
import { StudioDashboard, StudioDashboardService, StudioPeriod } from './studio-dashboard.service';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Subscription } from 'rxjs';
import { map } from 'rxjs/operators';
import {
  NavigationItem,
  NavigationLink
} from 'src/app/core/navigation/navigation-item.interface';
import { NavigationService } from 'src/app/core/navigation/navigation.service';
import { AuthService } from 'src/app/services/auth-service';
import {
  AdminDashboardService,
  DASHBOARD_PERIODS,
  DashboardData,
  DashboardPeriod
} from './admin-dashboard.service';
import { buildBarChart, parseDay } from './dashboard-chart';

/** Every usable link of the menu, whatever its group, the home aside. */
export function menuLinks(items: NavigationItem[]): NavigationLink[] {
  return items
    .flatMap((item) => (item.type === 'link' ? [item] : menuLinks(item.children)))
    .filter(
      (link) =>
        typeof link.route === 'string' &&
        link.route.replace(/\/+$/, '') !== '/index' &&
        // Same rule as the side menu: `disable` is 1 on an entry in service.
        link.disable !== 0
    );
}

/**
 * Home of the back office (`/index`): four key figures, the sign-ins per
 * day as a single-series bar chart (plain HTML/CSS, with the same data as
 * a table), the state of the services and the latest activity. All of it
 * comes from `GET /api/admin/dashboard`, which only administrators may
 * call: any other account gets the list of its own menu entries instead.
 */
/** The studio cards of the administrator, in the order of the template. */
const STUDIO_CARDS = ['alerts', 'traffic', 'payments', 'accounting', 'sms', 'backups', 'advisor', 'database', 'sync'] as const;

@Component({
  selector: 'vex-dashboard',
  templateUrl: './dashboard.component.html',
  styleUrl: './dashboard.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    RouterLink,
    MatFormFieldModule,
    MatIconModule,
    MatSelectModule,
    TranslateModule,
    VexChartComponent,
    PageToolbarComponent
  ]
})
export class DashboardComponent {
  private readonly service = inject(AdminDashboardService);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly studioService = inject(StudioDashboardService);
  private readonly memberService = inject(MemberDashboardService);
  private readonly features = inject(FeatureFlagsService);
  private readonly chatApi = inject(ChatApiService);
  /** Changes of this device not yet on the server (its sync centre). */
  readonly pendingChanges = inject(OutboxService).unsynced;

  readonly periods = DASHBOARD_PERIODS;
  /** Greeting of the welcome card. */
  readonly firstName = inject(AuthService).user?.first_name ?? '';
  /** Shortcuts of the welcome card: where an administrator goes next. */
  readonly shortcuts = [
    { labelKey: 'admin_dashboard.welcome.users', icon: 'mat:group', route: '/index/users' },
    { labelKey: 'admin_dashboard.welcome.tables', icon: 'mat:table_chart', route: '/index/studio/tables' },
    { labelKey: 'admin_dashboard.welcome.logs', icon: 'mat:receipt_long', route: '/index/studio/ops/logs' }
  ];
  readonly isAdmin = inject(AuthService).getRolesNames().includes('admin');

  readonly days = signal<DashboardPeriod>(7);
  readonly data = signal<DashboardData | null>(null);
  readonly loading = signal(false);
  readonly failed = signal(false);

  /** The blocks of `GET /api/studio/dashboard` (administrators only). */
  readonly studio = signal<StudioDashboard | null>(null);
  readonly studioFailed = signal(false);
  readonly bricks = computed(() =>
    Object.entries(this.studio()?.features ?? {}).map(([key, state]) => ({ key, state }))
  );

  /** What an account that is not an administrator sees: unread messages, own payments. */
  readonly chatEnabled = this.features.isEnabled('chat');
  readonly paymentsEnabled = this.features.isEnabled('payments');
  readonly syncEnabled = this.features.isEnabled('sync');
  readonly unreadMessages = signal<number | null>(null);
  readonly payments = signal<MemberPayment[] | null>(null);

  readonly trafficOptions: ApexOptions = {
    chart: { type: 'area', height: 120, sparkline: { enabled: true }, animations: { enabled: false } },
    stroke: { width: 1.5, curve: 'straight' },
    fill: { opacity: 0.15 },
    colors: ['#4F46E5'],
    tooltip: { enabled: false }
  };

  /**
   * How the studio cards close their grid. The traffic card takes two columns
   * from 768px (two rows as well from 1280px, with 4 columns): the last card
   * widens over the cells left on its row, so the grid never ends on holes.
   * `null` when the traffic card is the last one (it keeps its own size).
   */
  readonly cardFill = computed(() => {
    const studio = this.studio();
    const shown = STUDIO_CARDS.filter((key) => studio?.[key]);

    if (shown.length === 0 || shown[shown.length - 1] === 'traffic') {
      return { two: null, four: null };
    }

    const span = (columns: number, trafficCells: number): number => {
      const cells = shown.length + (studio?.traffic ? trafficCells - 1 : 0);
      const rest = cells % columns;

      return rest === 0 ? 1 : columns - rest + 1;
    };

    return { two: span(2, 2), four: span(4, 4) };
  });

  readonly trafficSeries = computed(() => {
    const traffic = this.studio()?.traffic;

    return [{ name: 'requests', data: traffic?.available ? traffic.series : [] }];
  });

  private readonly lang = toSignal(
    this.translate.onLangChange.pipe(map((event) => event.lang)),
    { initialValue: this.translate.currentLang || 'fr' }
  );

  /** What an account that is not an administrator can open. */
  readonly links = toSignal(
    inject(NavigationService).items$.pipe(map((items) => menuLinks(items))),
    { initialValue: [] as NavigationLink[] }
  );

  readonly chart = computed(() => buildBarChart(this.data()?.logins ?? []));

  /** Axis label of each day: the weekday over a week, the day number beyond. */
  readonly dayLabels = computed(() => {
    const logins = this.data()?.logins ?? [];
    const format = new Intl.DateTimeFormat(
      this.lang(),
      logins.length > 7 ? { day: 'numeric' } : { weekday: 'short' }
    );

    return logins.map((day) => format.format(parseDay(day.date)));
  });

  private request: Subscription | null = null;
  private studioRequest: Subscription | null = null;

  constructor() {
    if (this.isAdmin) {
      this.load();
    } else {
      this.loadMember();
    }
  }

  private loadMember(): void {
    if (this.chatEnabled) {
      void this.chatApi.channels().then((result) => {
        this.unreadMessages.set(
          result.data ? result.data.reduce((total, channel) => total + channel.unread_count, 0) : null
        );
      });
    }
    if (this.paymentsEnabled) {
      this.memberService
        .recentPayments()
        .pipe(takeUntilDestroyed(this.destroyRef))
        .subscribe({
          next: (payments) => this.payments.set(payments),
          error: () => this.payments.set(null)
        });
    }
  }

  setPeriod(value: string | number): void {
    const days = this.periods.find((period) => String(period) === String(value));

    if (days && days !== this.days()) {
      this.days.set(days);
      this.load();
    }
  }

  load(): void {
    this.request?.unsubscribe();
    this.studioRequest?.unsubscribe();
    this.studioFailed.set(false);
    const period: StudioPeriod = this.days() === 7 ? '7d' : '30d';
    this.studioRequest = this.studioService
      .load(period)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (data) => this.studio.set(data),
        error: () => this.studioFailed.set(true)
      });
    this.loading.set(true);
    this.failed.set(false);

    this.request = this.service
      .load(this.days())
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (data) => {
          this.data.set(data);
          this.loading.set(false);
        },
        error: () => {
          this.failed.set(true);
          this.loading.set(false);
        }
      });
  }

  /** `2026-10-23` as "23 oct. 2026" in the current language. */
  formatDay(date: string): string {
    return new Intl.DateTimeFormat(this.lang(), { dateStyle: 'medium' }).format(
      parseDay(date)
    );
  }

  formatMoment(value: string | null): string {
    if (!value) {
      return '';
    }

    return new Intl.DateTimeFormat(this.lang(), {
      dateStyle: 'medium',
      timeStyle: 'short'
    }).format(new Date(value));
  }

  formatNumber(value: number): string {
    return new Intl.NumberFormat(this.lang()).format(value);
  }

  formatPercent(value: number | null | undefined): string {
    return value === null || value === undefined
      ? '–'
      : new Intl.NumberFormat(this.lang(), { maximumFractionDigits: 1 }).format(value) + ' %';
  }

  /** An amount in minor units: no decimals for XOF, two for EUR (the exponent of the API). */
  formatMoney(amount: number, currency: string, exponent: number): string {
    try {
      return new Intl.NumberFormat(this.lang(), {
        style: 'currency',
        currency,
        minimumFractionDigits: exponent,
        maximumFractionDigits: exponent
      }).format(amount / 10 ** exponent);
    } catch {
      return `${this.formatNumber(amount / 10 ** exponent)} ${currency}`;
    }
  }

  formatBytes(bytes: number): string {
    return formatBytes(bytes);
  }

  formatMonth(date: string): string {
    return new Intl.DateTimeFormat(this.lang(), { month: 'long', year: 'numeric' }).format(
      parseDay(date)
    );
  }

  formatAge(hours: number | null): string {
    if (hours === null) {
      return '–';
    }

    return hours < 48
      ? this.translate.instant('admin_dashboard.blocks.hours', { count: this.formatNumber(hours) })
      : this.translate.instant('admin_dashboard.blocks.days', {
          count: this.formatNumber(Math.floor(hours / 24))
        });
  }
}
