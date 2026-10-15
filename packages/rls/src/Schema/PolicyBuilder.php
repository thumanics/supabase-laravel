<?php

namespace SupabaseLaravel\Rls\Schema;

use Closure;
use InvalidArgumentException;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Fluent CREATE POLICY builder.
 *
 *   Rls::policy('notes')->for('select')->to('authenticated')->using('user_id = auth.uid()')->create();
 *
 * Inside a Blueprint (`$table->policy()`) no terminal call is needed: the
 * statement is compiled with the rest of the blueprint.
 *
 * USING / WITH CHECK expressions are raw SQL: write them in migrations only,
 * never from user input. Wrap auth calls in a sub-select for performance:
 * `(select auth.uid()) = user_id`.
 */
class PolicyBuilder
{
    protected string $command = 'all';

    /** @var list<string> */
    protected array $roles = [];

    protected ?string $using = null;

    protected ?string $check = null;

    protected bool $permissive = true;

    /**
     * @param  (Closure(string): void)|null  $executor  runs a DDL statement (null when used from a Blueprint)
     */
    public function __construct(
        protected string $table,
        protected ?string $name = null,
        protected ?Closure $executor = null,
        protected string $prefix = '',
    ) {}

    /**
     * Command the policy applies to: select, insert, update, delete or all.
     */
    public function for(string $command): static
    {
        $command = strtolower(trim($command));

        if (! in_array($command, ['all', 'select', 'insert', 'update', 'delete'], true)) {
            throw new InvalidArgumentException("Unknown policy command [{$command}].");
        }

        $this->command = $command;

        return $this;
    }

    /**
     * Roles the policy applies to (TO ...). Default: public (every role).
     *
     * @param  string|list<string>  $roles
     */
    public function to(string|array $roles): static
    {
        $this->roles = array_values((array) $roles);

        return $this;
    }

    /**
     * USING expression: rows visible to select / update / delete.
     */
    public function using(string $expression): static
    {
        $this->using = $expression;

        return $this;
    }

    /**
     * WITH CHECK expression: rows allowed to be written by insert / update.
     */
    public function withCheck(string $expression): static
    {
        $this->check = $expression;

        return $this;
    }

    /**
     * Same expression for USING and WITH CHECK (owner-style policies).
     */
    public function usingAndCheck(string $expression): static
    {
        return $this->using($expression)->withCheck($expression);
    }

    /**
     * AS RESTRICTIVE: ANDed with permissive policies (e.g. MFA: auth.aal() = 'aal2').
     */
    public function restrictive(): static
    {
        $this->permissive = false;

        return $this;
    }

    public function permissive(): static
    {
        $this->permissive = true;

        return $this;
    }

    public function named(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function name(): string
    {
        if ($this->name !== null) {
            return $this->name;
        }

        $table = str_replace('.', '_', $this->table);
        $roles = $this->roles === [] ? 'public' : implode('_', $this->roles);

        return "{$table}_{$this->command}_{$roles}";
    }

    public function table(): string
    {
        return $this->table;
    }

    public function toSql(?string $prefix = null): string
    {
        $prefix ??= $this->prefix;

        if ($this->using === null && $this->check === null) {
            throw new InvalidArgumentException("Policy [{$this->name()}] needs a using() or withCheck() expression.");
        }

        if ($this->command === 'insert' && $this->using !== null) {
            throw new InvalidArgumentException("Policy [{$this->name()}]: INSERT policies only accept withCheck().");
        }

        if (in_array($this->command, ['select', 'delete'], true) && $this->check !== null) {
            throw new InvalidArgumentException("Policy [{$this->name()}]: {$this->command} policies only accept using().");
        }

        $sql = sprintf(
            'create policy %s on %s as %s for %s',
            Sql::identifier($this->name()),
            Sql::identifier($prefix.$this->table),
            $this->permissive ? 'permissive' : 'restrictive',
            $this->command,
        );

        if ($this->roles !== []) {
            $sql .= ' to '.Sql::roles($this->roles);
        }

        if ($this->using !== null) {
            $sql .= " using ({$this->using})";
        }

        if ($this->check !== null) {
            $sql .= " with check ({$this->check})";
        }

        return $sql;
    }

    public function dropSql(?string $prefix = null, bool $ifExists = true): string
    {
        $prefix ??= $this->prefix;

        return sprintf(
            'drop policy %s%s on %s',
            $ifExists ? 'if exists ' : '',
            Sql::identifier($this->name()),
            Sql::identifier($prefix.$this->table),
        );
    }

    /**
     * Execute CREATE POLICY now (static Rls::policy() form).
     */
    public function create(): void
    {
        if ($this->executor === null) {
            throw new InvalidArgumentException('This policy is compiled with its Blueprint; do not call create().');
        }

        ($this->executor)($this->toSql());
    }

    /**
     * Drop a policy with the same name if it exists, then create it.
     */
    public function recreate(): void
    {
        if ($this->executor === null) {
            throw new InvalidArgumentException('This policy is compiled with its Blueprint; do not call recreate().');
        }

        ($this->executor)($this->dropSql());
        $this->create();
    }
}
