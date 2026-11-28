<?php

/*
|--------------------------------------------------------------------------
| Vectors and embeddings (packages/vector)
|--------------------------------------------------------------------------
|
| pgvector extension, embedding providers and the tables whose embedding
| is recomputed by a job when a row changes. Defaults and every option:
| packages/vector/config/vector.php.
|
*/

return [

    'enabled' => env('VECTOR_ENABLED', true),

    'extension' => [
        'create' => env('VECTOR_CREATE_EXTENSION', true),
        // Supabase keeps it in `extensions` (on the search_path, config/database.php).
        'schema' => env('VECTOR_EXTENSION_SCHEMA', 'extensions'),
    ],

    // fake (deterministic, no network), ollama, openai.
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
            'dimensions' => env('OPENAI_EMBEDDING_DIMENSIONS'),
            'timeout' => (int) env('OPENAI_TIMEOUT', 60),
        ],
    ],

    // Dedicated queue: php artisan queue:work --queue=embeddings
    'queue' => [
        'connection' => env('VECTOR_QUEUE_CONNECTION'),
        'queue' => env('VECTOR_QUEUE', 'embeddings'),
    ],

    // Tables whose rows are embedded, e.g.
    // 'documents' => ['sources' => ['name', 'description'], 'column' => 'embedding', 'hash_column' => 'embedding_hash', 'dimensions' => 64],
    'tables' => [],

    'separator' => "\n\n",

    // Studio > Vectors (/vector/v1/admin): same gates as the other admin APIs.
    'routes' => [
        'enabled' => true,
        'prefix' => 'vector/v1',
        'middleware' => ['api', 'feature:vector', 'auth:sanctum', 'user.is.blocked', 'otp.verified'],
    ],

    'admin_roles' => ['admin'],

];
