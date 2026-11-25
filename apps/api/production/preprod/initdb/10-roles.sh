#!/bin/sh
# Run once by the PostgreSQL image, as the superuser, when the data directory
# is created: what a database administrator prepares for an installation whose
# roles are not superusers. The passwords come from the environment file of
# the stack; the rest is ../registry-check/dba.sql.
set -eu

psql -v ON_ERROR_STOP=1 -q -U postgres <<SQL
create role sl_install login password '${INSTALL_DB_PASSWORD}';
create role sl_registry login password '${REGISTRY_DB_PASSWORD}';
create role sl_admin login createdb createrole password '${ADMIN_DB_PASSWORD}';
create database sl_install owner sl_install;
create database sl_registry owner sl_registry;
SQL

psql -v ON_ERROR_STOP=1 -q -U postgres -f /dba/dba.sql
