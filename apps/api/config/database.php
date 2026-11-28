<?php

use Illuminate\Support\Str;

// Connection pooler (PgBouncer in transaction mode, compose profile `pooler`):
// DB_HOST / DB_PORT then name the pooler, and DB_POOLER=true switches the
// PDO prepared statements off the server (they do not survive a transaction
// pool). What needs a session of its own (LISTEN, session advisory locks,
// migrations) uses `pgsql_direct`: DB_DIRECT_HOST / DB_DIRECT_PORT name the
// database itself. Both empty: nothing changes, `pgsql_direct` is the default
// connection under another name (docs/deploiement.md, Pooler de connexions).
$directHost = env('DB_DIRECT_HOST') ?: env('DB_HOST', '127.0.0.1');
$directPort = env('DB_DIRECT_PORT') ?: (env('DB_DIRECT_HOST') ? '5432' : env('DB_PORT', '5432'));
$pooler = filter_var(env('DB_POOLER', false), FILTER_VALIDATE_BOOL);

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
            'search_path' => env('DB_SEARCH_PATH', 'public,extensions'),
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
            'search_path' => env('DB_SEARCH_PATH', 'public,extensions'),
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
            // pdo_pgsql turns PDO::ATTR_TIMEOUT into the libpq connect_timeout (the
            // Laravel connector has no connect_timeout key): a dead server must not
            // hold a request that only wanted to log.
            'options' => extension_loaded('pdo_pgsql') ? [PDO::ATTR_TIMEOUT => 2] : [],
        ],

        // The database without the pooler, for what needs one session from end
        // to end: the LISTEN of realtime:listen, the session advisory locks, the
        // migrations. The role, the database and the TLS mode are those of
        // `pgsql`.
        'pgsql_direct' => [
            'driver' => 'pgsql',
            'host' => $directHost,
            'port' => $directPort,
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_SEARCH_PATH', 'public,extensions'),
            'sslmode' => env('DB_DIRECT_SSLMODE') ?: env('DB_SSLMODE', 'prefer'),
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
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
            // Supabase keeps the extensions (pgvector, pgcrypto) in the schema
            // `extensions`: on the path, `vector`, `<=>` or `digest()` resolve
            // without a schema in the code and the migrations. A list, in order.
            'search_path' => env('DB_SEARCH_PATH', 'public,extensions'),
            // require in production: the database refuses plain connections
            // (production/postgres-ha, POSTGRES_SSL=require); prefer accepts both.
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // Names the sessions of the API (requests, queue workers, scheduler,
            // realtime:listen) in pg_stat_activity: Studio > Connections refuses
            // to cancel or terminate them (studio.connections.protected_applications).
            'application_name' => env('DB_APPLICATION_NAME', 'laravel-api'),
            // Behind a transaction pooler: no server side prepared statements.
            'options' => $pooler ? [PDO::ATTR_EMULATE_PREPARES => true] : [],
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
        // It holds session advisory locks (provisioning, branches): without
        // PLATFORM_DB_HOST it follows the direct connection, never the pooler.
        'platform' => [
            'driver' => 'pgsql',
            'host' => env('PLATFORM_DB_HOST') ?: $directHost,
            'port' => env('PLATFORM_DB_PORT') ?: $directPort,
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
            'host' => env('PLATFORM_ADMIN_DB_HOST') ?: (env('PLATFORM_DB_HOST') ?: $directHost),
            'port' => env('PLATFORM_ADMIN_DB_PORT') ?: (env('PLATFORM_DB_PORT') ?: $directPort),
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
