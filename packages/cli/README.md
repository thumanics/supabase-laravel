# supabase-laravel CLI

Command line of a supabase-laravel installation: declarative schemas, database
branches, edge functions and TypeScript types, from a terminal or a CI job. Node.js 20 or
later, no runtime dependency.

## Installation

Not published on npm yet. From a checkout of the monorepo:

```bash
cd packages/cli
npm install        # TypeScript only; skipped when apps/web is installed
npm run build
npm link           # puts `supabase-laravel` on the PATH (or run node bin/supabase-laravel)
```

## Signing in

Create a personal access token as an administrator (Studio, Settings >
Security > Access tokens) with the scopes you need:

| Scope | Commands |
|---|---|
| `schema:read` | `db dump`, `gen types` |
| `schema:write` | `db diff` (the files run in a disposable database of the cluster; every call is audited) and `db push` (the server also needs `SCHEMA_PUSH=true`, and `DECLARATIVE_ALLOW_CODE_PUSH=true` / `DECLARATIVE_ALLOW_SECURITY_PUSH=true` for a diff flagged `code` / `security`) |
| `branches` | `branches list | create | diff | merge | delete` (`merge` also needs `BRANCHES_MERGE=true`) |
| `functions` | `functions list | deploy | delete` (`functions new` needs no token) |

```bash
supabase-laravel login --api-url https://api.example.com       # asks for the token, without echo
echo "$TOKEN" | supabase-laravel login --api-url https://api.example.com --token-stdin
supabase-laravel whoami
supabase-laravel logout
```

The token is checked, then saved with the API URL in `credentials.json` under
`~/.config/supabase-laravel` (`%APPDATA%\supabase-laravel` on Windows), mode
`0600`. It is never printed and never accepted as an argument. It is only ever
sent to the URL it was saved for; plain `http` is accepted for localhost only
(or with `--allow-http`). `login` takes the URL from `--api-url`, the environment
or the prompt, never from the config file of the folder.

In CI, skip `login` and set `SUPABASE_LARAVEL_API_URL` and
`SUPABASE_LARAVEL_TOKEN`. The saved token is never sent to another URL than
the one it was saved for: when `SUPABASE_LARAVEL_API_URL` names another API,
`SUPABASE_LARAVEL_TOKEN` is required.

## Projects

```bash
supabase-laravel link https://api.example.com   # or: link <project-ref>
supabase-laravel projects list
supabase-laravel projects show <ref>
```

`link` writes `.supabase-laravel/config.json` in the current folder (no secret:
commit it). Its API URL is held to the same rule as `--api-url`, and a folder
linked to another API than the one you are logged in to is refused: if you
trust that folder, log in to its API yourself. When a reference is linked, `db push` refuses to run against an API
that answers for another project. `projects` lists every project when you
signed in with a platform key (`sl_plk_...`, `/platform/v1`); with a personal
access token it shows the installation that answers.

## Declarative schemas

```bash
supabase-laravel db dump                 # writes database/schema/{tables/*.sql,functions.sql,policies.sql}
# edit the files, add tables/<name>.sql ...
supabase-laravel db diff                 # what the database lacks, with the SQL and its flags
supabase-laravel db push                 # applies it, after you type the project reference
supabase-laravel db push --yes --allow-code --allow-security   # CI
```

- The files are sent to the API, which loads them in a disposable database and
  compares. The main database receives the SQL the server rebuilds from the
  catalogs of that database, not the text of the files; but function bodies,
  policies and grants in it are the ones you wrote. A push is your SQL on the
  main database: the server refuses it unless `SCHEMA_PUSH=true`, and refuses
  a diff flagged `code` or `security` unless `DECLARATIVE_ALLOW_CODE_PUSH` /
  `DECLARATIVE_ALLOW_SECURITY_PUSH` are on, whatever flags you pass.
- A statement that fails in the disposable database is reported by file,
  position and SQLSTATE; the text of the error stays in the log of the server.
- Only definitions are accepted: `create` / `alter` / `drop` of a table, index,
  function, procedure, policy, type, sequence or view, `grant` / `revoke` on an
  object, `comment`. Anything else is refused before it runs.
- A table or a function no file declares is left alone. `--prune` asks to drop
  them.
- Changes flagged `destructive`, `code` or `security` need
  `--allow-destructive`, `--allow-code`, `--allow-security`.
- Views, triggers and custom types are not compared.
- `--path <dir>` changes the folder (default `database/schema`).
- `db dump` keeps a file of `tables/` that matches no table of the database
  (one you wrote and did not push yet) and lists it; `--clean` removes it. It
  writes nothing through a symbolic link (the folder, `tables` or a file).
- Control characters in what the server sends (names, SQL, error messages) are
  printed as `\x1b`, never sent to the terminal.

On a production server, prefer `php artisan schema:diff --write`, which writes
a Laravel migration to review and run with `migrate`.

## Branches

```bash
supabase-laravel branches list
supabase-laravel branches create feature-a [--with-data]
supabase-laravel branches diff feature-a
supabase-laravel branches merge feature-a [--allow-code] [--allow-security] [--allow-destructive] [--accept-source-changes]
supabase-laravel branches delete feature-a
```

`merge` and `delete` ask you to type the name of the branch again. Without a
terminal they need `--yes`.

## Edge functions

The layout of the Supabase CLI: one folder per function under
`supabase/functions` (`--path <dir>` for another one), its entry point
`index.ts`.

```bash
supabase-laravel functions new hello                 # writes supabase/functions/hello/index.ts
supabase-laravel functions deploy hello              # sends the files of the folder (next version)
supabase-laravel functions deploy hello --no-verify-jwt   # callable without a user or a project key
supabase-laravel functions deploy                    # every folder that is a function (not _shared)
supabase-laravel functions list
supabase-laravel functions delete hello              # asks for the name again (--yes without a terminal)
```

A deployment sends the text files of the folder (`.ts`, `.js`, `.json`...;
hidden files, `node_modules` and symbolic links are left out) to
`POST /api/cli/v1/functions`; the API writes them where the edge runtime reads
them, and the function answers at `/functions/v1/<name>` on the next call.
Each function is deployed on its own: code shared between functions must be
copied into each folder (or imported by URL), a `../_shared` import does not
resolve on the server. `verify_jwt` stays what it was unless
`--no-verify-jwt` is given (it can be switched back in Studio > Edge Functions).

## TypeScript types

```bash
supabase-laravel gen types --output src/database.types.ts
```

The same types as `php artisan rest:openapi --types`, for the tables the Data
API exposes.

## Output and exit codes

`--json` prints the data alone on standard output, and errors as
`{"error":{"code":"...","message":"..."}}` on standard error. Exit codes: `0`
done, `1` failed (refused by the API, not confirmed, network), `2` misuse
(unknown command or option).

## Not available

`deploy`: application deployment is out of the scope of this platform (edge
functions: `functions deploy`).

## Development

```bash
npm test    # builds, then runs node --test with a simulated fetch
```
