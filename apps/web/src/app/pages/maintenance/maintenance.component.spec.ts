import { signal } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { MaintenanceInfo, MaintenanceService } from 'src/app/core/maintenance/maintenance.service';
import { MAINTENANCE_RETRY_SECONDS, MaintenanceComponent } from './maintenance.component';

describe('MaintenanceComponent', () => {
  let fixture: ComponentFixture<MaintenanceComponent>;
  let state: ReturnType<typeof signal<MaintenanceInfo>>;
  let refresh: jasmine.Spy;
  let leave: jasmine.Spy;
  let administrator: boolean;

  const on: MaintenanceInfo = { active: true, message: 'Back at noon', until: '2026-11-20T10:00:00+00:00', scheduled_at: null };
  const text = (): string => (fixture.nativeElement as HTMLElement).textContent ?? '';
  const find = (id: string): HTMLElement | null => (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`);

  beforeEach(() => {
    administrator = false;
    state = signal<MaintenanceInfo>(on);
    refresh = jasmine.createSpy('refresh').and.callFake(async () => state());
    leave = jasmine.createSpy('leave').and.resolveTo();

    TestBed.configureTestingModule({
      imports: [MaintenanceComponent, TranslateModule.forRoot()],
      providers: [{ provide: MaintenanceService, useValue: { state, refresh, leave, isAdministrator: () => administrator } }]
    });
  });

  it('shows the logo, the message and the planned end', fakeAsync(() => {
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();

    expect(find('maintenance-logo')?.getAttribute('src')).toBe('assets/img/logo/logo.svg');
    expect(find('maintenance-message')?.textContent).toContain('Back at noon');
    expect(find('maintenance-until')).not.toBeNull();
    expect(find('maintenance-until')?.textContent).toContain('maintenance.until');
    expect(text()).toContain('maintenance.retry_in');

    fixture.destroy();
  }));

  it('shows no end time when none is planned', fakeAsync(() => {
    state.set({ ...on, until: null });
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();

    expect(find('maintenance-until')).toBeNull();
    fixture.destroy();
  }));

  it('looks again every 30 seconds and stays while the maintenance is on', fakeAsync(() => {
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();
    expect(refresh).toHaveBeenCalledTimes(1);

    tick(MAINTENANCE_RETRY_SECONDS * 1000);
    flushMicrotasks();

    expect(refresh).toHaveBeenCalledTimes(2);
    expect(leave).not.toHaveBeenCalled();
    fixture.destroy();
  }));

  it('goes back where the person was as soon as the maintenance is over', fakeAsync(() => {
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();
    expect(leave).not.toHaveBeenCalled();

    state.set({ active: false, message: null, until: null, scheduled_at: null });
    tick(MAINTENANCE_RETRY_SECONDS * 1000);
    flushMicrotasks();

    expect(leave).toHaveBeenCalledTimes(1);
    fixture.destroy();
  }));

  it('lets an administrator through even while it is on', fakeAsync(() => {
    administrator = true;
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();

    expect(leave).toHaveBeenCalledTimes(1);
    fixture.destroy();
  }));

  it('retries at once on demand', fakeAsync(() => {
    fixture = TestBed.createComponent(MaintenanceComponent);
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();

    find('maintenance-retry')?.click();
    flushMicrotasks();

    expect(refresh).toHaveBeenCalledTimes(2);
    fixture.destroy();
  }));
});
