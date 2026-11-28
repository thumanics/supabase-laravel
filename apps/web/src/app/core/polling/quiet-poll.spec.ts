import { EnvironmentInjector, createEnvironmentInjector, runInInjectionContext, signal } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ConnectivityService } from '../offline/connectivity.service';
import { POLL_BACKOFF_CAP_MS, pollDelay, quietPoll } from './quiet-poll';

describe('quietPoll', () => {
  const BASE = 30_000;
  let browserOffline: ReturnType<typeof signal<boolean>>;
  let hidden: boolean;
  let scope: EnvironmentInjector;
  let task: jasmine.Spy<() => Promise<boolean | void>>;

  const start = (): void => runInInjectionContext(scope, () => quietPoll(task, BASE));

  beforeEach(() => {
    browserOffline = signal(false);
    hidden = false;
    spyOnProperty(document, 'hidden', 'get').and.callFake(() => hidden);
    TestBed.configureTestingModule({ providers: [{ provide: ConnectivityService, useValue: { browserOffline } }] });
    scope = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    task = jasmine.createSpy('task').and.resolveTo(true);
  });

  it('doubles the wait for each failure in a row, up to the cap', () => {
    expect(pollDelay(BASE, 0)).toBe(BASE);
    expect(pollDelay(BASE, 1)).toBe(2 * BASE);
    expect(pollDelay(BASE, 3)).toBe(8 * BASE);
    expect(pollDelay(BASE, 4)).toBe(POLL_BACKOFF_CAP_MS);
    expect(pollDelay(BASE, 40)).toBe(POLL_BACKOFF_CAP_MS);
    // A base longer than the cap is never shortened.
    expect(pollDelay(10 * 60_000, 0)).toBe(10 * 60_000);
    expect(pollDelay(10 * 60_000, 2)).toBe(10 * 60_000);
  });

  it('asks at the base pace while the tab is shown and the network is there', fakeAsync(() => {
    start();
    expect(task).not.toHaveBeenCalled();

    tick(BASE);
    expect(task).toHaveBeenCalledTimes(1);
    tick(BASE);
    expect(task).toHaveBeenCalledTimes(2);

    scope.destroy();
  }));

  it('asks nothing while the tab is hidden, and catches up when it is shown again', fakeAsync(() => {
    start();
    hidden = true;

    tick(3 * BASE);
    expect(task).not.toHaveBeenCalled();

    hidden = false;
    document.dispatchEvent(new Event('visibilitychange'));
    tick();
    expect(task).toHaveBeenCalledTimes(1);

    // The base pace starts again from that look.
    tick(BASE - 1);
    expect(task).toHaveBeenCalledTimes(1);
    tick(1);
    expect(task).toHaveBeenCalledTimes(2);

    scope.destroy();
  }));

  it('asks nothing while the browser has no network, and catches up when it is back', fakeAsync(() => {
    start();
    browserOffline.set(true);

    tick(2 * BASE);
    expect(task).not.toHaveBeenCalled();

    browserOffline.set(false);
    window.dispatchEvent(new Event('online'));
    tick();
    expect(task).toHaveBeenCalledTimes(1);

    scope.destroy();
  }));

  it('does not ask again on a tab shown again when no look was skipped', fakeAsync(() => {
    start();
    tick(BASE);
    expect(task).toHaveBeenCalledTimes(1);

    document.dispatchEvent(new Event('visibilitychange'));
    tick();
    expect(task).toHaveBeenCalledTimes(1);

    scope.destroy();
  }));

  it('slows down while the calls fail (a false or a rejection) and comes back to the base pace on a success', fakeAsync(() => {
    task.and.resolveTo(false);
    start();

    tick(BASE);
    expect(task).toHaveBeenCalledTimes(1);

    // One failure: the next look waits twice the base.
    tick(2 * BASE - 1);
    expect(task).toHaveBeenCalledTimes(1);
    task.and.rejectWith(new Error('down'));
    tick(1);
    expect(task).toHaveBeenCalledTimes(2);

    // Two failures: four times the base; then a success.
    task.and.resolveTo(true);
    tick(4 * BASE - 1);
    expect(task).toHaveBeenCalledTimes(2);
    tick(1);
    expect(task).toHaveBeenCalledTimes(3);

    tick(BASE);
    expect(task).toHaveBeenCalledTimes(4);

    scope.destroy();
  }));

  it('never waits longer than the cap, however long the server stays down', fakeAsync(() => {
    task.and.resolveTo(false);
    start();
    // 30 s, 1, 2, 4 min, then the cap.
    tick(BASE + 2 * BASE + 4 * BASE + 8 * BASE);
    expect(task).toHaveBeenCalledTimes(4);

    tick(POLL_BACKOFF_CAP_MS);
    expect(task).toHaveBeenCalledTimes(5);
    tick(POLL_BACKOFF_CAP_MS);
    expect(task).toHaveBeenCalledTimes(6);

    scope.destroy();
  }));

  it('stops with its owner: no timer and no listener is left', fakeAsync(() => {
    start();
    hidden = true;
    tick(BASE);
    scope.destroy();

    hidden = false;
    document.dispatchEvent(new Event('visibilitychange'));
    window.dispatchEvent(new Event('online'));
    tick(10 * BASE);
    expect(task).not.toHaveBeenCalled();
  }));
});
