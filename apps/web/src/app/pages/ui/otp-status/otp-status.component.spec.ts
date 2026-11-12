import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialogModule } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from 'src/app/services/auth-service';

import { OtpStatusComponent } from './otp-status.component';

describe('OtpStatusComponent', () => {
  let component: OtpStatusComponent;
  let fixture: ComponentFixture<OtpStatusComponent>;

  beforeEach(async () => {
    // ngOnInit reads the account's otp_enabled flag from AuthService.
    const auth = jasmine.createSpyObj<AuthService>('AuthService', ['UpdateOtp'], { user: null, response: null });

    await TestBed.configureTestingModule({
      imports: [OtpStatusComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        importProvidersFrom(TranslateModule.forRoot(), MatDialogModule),
        { provide: AuthService, useValue: auth }
      ]
    })
    .compileComponents();

    fixture = TestBed.createComponent(OtpStatusComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });

  it('has no second factor flag without an account', () => {
    expect(component.status()).toBeUndefined();
  });
});
