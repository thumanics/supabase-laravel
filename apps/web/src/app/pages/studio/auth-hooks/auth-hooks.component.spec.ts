import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { OpsError } from '../ops/ops-http';
import { AuthHooksComponent } from './auth-hooks.component';
import { AuthHook, AuthHooksOverview, AuthHooksService } from './auth-hooks.service';

const hook = (overrides: Partial<AuthHook> = {}): AuthHook => ({
  hook: 'custom_access_token',
  enabled: false,
  type: 'postgres',
  target: null,
  failure_mode: 'deny',
  default_failure_mode: 'deny',
  timeout_ms: 2000,
  secret_configured: false,
  updated_at: null,
  ...overrides
});

const overview = (): AuthHooksOverview => ({
  hooks: [hook({ hook: 'before_user_created' }), hook(), hook({ hook: 'post_login', failure_mode: 'allow', default_failure_mode: 'allow', enabled: true, type: 'http', target: 'https://hooks.test/login', secret_configured: true })],
  meta: {
    types: ['postgres', 'http'],
    failure_modes: ['deny', 'allow'],
    timeout_ms: { min: 100, max: 10000, default: 2000 },
    postgres_role: 'supabase_auth_admin',
    protected_claims: ['sub', 'role']
  }
});

/** Lets the promises of the component settle (whenStable does not track them), then renders. */
async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('AuthHooksComponent', () => {
  const setup = (api: Partial<Record<'save' | 'rotateSecret' | 'test', jasmine.Spy>> = {}) => {
    TestBed.configureTestingModule({
      imports: [AuthHooksComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), ...providePageToolbarTesting(), { provide: AuthHooksService, useValue: { overview: () => Promise.resolve({ data: overview(), error: null }), ...api } }]
    });
    const fixture = TestBed.createComponent(AuthHooksComponent);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('lists every hook point with its state; only a configured webhook offers a new secret', async () => {
    const fixture = setup();
    await settle(fixture);

    expect(el(fixture, 'hook-before_user_created')).not.toBeNull();
    expect(el(fixture, 'hook-custom_access_token')).not.toBeNull();
    expect(el(fixture, 'hooks-enabled-count')?.textContent).toContain('1 / 3');
    expect(el(fixture, 'hook-state-post_login')?.textContent).toContain('studio_auth_hooks.on');
    expect(el(fixture, 'hook-rotate-post_login')).not.toBeNull();
    expect(el(fixture, 'hook-rotate-custom_access_token')).toBeNull();
    // Nothing to test without a target.
    expect((el(fixture, 'hook-test-custom_access_token') as HTMLButtonElement).disabled).toBeTrue();
  });

  it('saves a webhook, shows its secret once and forgets it when the screen is left', async () => {
    const save = jasmine.createSpy('save').and.resolveTo({
      data: { ...hook({ enabled: true, type: 'http', target: 'https://hooks.test/token', secret_configured: true }), secret: 'whsec_c2VjcmV0' },
      error: null
    });
    const fixture = setup({ save });
    await settle(fixture);
    const component = fixture.componentInstance;

    component.forms['custom_access_token'].patchValue({ enabled: true, type: 'http', target: ' https://hooks.test/token ', timeout_ms: 1500 });
    await component.save(component.hooks()[1]);
    fixture.detectChanges();

    expect(save).toHaveBeenCalledOnceWith('custom_access_token', { enabled: true, type: 'http', target: 'https://hooks.test/token', failure_mode: 'deny', timeout_ms: 1500 });
    expect(el(fixture, 'hook-secret-value-custom_access_token')?.textContent).toContain('whsec_c2VjcmV0');
    expect(component.hooks()[1].enabled).toBeTrue();
    expect(Object.keys(component.hooks()[1])).not.toContain('secret');

    fixture.destroy();
    expect(component.secrets()).toEqual({});
  });

  it('refuses to turn a hook on without a target, and shows the reason the server gives for a refused one', async () => {
    const save = jasmine.createSpy('save').and.resolveTo({ data: null, error: new OpsError('Invalid', 422, 'validation', { target: ['This address is refused: private.'] }) });
    const fixture = setup({ save });
    await settle(fixture);
    const component = fixture.componentInstance;

    component.forms['custom_access_token'].patchValue({ enabled: true, target: '  ' });
    await component.save(component.hooks()[1]);
    expect(save).not.toHaveBeenCalled();
    expect(component.formErrors()['custom_access_token']).toBe('studio_auth_hooks.errors.invalid');

    component.forms['custom_access_token'].patchValue({ type: 'http', target: 'https://10.0.0.5/hook' });
    await component.save(component.hooks()[1]);
    expect(component.formErrors()['custom_access_token']).toBe('This address is refused: private.');
  });

  it('shows what the hook answered to the sample event', async () => {
    const test = jasmine.createSpy('test').and.resolveTo({
      data: { ok: false, duration_ms: 12, response: null, reason: 'timeout', detail: 'The webhook did not answer in time.', event: { metadata: { test: true } } },
      error: null
    });
    const fixture = setup({ test });
    await settle(fixture);

    await fixture.componentInstance.test(fixture.componentInstance.hooks()[2]);
    fixture.detectChanges();

    expect(test).toHaveBeenCalledOnceWith('post_login');
    expect(el(fixture, 'hook-result-post_login')?.textContent).toContain('studio_auth_hooks.reasons.timeout');
    expect(el(fixture, 'hook-response-post_login')).toBeNull();
  });
});
