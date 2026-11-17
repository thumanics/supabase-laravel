import { TestBed } from '@angular/core/testing';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';

describe('ConnectivityService', () => {
  let service: ConnectivityService;

  beforeEach(() => {
    service = TestBed.inject(ConnectivityService);
  });

  afterEach(() => {
    window.dispatchEvent(new Event('online'));
    TestBed.resetTestingModule();
  });

  it('is online by default, with no offline-since date', () => {
    expect(service.online()).toBeTrue();
    expect(service.offline()).toBeFalse();
    expect(service.offlineSince()).toBeNull();
  });

  it('follows the browser online / offline events', () => {
    window.dispatchEvent(new Event('offline'));
    expect(service.offline()).toBeTrue();
    expect(service.browserOffline()).toBeTrue();
    expect(service.offlineSince()).not.toBeNull();

    window.dispatchEvent(new Event('online'));
    expect(service.online()).toBeTrue();
    expect(service.offlineSince()).toBeNull();
  });

  it('goes offline on a real request failure although the browser claims to be online', () => {
    service.reportFailure();
    expect(service.offline()).toBeTrue();
    expect(service.browserOffline()).toBeFalse();
    expect(service.offlineSince()).not.toBeNull();
  });

  it('comes back online when the server answers again', () => {
    service.reportFailure();
    service.reportSuccess();
    expect(service.online()).toBeTrue();
    expect(service.offlineSince()).toBeNull();
  });

  it('keeps the first offline date through repeated failures', () => {
    const t0 = 1_700_000_000_000;
    const now = spyOn(Date, 'now').and.returnValue(t0);
    service.reportFailure();
    now.and.returnValue(t0 + 60_000);
    service.reportFailure();
    expect(service.offlineSince()).toBe(t0);
  });

  it('tells network failures from answers of the server', () => {
    expect([0, 502, 503, 504].every(isNetworkFailure)).toBeTrue();
    expect([200, 401, 403, 404, 422, 500].some(isNetworkFailure)).toBeFalse();
  });
});
