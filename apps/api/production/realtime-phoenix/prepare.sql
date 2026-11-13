-- Supabase Realtime (Phoenix): one-time preparation of the application
-- database. Run as a superuser, with the password of the new role:
--
--   psql -v realtime_password="'<the password>'" -d supabaselaravel -f prepare.sql
--
-- Safe to run again. It does not touch the application tables.

-- Where the server keeps its tenants and its own migrations.
create schema if not exists _realtime;
-- Where it installs its functions (realtime.apply_rls, subscriptions...).
create schema if not exists realtime;

-- The role the server connects with. Supabase runs it as a superuser
-- (supabase_admin): it creates replication slots and takes the role of each
-- subscriber. Keep its password in Dokploy only.
do $$
begin
    if not exists (select from pg_roles where rolname = 'supabase_admin') then
        create role supabase_admin login superuser createrole createdb replication bypassrls;
    end if;

    -- Roles the migrations of the server grant to. anon / authenticated /
    -- service_role already exist here (packages/rls); they are created only
    -- on a database that does not have them.
    if not exists (select from pg_roles where rolname = 'supabase_realtime_admin') then
        create role supabase_realtime_admin noinherit nologin;
    end if;
    if not exists (select from pg_roles where rolname = 'anon') then
        create role anon nologin noinherit;
    end if;
    if not exists (select from pg_roles where rolname = 'authenticated') then
        create role authenticated nologin noinherit;
    end if;
    if not exists (select from pg_roles where rolname = 'service_role') then
        create role service_role nologin noinherit bypassrls;
    end if;
end
$$;

alter role supabase_admin with password :realtime_password;

grant all on schema _realtime to supabase_admin;
grant all on schema realtime to supabase_admin, supabase_realtime_admin;

-- Postgres Changes only (needs wal_level=logical): the tables to stream are
-- added to this publication, for example
--   alter publication supabase_realtime add table public.chat_messages;
do $$
begin
    if not exists (select from pg_publication where pubname = 'supabase_realtime') then
        create publication supabase_realtime;
    end if;
end
$$;

-- Tokens: the server verifies HS256 tokens signed with REALTIME_JWT_SECRET
-- and reads the claims `role` (anon / authenticated / service_role), `sub`
-- and `exp`. The API of this project signs its access tokens with its own
-- keys (JWKS at /auth/v1/.well-known/jwks.json): either it issues a
-- dedicated realtime token with the shared secret, or the tenant is given
-- the JWKS (field jwt_jwks of the tenant, PUT /api/tenants/realtime-dev).
