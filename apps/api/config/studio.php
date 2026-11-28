<?php

use App\Services\Studio\Advisor\Rules\CacheHitRatioRule;
use App\Services\Studio\Advisor\Rules\DeadTuplesRule;
use App\Services\Studio\Advisor\Rules\DuplicateIndexRule;
use App\Services\Studio\Advisor\Rules\ExtensionInPublicRule;
use App\Services\Studio\Advisor\Rules\ForeignKeyWithoutIndexRule;
use App\Services\Studio\Advisor\Rules\LoginWithoutPasswordRule;
use App\Services\Studio\Advisor\Rules\OpenPolicyRule;
use App\Services\Studio\Advisor\Rules\RlsDisabledRule;
use App\Services\Studio\Advisor\Rules\RlsNoPolicyRule;
use App\Services\Studio\Advisor\Rules\SecretColumnsRule;
use App\Services\Studio\Advisor\Rules\SecurityDefinerRule;
use App\Services\Studio\Advisor\Rules\SeqScanRule;
use App\Services\Studio\Advisor\Rules\SlowStatementsRule;
use App\Services\Studio\Advisor\Rules\SslOffRule;
use App\Services\Studio\Advisor\Rules\SuperuserRolesRule;
use App\Services\Studio\Advisor\Rules\UnusedIndexRule;

