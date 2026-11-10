import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialogRef } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { AuthError, InvitedUser } from 'src/app/core/auth-client';
import { StudioUsersService } from '../studio-users.service';
import { InviteUserDialogComponent } from './invite-user-dialog.component';

describe('InviteUserDialogComponent', () => {
  let fixture: ComponentFixture<InviteUserDialogComponent>;
  let component: InviteUserDialogComponent;
  let users: jasmine.SpyObj<StudioUsersService>;
  let ref: jasmine.SpyObj<MatDialogRef<InviteUserDialogComponent, InvitedUser>>;

  beforeEach(async () => {
    users = jasmine.createSpyObj<StudioUsersService>('StudioUsersService', ['invite']);
    ref = jasmine.createSpyObj<MatDialogRef<InviteUserDialogComponent, InvitedUser>>('MatDialogRef', ['close']);

    await TestBed.configureTestingModule({
      imports: [InviteUserDialogComponent],
      providers: [
        provideNoopAnimations(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: StudioUsersService, useValue: users },
        { provide: MatDialogRef, useValue: ref }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(InviteUserDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('does not send an invalid address', async () => {
    component.form.patchValue({ email: 'not-an-email' });

    await component.submit();

    expect(users.invite).not.toHaveBeenCalled();
    expect(ref.close).not.toHaveBeenCalled();
  });

  it('sends the invitation and closes with the invited user', async () => {
    const invited: InvitedUser = { user: { id: 9, email: 'ada@example.com' }, reinvited: false };
    users.invite.and.resolveTo({ data: invited, error: null });
    component.form.patchValue({ email: 'ada@example.com', first_name: ' Ada ', role: 'admin' });

    await component.submit();

    expect(users.invite).toHaveBeenCalledWith('ada@example.com', { role: 'admin', firstName: 'Ada', lastName: null });
    expect(ref.close).toHaveBeenCalledWith(invited);
  });

  it('stays open and explains an address that already has an account', async () => {
    users.invite.and.resolveTo({ data: null, error: new AuthError('Taken.', 422, 'already_registered') });
    component.form.patchValue({ email: 'member@example.com' });

    await component.submit();
    fixture.detectChanges();

    expect(ref.close).not.toHaveBeenCalled();
    expect(component.error()).toBe('studio_users.invite.already_registered');
    expect((fixture.nativeElement as HTMLElement).querySelector('[role="alert"]')).not.toBeNull();
  });
});
