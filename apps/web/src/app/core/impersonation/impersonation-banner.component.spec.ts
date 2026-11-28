import { signal } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { ImpersonationService, ImpersonationState, NO_IMPERSONATION } from 'src/app/pages/studio/impersonation/impersonation.service';
import { IMPERSONATION_POLL_SECONDS, ImpersonationBannerComponent, remainingLabel } from './impersonation-banner.component';

describe('ImpersonationBannerComponent', () => {
  let fixture: ComponentFixture<ImpersonationBannerComponent>;
  let state: ReturnType<typeof signal<ImpersonationState>>;
  let end: jasmine.Spy;
  let refresh: jasmine.Spy;
  let service: { refreshFailed?: boolean };
  const find = (id: string): HTMLElement | null => (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`);

  beforeEach(() => {
    state = signal<ImpersonationState>(NO_IMPERSONATION);
    end = jasmine.createSpy('end').and.resolveTo({ data: {}, error: null });
    refresh = jasmine.createSpy('refresh').and.resolveTo(NO_IMPERSONATION);
    service = { state, end, refresh, leave: () => undefined } as { refreshFailed?: boolean };
    TestBed.configureTestingModule({
      imports: [ImpersonationBannerComponent, TranslateModule.forRoot()],
      providers: [{ provide: ImpersonationService, useValue: service }]
    });
    fixture = TestBed.createComponent(ImpersonationBannerComponent);
    fixture.detectChanges();
  });

  it('shows nothing while no session is open', () => {
    expect(find('impersonation-banner')).toBeNull();
  });

  it('shows a banner that cannot be dismissed, with the remaining time and one way out', () => {
    state.set({
      active: true,
      user: { id: 7, first_name: 'Awa', last_name: 'Diop', email: 'awa@example.test' },
      expires_at: new Date(Date.now() + 90_000).toISOString(),
      started_at: new Date().toISOString()
    });
    fixture.detectChanges();

    expect(find('impersonation-banner')).not.toBeNull();
    expect(find('impersonation-banner')?.querySelectorAll('button').length).toBe(1);
    find('impersonation-banner-end')?.click();
    expect(end).toHaveBeenCalled();
  });

  it('formats the remaining time and never goes below zero', () => {
    expect(remainingLabel(725)).toBe('12:05');
    expect(remainingLabel(-4)).toBe('0:00');
  });
});

describe('ImpersonationBannerComponent, the look at the session', () => {
  let fixture: ComponentFixture<ImpersonationBannerComponent>;
  let refresh: jasmine.Spy;
  let service: { refreshFailed?: boolean };
  let hidden: boolean;
  const PACE = IMPERSONATION_POLL_SECONDS * 1000;

  beforeEach(() => {
    hidden = false;
    spyOnProperty(document, 'hidden', 'get').and.callFake(() => hidden);
    refresh = jasmine.createSpy('refresh').and.resolveTo(NO_IMPERSONATION);
    service = { state: signal<ImpersonationState>(NO_IMPERSONATION), refresh, end: () => undefined, leave: () => undefined } as { refreshFailed?: boolean };
    TestBed.configureTestingModule({
      imports: [ImpersonationBannerComponent, TranslateModule.forRoot()],
      providers: [{ provide: ImpersonationService, useValue: service }]
    });
  });

  const create = (): void => {
    fixture = TestBed.createComponent(ImpersonationBannerComponent);
    fixture.detectChanges();
    flushMicrotasks();
  };

  it('asks now and every thirty seconds while the tab is shown', fakeAsync(() => {
    create();
    expect(refresh).toHaveBeenCalledTimes(1);

    tick(PACE);
    expect(refresh).toHaveBeenCalledTimes(2);
    tick(PACE);
    expect(refresh).toHaveBeenCalledTimes(3);

    fixture.destroy();
  }));

  it('asks nothing while the tab is hidden, and asks when it is shown again', fakeAsync(() => {
    create();
    hidden = true;

    tick(4 * PACE);
    expect(refresh).toHaveBeenCalledTimes(1);

    hidden = false;
    document.dispatchEvent(new Event('visibilitychange'));
    tick();
    expect(refresh).toHaveBeenCalledTimes(2);

    fixture.destroy();
  }));

  it('asks less often while the API does not answer', fakeAsync(() => {
    create();
    service.refreshFailed = true;

    tick(PACE);
    expect(refresh).toHaveBeenCalledTimes(2);
    // One failed look: a minute before the next, not thirty seconds.
    tick(PACE);
    expect(refresh).toHaveBeenCalledTimes(2);
    tick(PACE);
    expect(refresh).toHaveBeenCalledTimes(3);

    fixture.destroy();
  }));
});
