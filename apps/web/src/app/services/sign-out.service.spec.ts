import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { Subject, of, throwError } from 'rxjs';
import { OutboxService } from '../core/offline/outbox.service';
import { AuthService } from './auth-service';
import { SignOutService } from './sign-out.service';

describe('SignOutService', () => {
  let service: SignOutService;
  let auth: { user: unknown; logout: jasmine.Spy; forgetLocally: jasmine.Spy };
  let outbox: { refresh: jasmine.Spy; unsynced: ReturnType<typeof signal<number>>; discardAll: jasmine.Spy; message: jasmine.Spy };
  let dialog: { open: jasmine.Spy };
  let router: { navigate: jasmine.Spy };
  let snackbar: { open: jasmine.Spy };
  let answer: boolean | undefined;

  const overlay = (): HTMLElement | null => document.getElementById('app-sign-out-overlay');

  beforeEach(() => {
    answer = true;
    auth = { user: { roles: [{ name: 'user' }] }, logout: jasmine.createSpy('logout').and.returnValue(of({ message: '' })),
      forgetLocally: jasmine.createSpy('forgetLocally')
    };
    outbox = {
      refresh: jasmine.createSpy('refresh').and.resolveTo(),
      unsynced: signal(0),
      discardAll: jasmine.createSpy('discardAll').and.resolveTo(),
      message: jasmine.createSpy('message').and.returnValue('2 changes will be lost')
    };
    dialog = { open: jasmine.createSpy('open').and.callFake(() => ({ afterClosed: () => of(answer) })) };
    router = { navigate: jasmine.createSpy('navigate').and.resolveTo(true) };
    snackbar = { open: jasmine.createSpy('open') };

    TestBed.configureTestingModule({
      providers: [
        { provide: AuthService, useValue: auth },
        { provide: OutboxService, useValue: outbox },
        { provide: MatDialog, useValue: dialog },
        { provide: Router, useValue: router },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: TranslateService, useValue: { instant: (key: string) => key } }
      ]
    });
    service = TestBed.inject(SignOutService);
  });

  afterEach(() => overlay()?.remove());

  it('signs out without asking when nothing is queued, and lands on the login page', async () => {
    expect(await service.signOut()).toBeTrue();

    expect(dialog.open).not.toHaveBeenCalled();
    expect(auth.logout).toHaveBeenCalledTimes(1);
    expect(router.navigate).toHaveBeenCalledOnceWith(['/login']);
    expect(overlay()).toBeNull();
  });

  it('sends an administrator to the administrators login page', async () => {
    auth.user = { roles: [{ name: 'admin' }] };

    await service.signOut();

    expect(router.navigate).toHaveBeenCalledOnceWith(['/admin/login']);
  });

  it('covers the page while the server is asked, and uncovers it afterwards', async () => {
    const pending = new Subject<{ message: string }>();
    auth.logout.and.returnValue(pending);

    const done = service.signOut();
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve));
    expect(overlay()).not.toBeNull();
    expect(overlay()?.getAttribute('role')).toBe('status');

    pending.next({ message: '' });
    pending.complete();
    await done;
    expect(overlay()).toBeNull();
  });

  it('asks in a dialog of the application when changes are queued, and stays when refused', async () => {
    outbox.unsynced.set(2);
    answer = false;

    expect(await service.signOut()).toBeFalse();

    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(outbox.discardAll).not.toHaveBeenCalled();
    expect(auth.logout).not.toHaveBeenCalled();
    expect(overlay()).toBeNull();
  });

  it('discards the queue and signs out when the person accepts', async () => {
    outbox.unsynced.set(2);

    expect(await service.signOut()).toBeTrue();

    expect(outbox.discardAll).toHaveBeenCalledTimes(1);
    expect(auth.logout).toHaveBeenCalledTimes(1);
  });

  it('still ends on the login page when the queue cannot be read or the server refuses', async () => {
    outbox.refresh.and.rejectWith(new Error('no IndexedDB'));
    outbox.discardAll.and.rejectWith(new Error('no IndexedDB'));
    auth.logout.and.returnValue(throwError(() => ({ status: 500, error: { message: 'Server error' } })));

    expect(await service.signOut()).toBeTrue();

    expect(router.navigate).toHaveBeenCalledOnceWith(['/login']);
    expect(snackbar.open).toHaveBeenCalledWith('Server error', undefined, jasmine.any(Object));
    expect(overlay()).toBeNull();
  });

  it('does not wait for a local database that stays silent', async () => {
    outbox.refresh.and.returnValue(new Promise<void>(() => undefined));
    outbox.discardAll.and.returnValue(new Promise<void>(() => undefined));

    expect(await service.signOut()).toBeTrue();

    expect(auth.logout).toHaveBeenCalledTimes(1);
    expect(router.navigate).toHaveBeenCalledOnceWith(['/login']);
  }, 10000);

  it('signs out here and owes the sign-out when the server stays silent', async () => {
    jasmine.clock().install();
    try {
      auth.logout.and.returnValue(new Subject<{ message: string }>());
      const done = service.signOut();
      for (let step = 0; step < 6; step++) {
        await Promise.resolve();
      }
      jasmine.clock().tick(9000);
      for (let step = 0; step < 6; step++) {
        await Promise.resolve();
      }
      expect(await done).toBeTrue();
      expect(auth.forgetLocally).toHaveBeenCalledTimes(1);
      expect(router.navigate).toHaveBeenCalledOnceWith(['/login']);
    } finally {
      jasmine.clock().uninstall();
    }
  });

  it('ignores a second request while one is running', async () => {
    const pending = new Subject<{ message: string }>();
    auth.logout.and.returnValue(pending);

    const first = service.signOut();
    expect(await service.signOut()).toBeFalse();
    pending.next({ message: '' });
    pending.complete();
    await first;

    expect(auth.logout).toHaveBeenCalledTimes(1);
  });
});
