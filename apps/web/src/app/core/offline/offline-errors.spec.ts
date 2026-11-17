import { HttpErrorResponse } from '@angular/common/http';
import { isOfflineFailure } from './offline-errors';

describe('isOfflineFailure', () => {
  it('is true for a network failure and for the offline layer errors', () => {
    expect(isOfflineFailure(new HttpErrorResponse({ status: 0 }))).toBeTrue();
    expect(isOfflineFailure(new HttpErrorResponse({ status: 503 }))).toBeTrue();
    expect(isOfflineFailure(new HttpErrorResponse({ status: 0, error: { code: 'OFFLINE_UNAVAILABLE' } }))).toBeTrue();
    expect(isOfflineFailure({ status: 200, error: { code: 'OFFLINE_WRITE' } })).toBeTrue();
  });

  it('is false for the verdicts of the server and for anything else', () => {
    expect(isOfflineFailure(new HttpErrorResponse({ status: 401 }))).toBeFalse();
    expect(isOfflineFailure(new HttpErrorResponse({ status: 500 }))).toBeFalse();
    expect(isOfflineFailure(new HttpErrorResponse({ status: 422, error: { code: 'x' } }))).toBeFalse();
    expect(isOfflineFailure(null)).toBeFalse();
    expect(isOfflineFailure('boom')).toBeFalse();
  });
});
