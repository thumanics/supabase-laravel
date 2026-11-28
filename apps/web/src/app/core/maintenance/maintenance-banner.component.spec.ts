import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { BehaviorSubject } from 'rxjs';
import { AuthService } from 'src/app/services/auth-service';
import { MAINTENANCE_POLL_SECONDS, MaintenanceBannerComponent } from './maintenance-banner.component';
import { MaintenanceInfo, MaintenanceService, NO_MAINTENANCE } from './maintenance.service';

describe('MaintenanceBannerComponent', () => {
  let fixture: ComponentFixture<MaintenanceBannerComponent>;
  let state: ReturnType<typeof signal<MaintenanceInfo>>;
  let user$: BehaviorSubject<{ id: number; roles: { name: string }[] } | null>;
  let refresh: jasmine.Spy;

  const admin = { id: 1, roles: [{ name: 'admin' }] };
  const member = { id: 2, roles: [{ name: 'user' }] };
  const find = (id: string): HTMLElement | null => (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`);

  const create = (): void => {
    fixture = TestBed.createComponent(MaintenanceBannerComponent);
    fixture.detectChanges();
  };

  beforeEach(() => {
    sessionStorage.clear();
    state = signal<MaintenanceInfo>(NO_MAINTENANCE);
    user$ = new BehaviorSubject<{ id: number; roles: { name: string }[] } | null>(member);
    refresh = jasmine.createSpy('refresh').and.callFake(async () => state());

    TestBed.configureTestingModule({
      imports: [MaintenanceBannerComponent, TranslateModule.forRoot()],
      providers: [
        provideRouter([]),
        {
          provide: MaintenanceService,
          useValue: {
            state,
            refresh,
            active: computed(() => state().active),
            announced: computed(() => !state().active && state().scheduled_at !== null)
          }
        },
        { provide: AuthService, useValue: { user$, get user() { return user$.value; } } }
      ]
    });
  });

  afterEach(() => sessionStorage.clear());

  it('shows nothing while there is no maintenance', () => {
    create();
    expect(find('maintenance-admin-banner')).toBeNull();
    expect(find('maintenance-notice')).toBeNull();
  });

  it('keeps a bar for an administrator while the maintenance is on, with the link that turns it off', () => {
    user$.next(admin);
    state.set({ active: true, message: 'x', until: '2026-11-20T10:00:00+00:00', scheduled_at: null });
    create();

    expect(find('maintenance-admin-banner')).not.toBeNull();
    expect(find('maintenance-admin-until')).not.toBeNull();
    expect(find('maintenance-admin-link')?.getAttribute('href')).toBe('/index/settings/maintenance');
    expect(find('maintenance-notice')).toBeNull();
  });

  it('shows no bar to a user while it is on (they are on the maintenance screen)', () => {
    state.set({ active: true, message: 'x', until: null, scheduled_at: null });
    create();

    expect(find('maintenance-admin-banner')).toBeNull();
  });

  it('announces a planned maintenance to everybody, and a dismissed notice stays closed for that start', () => {
    state.set({ active: false, message: 'Update', until: null, scheduled_at: '2026-11-20T08:00:00+00:00' });
    create();

    expect(find('maintenance-notice')).not.toBeNull();
    expect(find('maintenance-notice-start')).not.toBeNull();
    expect(find('maintenance-notice-message')?.textContent).toContain('Update');

    find('maintenance-notice-dismiss')?.click();
    fixture.detectChanges();
    expect(find('maintenance-notice')).toBeNull();
    expect(sessionStorage.getItem('maintenance_notice_dismissed')).toBe('2026-11-20T08:00:00+00:00');

    fixture.destroy();
    create();
    expect(find('maintenance-notice')).toBeNull();

    // Another start time is a new announcement.
    state.set({ active: false, message: 'Update', until: null, scheduled_at: '2026-11-21T08:00:00+00:00' });
    fixture.detectChanges();
    expect(find('maintenance-notice')).not.toBeNull();
  });

  it('also announces it to an administrator', () => {
    user$.next(admin);
    state.set({ active: false, message: null, until: null, scheduled_at: '2026-11-20T08:00:00+00:00' });
    create();

    expect(find('maintenance-notice')).not.toBeNull();
    expect(find('maintenance-admin-banner')).toBeNull();
  });

  it('reads the settings now and every minute', fakeAsync(() => {
    create();
    flushMicrotasks();
    expect(refresh).toHaveBeenCalledTimes(1);

    tick(MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(2);

    fixture.destroy();
  }));

  it('does not read them while the tab is hidden, and reads them when it is shown again', fakeAsync(() => {
    let hidden = false;
    spyOnProperty(document, 'hidden', 'get').and.callFake(() => hidden);
    create();
    flushMicrotasks();
    expect(refresh).toHaveBeenCalledTimes(1);

    hidden = true;
    tick(3 * MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(1);

    hidden = false;
    document.dispatchEvent(new Event('visibilitychange'));
    tick();
    expect(refresh).toHaveBeenCalledTimes(2);

    fixture.destroy();
  }));

  it('reads them less often while the settings cannot be reached', fakeAsync(() => {
    const service = TestBed.inject(MaintenanceService) as unknown as { refreshFailed: boolean };
    create();
    flushMicrotasks();
    service.refreshFailed = true;

    tick(MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(2);

    // One failed look: the next one waits two minutes, not one.
    tick(MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(2);
    service.refreshFailed = false;
    tick(MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(3);

    // Reached again: back to one minute.
    tick(MAINTENANCE_POLL_SECONDS * 1000);
    expect(refresh).toHaveBeenCalledTimes(4);

    fixture.destroy();
  }));
});
