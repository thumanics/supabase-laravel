import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { ImpersonationService, ImpersonationState, NO_IMPERSONATION } from 'src/app/pages/studio/impersonation/impersonation.service';
import { ImpersonationBannerComponent, remainingLabel } from './impersonation-banner.component';

describe('ImpersonationBannerComponent', () => {
  let fixture: ComponentFixture<ImpersonationBannerComponent>;
  let state: ReturnType<typeof signal<ImpersonationState>>;
  let end: jasmine.Spy;
  const find = (id: string): HTMLElement | null => (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`);

  beforeEach(() => {
    state = signal<ImpersonationState>(NO_IMPERSONATION);
    end = jasmine.createSpy('end').and.resolveTo({ data: {}, error: null });
    TestBed.configureTestingModule({
      imports: [ImpersonationBannerComponent, TranslateModule.forRoot()],
      providers: [{ provide: ImpersonationService, useValue: { state, end, refresh: jasmine.createSpy('refresh').and.resolveTo(NO_IMPERSONATION), leave: () => undefined } }]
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
