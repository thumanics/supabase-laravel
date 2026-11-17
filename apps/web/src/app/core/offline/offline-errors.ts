import { isNetworkFailure } from './connectivity.service';
import { OFFLINE_ERROR_UNAVAILABLE, OFFLINE_ERROR_WRITE } from './offline-cache.service';

/**
 * The read failed because the server could not be reached (or the offline
 * layer refused it: nothing stored), not because the server said no. A list
 * whose read failed this way must say "not available offline", never show
 * its empty state: an empty list reads as "there is nothing".
 */
export function isOfflineFailure(error: unknown): boolean {
  if (typeof error !== 'object' || error === null) {
    return false;
  }
  const status = (error as { status?: unknown }).status;
  const code = (error as { error?: { code?: unknown } | null }).error?.code;
  return (
    code === OFFLINE_ERROR_UNAVAILABLE ||
    code === OFFLINE_ERROR_WRITE ||
    (typeof status === 'number' && isNetworkFailure(status))
  );
}
