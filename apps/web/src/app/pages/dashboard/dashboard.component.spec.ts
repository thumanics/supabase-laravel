import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSelect } from '@angular/material/select';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { NavigationItem } from 'src/app/core/navigation/navigation-item.interface';
import { NavigationService } from 'src/app/core/navigation/navigation.service';
import { AuthService } from 'src/app/services/auth-service';
import { environment } from 'src/environments/environment';
import { signal } from '@angular/core';
import { VexConfigService } from '@vex/config/vex-config.service';
import { BehaviorSubject } from 'rxjs';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { ChatApiService } from '../chat/chat-api.service';
import { AdminDashboardService, DashboardData } from './admin-dashboard.service';
import { StudioDashboard } from './studio-dashboard.service';
import { buildBarChart, niceScale, parseDay } from './dashboard-chart';
import { DashboardComponent, menuLinks } from './dashboard.component';

const MENU: NavigationItem[] = [
  { type: 'link', label: 'Tableau de bord', route: '/index', disable: 1 },
  {
    type: 'subheading',
    label: 'Données',
    children: [
      { type: 'link', label: 'Documents', route: '/index/document', disable: 1 },
      {
        type: 'dropdown',
        label: 'Suivi',
        children: [
          { type: 'link', label: 'Notifications', route: '/index/notifications', disable: 1 },
          { type: 'link', label: 'Fermé', route: '/index/closed', disable: 0 }
        ]
      }
    ]
  }
];

const URL = `${environment.apiUrl.replace(/\/+$/, '')}/admin/dashboard`;
const API = environment.apiUrl.replace(/\/+$/, '');

const STUDIO: StudioDashboard = {
  period: '7d',
  generated_at: '2026-10-21T08:00:00+00:00',
  features: { payments: 'all', chat: 'admins', cron: 'off' },
  alerts: {
    available: true,
    rules: 3,
    firing: 2,
    pending: 1,
    most_severe: { name: 'Erreurs 5xx', severity: 'critical', since: null }
  },
  traffic: { available: true, enabled: true, covers: '7d', requests: 12345, error_rate_5xx: 0.5, p95_ms: 120, series: [1, 2, 3] },
  payments: {
    available: true,
    collected: [{ currency: 'XOF', amount: 1500000, payments: 3, exponent: 0 }],
    total: 5,
    success_rate: 80,
    pending: 1
  },
  sms: { available: false },
  backups: { available: true, last_at: '2026-10-19T08:00:00+00:00', age_hours: 30, stale: true, threshold_hours: 26 },
  maintenance: { available: true, active: true, pending: false, until: null, scheduled_at: null }
};
const STUDIO_URL = `${API}/studio/dashboard`;
const PAYMENTS_URL = `${API}/payments`;

const DATA: DashboardData = {
  days: 7,
  stats: { users: 152, exposed_tables: 6, buckets: 1, objects: 3, failed_jobs: 2 },
  logins: [
    { date: '2026-10-17', count: 0 },
    { date: '2026-10-18', count: 3 },
    { date: '2026-10-19', count: 9 },
    { date: '2026-10-20', count: 9 },
    { date: '2026-10-21', count: 1 }
  ],
  services: [
    { key: 'database', status: 'ok', detail: 'PostgreSQL 17.6' },
    { key: 'queue', status: 'down', detail: 'redis' },
    { key: 'mail', status: 'disabled', detail: 'log' }
  ],
  recent_activity: [
    {
      id: 1,
      event: 'login',
      description: 'logged in',
      subject: null,
      causer: 'Ada Lovelace',
      created_at: '2026-10-21T08:00:00+00:00'
    }
  ]
};

describe('dashboard chart helpers', () => {
  it('rounds the scale up to a round number', () => {
    expect(niceScale(0)).toBe(4);
    expect(niceScale(4)).toBe(4);
    expect(niceScale(9)).toBe(10);
    expect(niceScale(18)).toBe(20);
    expect(niceScale(21)).toBe(50);
    expect(niceScale(1840)).toBe(2000);
  });

  it('labels only the first of the highest bars', () => {
    const chart = buildBarChart(DATA.logins);

    expect(chart.scale).toBe(10);
    expect(chart.total).toBe(22);
    expect(chart.bars.map((bar) => bar.peak)).toEqual([false, false, true, false, false]);
    expect(chart.bars.map((bar) => bar.height)).toEqual([0, 30, 90, 90, 10]);
    expect(chart.peak?.date).toBe('2026-10-19');
  });

  it('has no peak when nobody signed in', () => {
    const chart = buildBarChart([{ date: '2026-10-17', count: 0 }]);

    expect(chart.peak).toBeNull();
    expect(chart.bars[0].peak).toBeFalse();
  });

  it('reads a day as a local date', () => {
    const day = parseDay('2026-10-01');

    expect([day.getFullYear(), day.getMonth(), day.getDate()]).toEqual([2026, 9, 1]);
  });
});

