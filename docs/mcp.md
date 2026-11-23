# MCP server

`POST /api/mcp` exposes the project to AI assistants through the Model Context
Protocol (Streamable HTTP transport, plain JSON responses, protocol version
`2025-06-18`). `GET` answers 405 (no SSE stream) and JSON-RPC batches are refused.

## Authentication

Personal access tokens only (`Authorization: Bearer sl_pat_...`); a session
cookie never works. Create one in Settings > Security > Access tokens and give it:

- the `mcp` scope (opens the endpoint), and
- the scopes of the tools you want: `rest:read` (list_tables, describe_table,
  select_rows), `rest:write` (insert_rows, update_rows, delete_rows),
  `storage:read` (list_buckets, list_objects), `studio:read` and an
  administrator owner (get_advisors, get_logs).

`tools/list` only shows the tools the token may use: without `rest:write` the
assistant is in read-only mode. Tables and buckets restrictions of the token are
enforced. Every tool acts as the token owner (row level security and policies
apply). `update_rows` and `delete_rows` require at least one filter; filters
support `eq`, `neq`, `lt`, `gt`, `like` (`*` wildcard) and `in`; `select_rows`
returns at most 1000 rows. Requests are limited to 256 KB and results to 100 KB
(longer lists are cut and flagged `truncated`), see `config/mcp.php`.

## Client configuration

Claude Code:

```
claude mcp add --transport http my-project https://api.example.com/api/mcp \
  --header "Authorization: Bearer sl_pat_xxx"
```

Generic JSON configuration:

```json
{
  "mcpServers": {
    "my-project": {
      "type": "http",
      "url": "https://api.example.com/api/mcp",
      "headers": { "Authorization": "Bearer sl_pat_xxx" }
    }
  }
}
```

Errors never carry stack traces: protocol errors use JSON-RPC codes (-32700,
-32600, -32601, -32602, -32603), tool failures return `isError: true` with a
short message and code.
