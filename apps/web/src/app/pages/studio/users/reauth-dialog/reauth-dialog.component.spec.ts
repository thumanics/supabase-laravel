import { TestBed } from '@angular/core/testing';
import { MatDialogRef } from '@angular/material/dialog';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { AuthClient } from 'src/app/core/auth-client';
import { ReauthDialogComponent } from './reauth-dialog.component';

describe('ReauthDialogComponent', () => {
  it('sends the password when the form is submitted, and closes once accepted', async () => {
    const auth = { reauthenticate: jasmine.createSpy('reauthenticate').and.resolveTo({ data: { reauthenticated_at: null }, error: null }) };
    const ref = { close: jasmine.createSpy('close') };

    await TestBed.configureTestingModule({
      imports: [ReauthDialogComponent, NoopAnimationsModule, TranslateModule.forRoot()],
      providers: [
        { provide: AuthClient, useValue: auth },
        { provide: MatDialogRef, useValue: ref }
      ]
    }).compileComponents();

    const fixture = TestBed.createComponent(ReauthDialogComponent);
    fixture.componentInstance.password.setValue('a-test-value');
    fixture.detectChanges();

    // The browser's own submit (Enter, or the Confirm button): it must reach submit(), not reload the page.
    const form = (fixture.nativeElement as HTMLElement).querySelector('form') as HTMLFormElement;
    const event = new Event('submit', { cancelable: true });
    form.dispatchEvent(event);
    await fixture.whenStable();

    expect(event.defaultPrevented).toBeTrue();
    expect(auth.reauthenticate).toHaveBeenCalledOnceWith({ password: 'a-test-value' });
    expect(ref.close).toHaveBeenCalledOnceWith(true);
  });
});
