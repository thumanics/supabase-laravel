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
@Component({
  selector: 'vex-dashboard',
  templateUrl: './dashboard.component.html',
  styleUrl: './dashboard.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterLink, MatFormFieldModule, MatIconModule, MatSelectModule, TranslateModule]
})
export class DashboardComponent {
  private readonly service = inject(AdminDashboardService);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);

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

  constructor() {
    if (this.isAdmin) {
      this.load();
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
}
