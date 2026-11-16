import { DestroyRef, Signal, signal } from '@angular/core';

/**
 * Countdown before a new code may be asked: `seconds()` goes down to 0 once
 * a second. Stops with the component that owns it.
 */
export class ResendTimer {
  private readonly remaining = signal(0);
  private handle: ReturnType<typeof setInterval> | null = null;

  /** Seconds left; 0 when a new code may be asked. */
  readonly seconds: Signal<number> = this.remaining.asReadonly();

  constructor(destroyRef: DestroyRef) {
    destroyRef.onDestroy(() => this.stop());
  }

  start(seconds: number): void {
    this.stop();
    this.remaining.set(Math.max(0, Math.floor(seconds)));
    if (this.remaining() === 0) {
      return;
    }
    this.handle = setInterval(() => {
      this.remaining.update((left) => Math.max(0, left - 1));
      if (this.remaining() === 0) {
        this.stop();
      }
    }, 1000);
  }

  stop(): void {
    if (this.handle !== null) {
      clearInterval(this.handle);
      this.handle = null;
    }
  }
}
