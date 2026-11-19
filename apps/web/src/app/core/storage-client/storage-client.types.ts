/**
 * Types mirroring supabase-js `storage` (StorageClient / StorageFileApi).
 */

export interface StorageResult<T> {
  data: T | null;
  error: StorageError | null;
}

export class StorageError extends Error {
  constructor(
    message: string,
    public readonly statusCode: number,
    public readonly error: string
  ) {
    super(message);
    this.name = 'StorageError';
  }
}

export interface Bucket {
  id: string;
  name: string;
  owner: string | null;
  public: boolean;
  /** Bucket open to the members' own uploads (false: owner and admins only). */
  allow_member_uploads: boolean;
  file_size_limit: number | null;
  allowed_mime_types: string[] | null;
  created_at: string;
  updated_at: string;
}

export interface BucketOptions {
  public?: boolean;
  /** Open the bucket to the members' own uploads (false by default). */
  allowMemberUploads?: boolean;
  /** Bytes, or a size such as "5MB". */
  fileSizeLimit?: number | string | null;
  allowedMimeTypes?: string[] | null;
}

export interface FileObjectMetadata {
  eTag: string;
  size: number;
  mimetype: string;
  cacheControl: string;
  lastModified: string;
  contentLength: number;
  httpStatusCode: number;
}

/** Entry of `list()`: folders have `id === null` and no metadata. */
export interface FileObject {
  name: string;
  id: string | null;
  /** Owner id (not in the Supabase shape); null for folders. */
  owner?: string | null;
  updated_at: string | null;
  created_at: string | null;
  last_accessed_at: string | null;
  metadata: FileObjectMetadata | null;
}

export interface FileObjectInfo {
  id: string;
  name: string;
  bucket_id: string;
  owner: string | null;
  version: string;
  metadata: FileObjectMetadata | null;
  user_metadata: Record<string, unknown> | null;
  created_at: string;
  updated_at: string;
  last_accessed_at: string | null;
}

export interface FileOptions {
  /** Cache max-age in seconds (default "3600"). */
  cacheControl?: string;
  /** Used for raw bodies (string / ArrayBuffer); the server sniffs the real type. */
  contentType?: string;
  /** Overwrite an existing object you own (header x-upsert). */
  upsert?: boolean;
  metadata?: Record<string, unknown>;
  /**
   * Cancels the upload: the pending request is aborted and the call
   * resolves with a StorageError `aborted`. A resumable upload sends no
   * further chunk and is terminated on the server (TUS DELETE).
   */
  signal?: AbortSignal;
}

export interface TransformOptions {
  width?: number;
  height?: number;
  resize?: 'cover' | 'contain' | 'fill';
  quality?: number;
}

export interface SearchOptions {
  limit?: number;
  offset?: number;
  sortBy?: { column?: 'name' | 'created_at' | 'updated_at' | 'last_accessed_at'; order?: 'asc' | 'desc' };
  search?: string;
}

export interface DestinationOptions {
  destinationBucket?: string;
}

export interface UploadResult {
  id: string;
  path: string;
  fullPath: string;
}

export interface SignedUrl {
  error: string | null;
  path: string | null;
  signedUrl: string | null;
}

export interface ResumableUploadOptions extends FileOptions {
  /** Bytes per PATCH; must not exceed the server chunk limit (6 MB by default). */
  chunkSize?: number;
  onProgress?: (uploaded: number, total: number) => void;
  /** Resume a previous upload (its Location URL). When the server no longer knows it, a new one is started. */
  uploadUrl?: string;
  /** Called with the Location of an upload as soon as the server created it (keep it to resume after an interruption). */
  onUploadUrl?: (uploadUrl: string) => void;}

export type FileBody = Blob | File | ArrayBuffer | ArrayBufferView | string;

/** One RLS policy of a storage table (`GET /admin/policies`, admin only). */
export interface StoragePolicy {
  table: string;
  name: string;
  command: 'all' | 'select' | 'insert' | 'update' | 'delete' | string;
  permissive: boolean;
  roles: string[];
  using: string | null;
  with_check: string | null;
}

export interface StorageTableRlsState {
  name: string;
  rls_enabled: boolean;
  rls_forced: boolean;
}

export interface StoragePolicyCatalog {
  tables: StorageTableRlsState[];
  policies: StoragePolicy[];
}
