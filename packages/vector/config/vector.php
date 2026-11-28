<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the package
    |--------------------------------------------------------------------------
    |
    | When false no embedding is computed (the listener, the job and the
    | command do nothing); the migration and the schema helpers keep working.
    |
    */
    'enabled' => env('VECTOR_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Extension
    |--------------------------------------------------------------------------
    |
    | The package migration runs `create extension if not exists vector` when
    | pgvector is available on the server (pg_available_extensions) and skips
    | it, with a warning, otherwise: the application still migrates, only the
    | vector columns and the semantic search are missing.
    | https://supabase.com/docs/guides/ai/vector-columns
    |
    */
    'extension' => [
        'create' => env('VECTOR_CREATE_EXTENSION', true),
        // Schema the extension is created in (created when missing), e.g.
        // `extensions` as on Supabase: it must then be on the search_path of
        // the connection. null: the first schema of the search_path.
        'schema' => env('VECTOR_EXTENSION_SCHEMA'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Embedding providers
    |--------------------------------------------------------------------------
    |
    | `default` names the driver used when a table does not pick one. Every
    | driver implements SupabaseLaravel\Vector\Contracts\EmbeddingProvider
    | (embed(array $texts): array<list<float>>).
    |
    |   fake    deterministic hashed bag-of-words, normalised; for tests and
    |           local development, needs no network.
    |   ollama  POST {url}/api/embed {model, input}
    |           https://github.com/ollama/ollama/blob/main/docs/api.md#generate-embeddings
    |   openai  POST {url}/embeddings {model, input[, dimensions]}, Bearer key;
    |           any OpenAI-compatible server.
    |           https://platform.openai.com/docs/api-reference/embeddings
    |
    */
    'default' => env('VECTOR_DRIVER', 'fake'),

    'drivers' => [
        'fake' => [
            'driver' => 'fake',
            'dimensions' => (int) env('VECTOR_FAKE_DIMENSIONS', 64),
        ],
        'ollama' => [
            'driver' => 'ollama',
            'url' => env('OLLAMA_URL', 'http://127.0.0.1:11434'),
            'model' => env('OLLAMA_EMBEDDING_MODEL', 'nomic-embed-text'),
            'timeout' => (int) env('OLLAMA_TIMEOUT', 60),
        ],
        'openai' => [
            'driver' => 'openai',
            'url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'key' => env('OPENAI_API_KEY'),
            'model' => env('OPENAI_EMBEDDING_MODEL', 'text-embedding-3-small'),
            // Sent as the `dimensions` request parameter when set (text-embedding-3-*).
            'dimensions' => env('OPENAI_EMBEDDING_DIMENSIONS'),
            'timeout' => (int) env('OPENAI_TIMEOUT', 60),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue of the embedding jobs
    |--------------------------------------------------------------------------
    |
    | Embeddings are computed by SupabaseLaravel\Vector\Jobs\RefreshEmbedding
    | on a dedicated queue; a worker must listen to it:
    | `php artisan queue:work --queue=embeddings`.
    |
    */
    'queue' => [
        'connection' => env('VECTOR_QUEUE_CONNECTION'),
        'queue' => env('VECTOR_QUEUE', 'embeddings'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Embedded tables
    |--------------------------------------------------------------------------
    |
    | Which columns feed which embedding. When an Eloquent model of one of
    | these tables is saved (through /rest/v1 or any Eloquent write) and one
    | of its `sources` changed, a job recomputes the embedding of that row
    | under the service role, after the commit. Rows written with plain SQL
    | are caught up by `php artisan vector:sync`.
    |
    |   'documents' => [
    |       'sources' => ['title', 'content'],   // text columns, joined by `separator`
    |       'column' => 'embedding',             // vector(dimensions) column
    |       'hash_column' => 'embedding_hash',   // sha256 of the source text: nothing is recomputed when it did not change
    |       'dimensions' => 1536,                // must match the column and the provider
    |       'provider' => null,                  // driver name, null = `default`
    |       'key' => 'id',                       // primary key column
    |   ],
    |
    */
    'tables' => [],

    'separator' => "\n\n",

    /*
    |--------------------------------------------------------------------------
    | Administration (the Studio "Vectors" screen)
    |--------------------------------------------------------------------------
    |
    | GET {prefix}/admin/status (extension, provider, tables and how many
    | rows have an embedding) and POST {prefix}/admin/tables/{table}/reindex
    | (queues the RefreshEmbedding job for every row), for the users holding
    | one of `admin_roles` (spatie/laravel-permission), never a blocked
    | account. No role: nobody. Everything above stays read-only.
    |
    */
    'routes' => [
        'enabled' => true,
        'prefix' => 'vector/v1',
        'middleware' => ['api', 'auth:sanctum'],
    ],

    'admin_roles' => ['admin'],

];
