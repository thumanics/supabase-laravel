import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TranslateModule } from '@ngx-translate/core';
import { SettingsService } from 'src/app/services/settings.service';
import { Setting } from 'src/app/interfaces/setting';
import { AUTH_URL } from '../auth-client/auth-client.config';
import { ConnectivityService } from '../offline/connectivity.service';
import { CaptchaComponent } from './captcha.component';
import { CaptchaService } from './captcha.service';
import { CaptchaGate } from './captcha-gate';
import { CaptchaPublicConfig } from './captcha.types';
import { PowChallenge } from './pow-solver';

const URL = 'http://auth.test/auth/v1';

async function challengeFor(secret: number, maxnumber = 200): Promise<PowChallenge> {
  const salt = `abcdefabcdefabcdefabcdef?expires=${Math.floor(Date.now() / 1000) + 300}&`;
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(salt + secret));
  return {
    algorithm: 'SHA-256',
    challenge: Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join(''),
    salt,
    maxnumber,
    signature: 'sig'
  };
}

@Component({
  imports: [CaptchaComponent],
  template: `<vex-captcha (token)="gate.token.set($event)" />
    <button type="submit" [disabled]="!gate.ready()">Go</button>`
})
class HostComponent {
  readonly gate = new CaptchaGate();
}

async function until(condition: () => boolean, timeout = 5000): Promise<void> {
  const started = Date.now();
  while (!condition()) {
    if (Date.now() - started > timeout) {
      throw new Error('Timed out');
    }
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
}

describe('CaptchaComponent', () => {
  let fixture: ComponentFixture<HostComponent>;
  let http: HttpTestingController;
  let settings: SettingsService;
  let online: ReturnType<typeof signal<boolean>>;

  const status = (): string | null =>
    fixture.nativeElement.querySelector('[data-testid="captcha-status"]')?.getAttribute('data-state') ?? null;
  const button = (): HTMLButtonElement => fixture.nativeElement.querySelector('button[type="submit"]');

  function configure(captcha: CaptchaPublicConfig | undefined): void {
    settings.setting = { captcha } as Setting;
  }

  beforeEach(() => {
    online = signal(true);
    TestBed.configureTestingModule({
      imports: [HostComponent, TranslateModule.forRoot()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: AUTH_URL, useValue: URL },
        { provide: ConnectivityService, useValue: { online: online.asReadonly() } }
      ]
    });
    http = TestBed.inject(HttpTestingController);
    settings = TestBed.inject(SettingsService);
  });

  afterEach(() => http.verify());

  it('renders nothing and asks for nothing while the CAPTCHA is off', () => {
    configure({ enabled: false, provider: 'pow', site_key: null });
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="captcha"]')).toBeNull();
    http.expectNone(`${URL}/captcha/challenge`);
    expect(button().disabled).toBeFalse();
  });

  it('renders nothing on an API that does not know the CAPTCHA', () => {
    configure(undefined);
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="captcha"]')).toBeNull();
    expect(button().disabled).toBeFalse();
  });

  it('solves the challenge in the background: verifying, then verified, then the form may be sent', async () => {
    configure({ enabled: true, provider: 'pow', site_key: null });
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();

    expect(status()).toBe('verifying');
    expect(button().disabled).toBeTrue();

    http.expectOne(`${URL}/captcha/challenge`).flush(await challengeFor(123));
    await until(() => fixture.componentInstance.gate.token() !== null);
    fixture.detectChanges();

    expect(status()).toBe('verified');
    expect(button().disabled).toBeFalse();
    const sent = JSON.parse(atob(fixture.componentInstance.gate.value() as string));
    expect(sent.number).toBe(123);
    expect(sent.signature).toBe('sig');
    // A live region and a labelled group for assistive technology.
    expect(fixture.nativeElement.querySelector('[role="group"]').getAttribute('aria-label')).toBe('captcha.label');
    expect(fixture.nativeElement.querySelector('[aria-live="polite"]')).not.toBeNull();
  });

  it('solves another challenge once the token is used', async () => {
    configure({ enabled: true, provider: 'pow', site_key: null });
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    http.expectOne(`${URL}/captcha/challenge`).flush(await challengeFor(5));
    await until(() => fixture.componentInstance.gate.token() !== null);

    const captcha = fixture.debugElement.children[0].componentInstance as CaptchaComponent;
    captcha.reset();
    fixture.detectChanges();

    expect(fixture.componentInstance.gate.token()).toBeNull();
    expect(button().disabled).toBeTrue();
    http.expectOne(`${URL}/captcha/challenge`).flush(await challengeFor(9));
    await until(() => fixture.componentInstance.gate.token() !== null);
    expect(JSON.parse(atob(fixture.componentInstance.gate.value() as string)).number).toBe(9);
  });

  it('says so and offers a retry when the challenge cannot be fetched', async () => {
    configure({ enabled: true, provider: 'pow', site_key: null });
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();

    http.expectOne(`${URL}/captcha/challenge`).flush('boom', { status: 500, statusText: 'Server Error' });
    await new Promise((resolve) => setTimeout(resolve, 20));
    fixture.detectChanges();

    expect(status()).toBe('error');
    expect(button().disabled).toBeTrue();

    fixture.nativeElement.querySelector('[data-testid="captcha-retry"]').click();
    http.expectOne(`${URL}/captcha/challenge`).flush(await challengeFor(1));
    await until(() => fixture.componentInstance.gate.token() !== null);
  });

  it('never fetches a challenge while offline, and starts when the network is back', async () => {
    online.set(false);
    configure({ enabled: true, provider: 'pow', site_key: null });
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();

    expect(status()).toBe('offline');
    expect(button().disabled).toBeTrue();
    http.expectNone(`${URL}/captcha/challenge`);

    online.set(true);
    fixture.detectChanges();
    http.expectOne(`${URL}/captcha/challenge`).flush(await challengeFor(2));
    await until(() => fixture.componentInstance.gate.token() !== null);
  });

  it('loads the script of a third-party provider only when it is selected, and renders its widget', async () => {
    const calls: Record<string, unknown>[] = [];
    (window as unknown as Record<string, unknown>)['turnstile'] = {
      render: (_element: HTMLElement, options: Record<string, unknown>) => {
        calls.push(options);
        return 'widget-1';
      },
      reset: () => undefined,
      remove: () => undefined
    };
    const service = TestBed.inject(SettingsService);
    service.setting = { captcha: { enabled: true, provider: 'turnstile', site_key: 'site-key' } } as Setting;
    spyOn(TestBed.inject(CaptchaService), 'loadScript').and.resolveTo();

    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    await until(() => calls.length > 0);

    expect(calls[0]['sitekey']).toBe('site-key');
    http.expectNone(`${URL}/captcha/challenge`);
    (calls[0]['callback'] as (token: string) => void)('provider-token');
    fixture.detectChanges();

    expect(fixture.componentInstance.gate.value()).toBe('provider-token');
    expect(status()).toBe('verified');
    delete (window as unknown as Record<string, unknown>)['turnstile'];
  });
});
