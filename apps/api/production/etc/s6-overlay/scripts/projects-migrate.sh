#!/bin/sh

# Run by the db-migration one-shot after `migrate --force`. Does nothing in
# the single mode. In the registry mode: the migrations of the registry, then
# of every project. Only the migrations: `platform:install` is run once by
# hand (it also registers the installation and its origins, which an operator
# may have changed since).
#
# A failure never goes unseen: it is printed as an error, and the projects
# are not migrated on a registry that could not be. The container still
# starts (the installation keeps serving) unless PROJECTS_MIGRATE_STRICT=1,
# which makes the start fail instead.
cd /var/www/html

if [ "${PROJECTS_MODE:-single}" != "registry" ]; then
    exit 0
fi

fail() {
    echo "ERROR projects-migrate: $1" >&2

    if [ "${PROJECTS_MIGRATE_STRICT:-0}" = "1" ]; then
        exit 1
    fi

    exit 0
}

php artisan migrate --database=platform --path=database/migrations/platform --force     || fail "the registry was not migrated; the projects were left as they are"

php artisan projects:migrate --all     || fail "some projects were not migrated (php artisan projects:migrate <ref> to retry one)"

exit 0
