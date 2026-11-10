import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { of, throwError } from 'rxjs';
import { HttpErrorResponse } from '@angular/common/http';
import { AuthClient, AuthError } from 'src/app/core/auth-client';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { StudioUsersService, activeBanEnd, customBanDuration, deviceLabel } from './studio-users.service';

describe('StudioUsersService', () => {
  let service: StudioUsersService;
  let admin: jasmine.SpyObj<AuthClient['admin']>;
  let api: jasmine.SpyObj<GenericApiService>;
  let dialog: jasmine.SpyObj<MatDialog>;

  const reauthRequired = { data: null, error: new AuthError('Reauthenticate.', 403, 'reauthentication_required') };

  function dialogClosingWith(value: boolean | undefined): void {
    dialog.open.and.returnValue({ afterClosed: () => of(value) } as ReturnType<MatDialog['open']>);
  }

  beforeEach(() => {
    admin = jasmine.createSpyObj<AuthClient['admin']>('AuthAdminApi', [
      'inviteUserByEmail',
      'listUserSessions',
      'revokeUserSession',
      'revokeAllUserSessions',
      'resetUserFactors',
      'banUser',
      'unbanUser'
    ]);
    api = jasmine.createSpyObj<GenericApiService>('GenericApiService', ['getOne']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);

    TestBed.configureTestingModule({
      providers: [
        { provide: AuthClient, useValue: { admin } },
        { provide: GenericApiService, useValue: api },
        { provide: MatDialog, useValue: dialog }
      ]
    });
    service = TestBed.inject(StudioUsersService);
  });

  it('loads the account by its slug', async () => {
    api.getOne.and.returnValue(of({ data: { id: 7, slug: 'ada', email: 'ada@example.com' } } as ResponseGenericApi<unknown>));

    const { data, error } = await service.loadUser('ada');

    expect(api.getOne).toHaveBeenCalledWith('users', 'ada');
    expect(error).toBeNull();
    expect(data?.id).toBe(7);
  });

  it('returns a failed load as an error value', async () => {
    api.getOne.and.returnValue(throwError(() => new HttpErrorResponse({ status: 404, error: { message: 'Not found', code: 'not_found' } })));

    const { data, error } = await service.loadUser('ghost');

    expect(data).toBeNull();
    expect(error?.code).toBe('not_found');
  });

  it('reads the sessions without asking for the password', async () => {
    admin.listUserSessions.and.resolveTo({ data: [], error: null });

    await service.listSessions(7);

    expect(admin.listUserSessions).toHaveBeenCalledWith(7);
    expect(dialog.open).not.toHaveBeenCalled();
  });

  it('asks the password then retries a write refused for an old authentication', async () => {
    admin.banUser.and.returnValues(
      Promise.resolve(reauthRequired),
      Promise.resolve({ data: { banned_until: '2026-11-11T10:00:00+00:00' }, error: null })
    );
    dialogClosingWith(true);

    const { data, error } = await service.ban(7, '24h');

    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(admin.banUser).toHaveBeenCalledTimes(2);
    expect(admin.banUser).toHaveBeenCalledWith(7, '24h');
    expect(error).toBeNull();
    expect(data?.banned_until).toBe('2026-11-11T10:00:00+00:00');
  });

  it('gives the refusal back when the password dialog is cancelled', async () => {
    admin.resetUserFactors.and.resolveTo(reauthRequired);
    dialogClosingWith(undefined);

    const { error } = await service.resetMfa(7);

    expect(admin.resetUserFactors).toHaveBeenCalledTimes(1);
    expect(error?.code).toBe('reauthentication_required');
  });

  it('does not open the password dialog for another error', async () => {
    admin.inviteUserByEmail.and.resolveTo({ data: null, error: new AuthError('Taken.', 422, 'already_registered') });

    const { error } = await service.invite('member@example.com', { role: 'user' });

    expect(admin.inviteUserByEmail).toHaveBeenCalledWith('member@example.com', { role: 'user' });
    expect(dialog.open).not.toHaveBeenCalled();
    expect(error?.code).toBe('already_registered');
  });

  it('forwards session revocations and the unban', async () => {
    admin.revokeUserSession.and.resolveTo({ data: { id: 's-1' }, error: null });
    admin.revokeAllUserSessions.and.resolveTo({ data: { revoked: 2 }, error: null });
    admin.unbanUser.and.resolveTo({ data: { banned_until: null }, error: null });

    expect((await service.revokeSession(7, 's-1')).data).toEqual({ id: 's-1' });
    expect((await service.revokeAllSessions(7)).data).toEqual({ revoked: 2 });
    expect((await service.unban(7)).data).toEqual({ banned_until: null });
    expect(admin.revokeUserSession).toHaveBeenCalledWith(7, 's-1');
  });
});

describe('studio users helpers', () => {
  it('builds a custom ban duration from a positive whole amount only', () => {
    expect(customBanDuration(90, 'm')).toBe('90m');
    expect(customBanDuration('3', 'd')).toBe('3d');
    expect(customBanDuration(0, 'h')).toBeNull();
    expect(customBanDuration(1.5, 'h')).toBeNull();
    expect(customBanDuration(null, 'h')).toBeNull();
  });

  it('considers a ban over once its date is past', () => {
    const now = Date.parse('2026-11-10T10:00:00Z');

    expect(activeBanEnd({ banned_until: '2026-11-10T11:00:00Z' }, now)?.toISOString()).toBe('2026-11-10T11:00:00.000Z');
    expect(activeBanEnd({ banned_until: '2026-11-10T09:59:59Z' }, now)).toBeNull();
    expect(activeBanEnd({ banned_until: null }, now)).toBeNull();
    expect(activeBanEnd(null, now)).toBeNull();
  });

  it('labels a device from its name or its user agent', () => {
    expect(deviceLabel({ device_name: 'phone', user_agent: 'x', kind: 'token' })).toBe('phone');
    expect(
      deviceLabel({
        device_name: null,
        user_agent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
        kind: 'browser'
      })
    ).toBe('Chrome · Windows');
    expect(deviceLabel({ device_name: null, user_agent: null, kind: 'token' })).toBe('token');
  });
});
