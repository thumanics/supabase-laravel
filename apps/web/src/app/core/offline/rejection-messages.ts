import { OutboxEntry } from './outbox-model';

/**
 * The codes the server gives a refused change (`SYNC0xx` of the synchronisation
 * API, the Data API's own) and the translation key of the sentence that says
 * it in plain language. A code not listed has no sentence: the screen shows
 * the server's message instead.
 */
const REASONS: Readonly<Record<string, string>> = {
  SYNC004: 'hook',
  SYNC010: 'id_reused',
  SYNC020: 'read_only_table',
  SYNC021: 'operation_not_allowed',
  SYNC022: 'base_missing',
  SYNC040: 'other_account',
  SYNC041: 'ledger_full',
  SYNC050: 'id_not_reserved',
  SYNC051: 'bad_key',
  SYNC053: 'key_mismatch',
  SYNC070: 'dependency',
  SYNC080: 'module_unavailable',
  SYNC081: 'field_removed',
  SYNC082: 'scope_missing',
  module_unavailable: 'module_unavailable',
  SYNC090: 'try_later',
  '42501': 'forbidden',
  PT422: 'validation',
  '23505': 'duplicate',
  '23503': 'reference',
  '23502': 'missing_value',
  '40001': 'try_later',
  '40P01': 'try_later',
  '55P03': 'try_later',
  '57014': 'try_later',
  '53300': 'try_later',
  PGRST205: 'table_unknown',
  upload_failed: 'upload_failed',
  upload_cancelled: 'upload_cancelled',
  gone: 'gone',
  conflict: 'create_conflict',
  'HTTP 400': 'malformed',
  'HTTP 413': 'too_big',
  'HTTP 422': 'malformed'
};

/** Codes of a failure that may well not happen again: the entry can be tried once more. */
const TRANSIENT = new Set(['SYNC090', '40001', '40P01', '55P03', '57014', '53300']);

/** The translation key of the sentence for a code, or null. */
export function reasonKey(code: string | null | undefined): string | null {
  const name = code === null || code === undefined ? undefined : REASONS[code];
  return name === undefined ? null : `outbox.reason.${name}`;
}

/** Whether a refused update or deletion may be sent again (a lock, a timeout, a busy server). */
export function isTransientRejection(entry: OutboxEntry): boolean {
  return (
    entry.state === 'rejected' && (entry.kind ?? 'update') !== 'insert' && entry.lastError != null && TRANSIENT.has(entry.lastError.code)
  );
}
