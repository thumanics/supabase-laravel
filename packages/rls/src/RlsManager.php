<?php

namespace SupabaseLaravel\Rls;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use SupabaseLaravel\Rls\Contracts\ClaimsProvider;
use SupabaseLaravel\Rls\Exceptions\InvalidRoleException;
use SupabaseLaravel\Rls\Exceptions\UnsupportedDriverException;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Schema\RlsSchema;
use SupabaseLaravel\Rls\Support\RoleSettings;
use Throwable;

/**
 * Applies a PostgreSQL role + JWT claims to the connection for the duration of
 * a transaction, PostgREST style:
 *
 *   BEGIN; SET LOCAL ROLE <role>; select set_config('request.jwt.claims', <json>, true); ... COMMIT;
 *
 * Both settings are transaction-local, so nothing leaks to the next request
 * even when the PDO connection (or a transaction-mode pooler) is reused.
 * Contexts nest (savepoints): when an inner context ends inside an outer
 * transaction, the outer role/claims are re-applied.
 */
class RlsManager
{
    public const CLAIMS_SETTING = 'request.jwt.claims';

    /** @var list<RlsContext> */
    protected array $stack = [];

    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
        protected ClaimsProvider $claims,
        protected RlsSchema $schema,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Migration helpers (delegated to RlsSchema)
    |--------------------------------------------------------------------------
    */

    public function schema(): RlsSchema
    {
        return $this->schema;
    }

    public function enable(string $table, bool $force = false): void
    {
        $this->schema->enable($table, $force);
    }

    public function disable(string $table): void
    {
        $this->schema->disable($table);
    }

    public function policy(string $table, ?string $name = null): PolicyBuilder
    {
        return $this->schema->policy($table, $name);
    }

    public function dropPolicy(string $table, string $name): void
    {
        $this->schema->dropPolicy($table, $name);
    }

    /**
     * @param  string|list<string>|null  $roles
     * @param  array<int|string, string|list<string>>  $privileges
     */
    public function expose(string $table, string|array|null $roles = null, array $privileges = ['select', 'insert', 'update', 'delete']): void
    {
        $this->schema->expose($table, $roles, $privileges);
    }

    /**
     * @param  string|list<string>|null  $roles
     * @param  list<string>|null  $privileges
     */
    public function revoke(string $table, string|array|null $roles = null, ?array $privileges = null): void
    {
        $this->schema->revoke($table, $roles, $privileges);
    }

    /**
     * @return array<string, list<string>>
     */
    public function syncGrants(bool $prune = false): array
    {
        return $this->schema->syncGrants($prune);
    }

    /**
     * @param  list<string>  $tables
     *
     * @throws \RuntimeException
     */
    public function assertConnectionRoleKeepsEveryRow(array $tables, string $reason): void
    {
        $this->schema->assertConnectionRoleKeepsEveryRow($tables, $reason);
    }

    /*
    |--------------------------------------------------------------------------
    | Runtime context
    |--------------------------------------------------------------------------
    */

    /**
     * Run the callback as the given user (role `authenticated`).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asUser(Authenticatable $user, Closure $callback, ?Request $request = null): mixed
    {
        return $this->as($this->roleName('authenticated'), $this->claims->forUser($user, $request), $callback);
    }

    /**
     * The claims `asUser()` would set for this account, for a caller that
     * runs many statements as the same account and builds them once (then
     * `as($this->roleName('authenticated'), $claims, ...)`).
     *
     * @return array<string, mixed>
     */
    public function claimsForUser(Authenticatable $user): array
    {
        return $this->claims->forUser($user, null);
    }

