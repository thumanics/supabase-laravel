import { TestBed } from '@angular/core/testing';
import { SessionErrorHandler } from '../../interceptors/error.interceptor';
import { AuthClient } from '../auth-client/auth-client.service';
import { IdleTimeoutService } from './idle-timeout.service';

describe('IdleTimeoutService (fail closed)', () => {
  let outcome: 'confirmed' | 'ended' | 'unreachable' | 'error';
  let endSessionLocally: jasmine.Spy;
  let service: IdleTimeoutService;

  beforeEach(() => {
    outcome = 'confirmed';
    endSessionLocally = jasmine.createSpy('endSessionLocally');
    TestBed.configureTestingModule({
      providers: [
        { provide: AuthClient, useValue: { verifyWithServer: () => Promise.resolve(outcome) } },
        { provide: SessionErrorHandler, useValue: { endSessionLocally } }
      ]
    });
    service = TestBed.inject(IdleTimeoutService);
  });

  it('lets the user continue when the server confirms the session', async () => {
    expect(await service.onIdleElapsed()).toBe('continue');
    expect(endSessionLocally).not.toHaveBeenCalled();
  });

  it('ends the session locally when the idle period elapsed and the server cannot be reached', async () => {
    outcome = 'unreachable';
    expect(await service.onIdleElapsed()).toBe('locked');
    expect(endSessionLocally).toHaveBeenCalledTimes(1);
  });

  it('signs out normally when the server refuses or fails', async () => {
    outcome = 'ended';
    expect(await service.onIdleElapsed()).toBe('logout');
    outcome = 'error';
    expect(await service.onIdleElapsed()).toBe('logout');
    expect(endSessionLocally).not.toHaveBeenCalled();
  });
});
