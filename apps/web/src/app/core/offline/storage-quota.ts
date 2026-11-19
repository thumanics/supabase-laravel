/**
 * Room left in the browser's quota for this site (`navigator.storage.estimate()`), in bytes; null when the
 * browser does not say. A file is refused when keeping it would leave less than the configured margin.
 */
export async function freeQuotaBytes(): Promise<number | null> {
  try {
    const estimate = await navigator.storage?.estimate?.();
    if (estimate && typeof estimate.usage === 'number' && typeof estimate.quota === 'number') {
      return Math.max(0, estimate.quota - estimate.usage);
    }
  } catch {
    // No estimate: the caps of the configuration are the only limit.
  }
  return null;
}

/** "12.3 MB" for a size in bytes (messages and the sync centre). */
export function formatBytes(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`;
  }
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}