    /**
     * Run the callback as an unauthenticated visitor (role `anon`).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asAnonymous(Closure $callback, ?Request $request = null): mixed
    {
        return $this->as($this->roleName('anon'), $this->claims->forAnonymous($request), $callback);
    }

    /**
     * Run the callback with the service role (bypasses RLS): jobs, commands, system work.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asService(Closure $callback): mixed
    {
        return $this->as($this->roleName('service'), $this->claims->forService(), $callback);
    }

    /**
     * Run the callback under an explicit role and claim set.
     *
     * @template T
     *
     * @param  array<string, mixed>  $claims
     * @param  Closure(): T  $callback
     * @param  (Closure(T): bool)|null  $shouldRollback  decides, from the callback result, whether to roll back instead of committing
     * @param  array<string, string>  $settings  transaction-local settings of the role (roleSettings()), set with it
     * @return T
     */
    public function as(string $role, array $claims, Closure $callback, ?Closure $shouldRollback = null, array $settings = []): mixed
    {
        if (! $this->isActive()) {
            return $callback();
        }

        $connection = $this->connection();
        $context = new RlsContext($this->assertRole($role), $claims + ['role' => $role], $this->assertSettings($settings));

        $connection->beginTransaction();
        $this->stack[] = $context;
        $previous = [];

        try {
            $previous = $this->capture($connection, $context);
            $this->apply($connection, $context);
            $result = $callback();
        } catch (Throwable $exception) {
            array_pop($this->stack);
            $this->rollBackQuietly($connection);
            $this->restore($connection);

            throw $exception;
        }

        array_pop($this->stack);

        if ($shouldRollback !== null && $shouldRollback($result)) {
            $connection->rollBack();
            $previous = [];
        } else {
            $connection->commit();
        }

        $this->restore($connection, $previous);

        return $result;
    }

    /**
     * The transaction-local settings that come with a role key ('anon',
     * 'authenticated', 'service'): its timeouts from `rls.role_timeouts`.
     *
     * @return array<string, string>
     */
    public function roleSettings(string $key): array
    {
        return RoleSettings::of($this->config, $key);
    }

    /**
     * A setting the current context applied (e.g. 'statement_timeout'), or
     * null when there is no context or it leaves that setting alone.
     */
    public function currentSetting(string $name): ?string
    {
        return $this->current()?->settings[$name] ?? null;
    }

