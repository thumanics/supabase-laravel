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

-- PostgreSQL must run with `wal_level=logical` for the server to accept
-- websockets at all. For Postgres Changes, the tables to stream are added to
-- this publication, for example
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
-- keys (JWKS at /auth/v1/.well-known/jwks.json): either it issues a
-- dedicated realtime token with the shared secret, or the tenant is given
-- the JWKS (field jwt_jwks of the tenant, PUT /api/tenants/realtime-dev).
