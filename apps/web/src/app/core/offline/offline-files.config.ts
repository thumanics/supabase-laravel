import { InjectionToken } from '@angular/core';

/**
 * Limits of the files kept on the device (design, section 8.1). The front config: provide
 * another value of `OFFLINE_FILES_CONFIG` to change them.
 */
export interface OfflineFilesConfig {
  /** Largest file that may wait for the network (option B). A larger one is refused with a clear message. */
  maxFileBytes: number;
  /** Everything that waits for the network, per user. A file that would go beyond is refused. */
  maxQueueBytes: number;
  /** Files kept "available offline" (option C): beyond it the least recently used goes first. */
  cacheBytes: number;
  /** Room that must remain free in the browser's quota after a file is kept; below it the file is refused. */
  minFreeBytes: number;
}

export const OFFLINE_FILES_DEFAULTS: OfflineFilesConfig = {
  maxFileBytes: 10 * 1024 * 1024,
  maxQueueBytes: 50 * 1024 * 1024,
  cacheBytes: 200 * 1024 * 1024,
  minFreeBytes: 20 * 1024 * 1024
};

export const OFFLINE_FILES_CONFIG = new InjectionToken<OfflineFilesConfig>('OFFLINE_FILES_CONFIG', {
  providedIn: 'root',
  factory: () => OFFLINE_FILES_DEFAULTS
});
