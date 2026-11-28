import { importProvidersFrom, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthClient, AuthError } from 'src/app/core/auth-client';
import { PhoneSettingsComponent } from './phone-settings.component';

/**
 * POST /auth/v1/phone/verify is guarded by `auth.reauth`: a verified number
 * signs in by itself. The page asks the password (the real ReauthService,
 * its dialog stubbed) and sends the same code again.
 */
describe('PhoneSettingsComponent', () => {
  let fixture: ComponentFixture<PhoneSettingsComponent>;
  let component: PhoneSettingsComponent;
  let verifyPhone: jasmine.Spy;
  let dialogOpen: jasmine.Spy;
  let snackbar: jasmine.Spy;

  const refusal = { data: null, error: new AuthError('Unauthorized', 403, 'reauthentication_required') };
  const verified = { data: { phone_verified: true }, error: null };

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  /** The dialog of ReauthService, closed with what the person did. */
  const reauthDialog = (confirmed: boolean): void => {
    dialogOpen.and.returnValue({ afterClosed: () => of(confirmed) });
  };

  const sendCode = async (): Promise<void> => {
    await component.send();
    component.code.set('123456');
    fixture.detectChanges();
  };

  beforeEach(async () => {
    verifyPhone = jasmine.createSpy('verifyPhone');
    dialogOpen = jasmine.createSpy('open');
    snackbar = jasmine.createSpy('open');

    await TestBed.configureTestingModule({
      imports: [PhoneSettingsComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        {
          provide: AuthClient,
          useValue: {
            user: signal({ phone: '+33612345678', phone_verified_at: null }),
            challengePhone: jasmine.createSpy('challengePhone').and.resolveTo({ data: { message: 'sent' }, error: null }),
            verifyPhone
          }
        },
        { provide: MatDialog, useValue: { open: dialogOpen } },
        { provide: MatSnackBar, useValue: { open: snackbar } }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(PhoneSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('verifies the number at once when the authentication is recent', async () => {
    verifyPhone.and.resolveTo(verified);
    await sendCode();

    await component.confirm();
    fixture.detectChanges();

    expect(verifyPhone).toHaveBeenCalledOnceWith({ token: '123456' });
    expect(dialogOpen).not.toHaveBeenCalled();
    expect(component.verified()).toBeTrue();
    expect(element('phone-verified')).not.toBeNull();
    expect(snackbar).toHaveBeenCalled();
  });

  it('asks the password when the API wants a recent authentication, then sends the same code again', async () => {
    verifyPhone.and.returnValues(Promise.resolve(refusal), Promise.resolve(verified));
    reauthDialog(true);
    await sendCode();

    await component.confirm();
    fixture.detectChanges();

    expect(dialogOpen).toHaveBeenCalledTimes(1);
    expect(verifyPhone.calls.allArgs()).toEqual([[{ token: '123456' }], [{ token: '123456' }]]);
    expect(component.verified()).toBeTrue();
    expect(component.errorKey()).toBeNull();
    expect(element('phone-verified')).not.toBeNull();
  });

  it('leaves the number unverified when the password is not given', async () => {
    verifyPhone.and.resolveTo(refusal);
    reauthDialog(false);
    await sendCode();

    await component.confirm();
    fixture.detectChanges();

    expect(dialogOpen).toHaveBeenCalledTimes(1);
    expect(verifyPhone).toHaveBeenCalledTimes(1);
    expect(component.verified()).toBeFalse();
    expect(component.errorKey()).not.toBeNull();
    expect(element('phone-error')).not.toBeNull();
    expect(snackbar).not.toHaveBeenCalled();
  });
});
