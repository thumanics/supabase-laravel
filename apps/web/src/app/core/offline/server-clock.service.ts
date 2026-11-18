import { Injectable, inject } from '@angular/core';
import { OfflineStore } from './offline-store';

/** How often the reading of the clock is written down (ms). */
export const CLOCK_SAVE_INTERVAL_MS = 30_000;

/** What is kept of the clock between two page loads (`meta` key `clock`). */
interface SavedClock {
  /** Trusted time (server scale, epoch ms) at the moment of the save. */
  trusted: number;
  /** The device clock at that moment. */
  device: number;
}

/**
 * The time every age window of the offline copy is measured with (7 days of the
 * copy and of the session snapshot, the life of a reserved id, the age of a
 * queued change). The device clock is NOT trusted: a person who sets it back
 * would extend all of them.
 *
 * - Whenever the server answers (a pull, a push, a reservation: they carry
 *   `server_time`) the service is re-anchored to it. From then on time moves with
 *   `performance.now()`, a monotonic clock that a change of the system date does
 *   not move.
 * - It is saved (trusted time + device time) every 30 s and when the page is
 *   hidden. A page that loads without having heard the server yet adds the device
 *   time elapsed since the last save; a device clock that is BEHIND the saved value
 *   adds nothing (never a negative delta), so a set-back cannot give time back.
 * - Before anything was ever saved, it is the device clock.
 *
 * Limits, said plainly: (1) a clock set FORWARD makes a cold start without
 * the server age faster (the safe direction: windows end early); (2) real time that
 * passes while the page is closed AND the device clock is wrong is not counted until
 * the server is reached again; (3) the very first window of a device that never
 * reached the server has only the device clock to go on. The server stays the judge
 * of every session and every id: this only decides what the screen shows and
 * what is sent.
 */
@Injectable({ providedIn: 'root' })
export class ServerClock {
  private readonly store = inject(OfflineStore);

  /** Trusted time at `anchorPerf`; null until a reading exists. */
  private anchor: number | null = null;
  private anchorPerf = 0;
  private lastSave = -Infinity;
  private loaded: Promise<void> | null = null;

  constructor() {
    if (typeof document !== 'undefined') {
      document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
          void this.save();
        }
      });
    }
  }

  /** Trusted now (epoch ms, server scale). Synchronous: falls back to the device clock until a reading exists. */
  now(): number {
    if (this.anchor === null) {
      return Date.now();
    }
    return this.anchor + (performance.now() - this.anchorPerf);
  }

  /** Reads the last saved reading (once). Call before relying on `now()` at start. */
  ready(): Promise<void> {
    this.loaded ??= this.restore();
    return this.loaded;
  }

  /** The server said what time it is (`server_time` of an answer). */
  observe(serverTime: string | null | undefined): void {
    const at = typeof serverTime === 'string' ? Date.parse(serverTime) : NaN;
    if (!Number.isFinite(at)) {
      return;
    }
    this.anchor = at;
    this.anchorPerf = performance.now();
    void this.save(true);
  }

  /** How far the device clock is from the server's (ms, positive: the device is ahead); null before a reading. */
  skew(): number | null {
    return this.anchor === null ? null : Date.now() - this.now();
  }

  /** Writes the reading down, at most every `CLOCK_SAVE_INTERVAL_MS` unless forced by a new observation or a hide. */
  async save(force = false): Promise<void> {
    if (this.anchor === null) {
      return;
    }
    const perf = performance.now();
    if (!force && perf - this.lastSave < CLOCK_SAVE_INTERVAL_MS && !document.hidden) {
      return;
    }
    this.lastSave = perf;
    try {
      await this.store.setMeta('clock', JSON.stringify({ trusted: this.now(), device: Date.now() } satisfies SavedClock));
    } catch {
      // No storage: the reading stays in memory.
    }
  }

  /** Periodic call (the sync interval): keeps the saved reading near the present. */
  tick(): void {
    void this.save();
  }

  private async restore(): Promise<void> {
    try {
      const raw = await this.store.getMeta('clock');
      if (raw === undefined || this.anchor !== null) {
        return;
      }
      const saved = JSON.parse(raw) as Partial<SavedClock>;
      if (typeof saved.trusted !== 'number' || typeof saved.device !== 'number' || !Number.isFinite(saved.trusted) || !Number.isFinite(saved.device)) {
        return;
      }
      // Never a negative elapsed time: a device clock set back gives nothing back.
      const elapsed = Math.max(0, Date.now() - saved.device);
      this.anchor = saved.trusted + elapsed;
      this.anchorPerf = performance.now();
    } catch {
      // Unreadable: the device clock stays the reference.
    }
  }
}
