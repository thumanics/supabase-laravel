import { fakeAsync, tick } from '@angular/core/testing';
import { RefreshGate } from './module-refresh-gate';

describe('RefreshGate', () => {
  it('reloads once for a burst of requests, after a calm', fakeAsync(() => {
    const run = jasmine.createSpy('run');
    const gate = new RefreshGate(run, 300);

    gate.request();
    tick(200);
    gate.request();
    tick(200);
    gate.request();
    tick(299);
    expect(run).not.toHaveBeenCalled();

    tick(1);

    expect(run).toHaveBeenCalledTimes(1);
  }));

  it('does not reload while a dialog is open, and reloads once when it closes', fakeAsync(() => {
    const run = jasmine.createSpy('run');
    const gate = new RefreshGate(run, 300);

    gate.hold();
    gate.request();
    gate.request();
    tick(5000);
    expect(run).not.toHaveBeenCalled();

    gate.release();
    tick(300);

    expect(run).toHaveBeenCalledTimes(1);
  }));

  it('a dialog that closes with nothing to reload reloads nothing', fakeAsync(() => {
    const run = jasmine.createSpy('run');
    const gate = new RefreshGate(run, 300);

    gate.hold();
    gate.release();
    tick(1000);

    expect(run).not.toHaveBeenCalled();
  }));

  it('a request that was waiting is dropped with the gate', fakeAsync(() => {
    const run = jasmine.createSpy('run');
    const gate = new RefreshGate(run, 300);

    gate.request();
    gate.destroy();
    tick(1000);

    expect(run).not.toHaveBeenCalled();
  }));
});
