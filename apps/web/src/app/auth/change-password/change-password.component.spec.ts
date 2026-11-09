import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialogModule } from '@angular/material/dialog';
import { MatSnackBarModule } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { FormlyModule } from '@ngx-formly/core';
import { TranslateModule } from '@ngx-translate/core';
import { IconsService } from 'src/app/core/icons/icons.service';
import { ValidationFormly } from 'src/app/interfaces/ValidationFormly';
import { AuthService } from 'src/app/services/auth-service';

import { ChangePasswordComponent } from './change-password.component';

describe('ChangePasswordComponent', () => {
  let component: ChangePasswordComponent;
  let fixture: ComponentFixture<ChangePasswordComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ChangePasswordComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        // The `mat:` svgIcons of the password fields are fetched through HttpClient.
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        // The password form uses the app's Formly validators (passwordStrength...).
        importProvidersFrom(
          TranslateModule.forRoot(),
          MatSnackBarModule,
          MatDialogModule,
          FormlyModule.forRoot(ValidationFormly)
        ),
        // The component only calls resetPassword() on submit: a stub is enough.
        {
          provide: AuthService,
          useValue: jasmine.createSpyObj<AuthService>('AuthService', [
            'resetPassword'
          ])
        }
      ]
    }).compileComponents();

    // Registers the `mat:` svgIcon resolver as the app does at bootstrap: the
    // icon requests land in the HTTP testing backend instead of logging errors.
    TestBed.inject(IconsService);

    fixture = TestBed.createComponent(ChangePasswordComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
