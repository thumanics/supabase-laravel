import { DestroyRef, inject } from '@angular/core';
import { ConnectivityService } from '../offline/connectivity.service';

/** The longest wait between two tries of a poll whose calls keep failing. */
export const POLL_BACKOFF_CAP_MS = 5 * 60_000;

/**
 * The wait before the next try: the base pace, doubled for each failure in a
 * row, never above the cap (nor below the base when the base is the longer).
 */
export function pollDelay(baseMs: number, failures: number, capMs: number = POLL_BACKOFF_CAP_MS): number {
  return Math.min(baseMs * 2 ** Math.max(0, failures), Math.max(baseMs, capMs));
}

/**
 * Calls `task` every `baseMs` for as long as the caller lives, without
 * wasting requests:
 *  - nothing is asked while the tab is hidden or the browser has no network;
 *    the look that was skipped is done as soon as the tab is shown again or
 *    the network is back;
 *  - a failure (the task resolves to `false`, or rejects) doubles the wait,
 *    up to `POLL_BACKOFF_CAP_MS`; a success brings the base pace back.
 *
 * Only the browser's own "no network" pauses the poll: a server marked
 * unreachable is still asked (at the backed-off pace), since an answer is what
 * marks it reachable again.
 *
 * To be called in an injection context (a constructor): the timer and the
 * listeners go with the caller.
 */
export function quietPoll(task: () => Promise<boolean | void>, baseMs: number): void {
  const connectivity = inject(ConnectivityService);
  const destroyRef = inject(DestroyRef);

  let failures = 0;
  let timer: ReturnType<typeof setTimeout> | null = null;
  let skipped = false;
  let running = false;
  let stopped = false;

  const paused = (): boolean => document.hidden || connectivity.browserOffline();

  const schedule = (): void => {
    timer = setTimeout(() => {
      timer = null;
      if (paused()) {
        skipped = true;
        schedule();
        return;
      }
      void run();
    }, pollDelay(baseMs, failures));
  };

  const run = async (): Promise<void> => {
    running = true;
    skipped = false;
    let ok: boolean;
    try {
      ok = (await task()) !== false;
    } catch {
      ok = false;
    }
    running = false;
    if (stopped) {
      return;
    }
    failures = ok ? 0 : failures + 1;
    schedule();
  };

  /** The tab is shown again, or the network is back: do the look that was skipped. */
  const wake = (): void => {
    if (stopped || running || !skipped || paused()) {
      return;
    }
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
    void run();
  };

  document.addEventListener('visibilitychange', wake);
  window.addEventListener('online', wake);
  destroyRef.onDestroy(() => {
    stopped = true;
    if (timer !== null) {
      clearTimeout(timer);
    }
    document.removeEventListener('visibilitychange', wake);
    window.removeEventListener('online', wake);
  });

  schedule();
}
