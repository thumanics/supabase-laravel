-- Supabase Realtime (Phoenix): preparation of the application database.
--
-- The compose runs this file by itself before the server starts (service
-- `realtime-prepare`); it can also be run by hand as a superuser:
--
--   psql -v ON_ERROR_STOP=1 -d supabaselaravel -f prepare.sql
--
-- Additive and safe to run again: two schemas and the roles the migrations
-- of the server grant to. It does not touch the application tables and
-- creates no login role and no password. Without the `_realtime` schema the
-- server stops at boot with "Could not create schema migrations table".

-- Where the server keeps its tenants and its own migrations.
create schema if not exists _realtime;
-- Where it installs its functions (realtime.apply_rls, subscriptions...).
create schema if not exists realtime;

-- Roles its migrations grant to. anon / authenticated / service_role already
-- exist here (packages/rls); each one is created only where it is missing.
select format('create role %I %s', wanted.name, wanted.options)
from (values
    ('supabase_realtime_admin', 'noinherit nologin'),
    ('anon', 'nologin noinherit'),
    ('authenticated', 'nologin noinherit'),
    ('service_role', 'nologin noinherit bypassrls')
) as wanted(name, options)
where not exists (select from pg_roles where rolname = wanted.name)
\gexec

grant all on schema realtime to supabase_realtime_admin;

-- Postgres Changes needs PostgreSQL started with `wal_level=logical`; the
-- tables to stream are then added to this publication, for example
--   alter publication supabase_realtime add table public.chat_messages;
select 'create publication supabase_realtime'
where not exists (select from pg_publication where pubname = 'supabase_realtime')
\gexec

-- The server connects with REALTIME_DB_USER. It needs to own what it
-- creates in these two schemas, to create a replication slot and to take
-- the role of each subscriber: a superuser (what Supabase does with
-- `supabase_admin`), which the `postgres` role of this database already is.
--
-- Tokens: the server verifies HS256 tokens signed with REALTIME_JWT_SECRET
-- and reads the claims `role` (anon / authenticated / service_role), `sub`
-- and `exp`. The API of this project signs its access tokens with its own
-- ES256 keys (JWKS at /auth/v1/.well-known/jwks.json): the tenant is given
-- that key set (jwt_jwks, from REALTIME_JWT_JWKS at every start, or pushed by
-- `php artisan realtime:phoenix-tenant`), so it verifies both.
--
-- What the server creates itself on its first start, on this database:
-- realtime.messages (row level security on, select / insert / update granted
-- to anon, authenticated and service_role) and its functions. Nobody joins a
-- private channel until a policy on realtime.messages lets them: those of the
-- application come from its migrations (add_chat_rooms_policy,
-- add_realtime_topics_policy), which skip the table while it does not exist;
-- after that first start, run `php artisan realtime:phoenix-tenant --policies`
-- (`projects:realtime-tenant <ref> --policies` for a project).
--
-- Postgres Changes with row level security, per table to stream:
--   alter publication supabase_realtime add table public.<table>;
--   alter table public.<table> replica identity full;  -- old row on update / delete
--   grant select on public.<table> to authenticated;   -- the policies decide the rows
-- The server reads each change under the role and the claims of the
-- subscriber (auth.uid(), auth.jwt() read request.jwt.claims), so a row is
-- only sent to who may select it.
