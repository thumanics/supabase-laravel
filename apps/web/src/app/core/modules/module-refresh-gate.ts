/**
 * One reload for a burst of changes, and none while the person is typing: `request()` schedules `run` after a calm
 * of `delay` ms (each new request restarts the wait); while `hold()` is in force (a dialog with unsaved input is
 * open) nothing runs, and what was asked meanwhile runs once, at `release()`.
 */
export class RefreshGate {
  private timer: ReturnType<typeof setTimeout> | null = null;
  private holds = 0;
  private waiting = false;

  constructor(
    private readonly run: () => void,
    private readonly delay = 300
  ) {}

  request(): void {
    this.waiting = true;
    if (this.holds > 0) {
      return;
    }
    this.cancelTimer();
    this.timer = setTimeout(() => {
      this.timer = null;
      this.flush();
    }, this.delay);
  }

  hold(): void {
    this.holds++;
    this.cancelTimer();
  }

  release(): void {
    this.holds = Math.max(0, this.holds - 1);
    if (this.holds === 0 && this.waiting) {
      this.request();
    }
  }

  destroy(): void {
    this.cancelTimer();
    this.waiting = false;
  }

  private flush(): void {
    if (this.holds > 0 || !this.waiting) {
      return;
    }
    this.waiting = false;
    this.run();
  }

  private cancelTimer(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }
}
