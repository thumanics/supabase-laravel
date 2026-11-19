import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  effect,
  inject,
  output,
  signal,
  untracked,
  viewChild
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { TranslateModule } from '@ngx-translate/core';
import { ConnectivityService } from '../offline/connectivity.service';
import { CaptchaService } from './captcha.service';
import { CaptchaProvider } from './captcha.types';
import { PowSolving, powExpiry } from './pow-solver';

export type CaptchaState = 'idle' | 'verifying' | 'verified' | 'error' | 'offline';

/** The part of the widget API of Turnstile and hCaptcha this component uses. */
interface WidgetApi {
  render(
    element: HTMLElement,
    options: Record<string, unknown>
  ): string | number;
  reset(id?: string | number): void;
  remove?(id?: string | number): void;
}

/** Margin before the expiry of a challenge at which a new one is solved. */
const RENEW_MARGIN_MS = 10_000;

/**
 * The CAPTCHA of a guest form: emits the token to send with the request
 * (`null` while there is none), and renders nothing when an administrator
 * keeps the CAPTCHA off.
 *
 * - `pow` (default): fetches a challenge and solves it in a Web Worker
 *   ("Vérification…" then "Vérifié"), and solves another one before the
 *   token expires.
 * - `turnstile` / `hcaptcha`: loads the script of the provider from its own
 *   domain (only when it is the selected one) and renders its widget.
 *
 * A token is good for ONE request: the form calls `reset()` once it was
 * used. Nothing is fetched while the browser is offline (the sign-in calls
 * are online only): the component says so and starts when the network is
 * back, it never holds anything up.
 */
@Component({
  selector: 'vex-captcha',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatProgressSpinnerModule, TranslateModule],
  host: { class: 'block' },
  template: `
    @if (service.required()) {
      <div
        class="captcha flex flex-col gap-2"
        role="group"
        data-testid="captcha"
        [attr.aria-label]="'captcha.label' | translate">
        @if (service.provider() !== 'pow') {
          <div #widget class="captcha__widget" data-testid="captcha-widget"></div>
        }
        <div
          class="flex flex-wrap items-center gap-2 text-sm"
          [class.text-secondary]="state() !== 'error'"
          [class.text-red-600]="state() === 'error'"
          aria-live="polite"
          data-testid="captcha-status"
          [attr.data-state]="state()">
          @switch (state()) {
            @case ('verifying') {
              <mat-spinner diameter="16" aria-hidden="true"></mat-spinner>
              <span>{{ 'captcha.verifying' | translate }}</span>
            }
            @case ('verified') {
              <span aria-hidden="true">&#10003;</span>
              <span>{{ 'captcha.verified' | translate }}</span>
            }
            @case ('offline') {
              <span>{{ 'captcha.offline' | translate }}</span>
            }
            @case ('error') {
              <span role="alert">{{ 'captcha.error' | translate }}</span>
              <button mat-button type="button" data-testid="captcha-retry" (click)="reset()">
                {{ 'captcha.retry' | translate }}
              </button>
            }
          }
        </div>
      </div>
    }
  `
})
export class CaptchaComponent {
  protected readonly service = inject(CaptchaService);
  private readonly connectivity = inject(ConnectivityService);
  private readonly widget = viewChild<ElementRef<HTMLElement>>('widget');

  /** The token to send; `null` when there is none (yet, anymore). */
  readonly token = output<string | null>();
  readonly state = signal<CaptchaState>('idle');

  /** Bumped by every (re)start: an answer of an older run is dropped. */
  private run = 0;
  private renewTimer: ReturnType<typeof setTimeout> | undefined;
  private solving: PowSolving | undefined;
  private widgetId: string | number | undefined;
  private widgetApi: WidgetApi | undefined;

  constructor() {
    effect(() => {
      // What decides what runs: the switch, the provider, the network, the widget host.
      const required = this.service.required();
      const provider = this.service.provider();
      const online = this.connectivity.online();
      const host = this.widget();
      untracked(() => this.start(required, provider, online, host?.nativeElement));
    });
    inject(DestroyRef).onDestroy(() => this.stop());
  }

  /** Asks for a new token: the one in hand was used, or the last try failed. */
  reset(): void {
    const host = this.widget();
    this.start(
      this.service.required(),
      this.service.provider(),
      this.connectivity.online(),
      host?.nativeElement,
      true
    );
  }

  private start(
    required: boolean,
    provider: CaptchaProvider,
    online: boolean,
    host: HTMLElement | undefined,
    keepWidget = false
  ): void {
    const widgetToKeep = keepWidget && provider !== 'pow' ? this.widgetId : undefined;
    this.stop(widgetToKeep !== undefined);
    const run = ++this.run;
    this.token.emit(null);

    if (!required) {
      this.state.set('idle');
      return;
    }
    if (!online) {
      this.state.set('offline');
      return;
    }
    this.state.set('verifying');

    if (provider === 'pow') {
      void this.solvePow(run);
    } else if (host) {
      void this.renderWidget(run, provider, host, widgetToKeep);
    }
  }

  private async solvePow(run: number): Promise<void> {
    try {
      const challenge = await this.service.fetchChallenge();
      if (run !== this.run) {
        return;
      }
      const solving = this.service.solve(challenge);
      this.solving = solving;
      const token = await solving.token;
      if (run !== this.run) {
        return;
      }
      if (token === null) {
        throw new Error('No solution');
      }
      this.state.set('verified');
      this.token.emit(token);

      const expires = powExpiry(challenge.salt);
      if (expires !== null) {
        const wait = Math.max(5_000, expires * 1000 - Date.now() - RENEW_MARGIN_MS);
        this.renewTimer = setTimeout(() => {
          if (run === this.run) {
            this.reset();
          }
        }, wait);
      }
    } catch {
      if (run === this.run) {
        this.state.set('error');
      }
    }
  }

  private async renderWidget(
    run: number,
    provider: Exclude<CaptchaProvider, 'pow'>,
    host: HTMLElement,
    existing: string | number | undefined
  ): Promise<void> {
    try {
      await this.service.loadScript(provider);
      if (run !== this.run) {
        return;
      }
      const api = (window as unknown as Record<string, WidgetApi | undefined>)[provider];
      if (!api) {
        throw new Error('The widget is not available.');
      }
      this.widgetApi = api;

      if (existing !== undefined) {
        api.reset(existing);
        this.widgetId = existing;
        return;
      }

      this.widgetId = api.render(host, {
        sitekey: this.service.siteKey(),
        theme: document.body.classList.contains('dark') ? 'dark' : 'light',
        callback: (token: string) => {
          // The widget outlives the runs: a token is good while it is on the page.
          if (this.widgetApi === api) {
            this.state.set('verified');
            this.token.emit(token);
          }
        },
        'expired-callback': () => {
          this.state.set('verifying');
          this.token.emit(null);
        },
        'error-callback': () => {
          this.state.set('error');
          this.token.emit(null);
        }
      });
    } catch {
      if (run === this.run) {
        this.state.set('error');
      }
    }
  }

  private stop(keepWidget = false): void {
    clearTimeout(this.renewTimer);
    this.renewTimer = undefined;
    this.solving?.cancel();
    this.solving = undefined;
    if (!keepWidget && this.widgetId !== undefined) {
      try {
        this.widgetApi?.remove?.(this.widgetId);
      } catch {
        // The widget is gone with its element.
      }
      this.widgetId = undefined;
    }
  }
}
