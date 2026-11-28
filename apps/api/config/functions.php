<?php

/*
|--------------------------------------------------------------------------
| Edge Functions (/functions/v1/{name}, Studio > Edge Functions, CLI)
|--------------------------------------------------------------------------
|
| The functions run in the official `supabase/edge-runtime` container
| (apps/api/production/edge-functions): its `main` router loads
| <path>/<name>/index.ts in a worker. The API relays /functions/v1/{name}
| to it after its own checks (the function exists and is active; with
| `verify_jwt`, a user or a key of the project), and writes the code the
| Studio or the CLI deploys into `path`, the directory the runtime mounts
| as /home/deno/functions.
|
| `upstream`: http(s)://host:port of the runtime, never exposed itself.
| Empty (the default): /functions/v1 answers 404 `functions_disabled`; the
| code can still be deployed.
| `relay_secret`: sent as `x-sl-relay` to the runtime, which then trusts the
| decisions of the API (verify_jwt, directory). Same value as
| FUNCTIONS_RELAY_SECRET of the runtime; empty: the runtime checks nothing
| unless its own VERIFY_JWT is on.
| `max_files` / `max_bytes`: one deployment (all the files together).
|
*/

return [

    'upstream' => rtrim((string) env('FUNCTIONS_UPSTREAM', ''), '/'),

    'path' => env('FUNCTIONS_PATH') ?: storage_path('app/edge-functions'),

    'relay_secret' => (string) env('FUNCTIONS_RELAY_SECRET', ''),

    'timeout' => (int) env('FUNCTIONS_TIMEOUT', 150),

    'connect_timeout' => (int) env('FUNCTIONS_CONNECT_TIMEOUT', 5),

    'max_files' => (int) env('FUNCTIONS_MAX_FILES', 50),

    'max_bytes' => (int) env('FUNCTIONS_MAX_BYTES', 2 * 1024 * 1024),

    /** Extensions a deployed file may have (text only). */
    'extensions' => ['ts', 'tsx', 'js', 'jsx', 'mjs', 'cjs', 'json', 'jsonc', 'md', 'txt', 'html', 'css', 'sql', 'toml', 'yaml', 'yml', 'csv', 'svg'],

    /** What the Studio test call shows of a response body, at most. */
    'invoke_preview_bytes' => (int) env('FUNCTIONS_INVOKE_PREVIEW_BYTES', 65536),
];
