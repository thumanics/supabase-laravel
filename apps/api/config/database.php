<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],
        'mysql-job-status' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // Read replica (production/postgres-ha), as a connection of its own:
        // only code that asks for it reads there (the SQL editor of the
        // studio in read mode). The default connection never reads from a
        // replica: a few milliseconds behind, it could still show a session
        // just revoked, an account just blocked or a code just spent.
        // Without DB_READ_HOST it is the primary under another name.
        'pgsql_read' => [
            'driver' => 'pgsql',
            'host' => env('DB_READ_HOST') ?: env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_READ_PORT') ?: env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_READ_SSLMODE') ?: env('DB_SSLMODE', 'prefer'),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
        ],

        // Studio > Log drains: the buffer of the log handler is written on its
        // own session (studio.log_drains.connection). It is never inside the
        // transaction of a request (a request that fails and rolls back still
        // leaves its log behind), never under the role of a row level security
        // request (SET LOCAL ROLE has no privilege on the buffer), and a failure
        // of the handler cannot abort the transaction of the caller.
        'pgsql_log' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
            // pdo_pgsql turns PDO::ATTR_TIMEOUT into the libpq connect_timeout (the
            // Laravel connector has no connect_timeout key): a dead server must not
            // hold a request that only wanted to log.
            'options' => extension_loaded('pdo_pgsql') ? [PDO::ATTR_TIMEOUT => 2] : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            // require in production: the database refuses plain connections
            // (production/postgres-ha, POSTGRES_SSL=require); prefer accepts both.
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // Names the sessions of the API (requests, queue workers, scheduler,
            // realtime:listen) in pg_stat_activity: Studio > Connections refuses
            // to cancel or terminate them (studio.connections.protected_applications).
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
            // spatie/laravel-backup (backup:run) and backup:restore: directory
            // of pg_dump / psql when they are not in PATH (same major version
            // as the server: pg_dump 17 refuses a server 18), trailing slash
            // optional.
            'dump' => [
                'dump_binary_path' => env('DB_DUMP_BINARY_PATH', ''),
                'timeout' => (int) env('DB_DUMP_TIMEOUT', 3600),
            ],
        ],

        // Registry of the projects hosted by this installation (docs/conception-multi-projets.md).
        // Only opened in PROJECTS_MODE=registry and by `platform:install`. Without PLATFORM_DB_*
        // it is the application database under another name.
        'platform' => [
            'driver' => 'pgsql',
            'host' => env('PLATFORM_DB_HOST') ?: env('DB_HOST', '127.0.0.1'),
            'port' => env('PLATFORM_DB_PORT') ?: env('DB_PORT', '5432'),
            'database' => env('PLATFORM_DB_DATABASE') ?: env('DB_DATABASE', 'laravel'),
            'username' => env('PLATFORM_DB_USERNAME') ?: env('DB_USERNAME', 'root'),
            'password' => env('PLATFORM_DB_PASSWORD') ?: env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('PLATFORM_DB_SCHEMA', 'public'),
            'sslmode' => env('PLATFORM_DB_SSLMODE') ?: env('DB_SSLMODE', 'prefer'),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
        ],

        // Administration of the cluster for the provisioning of the projects (projects:create,
        // projects:purge): CREATE / DROP DATABASE and ROLE. A role with CREATEDB and CREATEROLE;
        // without PLATFORM_ADMIN_DB_* it is the role of PLATFORM_DB_*, never the role of the
        // installation (DB_USERNAME): provisioning refuses to run with that one.
        'platform_admin' => [
            'driver' => 'pgsql',
            'host' => env('PLATFORM_ADMIN_DB_HOST') ?: (env('PLATFORM_DB_HOST') ?: env('DB_HOST', '127.0.0.1')),
            'port' => env('PLATFORM_ADMIN_DB_PORT') ?: (env('PLATFORM_DB_PORT') ?: env('DB_PORT', '5432')),
            'database' => env('PLATFORM_ADMIN_DB_DATABASE') ?: (env('PLATFORM_DB_DATABASE') ?: env('DB_DATABASE', 'laravel')),
            'username' => env('PLATFORM_ADMIN_DB_USERNAME') ?: (env('PLATFORM_DB_USERNAME') ?: null),
            'password' => env('PLATFORM_ADMIN_DB_PASSWORD') ?: (env('PLATFORM_DB_PASSWORD') ?: ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('PLATFORM_ADMIN_DB_SSLMODE') ?: (env('PLATFORM_DB_SSLMODE') ?: env('DB_SSLMODE', 'prefer')),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'predis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