describe('AdminDashboardService', () => {
  it('asks the admin endpoint for the period and unwraps `data`', () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()]
    });
    const http = TestBed.inject(HttpTestingController);
    let received: DashboardData | undefined;

    TestBed.inject(AdminDashboardService)
      .load(30)
      .subscribe((data) => (received = data));

    const request = http.expectOne((req) => req.url === URL);
    expect(request.request.method).toBe('GET');
    expect(request.request.params.get('days')).toBe('30');
    request.flush({ data: DATA });

    expect(received).toEqual(DATA);
    http.verify();
  });
});

describe('DashboardComponent', () => {
  let fixture: ComponentFixture<DashboardComponent>;
  let http: HttpTestingController;

  function create(roles: string[]): HTMLElement {
    TestBed.configureTestingModule({
      imports: [DashboardComponent, TranslateModule.forRoot()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: AuthService, useValue: { getRolesNames: () => roles } },
        { provide: NavigationService, useValue: { items$: of(MENU) } },
        { provide: FeatureFlagsService, useValue: { isEnabled: (key: string) => ['chat', 'payments', 'sync'].includes(key) } },
        { provide: OutboxService, useValue: { unsynced: signal(2) } },
        {
          provide: VexConfigService,
          useValue: {
            config$: new BehaviorSubject({ toolbar: { fixed: true }, layout: 'vertical' }),
            select: () => of('vertical')
          }
        },
        {
          provide: ChatApiService,
          useValue: { channels: () => Promise.resolve({ data: [{ unread_count: 3 }, { unread_count: 4 }], error: null }) }
        }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(DashboardComponent);
    fixture.detectChanges();

    return fixture.nativeElement as HTMLElement;
  }

  function flushStudio(data: StudioDashboard = STUDIO): void {
    http
      .match((req) => req.url === STUDIO_URL)
      .filter((req) => !req.cancelled)
      .forEach((req) => req.flush({ data }));
  }

  afterEach(() => {
    flushStudio();
    http.match((req) => req.url === PAYMENTS_URL).forEach((req) => req.flush({ data: [] }));
    http.verify();
  });

  it('calls nothing for an account that is not an administrator', () => {
    const element = create(['user']);

    http.expectNone((req) => req.url === URL);
    expect(element.querySelector('.dashboard__notice')).not.toBeNull();
    expect(element.querySelector('.dashboard__tiles')).toBeNull();
    expect(element.querySelector('#dashboard-period')).toBeNull();
  });

  it('lists the menu entries of an account that is not an administrator', () => {
    const element = create(['user']);
    const links = Array.from(element.querySelectorAll<HTMLAnchorElement>('.dashboard__links a'));

    // Every usable link, whatever its group; the home itself and a closed entry aside.
    expect(menuLinks(MENU).map((link) => link.route)).toEqual([
      '/index/document',
      '/index/notifications'
    ]);
    expect(links.map((link) => link.textContent?.trim())).toEqual(['Documents', 'Notifications']);
    expect(links.map((link) => link.getAttribute('href'))).toEqual([
      '/index/document',
      '/index/notifications'
    ]);
  });

  it('has a single page header: the title and, for an administrator, the period', () => {
    const element = create(['admin']);
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    fixture.detectChanges();

    expect(element.querySelectorAll('h1').length).toBe(1);
    expect(element.querySelector('vex-secondary-toolbar #dashboard-period')).not.toBeNull();
    expect(element.querySelector('.sp-header')).toBeNull();
    expect(element.querySelector('.dashboard__links')).toBeNull();
  });

  it('shows the figures, one bar per day, the services and the activity', () => {
    const element = create(['admin']);

    http.expectOne((req) => req.url === URL && req.params.get('days') === '7').flush({ data: DATA });
    fixture.detectChanges();

    const figures = Array.from(element.querySelectorAll('.dashboard__figure')).map((node) =>
      node.textContent?.trim()
    );
    expect(figures).toEqual(['152', '6', '1', '2']);

    expect(element.querySelectorAll('.chart__bar').length).toBe(5);
    expect(element.querySelectorAll('.chart__value').length).toBe(1);
    expect(element.querySelector('.chart__value')?.textContent?.trim()).toBe('9');
    expect(element.querySelector('.chart')?.getAttribute('role')).toBe('img');
    // The same series as a table: one row per day.
    expect(element.querySelectorAll('.chart__data tbody tr').length).toBe(5);

    const services = element.querySelectorAll('.services__item');
    expect(services.length).toBe(3);
    // A state is always spelled out next to its icon, never colour alone.
    services.forEach((service) => {
      expect(service.querySelector('svg')).not.toBeNull();
      expect(service.querySelector('.services__state')?.textContent?.trim()).toBeTruthy();
    });
    expect(services[0].querySelector('.services__icon--ok')).not.toBeNull();
    expect(services[1].querySelector('.services__icon--down')).not.toBeNull();

    expect(element.querySelectorAll('.activity').length).toBe(1);
    expect(element.querySelector('.activity')?.textContent).toContain('Ada Lovelace');
  });

  it('reloads the series when the period changes', () => {
    const element = create(['admin']);
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    fixture.detectChanges();

    expect(element.querySelector('mat-form-field mat-select#dashboard-period')).not.toBeNull();
    fixture.debugElement.query(By.directive(MatSelect)).triggerEventHandler('selectionChange', { value: 30 });

    http
      .expectOne((req) => req.url === URL && req.params.get('days') === '30')
      .flush({ data: { ...DATA, days: 30 } });
    fixture.detectChanges();

    expect(fixture.componentInstance.days()).toBe(30);
  });

  it('offers a retry when the endpoint fails', () => {
    const element = create(['admin']);
    http.expectOne((req) => req.url === URL).flush('boom', { status: 500, statusText: 'Server Error' });
    fixture.detectChanges();

    expect(element.querySelector('[role="alert"]')).not.toBeNull();
    expect(element.querySelector('.dashboard__tiles')).toBeNull();

    element.querySelector<HTMLButtonElement>('[role="alert"] button')!.click();
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    fixture.detectChanges();

    expect(element.querySelector('[role="alert"]')).toBeNull();
    expect(element.querySelector('.dashboard__tiles')).not.toBeNull();
  });

  it('shows the Studio blocks, each linking to its screen, and says when one is unavailable', () => {
    const element = create(['admin']);
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    flushStudio();
    fixture.detectChanges();

    const card = (name: string): HTMLElement => element.querySelector<HTMLElement>(`[data-testid="card-${name}"]`)!;

    expect(card('alerts').getAttribute('href')).toBe('/index/studio/alerts');
    expect(card('alerts').textContent).toContain('Erreurs 5xx');
    expect(card('traffic').getAttribute('href')).toBe('/index/studio/reports');
    expect(card('payments').getAttribute('href')).toBe('/index/studio/payments');
    // XOF has no decimals.
    expect(card('payments').textContent).toMatch(/1\D?500\D?000/);
    expect(card('payments').textContent).not.toContain(',00');
    expect(card('sms').textContent).toContain('admin_dashboard.blocks.unavailable');
    expect(card('backups').querySelector('[data-testid="backup-pill"]')?.classList).toContain('sp-pill--warn');
    // Blocks the API left out (brick off) are not drawn.
    expect(element.querySelector('[data-testid="card-accounting"]')).toBeNull();
    expect(element.querySelector('[data-testid="card-sync"]')).toBeNull();
    expect(element.querySelectorAll('[data-testid="bricks"] .services__item').length).toBe(3);
    expect(element.querySelector('[role="status"][href]')?.getAttribute('href')).toBe('/index/settings/show?tab=maintenance');
  });

  it('asks the studio endpoint again for the new period', () => {
    create(['admin']);
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    expect(http.match((req) => req.url === STUDIO_URL && req.params.get('period') === '7d').length).toBe(1);

    fixture.componentInstance.setPeriod(30);

    http.expectOne((req) => req.url === URL && req.params.get('days') === '30').flush({ data: DATA });
    const studio = http.expectOne((req) => req.url === STUDIO_URL);
    expect(studio.request.params.get('period')).toBe('30d');
    studio.flush({ data: { ...STUDIO, period: '30d' } });
  });

  it('keeps the rest of the page when the studio endpoint fails', () => {
    const element = create(['admin']);
    http.expectOne((req) => req.url === URL).flush({ data: DATA });
    http.expectOne((req) => req.url === STUDIO_URL).flush('boom', { status: 500, statusText: 'Server Error' });
    fixture.detectChanges();

    expect(element.querySelector('.dashboard__tiles')).not.toBeNull();
    expect(element.querySelector('[data-testid="admin-cards"]')).toBeNull();
    expect(element.querySelector('[role="alert"]')).not.toBeNull();
  });

  it('gives a member their own cards and never calls an admin endpoint', async () => {
    const element = create(['user']);
    await fixture.whenStable();
    http.match((req) => req.url === PAYMENTS_URL).forEach((req) =>
      req.flush({ data: [{ id: 'p1', provider: 'wave', status: 'succeeded', amount: 5000, currency: 'XOF', amount_display: '5 000 XOF', description: 'Abonnement', created_at: null }] })
    );
    fixture.detectChanges();

    http.expectNone((req) => req.url === URL || req.url === STUDIO_URL);
    const cards = element.querySelector('[data-testid="member-cards"]')!;
    expect(cards.textContent).toContain('7');
    expect(cards.querySelector('a[href="/index/settings/sync"]')?.textContent).toContain('2');
    expect(element.querySelector('[data-testid="member-payments"]')?.textContent).toContain('5 000 XOF');
    expect(element.querySelector('vex-secondary-toolbar')).not.toBeNull();
    expect(element.querySelector('.dashboard__tiles')).toBeNull();
  });
});
