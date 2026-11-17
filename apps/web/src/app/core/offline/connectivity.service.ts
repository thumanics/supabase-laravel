import { DestroyRef, Injectable, computed, inject, signal } from '@angular/core';

/**
 * A status that says "the server was not reached" rather than "the server
 * refused": 0 is the browser's answer to a request that never completed, the
 * 502/503/504 are those of a gateway whose API is down. A 4xx or any other 5xx
 * is an answer of the server, and the server stays the judge of those.
 */
export function isNetworkFailure(status: number): boolean {
  return status === 0 || status === 502 || status === 503 || status === 504;
}

/**
 * Is the server reachable? `navigator.onLine` only says whether the machine
 * has a network interface (it is true behind a dead Wi-Fi), so it is combined
 * with what real requests report: a network failure marks the server
 * unreachable, any answer of the server marks it reachable again. The
 * interceptor `connectivityInterceptor` feeds `reportFailure` / `reportSuccess`
 * for every call to the API.
 */
@Injectable({ providedIn: 'root' })
export class ConnectivityService {
  private readonly navigatorOnline = signal(readNavigatorOnline());
  private readonly reachable = signal(true);
  private readonly since = signal<number | null>(null);

  /** The browser itself says it has no network: nothing is worth trying. */
  readonly browserOffline = computed(() => !this.navigatorOnline());
  /** True when the server can be reached as far as we know. */
  readonly online = computed(() => this.navigatorOnline() && this.reachable());
  readonly offline = computed(() => !this.online());
  /** Epoch ms of the moment the app went offline; null while online. */
  readonly offlineSince = this.since.asReadonly();

  constructor() {
    const onOnline = () => {
      this.navigatorOnline.set(true);
      // Optimistic: the next request tells (and reports a failure if wrong).
      this.reachable.set(true);
      this.sync();
    };
    const onOffline = () => {
      this.navigatorOnline.set(false);
      this.sync();
    };
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    inject(DestroyRef).onDestroy(() => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
    });
    this.sync();
  }

  /** A request failed on the network (see `isNetworkFailure`). */
  reportFailure(): void {
    this.reachable.set(false);
    this.sync();
  }

  /** The server answered, whatever the answer. */
  reportSuccess(): void {
    if (!this.reachable()) {
      this.reachable.set(true);
      this.sync();
    }
  }

  private sync(): void {
    if (this.offline()) {
      this.since.update((value) => value ?? Date.now());
    } else {
      this.since.set(null);
    }
  }
}

function readNavigatorOnline(): boolean {
  return typeof navigator === 'undefined' || navigator.onLine !== false;
}
