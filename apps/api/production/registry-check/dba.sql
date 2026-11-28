-- Run once by a superuser when the cluster is prepared (up.sh). Kept apart so
-- that the list of what a non-superuser installation needs stays readable.
--
-- The three roles of the RLS layer are cluster-wide. BYPASSRLS can only be
-- given by a superuser, so they are created here, not by the migrations.
create role anon nologin noinherit;
create role authenticated nologin noinherit;
create role service_role nologin noinherit bypassrls;

-- The installation switches to them (SET LOCAL ROLE).
grant anon, authenticated, service_role to sl_install;

-- pgvector is not a trusted extension: only a superuser creates it. Once in
-- the database of the installation, and once in a template the projects are
-- copied from (PROJECTS_DB_TEMPLATE): the administration role of the
-- projects is not a superuser either. Supabase keeps extensions in the
-- schema `extensions` (on the search_path of the API, config/database.php),
-- not in `public` (advisor rule extension_in_public); every role may use it,
-- each database being closed to the roles of the others. Owned by
-- pg_database_owner: the role owning the database (the installation, or the
-- project whose database is copied from the template) may create in it,
-- which moving pgcrypto there needs.
\connect sl_install
create schema if not exists extensions authorization pg_database_owner;
grant usage on schema extensions to public;
create extension if not exists vector schema extensions;
\connect postgres
create database sl_template;
\connect sl_template
create schema if not exists extensions authorization pg_database_owner;
grant usage on schema extensions to public;
create extension if not exists vector schema extensions;
\connect postgres
alter database sl_template with is_template true allow_connections false;

-- A new database lets every role connect: closed, each one to its own role
-- (docs/deploiement.md § 5, point 3). `projects:create` refuses to run while
-- the registry or the installation is open.
grant connect on database sl_registry to sl_registry;
revoke connect on database sl_registry from public;
grant connect on database sl_install to sl_install;
revoke connect on database sl_install from public;

-- The administration role gives the three roles to the role of every new
-- project (PROJECTS_DB_MEMBER_OF): since PostgreSQL 16 that needs the ADMIN
-- option on them. It does not become a member itself.
grant anon, authenticated, service_role to sl_admin with admin option, inherit false, set false;