    /**
     * Run the callback in a transaction of ANOTHER connection (a read
     * replica of the one this manager handles) under the context applied
     * right now: same role, same claims. Without a current context the
     * callback runs as that connection's own role, like on the primary.
     * Nothing is pushed on the stack: the context belongs to the request,
     * the other connection only mirrors it for the time of the callback.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function mirror(ConnectionInterface $connection, Closure $callback): mixed
    {
        $context = $this->isActive() ? $this->current() : null;

        return $connection->transaction(function () use ($connection, $context, $callback): mixed {
            if ($context !== null) {
                $this->apply($connection, $context);
            }

            return $callback();
        });
    }

    /**
     * Context currently applied to the connection, if any.
     */
    public function current(): ?RlsContext
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }

    public function role(): ?string
    {
        return $this->current()?->role;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function claims(): ?array
    {
        return $this->current()?->claims;
    }

    /**
     * Whether a context is applied right now.
     */
    public function active(): bool
    {
        return $this->current() !== null;
    }

    /**
     * True when the package is enabled and the connection is PostgreSQL.
     *
     * @throws UnsupportedDriverException when rls.non_pgsql is 'fail' and the driver is not pgsql
     */
    public function isActive(): bool
    {
        if (! $this->config->get('rls.enabled', true)) {
            return false;
        }

        if ($this->isPostgres()) {
            return true;
        }

        if ($this->config->get('rls.non_pgsql', 'noop') === 'fail') {
            throw new UnsupportedDriverException(sprintf(
                'Row Level Security requires PostgreSQL; connection [%s] uses driver [%s].',
                $this->connectionName() ?? 'default',
                $this->connection()->getDriverName(),
            ));
        }

        return false;
    }

    public function isPostgres(): bool
    {
        $connection = $this->connection();

        return $connection instanceof PostgresConnection || $connection->getDriverName() === 'pgsql';
    }

    public function connection(): ConnectionInterface
    {
        return $this->db->connection($this->connectionName());
    }

    public function connectionName(): ?string
    {
        $name = $this->config->get('rls.connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Name of a configured role: 'anon', 'authenticated' or 'service'.
     */
    public function roleName(string $key): string
    {
        $name = $this->config->get("rls.roles.{$key}");

        if (! is_string($name) || $name === '') {
            throw new InvalidRoleException("No PostgreSQL role configured for [rls.roles.{$key}].");
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    public function roleNames(): array
    {
        return array_values(array_map(fn ($key) => $this->roleName($key), ['anon', 'authenticated', 'service']));
    }

    /**
     * Ensure the role is one of the configured roles (closed list, never user input).
     */
    public function assertRole(string $role): string
    {
        if (! in_array($role, $this->roleNames(), true) || preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new InvalidRoleException("Role [{$role}] is not one of the configured RLS roles.");
        }

        return $role;
    }

    /**
     * Issue SET LOCAL ROLE + set_config on an already open transaction.
     */
    protected function apply(ConnectionInterface $connection, RlsContext $context): void
    {
        $connection->unprepared(sprintf('SET LOCAL ROLE "%s"', $context->role));
        $this->setLocal($connection, [self::CLAIMS_SETTING => $context->claimsJson()] + $context->settings);
    }

    /**
     * The values the context's settings have before it applies them, when
     * the context opens a savepoint inside an outer transaction: releasing
     * the savepoint keeps SET LOCAL values, so restore() puts these back.
     * A context that opens the transaction needs nothing (COMMIT drops them).
     *
     * @return array<string, string>
     */
    protected function capture(ConnectionInterface $connection, RlsContext $context): array
    {
        if ($context->settings === [] || $connection->transactionLevel() <= 1) {
            return [];
        }

        $names = array_keys($context->settings);
        $columns = implode(', ', array_map(fn (int $index): string => "pg_catalog.current_setting(?) as s{$index}", array_keys($names)));
        $row = (array) $connection->selectOne("select {$columns}", $names);
        $previous = [];

        foreach ($names as $index => $name) {
            $previous[$name] = (string) ($row["s{$index}"] ?? '');
        }

        return $previous;
    }

    /**
     * @param  array<string, string>  $settings
     */
    protected function setLocal(ConnectionInterface $connection, array $settings): void
    {
        if ($settings === []) {
            return;
        }

        $calls = implode(', ', array_fill(0, count($settings), 'set_config(?, ?, true)'));
        $bindings = [];

        foreach ($settings as $name => $value) {
            array_push($bindings, $name, $value);
        }

        $connection->select("select {$calls}", $bindings);
    }

    /**
     * Only the settings RoleSettings knows, with a duration as value.
     *
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    protected function assertSettings(array $settings): array
    {
        foreach ($settings as $name => $value) {
            if (! in_array($name, RoleSettings::NAMES, true)) {
                throw new InvalidArgumentException("Setting [{$name}] cannot come with an RLS role.");
            }

            $settings[$name] = RoleSettings::duration($name, $value);
        }

        return $settings;
    }

    /**
     * After a context ended: if we are still inside an outer transaction
     * (savepoint released), SET LOCAL values survive, so either re-apply the
     * enclosing context or reset explicitly. Outside a transaction PostgreSQL
     * already dropped them.
     *
     * @param  array<string, string>  $previous  the settings to put back (capture())
     */
    protected function restore(ConnectionInterface $connection, array $previous = []): void
    {
        if ($connection->transactionLevel() <= 0) {
            return;
        }

        $this->setLocal($connection, $previous);

        if (($outer = $this->current()) !== null) {
            $this->apply($connection, $outer);

            return;
        }

        $connection->unprepared('RESET ROLE');
        $connection->select('select set_config(?, ?, true)', [self::CLAIMS_SETTING, '']);
    }

    protected function rollBackQuietly(ConnectionInterface $connection): void
    {
        try {
            $connection->rollBack();
        } catch (Throwable) {
            // The original exception is more useful than a failed rollback (e.g. lost connection).
        }
    }
}
