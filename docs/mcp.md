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

## OAuth 2.1 (no personal token to copy)

MCP clients that implement the MCP authorization flow need no `sl_pat_` token:
an unauthenticated `POST /api/mcp` answers `401` with
`WWW-Authenticate: Bearer resource_metadata="<origin>/.well-known/oauth-protected-resource"`
(RFC 9728), which leads to `/.well-known/oauth-authorization-server` (RFC 8414).
The client registers itself (`POST /oauth/register`, RFC 7591, public clients only,
PKCE), sends the user to `GET /oauth/authorize` (the consent page of the web
application, `/oauth/consent`) and exchanges the code at `POST /oauth/token`
(`authorization_code` with a mandatory S256 `code_verifier`, then rotating
`refresh_token`). `POST /oauth/revoke` is RFC 7009.

- The access token (`sl_oat_`, 1 hour by default) is a row of `access_tokens`
  with `kind = oauth`: the scopes, the deny by default rule, `neverWithToken` and
  every revocation (password change, block...) apply as for a personal token.
  Refresh tokens (`sl_ort_`, 30 days, rotated at each use) are revoked with them;
  presenting a replaced refresh token revokes the whole authorization.
- Granted scopes = requested ∩ the client's allowed scopes ∩ what the user may
  hold (`studio:*` only for an administrator). Without `scope`, `oauth.default_scopes`.
- A user lists and revokes the applications in Settings > Security > Authorised
  applications; an administrator manages the clients in Studio > OAuth
  applications (a confidential client's secret is shown once).
- Configuration: `config/oauth.php` (`OAUTH_ENABLED`, `OAUTH_DYNAMIC_REGISTRATION`,
  token lifetimes, registrable scopes, registration rate limit and cap).
