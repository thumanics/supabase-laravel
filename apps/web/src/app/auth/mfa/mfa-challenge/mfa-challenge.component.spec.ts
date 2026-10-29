import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthClient, Factor } from 'src/app/core/auth-client';
import { AuthService } from 'src/app/services/auth-service';
import { MfaChallengeComponent } from './mfa-challenge.component';

const totp: Factor = { id: 'f1', type: 'totp', status: 'verified', friendly_name: 'Phone', last_used_at: null, created_at: null };
const email: Factor = { id: 'email', type: 'email', status: 'verified', friendly_name: 'E-mail', last_used_at: null, created_at: null };

describe('MfaChallengeComponent', () => {
  let factors: ReturnType<typeof signal<Factor[] | null>>;
  let fixture: ComponentFixture<MfaChallengeComponent>;

  async function setup(list: Factor[]): Promise<void> {
    factors = signal<Factor[] | null>(null);
    const authClient = {
      user: signal(null),
      factors,
      mfa: {
        listFactors: async () => {
          factors.set(list);
          return {
            data: {
              all: list,
              totp: list.filter((factor) => factor.type === 'totp'),
              email: list.filter((factor) => factor.type === 'email'),
              aal: 'aal1',
              recoveryCodesRemaining: 0
            },
            error: null
          };
        }
      }
    };

    await TestBed.configureTestingModule({
      imports: [MfaChallengeComponent, TranslateModule.forRoot()],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        { provide: AuthClient, useValue: authClient },
        { provide: AuthService, useValue: { logout: () => of({}) } }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(MfaChallengeComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  const emailLink = (): HTMLElement | null => fixture.nativeElement.querySelector('a[href*="method=email"]');

  it('offers the e-mailed code only to an account that chose it', async () => {
    // Authenticator alone: the API refuses an e-mailed code for this account.
    await setup([totp]);
    expect(fixture.componentInstance.hasEmailFactor()).toBeFalse();
    expect(emailLink()).toBeNull();
  });

  it('keeps the e-mailed code for an account with the e-mail factor too', async () => {
    await setup([totp, email]);
    expect(fixture.componentInstance.hasEmailFactor()).toBeTrue();
    expect(emailLink()).not.toBeNull();
  });
});
