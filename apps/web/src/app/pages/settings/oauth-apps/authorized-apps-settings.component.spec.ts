import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthorizedApplication, OAuthService } from '../../oauth/oauth.service';
import { AuthorizedAppsSettingsComponent } from './authorized-apps-settings.component';

const app = (overrides: Partial<AuthorizedApplication> = {}): AuthorizedApplication => ({
  id: '11111111-1111-4111-8111-111111111111',
  name: 'Assistant',
  dynamic: true,
  scopes: ['mcp', 'rest:read'],
  authorized_at: '2026-11-01T00:00:00Z',
  last_used_at: null,
  ...overrides
});

/** Lets the promises of the component settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('AuthorizedAppsSettingsComponent', () => {
  const setup = (apps: AuthorizedApplication[], revoke = jasmine.createSpy('revoke').and.resolveTo({ data: { revoked: 2 }, error: null }), confirmed = true) => {
    TestBed.configureTestingModule({
      imports: [AuthorizedAppsSettingsComponent, TranslateModule.forRoot()],
      providers: [
        provideNoopAnimations(),
        { provide: OAuthService, useValue: { applications: () => Promise.resolve({ data: apps, error: null }), revokeApplication: revoke } }
      ]
    });
    TestBed.overrideProvider(MatDialog, { useValue: { open: () => ({ afterClosed: () => of(confirmed) }) } });
    const fixture = TestBed.createComponent(AuthorizedAppsSettingsComponent);
    fixture.detectChanges();
    return { fixture, revoke };
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('says so when no application holds a grant', async () => {
    const { fixture } = setup([]);
    await settle(fixture);
    fixture.detectChanges();

    expect(el(fixture, 'app-empty')).not.toBeNull();
  });

  it('lists the applications, flags an unverified one, and revokes after confirmation', async () => {
    const { fixture, revoke } = setup([app()]);
    await settle(fixture);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('Assistant');
    expect(fixture.nativeElement.textContent).toContain('mcp, rest:read');
    expect(el(fixture, 'app-unverified')).not.toBeNull();

    el(fixture, 'app-revoke-11111111-1111-4111-8111-111111111111')?.click();
    await settle(fixture);

    expect(revoke).toHaveBeenCalledOnceWith('11111111-1111-4111-8111-111111111111');
  });

  it('does nothing when the confirmation is refused', async () => {
    const { fixture, revoke } = setup([app()], undefined, false);
    await settle(fixture);
    fixture.detectChanges();

    el(fixture, 'app-revoke-11111111-1111-4111-8111-111111111111')?.click();
    await settle(fixture);

    expect(revoke).not.toHaveBeenCalled();
  });
});
