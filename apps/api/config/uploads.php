<?php

/*
|--------------------------------------------------------------------------
| Temporary uploads (FileUploadController)
|--------------------------------------------------------------------------
|
| Hardening knobs for the chunked / direct temporary upload endpoints.
| Every size is expressed in bytes unless the key name says otherwise.
|
*/

return [

    /*
    | Private disk that receives chunks and assembled files. The default is
    | registered at runtime by AppServiceProvider::configureStorageDisks() as a
    | system disk (root storage/app/private/temporaryDirectory, visibility
    | private, no public URL). Never point this at a public disk.
    */
    'disk' => env('UPLOADS_TEMP_DISK', 'temporaryDirectory'),

    // Used only when the disk above is not registered (e.g. isolated tests).
    'fallback_disk' => 'local',

    // Upper bound of the `totalChunks` field of a chunked upload.
    'max_chunks' => (int) env('UPLOADS_MAX_CHUNKS', 2000),

    // Maximum size of a single chunk (also applied by the validation `max:` rule).
    'chunk_max_bytes' => (int) env('UPLOADS_CHUNK_MAX_BYTES', 5 * 1024 * 1024),

    // Maximum size of the whole file, enforced across chunks and on direct uploads.
    'max_total_bytes' => (int) env('UPLOADS_MAX_TOTAL_BYTES', 50 * 1024 * 1024),

    // Unfinished chunked uploads a single user may keep open at the same time.
    'max_pending_chunk_uploads' => (int) env('UPLOADS_MAX_PENDING_CHUNK_UPLOADS', 10),

    // Age (minutes) after which an unfinished chunk directory counts as abandoned
    // and may be purged to free a slot for the user.
    'chunk_ttl_minutes' => (int) env('UPLOADS_CHUNK_TTL_MINUTES', 120),

    // Unconfirmed assembled files (TemporyFile rows) a single user may hold.
    'max_pending_files' => (int) env('UPLOADS_MAX_PENDING_FILES', 50),

    /*
    | Client-supplied identifiers. `fileIdentifier` ends up in a storage path so
    | it must stay strictly alphanumeric. `originalName` is only stored in the
    | database (the file on disk is always renamed to a UUID) so this pattern
    | can safely be relaxed if end users need spaces or accented characters.
    */
    // No `.` or `..` segment: `chunks/{uid}/..` would resolve to the folder of
    // every user's uploads in progress.
    'identifier_pattern' => '/^(?!.*\.\.)[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/',
    'original_name_pattern' => '/^[A-Za-z0-9._-]{1,120}$/',
    'collection_pattern' => '/^(?!.*\.\.)[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/',

    // Extensions accepted by the chunked endpoint (lower-case, no dot).
    'allowed_extensions' => [
        'pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'txt', 'csv', 'zip',
    ],

    // Extensions accepted by the direct (non-chunked) endpoint. Business rule:
    // documents uploaded in one request are PDFs.
    'complete_extensions' => ['pdf'],

    /*
    | MIME family expected for each extension, checked with finfo on the real
    | file content after assembly. A trailing "*" acts as a wildcard on the
    | subtype. Lower-case comparison.
    */
    'extension_mimes' => [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'txt' => ['text/*'],
        'csv' => ['text/*', 'application/csv'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
    ],

    // Sniffed MIME types that are never accepted, whatever the extension says.
    'denied_mimes' => [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'text/x-php',
        'application/x-httpd-php',
        'application/x-php',
        'text/javascript',
        'application/javascript',
        'application/x-sh',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-msdownload',
    ],

];
