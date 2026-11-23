<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MCP server (POST /api/mcp)
    |--------------------------------------------------------------------------
    | Model Context Protocol over Streamable HTTP, personal access tokens only
    | (scope `mcp`, plus the scopes of each tool).
    */

    'protocol_version' => '2025-06-18',

    'server' => ['name' => 'supabase-laravel', 'version' => '1.0.0'],

    /** Largest request body, in bytes. */
    'max_request_bytes' => (int) env('MCP_MAX_REQUEST_BYTES', 256 * 1024),

    /** Largest tool result, in bytes of JSON: longer lists are cut and flagged `truncated`. */
    'max_result_bytes' => (int) env('MCP_MAX_RESULT_BYTES', 100 * 1024),

    /** Rows of one select_rows call (never above rest.max_rows). */
    'max_rows' => 1000,

    /** Rows of one insert_rows call. */
    'max_insert_rows' => 100,

    /** Entries of one get_logs call. */
    'max_logs' => 200,
];
