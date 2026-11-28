import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { isReturnUrlAllowed } from 'src/app/guards/auth.guard';
import { ConsentContext, OAuthService } from '../oauth.service';
import { OAuthConsentComponent, isSafeRedirect } from './oauth-consent.component';

const QUERY = {
  client_id: '11111111-1111-4111-8111-111111111111',
  redirect_uri: 'https://client.test/callback',
  response_type: 'code',
  scope: 'mcp rest:read',
  state: 'xyz',
  code_challenge: 'c'.repeat(43),
  code_challenge_method: 'S256',
  ignored: 'not forwarded'
};

const context = (overrides: Partial<ConsentContext['client']> = {}): ConsentContext => ({
  client: { id: QUERY.client_id, name: 'Assistant', dynamic: false, confidential: false, ...overrides },
  scopes: ['mcp', 'rest:read'],
  redirect_host: 'client.test'
});

class TestConsent extends OAuthConsentComponent {
  navigated: string[] = [];
  protected override navigate(url: string): void {
    this.navigated.push(url);
  }
}

/** Lets the promises of the component settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('OAuthConsentComponent', () => {
  const setup = (api: Partial<OAuthService>) => {
    TestBed.configureTestingModule({
      imports: [TestConsent, TranslateModule.forRoot()],
      providers: [
        { provide: OAuthService, useValue: api },
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(QUERY) } } }
      ]
    });
    const fixture = TestBed.createComponent(TestConsent);
    fixture.detectChanges();
    return fixture;
  };
  const click = (root: HTMLElement, testid: string) => (root.querySelector(`[data-testid="${testid}"]`) as HTMLButtonElement).click();

  it('shows the client, where it will be sent back and the grantable scopes', async () => {
    const received: Record<string, string>[] = [];
    const fixture = setup({
      context: (params) => {
        received.push(params as Record<string, string>);
        return Promise.resolve({ data: context(), error: null });
      }
    });
    await settle(fixture);
    fixture.detectChanges();
    const text = (fixture.nativeElement as HTMLElement).textContent ?? '';

    expect(fixture.componentInstance.context()?.client.name).toBe('Assistant');
    expect(text).toContain('client.test');
    expect(text).toContain('rest:read');
    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="consent-unverified"]')).toBeNull();
    // Only the parameters of an authorization request are forwarded.
    expect(Object.keys(received[0]).sort()).toEqual(Object.keys(QUERY).filter((key) => key !== 'ignored').sort());
  });

  it('warns about a self-registered client', async () => {
    const fixture = setup({ context: () => Promise.resolve({ data: context({ dynamic: true }), error: null }) });
    await settle(fixture);
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="consent-unverified"]')).not.toBeNull();
  });

  it('follows the redirection of an allow decision', async () => {
    const decisions: string[] = [];
    const fixture = setup({
      context: () => Promise.resolve({ data: context(), error: null }),
      decide: (_params, decision) => {
        decisions.push(decision);
        return Promise.resolve({ data: 'https://client.test/callback?code=abc&state=xyz', error: null });
      }
    });
    await settle(fixture);
    fixture.detectChanges();

    click(fixture.nativeElement, 'consent-allow');
    await settle(fixture);

    expect(decisions).toEqual(['allow']);
    expect(fixture.componentInstance.navigated).toEqual(['https://client.test/callback?code=abc&state=xyz']);
  });

  it('sends a refusal too, and never follows an unsafe redirection', async () => {
    const answers = ['https://client.test/callback?error=access_denied', 'javascript:alert(1)'];
    const decisions: string[] = [];
    const fixture = setup({
      context: () => Promise.resolve({ data: context(), error: null }),
      decide: (_params, decision) => {
        decisions.push(decision);
        return Promise.resolve({ data: answers.shift() ?? null, error: null });
      }
    });
    await settle(fixture);
    fixture.detectChanges();

    click(fixture.nativeElement, 'consent-deny');
    await settle(fixture);
    expect(decisions).toEqual(['deny']);
    expect(fixture.componentInstance.navigated.length).toBe(1);

    // A followed decision leaves the page (busy stays set): start a new screen state.
    fixture.componentInstance.busy.set(false);
    fixture.detectChanges();
    click(fixture.nativeElement, 'consent-allow');
    await settle(fixture);
    fixture.detectChanges();
    expect(fixture.componentInstance.navigated.length).toBe(1);
    expect((fixture.nativeElement as HTMLElement).querySelector('[data-testid="consent-error"]')).not.toBeNull();
  });

  it('shows an error instead of the screen when the request is refused', async () => {
    const fixture = setup({ context: () => Promise.resolve({ data: null, error: { status: 422, code: 'invalid_request', message: 'x', name: 'OpsError', details: null } }) });
    await settle(fixture);
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    expect(root.querySelector('[data-testid="consent-error"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="consent-allow"]')).toBeNull();
  });
});

describe('isSafeRedirect', () => {
  it('accepts https addresses, and nothing that is not an http(s) address', () => {
    expect(isSafeRedirect('https://client.test/cb?code=1')).toBe(true);
    expect(isSafeRedirect('javascript:alert(1)')).toBe(false);
    expect(isSafeRedirect('data:text/html,x')).toBe(false);
    expect(isSafeRedirect('/relative')).toBe(false);
  });

  it('accepts plain http only towards the machine itself', () => {
    expect(isSafeRedirect('http://127.0.0.1:5000/cb')).toBe(true);
    expect(isSafeRedirect('http://localhost:8765/callback?code=1')).toBe(true);
    expect(isSafeRedirect('http://LOCALHOST/cb')).toBe(true);
    expect(isSafeRedirect('http://[::1]:5000/cb')).toBe(true);

    expect(isSafeRedirect('http://client.test/cb?code=1')).toBe(false);
    expect(isSafeRedirect('http://192.168.1.13/cb')).toBe(false);
    expect(isSafeRedirect('http://localhost.evil.test/cb')).toBe(false);
    expect(isSafeRedirect('http://127.0.0.1.evil.test/cb')).toBe(false);
    expect(isSafeRedirect('http://localhost@evil.test/cb')).toBe(false);
  });
});

describe('return URL of the consent page', () => {
  it('is followed after the sign-in, whatever the menus', () => {
    expect(isReturnUrlAllowed('/oauth/consent?client_id=1&scope=mcp', [])).toBe(true);
    expect(isReturnUrlAllowed('/oauth/consent', null)).toBe(true);
    expect(isReturnUrlAllowed('/oauth/consenting', [])).toBe(false);
    expect(isReturnUrlAllowed('/oauth/other', [])).toBe(false);
  });
});
