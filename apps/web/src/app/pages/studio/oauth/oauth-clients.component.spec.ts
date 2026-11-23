import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { OAuthClient, OAuthClientsService } from './oauth-clients.service';
import { OAuthClientsComponent } from './oauth-clients.component';

const client = (overrides: Partial<OAuthClient> = {}): OAuthClient => ({
  id: '11111111-1111-4111-8111-111111111111',
  name: 'Backoffice',
  type: 'confidential',
  dynamic: false,
  redirect_uris: ['https://backoffice.test/cb'],
  allowed_scopes: ['mcp'],
  revoked: false,
  revoked_at: null,
  created_at: '2026-11-01T00:00:00Z',
  active_tokens: 3,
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

describe('OAuthClientsComponent', () => {
  const setup = (create = jasmine.createSpy('create').and.resolveTo({ data: { ...client(), client_secret: 'the-secret-value' }, error: null })) => {
    TestBed.configureTestingModule({
      imports: [OAuthClientsComponent, TranslateModule.forRoot()],
      providers: [
        provideNoopAnimations(),
        ...providePageToolbarTesting(),
        {
          provide: OAuthClientsService,
          useValue: {
            overview: () => Promise.resolve({ data: { clients: [client(), client({ id: '22222222-2222-4222-8222-222222222222', revoked: true, dynamic: true, type: 'public' })], scopes: ['mcp', 'rest:read'] }, error: null }),
            create
          }
        }
      ]
    });
    const fixture = TestBed.createComponent(OAuthClientsComponent);
    fixture.detectChanges();
    return { fixture, create };
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('lists the clients; only a standing one can be revoked', async () => {
    const { fixture } = setup();
    await settle(fixture);
    fixture.detectChanges();

    expect(el(fixture, 'oauth-row-11111111-1111-4111-8111-111111111111')?.textContent).toContain('Backoffice');
    expect(el(fixture, 'oauth-revoke-11111111-1111-4111-8111-111111111111')).not.toBeNull();
    expect(el(fixture, 'oauth-revoke-22222222-2222-4222-8222-222222222222')).toBeNull();
    expect(el(fixture, 'oauth-revoked-22222222-2222-4222-8222-222222222222')).not.toBeNull();
  });

  it('creates a client, shows its secret once and forgets it when the screen is left', async () => {
    const { fixture, create } = setup();
    await settle(fixture);
    const component = fixture.componentInstance;

    component.form.patchValue({ name: 'Backoffice', redirects: 'https://backoffice.test/cb\nhttp://127.0.0.1:8000/cb' });
    component.toggle('rest:read', true);
    await component.submit();
    fixture.detectChanges();

    expect(create).toHaveBeenCalledOnceWith({
      name: 'Backoffice',
      type: 'confidential',
      redirect_uris: ['https://backoffice.test/cb', 'http://127.0.0.1:8000/cb'],
      allowed_scopes: ['mcp', 'rest:read']
    });
    expect(el(fixture, 'oauth-secret-value')?.textContent).toContain('the-secret-value');

    fixture.destroy();
    expect(component.secret()).toBeNull();
  });

  it('refuses an incomplete form without calling the API', async () => {
    const { fixture, create } = setup();
    await settle(fixture);

    await fixture.componentInstance.submit();

    expect(create).not.toHaveBeenCalled();
    expect(fixture.componentInstance.formError()).toBe('studio_oauth.errors.invalid');
  });
});