return [

    /*
    |--------------------------------------------------------------------------
    | SQL editor (Studio > SQL, POST /api/studio/sql)
    |--------------------------------------------------------------------------
    |
    | Administrators only. A query runs alone (one statement), in a READ ONLY
    | transaction that is always rolled back, with a statement timeout and a
    | cap on the rows sent back; each run is written to the activity log.
    |
    | `allow_writes`: also accept `write: true` (INSERT / UPDATE / DELETE /
    | DDL, committed). Off unless STUDIO_SQL_WRITES=true: whoever may write
    | SQL here can do anything the application's database role can.
    | `masked_columns`: result columns whose name matches are shown masked
    | (a safeguard against reading a secret by accident, not a boundary).
    | The advisor (secret_columns) reads it too, in PostgreSQL: `token(?!able)`
    | leaves out the morph key of a token (tokenable_id, tokenable_type),
    | which names the owner, not a secret.
    |
    */

    'sql' => [
        'allow_writes' => (bool) env('STUDIO_SQL_WRITES', false),
        // Where a read runs: the replica when DB_READ_HOST is set (a long
        // query then costs the primary nothing). A write always runs on
        // the default connection.
        'read_connection' => env('DB_READ_HOST') ? 'pgsql_read' : null,
        'timeout_ms' => (int) env('STUDIO_SQL_TIMEOUT_MS', 10000),
        'max_rows' => (int) env('STUDIO_SQL_MAX_ROWS', 500),
        'masked_columns' => '/pass(word)?|secret|token(?!able)|code_hash|private_key|otp_code/i',
    ],

    /*
    |--------------------------------------------------------------------------
    | Row policies (Studio > Row policies, /api/studio/policies)
    |--------------------------------------------------------------------------
    |
    | Administrators always read the row level security of the tables. With
    | `allow_writes` (STUDIO_POLICY_WRITES=true) they also create and drop
    | policies and switch RLS on a table: that decides who reads and writes
    | what, so it is off unless asked for. Every change is logged.
    |
    */

    'policies' => [
        'allow_writes' => (bool) env('STUDIO_POLICY_WRITES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema designer (Studio > Tables > Schema, /api/studio/schema)
    |--------------------------------------------------------------------------
    |
    | Administrators always read the tables of the `public` schema and their
    | foreign keys. With `allow_writes` (STUDIO_SCHEMA_WRITES=true) they also
    | create tables, add / rename / drop columns and add / drop foreign keys:
    | the statements are built from validated names and whitelisted types,
    | never from free SQL, and every change is logged.
    |
    | Tables that hold secrets (realtime.unpublishable, studio.ai.refused_tables)
    | are never listed nor targeted. `protected_tables` (names or `*`
    | patterns): the tables of the platform itself, shown read-only; a new
    | table may still reference them (owner_id -> users.id).
    |
    */

    'schema' => [
        'allow_writes' => (bool) env('STUDIO_SCHEMA_WRITES', false),
        'lock_timeout_ms' => 5000,
        // The longest one statement of a change may run (a default that
        // rewrites the table, the validation of a foreign key, its index).
        'statement_timeout_ms' => 15000,
        'max_columns' => 60,
        // The tables of the platform a foreign key may reference (names or
        // `*` patterns), by their primary key, with cascade or set null.
        'referencable_tables' => ['users'],
        'protected_tables' => [
            'users', 'roles', 'permissions', 'model_has_*', 'role_has_permissions', 'menus', 'categories', 'countries',
            'modules', 'module_*', 'notifications', 'media', 'documents', 'languages', 'language_lines', 'user_languages',
            'preferences', 'themes', 'colors', 'dynamic_routes', 'generate_ids', 'temporyfiles', 'employees', 'messages',
            'conversations', 'conversation_user', 'impersonations', 'email_templates', 'app_settings_media',
            'accounting_*', 'alert_*', 'backup_*', 'database_restore_requests', 'chat_*', 'cron_*', 'log_drain*', 'payment*', 'sms_*', 'storage_*', 'studio_*',
            'realtime_*', 'vector_*', 'pulse_*', 'spatial_ref_sys', 'edge_functions',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Database objects (Studio > Database > Roles, Extensions, Functions, Triggers)
    |--------------------------------------------------------------------------
    |
    | Administrators always read the roles, the extensions, the functions and
    | the triggers of the database. Each screen has its own switch for the
    | writes (STUDIO_ROLE_WRITES, STUDIO_EXTENSION_WRITES,
    | STUDIO_FUNCTION_WRITES, STUDIO_TRIGGER_WRITES): off unless asked for.
    | A write needs a recent authentication, runs as ONE statement built from
    | quoted identifiers, and is written to the activity log.
    |
    | `system_schemas`: schemas whose functions and triggers are never listed
    | nor targeted (the catalogs, and the schemas of the platform's own
    | services). `protected_roles`: roles that are never altered nor dropped,
    | besides superusers, the `pg_*` roles, the role of the application's
    | own connection and the roles of the row level security.
    |
    */

    'database_objects' => [
        'roles' => [
            'allow_writes' => (bool) env('STUDIO_ROLE_WRITES', false),
            'protected_roles' => ['postgres', 'supabase_admin', 'supabase_auth_admin', 'authenticator', 'replicator'],
        ],
        'extensions' => [
            'allow_writes' => (bool) env('STUDIO_EXTENSION_WRITES', false),
            'default_schema' => env('STUDIO_EXTENSION_SCHEMA', 'public'),
            'protected_extensions' => ['plpgsql'],
        ],
        'functions' => [
            'allow_writes' => (bool) env('STUDIO_FUNCTION_WRITES', false),
        ],
        'triggers' => [
            'allow_writes' => (bool) env('STUDIO_TRIGGER_WRITES', false),
        ],
        'statement_timeout_ms' => (int) env('STUDIO_OBJECTS_TIMEOUT_MS', 15000),
        'system_schemas' => ['pg_catalog', 'information_schema', 'pg_toast', 'auth', 'storage', 'realtime', 'graphql', 'graphql_public', 'vault', 'extensions', 'pgbouncer', '_realtime', 'supabase_functions'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Database (Studio > Database, /api/studio/database)
    |--------------------------------------------------------------------------
    |
    | The API only writes rows the backup companion of the database stack
    | (production/postgres-ha) picks up; pgBackRest runs there.
    |
    | `backup_settings_key`: the key the secret of the remote (S3) repository
    | is encrypted with, in SQL (pgcrypto). The SAME value must be set on the
    | database stack, which decrypts it. Empty: the remote repository cannot
    | be saved. Generate one with `openssl rand -hex 32`.
    | `restore_enabled`: let an administrator ask for a restore to a point in
    | time from the Studio (everything written after that instant is lost
    | and the database restarts). Off unless STUDIO_DATABASE_RESTORE=true.
    |
    */

    'database' => [
        'backup_settings_key' => (string) env('BACKUP_SETTINGS_KEY', ''),
        'restore_enabled' => (bool) env('STUDIO_DATABASE_RESTORE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections (Studio > Connections, /api/studio/connections)
    |--------------------------------------------------------------------------
    |
    | The sessions of the database (pg_stat_activity). An administrator who
    | signed in recently may cancel the running query or terminate the
    | connection of a client session. Always refused: the session of the
    | request itself, the backends that are not clients (autovacuum,
    | walsender, workers), the other sessions of the API itself (named by
    | database.connections.pgsql.application_name, `laravel-api` by default:
    | keep the two in step), and the sessions of the realtime server and of
    | the backup / replication roles (the two patterns below, matched on the
    | application_name and on the role name). An invalid pattern protects
    | everything. Query texts are shown and logged with passwords masked.
    |
    | `allow_superuser_kill`: also accept the sessions of a superuser role.
    |
    */

    'connections' => [
        'allow_superuser_kill' => (bool) env('STUDIO_CONNECTIONS_ALLOW_SUPERUSER_KILL', false),
        'protected_applications' => '/^laravel-api$|realtime|phoenix|pgbackrest|backup|replica|walsender|walreceiver|pg_basebackup|pg_receivewal|pg_rewind/i',
        'protected_roles' => '/^(supabase_realtime_admin|realtime|replicator|replication|pgbackrest|backup|postgres_backup)/i',
        'max_rows' => 500,
        'timeout_ms' => 3000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Advisor (Studio > Advisor, /api/studio/advisor)
    |--------------------------------------------------------------------------
    |
    | Findings computed from the catalogs, never fixed by the page: the
    | suggested SQL is only shown. `rules`: the classes (App\Services\Studio\
    | Advisor\AdvisorRule) that run, add one here to add a rule. The result
    | is cached `cache_seconds`; a rule that cannot run reports itself
    | unavailable.
    |
    */

    'advisor' => [
        'cache_seconds' => 60,
        'timeout_ms' => 8000,
        'rules' => [
            RlsDisabledRule::class,
            RlsNoPolicyRule::class,
            OpenPolicyRule::class,
            SecretColumnsRule::class,
            SecurityDefinerRule::class,
            ExtensionInPublicRule::class,
            LoginWithoutPasswordRule::class,
            SuperuserRolesRule::class,
            SslOffRule::class,
            ForeignKeyWithoutIndexRule::class,
            UnusedIndexRule::class,
            DuplicateIndexRule::class,
            SeqScanRule::class,
            DeadTuplesRule::class,
            SlowStatementsRule::class,
            CacheHitRatioRule::class,
        ],
        // Superusers that are expected (any other one is reported).
        'expected_superusers' => ['postgres', 'supabase_admin'],
        // Tables whose name says the rows are private (an open policy there is critical).
        'sensitive_tables' => '/user|account|password|token|session|secret|credential|key|payment|invoice|order|message|profile|member|customer|device|otp|login/i',
        // Indexes smaller than this (bytes) are not worth reporting as unused.
        'unused_index_min_bytes' => 1024 * 1024,
        'seq_scan_min_rows' => 10000,
        'seq_scan_min_scans' => 100,
        'seq_scan_ratio' => 0.5,
        'dead_tuples_min' => 1000,
        'dead_tuples_ratio' => 0.1,
        'never_vacuumed_min_rows' => 1000,
        'slow_statement_ms' => 100,
        'slow_statement_min_calls' => 5,
        'cache_hit_min_ratio' => 0.99,
        'cache_hit_min_blocks' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reports and metrics (Studio > Reports, /api/studio/reports, /api/metrics)
    |--------------------------------------------------------------------------
    |
    | `enabled` (STUDIO_METRICS_ENABLED): record the traffic of the `api`
    | group. A request only increments a few counters of the cache (store
    | `cache_store`, the default one when empty: use Redis in production) for
    | its minute; the command studio:metrics-flush, scheduled every minute,
    | adds the finished minutes to studio_metric_buckets and purges the rows
    | older than `retention_days`. A route is counted by its name, by its
    | URI pattern when it has none, never by its raw path.
    | `ignored_routes`: route names / URI patterns (Str::is) never recorded.
    | `latency_bounds_ms`: upper bounds of the latency histogram (one more
    | bucket holds the slower requests); the table has one column per bucket,
    | so changing the number of bounds needs a migration.
    | `token` (STUDIO_METRICS_TOKEN): bearer token of GET /api/metrics
    | (Prometheus). Empty: the endpoint answers 404.
    | `queues`: queues whose pending jobs are counted when the queue is not
    | the database one.
    |
    */

    'reports' => [
        'enabled' => (bool) env('STUDIO_METRICS_ENABLED', true),
        'cache_store' => env('STUDIO_METRICS_CACHE_STORE'),
        'retention_days' => (int) env('STUDIO_METRICS_RETENTION_DAYS', 14),
        'flush_lookback_minutes' => 5,
        'ignored_routes' => ['studio.reports.*', 'metrics', 'up', 'health*'],
        'latency_bounds_ms' => [5, 10, 25, 50, 100, 250, 500, 1000, 2500],
        'timeout_ms' => 5000,
        'token' => (string) env('STUDIO_METRICS_TOKEN', ''),
        'queues' => ['default', 'high', 'low', 'mail', 'notifications', 'media_queue', 'files', 'webhooks', 'cron', 'embeddings'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Log drains (Studio > Log drains, /api/studio/log-drains)
    |--------------------------------------------------------------------------
    |
    | Export of the application logs (a Monolog handler on the default stack),
    | of the activity log and of the authentication audit trail to HTTP, Grafana
    | Loki, Sentry or an S3 bucket. Nothing is sent on the request path: records
    | are appended to the table log_drain_events (only while an enabled drain
    | wants them) and the command `logs:drain`, scheduled every minute, ships
    | them. Secrets are encrypted with the application key (APP_KEY) and never
    | returned by the API.
    |
    | `connection`: the database connection of the buffer and of the drains: its
    | own session (`pgsql_log`), so that a log written under the role of a row
    | level security request, or in a transaction that rolls back, is neither
    | refused nor lost, and never aborts the transaction of the caller. Tests use
    | the default connection.
    | `buffer_max`: the most events the buffer keeps; the oldest are dropped.
    | `batch_size`: events per drain and per run (Sentry sends one request per
    | event: 50). `timeout`: seconds for connecting and for the answer.
    | `allow_private_networks`: accept destinations on private addresses
    | (10/8, 172.16/12, 192.168/16, loopback, 100.64/10, fc00::/7). False by
    | default: the server only reaches public addresses. Set true
    | (STUDIO_LOG_DRAINS_ALLOW_PRIVATE) when Loki, a collector or the Android
    | SMS gateway sit on the LAN; the same switch covers every address checked
    | by DestinationGuard (alert webhooks, SMS gateway, addresses typed in
    | Studio > Configuration). A hosted project never overrides it
    | (PlatformSettings::RESERVED).
    | Link-local and cloud metadata addresses (169.254.0.0/16, fe80::/10,
    | fd00:ec2::254, ...) are refused whatever this says. The host is resolved
    | and every address checked, at save time and at each delivery; redirects
    | are never followed.
    | `redact_keys`: context keys whose value is masked before the export.
    | `max_backoff_seconds`: ceiling of the exponential backoff after a failure.
    |
    */

    'log_drains' => [
        'enabled' => (bool) env('STUDIO_LOG_DRAINS', true),
        'connection' => env('STUDIO_LOG_DRAINS_CONNECTION', 'pgsql_log'),
        'buffer_max' => (int) env('STUDIO_LOG_DRAINS_BUFFER_MAX', 50000),
        'batch_size' => 500,
        'timeout' => 5,
        'settle_seconds' => (int) env('STUDIO_LOG_DRAINS_SETTLE', 5),
        'allow_private_networks' => (bool) env('STUDIO_LOG_DRAINS_ALLOW_PRIVATE', false),
        'redact_keys' => '/pass(word|wd)?|secret|token|authorization|cookie|api[_-]?key|private[_-]?key|credential|bearer|otp|code_hash|signature|dsn|^code$|session/i',
        'max_backoff_seconds' => 3600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts (Studio > Alerts, /api/studio/alerts, /api/health)
    |--------------------------------------------------------------------------
    |
    | The command `alerts:evaluate`, scheduled every minute, judges every
    | enabled rule (alert_rules) against the metrics of Studio > Reports, the
    | database status and the log drains, keeps its state (alert_states) and
    | notifies the channels (alert_channels: e-mail, webhook, SMS, in-app).
    | `enabled`: switch the evaluation off (STUDIO_ALERTS). `retention_days`:
    | age of the history (alert_events) that is purged. `timeout`: seconds
    | for connecting to and waiting for a webhook. Webhook addresses follow
    | the SSRF rules of the log drains (DestinationGuard, including
    | studio.log_drains.allow_private_networks).
    | `heartbeat_max_age`: seconds after which /api/health reports the
    | scheduler stale. `queue_stale_minutes`: age of the oldest waiting job
    | after which /api/health reports the queue as not consumed.
    |
    */

    'alerts' => [
        'enabled' => (bool) env('STUDIO_ALERTS', true),
        'retention_days' => (int) env('STUDIO_ALERTS_RETENTION_DAYS', 90),
        'timeout' => 5,
        'heartbeat_max_age' => 180,
        'queue_stale_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS (Studio > SMS)
    |--------------------------------------------------------------------------
    |
    | Every text message (sign-in codes, alerts, tests) goes through
    | App\Services\Sms\SmsDispatcher, which keeps a log (sms_messages: the
    | number masked and hashed, never the body of a code) and tries the
    | providers in `providers` order (comma list of android_gateway, twilio,
    | log; empty: the driver of supabase-auth.sms). `retention_days`: age of
    | the log that is purged. `global_hourly_cap`: messages accepted per hour,
    | all purposes together, to protect the SIM card (0: no limit).
    | `recipient_hourly_cap`: per number. `webhook_signing_key`: HMAC key of
    | the delivery reports of the Android gateway (kept encrypted by
    | PlatformSettings, never returned). `webhook_tolerance`: accepted age of
    | a report in seconds. `health_ttl`: seconds a status is cached. A phone
    | that was not seen for `device_offline_minutes` is offline.
    |
    */

    'sms' => [
        'providers' => env('STUDIO_SMS_PROVIDERS'),
        'retention_days' => (int) env('STUDIO_SMS_RETENTION_DAYS', 30),
        'global_hourly_cap' => (int) env('STUDIO_SMS_GLOBAL_HOURLY_CAP', 120),
        'recipient_hourly_cap' => 10,
        'webhook_signing_key' => env('SMS_GATEWAY_SIGNING_KEY'),
        'webhook_tolerance' => 300,
        'health_ttl' => 60,
        'device_offline_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | AI assistant (Studio > SQL, Row policies, Modules)
    |--------------------------------------------------------------------------
    |
    | Writes a SQL query, a row policy or a module definition from a sentence.
    | It only proposes text: nothing is run. Off until an administrator turns
    | it on and names a provider (Studio > Configuration > AI). `driver`:
    | openai (Chat Completions API, also spoken by compatible servers through
    | `base_url`) or ollama (/api/chat). The API key is kept in the vault by
    | PlatformSettings and never returned. Only schema metadata is sent to
    | the provider (tables, columns, types, foreign keys, the policies of the
    | targeted table): never a row, never a masked column, never a table
    | that holds secrets (`refused_tables`).
    |
    | `allow_private_networks` (environment only): accept a provider on a
    | private or loopback address (a local Ollama), over http as well.
    | `audit_content` (environment only): also write the prompt and the
    | answer to the activity log; off, only their lengths are kept.
    |
    */

    'ai' => [
        'enabled' => (bool) env('STUDIO_AI_ENABLED', false),
        'driver' => env('STUDIO_AI_DRIVER'),
        'model' => env('STUDIO_AI_MODEL'),
        'base_url' => env('STUDIO_AI_BASE_URL'),
        'api_key' => env('STUDIO_AI_API_KEY'),
        'max_tokens' => (int) env('STUDIO_AI_MAX_TOKENS', 1024),
        'daily_quota' => (int) env('STUDIO_AI_DAILY_QUOTA', 50),
        'timeout' => (int) env('STUDIO_AI_TIMEOUT', 60),
        'allow_private_networks' => (bool) env('STUDIO_AI_ALLOW_PRIVATE_NETWORKS', false),
        'audit_content' => (bool) env('STUDIO_AI_AUDIT_CONTENT', false),
        // Tables never described nor targeted, on top of realtime.unpublishable.
        'refused_tables' => ['vault_*', 'database_branch*', 'platform_settings', 'storage_s3_keys', 'access_tokens', 'activity_log', '*token*', '*secret*', '*password*'],
        'max_response_bytes' => 262144,
        'max_output_chars' => 20000,
        'max_prompt_chars' => 2000,
        'max_context_chars' => 12000,
        'max_context_tables' => 60,
        'max_context_columns' => 60,
    ],

];
