import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AdminDeviceSession, AuthError } from 'src/app/core/auth-client';
import { IconsService } from 'src/app/core/icons/icons.service';
import { StudioUser, StudioUsersService } from '../studio-users.service';
import { StudioUserComponent } from './studio-user.component';

describe('StudioUserComponent', () => {
  let fixture: ComponentFixture<StudioUserComponent>;
  let component: StudioUserComponent;
  let users: jasmine.SpyObj<StudioUsersService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const account: StudioUser = { id: 7, slug: 'ada', first_name: 'Ada', last_name: 'L', email: 'ada@example.com', banned_until: null };
  const session = (id: string): AdminDeviceSession => ({
    id,
    kind: 'browser',
    aal: 'aal1',
    ip: '10.0.0.1',
    user_agent: 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0',
    device_name: null,
    created_at: '2026-11-10T08:00:00Z',
    last_seen_at: '2026-11-10T09:00:00Z',
    expires_at: null,
    current: false
  });

  function confirmWith(answer: boolean): void {
    dialog.open.and.returnValue({ afterClosed: () => of(answer) } as ReturnType<MatDialog['open']>);
  }

  function element(testId: string): HTMLElement | null {
    return (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${testId}"]`);
  }

  async function settle(): Promise<void> {
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    users = jasmine.createSpyObj<StudioUsersService>('StudioUsersService', [
      'loadUser',
      'listSessions',
      'revokeSession',
      'revokeAllSessions',
      'resetMfa',
      'ban',
      'unban'
    ]);
    users.loadUser.and.resolveTo({ data: { ...account }, error: null });
    users.listSessions.and.resolveTo({ data: [session('s-1'), session('s-2')], error: null });
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    await TestBed.configureTestingModule({
      imports: [StudioUserComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: StudioUsersService, useValue: users },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ slug: 'ada' }) } } }
      ]
    }).compileComponents();

    TestBed.inject(IconsService);
    fixture = TestBed.createComponent(StudioUserComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await component.load();
    await settle();
  });

  it('drops the sessions of an account another one has replaced meanwhile', async () => {
    const other: StudioUser = { ...account, id: 8, slug: 'bob', first_name: 'Bob' };
    let answerFormer: (value: { data: AdminDeviceSession[]; error: null }) => void = () => undefined;
    users.listSessions.and.callFake((id: number) =>
      id === 7
        ? new Promise((resolve) => (answerFormer = resolve))
        : Promise.resolve({ data: [session('s-9')], error: null })
    );

    const former = component.loadSessions();
    users.loadUser.and.resolveTo({ data: other, error: null });
    fixture.componentRef.setInput('slug', 'bob');
    await settle();
    await component.load();

    // The answer of the former account lands last.
    answerFormer({ data: [session('s-1'), session('s-2')], error: null });
    await former;

    expect(component.user()?.id).toBe(8);
    expect(component.sessions().map((item) => item.id)).toEqual(['s-9']);
  });

  it('loads the account of the route and lists its sessions', () => {
    expect(users.loadUser).toHaveBeenCalledWith('ada');
    expect(users.listSessions).toHaveBeenCalledWith(7);
    expect(component.name()).toBe('Ada L');
    expect((fixture.nativeElement as HTMLElement).querySelectorAll('[data-testid="session-row"]').length).toBe(2);
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('Firefox · Linux');
  });

  it('revokes one session only after the confirmation', async () => {
    confirmWith(false);
    await component.revoke(session('s-1'));
    expect(users.revokeSession).not.toHaveBeenCalled();

    confirmWith(true);
    users.revokeSession.and.resolveTo({ data: { id: 's-1' }, error: null });
    await component.revoke(session('s-1'));

    expect(users.revokeSession).toHaveBeenCalledWith(7, 's-1');
    expect(component.sessions().map((item) => item.id)).toEqual(['s-2']);
    expect(snackbar.open).toHaveBeenCalled();
  });

  it('revokes every session', async () => {
    confirmWith(true);
    users.revokeAllSessions.and.resolveTo({ data: { revoked: 2 }, error: null });

    await component.revokeAll();
    await settle();

    expect(component.sessions()).toEqual([]);
    expect(element('no-session')).not.toBeNull();
  });

  it('resets the MFA after a confirmation', async () => {
    confirmWith(true);
    users.resetMfa.and.resolveTo({ data: { message: 'ok' }, error: null });

    await component.resetMfa();

    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(users.resetMfa).toHaveBeenCalledWith(7);
  });

  it('bans with the chosen preset, shows the end date and closes the sessions', async () => {
    confirmWith(true);
    const until = new Date(Date.now() + 3_600_000).toISOString();
    users.ban.and.resolveTo({ data: { banned_until: until }, error: null });

    component.banChoice.set('1h');
    await component.ban();
    await settle();

    expect(users.ban).toHaveBeenCalledWith(7, '1h');
    expect(component.bannedUntil()?.toISOString()).toBe(until);
    expect(component.sessions()).toEqual([]);
    expect(element('banned-chip')).not.toBeNull();
  });

  it('bans for a custom duration and refuses an invalid one', async () => {
    confirmWith(true);
    users.ban.and.resolveTo({ data: { banned_until: new Date(Date.now() + 1000).toISOString() }, error: null });

    component.banChoice.set('custom');
    component.customAmount.set(0);
    expect(component.banDuration()).toBeNull();
    await component.ban();
    expect(users.ban).not.toHaveBeenCalled();

    component.customAmount.set(90);
    component.customUnit.set('m');
    await component.ban();
    expect(users.ban).toHaveBeenCalledWith(7, '90m');
  });

  it('lifts a ban', async () => {
    component.user.set({ ...account, banned_until: new Date(Date.now() + 3_600_000).toISOString() });
    confirmWith(true);
    users.unban.and.resolveTo({ data: { banned_until: null }, error: null });

    await component.unban();

    expect(users.unban).toHaveBeenCalledWith(7);
    expect(component.bannedUntil()).toBeNull();
  });

  it('keeps the state and tells the administrator when the API refuses', async () => {
    confirmWith(true);
    users.ban.and.resolveTo({ data: null, error: new AuthError('You cannot ban your own account.', 422, 'self_ban') });

    await component.ban();

    expect(component.bannedUntil()).toBeNull();
    expect(component.sessions().length).toBe(2);
    expect(snackbar.open).toHaveBeenCalled();
  });

  it('reports an unknown account', async () => {
    users.loadUser.and.resolveTo({ data: null, error: new AuthError('Not found', 404, 'not_found') });

    await component.load();

    expect(component.notFound()).toBeTrue();
  });

  it('follows the account its host selects and asks to be closed', async () => {
    const closed = jasmine.createSpy('closed');
    component.closed.subscribe(closed);

    fixture.componentRef.setInput('slug', 'grace');
    fixture.detectChanges();
    await settle();

    expect(users.loadUser.calls.mostRecent().args).toEqual(['grace']);
    // Sessions and security are sections of one panel, not tabs.
    expect(element('revoke-all')).not.toBeNull();
    expect(element('reset-mfa')).not.toBeNull();
    expect(element('ban-duration')).not.toBeNull();

    element('close-panel')?.click();
    expect(closed).toHaveBeenCalledTimes(1);
  });
});
