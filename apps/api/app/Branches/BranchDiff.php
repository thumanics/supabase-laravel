<?php

declare(strict_types=1);

namespace App\Branches;

/**
 * What changed between two snapshots of BranchSchema (the source when the
 * branch was created, and the branch now), and the SQL that makes the first
 * one look like the second. Definitions only: no row of the branch is ever
 * copied. Applying a definition is not harmless for all that: it can make the
 * source EVALUATE what the branch wrote (see `code`), on its own rows and with
 * the rights of whoever merges or, later, of whoever writes to the table.
 *
 * Every statement is built from catalog output (pg_get_constraintdef,
 * pg_get_indexdef, pg_get_functiondef, format_type, pg_get_expr) and from
 * names quoted here; nothing a caller typed is put in.
 *
 * A change is `destructive` when it can lose rows or values (dropped table
 * or column, changed type) : a merge asks for them explicitly.
 *
 * A change is `code` when it makes the source evaluate an expression or a
 * function body that comes from the branch: a function added or changed, a
 * CHECK or exclusion constraint, an index on an expression or with a
 * predicate, a default that is not a constant, a generated column, a changed
 * type (`using`), a row policy. A function called there may write anything.
 *
 * A change is `security` when it opens something: row level security switched
 * off or no longer forced, a policy dropped or replaced, a grant to `public`
 * or `anon`, a SECURITY DEFINER function, a function that policies call.
 * Each of the three needs an agreement of its own.
 *
 * A function is merged WITH its rights: `revoke all ... from public`, then
 * the grants of the branch. A SECURITY DEFINER function is never granted to
 * PUBLIC by a merge, whatever the branch says: grant it to the roles meant.
 *
 * @phpstan-import-type SchemaSnapshot from BranchSchema
 * @phpstan-import-type TableSnapshot from BranchSchema
 *
 * @phpstan-type Change array{kind: string, action: string, table: string|null, name: string, destructive: bool, code: bool, security: bool, statements: list<string>, phase: int}
 */
class BranchDiff
{
    private const EMPTY_TABLE = ['rls' => false, 'force_rls' => false, 'columns' => [], 'constraints' => [], 'indexes' => [], 'expression_indexes' => [], 'policies' => [], 'grants' => []];

    private const NO_ROUTINE = ['definer' => false, 'grants' => []];

    /** Roles that are everybody, or nobody in particular. */
    private const OPEN_ROLES = ['public', 'anon'];

    private const SEQUENCE_DEFAULT = '/^nextval\(\'([A-Za-z0-9_."]+)\'::regclass\)$/';

    /** A literal, cast or not: the only default that evaluates nothing. */
    private const CONSTANT_DEFAULT = '/^(?:-?\d+(?:\.\d+)?|true|false|NULL|\'(?:[^\'\\\\]|\'\')*\')(?:::[a-z][a-z0-9_ ]*(?:\(\d+(?:,\d+)?\))?(?:\[\])?)*$/';

    /** Built in, without argument: nothing of the branch is evaluated. */
    private const BUILT_IN_DEFAULTS = ['now()', 'CURRENT_TIMESTAMP', 'CURRENT_DATE', 'gen_random_uuid()'];

    private const COMMANDS = ['ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    private const PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'];

    /**
     * @param  SchemaSnapshot  $base
     * @param  SchemaSnapshot  $branch
     * @return list<Change> in the order the statements must run
     */
    public function compare(array $base, array $branch): array
    {
        $changes = [];

        $policies = $this->policyExpressions($base).$this->policyExpressions($branch);

        foreach ($branch['functions'] as $signature => $definition) {
            $existed = isset($base['functions'][$signature]);
            $routine = $branch['routines'][$signature] ?? self::NO_ROUTINE;
            // A function that is new on the source gets the default rights there: its owner and PUBLIC.
            $before = $existed ? ($base['routines'][$signature] ?? self::NO_ROUTINE)['grants'] : ['public:EXECUTE'];
            $keyword = $this->routineKeyword($definition);
            $added = array_values(array_diff($routine['grants'], $before));
            $removed = array_values(array_diff($before, $routine['grants']));

            if (! $existed || $base['functions'][$signature] !== $definition) {
                // `create or replace` keeps the rights the function had on the source:
                // they are set again from what the branch says.
                $statements = [$definition, "revoke all on {$keyword} {$signature} from public"];

                foreach ($removed as $grant) {
                    if ($grant !== 'public:EXECUTE') {
                        $statements[] = $this->execute($keyword, $signature, $grant, false);
                    }
                }

                foreach ($routine['grants'] as $grant) {
                    // Never PUBLIC on a function that runs with the rights of its owner.
                    if (! ($routine['definer'] && $grant === 'public:EXECUTE')) {
                        $statements[] = $this->execute($keyword, $signature, $grant, true);
                    }
                }

                $changes[] = $this->change(
                    'function', $existed ? 'alter' : 'add', null, $signature, false, $statements, 10,
                    code: true,
                    security: $routine['definer'] || $this->open($added) || $this->calledByPolicies($signature, $policies),
                );

                continue;
            }

            foreach ($added as $grant) {
                $changes[] = $this->change('grant', 'add', null, $signature.' '.$grant, false, [$this->execute($keyword, $signature, $grant, true)], 90, security: $this->open([$grant]));
            }

            foreach ($removed as $grant) {
                $changes[] = $this->change('grant', 'drop', null, $signature.' '.$grant, false, [$this->execute($keyword, $signature, $grant, false)], 90);
            }
        }

        foreach (array_diff_key($base['functions'], $branch['functions']) as $signature => $definition) {
            $changes[] = $this->change('function', 'drop', null, $signature, true, ['drop '.$this->routineKeyword($definition)." {$signature}"], 95);
        }

        foreach ($branch['tables'] as $name => $table) {
            $before = $base['tables'][$name] ?? null;

            if ($before === null) {
                $changes = [...$changes, ...$this->createTable($name, $table)];
            } else {
                $changes = [...$changes, ...$this->columns($name, $before, $table)];
            }

            $changes = [...$changes, ...$this->parts($name, $before ?? self::EMPTY_TABLE, $table, $before === null)];
        }

        foreach (array_keys(array_diff_key($base['tables'], $branch['tables'])) as $name) {
            $changes[] = $this->change('table', 'drop', $name, $name, true, ['drop table '.$this->table($name)], 50);
        }

        usort($changes, static fn (array $a, array $b): int => $a['phase'] <=> $b['phase']);

        return $changes;
    }

    /**
     * @param  list<Change>  $changes
     * @return list<string>
     */
    public function statements(array $changes): array
    {
        return array_merge(...array_map(static fn (array $change): array => $change['statements'], $changes), ...[[]]);
    }

    /**
     * The statements that give a database restored WITHOUT any privilege the
     * rights this snapshot describes, on its tables and on its functions.
     *
     * @param  SchemaSnapshot  $snapshot
     * @return list<string>
     */
    public function grants(array $snapshot): array
    {
        $statements = [];

        foreach ($snapshot['tables'] as $name => $table) {
            foreach ($table['grants'] as $grant) {
                $statements[] = $this->grant($name, $grant, true);
            }
        }

        foreach ($snapshot['routines'] as $signature => $routine) {
            $keyword = $this->routineKeyword($snapshot['functions'][$signature] ?? '');

            if (! in_array('public:EXECUTE', $routine['grants'], true)) {
                $statements[] = "revoke all on {$keyword} {$signature} from public";
            }

            foreach ($routine['grants'] as $grant) {
                if ($grant !== 'public:EXECUTE') {
                    $statements[] = $this->execute($keyword, $signature, $grant, true);
                }
            }
        }

        return array_values(array_filter($statements, static fn (?string $statement): bool => $statement !== null));
    }

    /**
     * @param  TableSnapshot  $table
     * @return list<Change>
     */
    private function createTable(string $name, array $table): array
    {
        $changes = [];
        $columns = [];
        $code = false;

        foreach ($table['columns'] as $column => $definition) {
            $columns[] = $this->column($column, $definition);
            $code = $code || $this->evaluates($definition);

            foreach ($this->sequenceStatements($name, $column, $definition['default']) as [$phase, $statement]) {
                $changes[] = $this->change('sequence', 'add', $name, $column, false, [$statement], $phase);
            }
        }

        $changes[] = $this->change('table', 'add', $name, $name, false, ['create table '.$this->table($name).' ('.implode(', ', $columns).')'], 20, code: $code);

        return $changes;
    }

    /**
     * @param  TableSnapshot  $before
     * @param  TableSnapshot  $after
     * @return list<Change>
     */
    private function columns(string $name, array $before, array $after): array
    {
        $changes = [];
        $table = $this->table($name);

        foreach ($after['columns'] as $column => $definition) {
            $old = $before['columns'][$column] ?? null;
            $quoted = $this->quote($column);

            if ($old === null) {
                foreach ($this->sequenceStatements($name, $column, $definition['default']) as [$phase, $statement]) {
                    $changes[] = $this->change('sequence', 'add', $name, $column, false, [$statement], $phase === 15 ? 15 : 35);
                }

                $changes[] = $this->change('column', 'add', $name, $column, false, ["alter table {$table} add column ".$this->column($column, $definition)], 30, code: $this->evaluates($definition));

                continue;
            }

            $statements = [];
            $code = false;

            if ($old['type'] !== $definition['type']) {
                // The cast runs on every row (and the checks of a domain with it).
                $code = true;
                $statements[] = "alter table {$table} alter column {$quoted} type {$definition['type']} using {$quoted}::{$definition['type']}";
            }

            if ($old['default'] !== $definition['default'] && $definition['generated'] === '' && $old['generated'] === '') {
                $code = $code || $this->evaluates($definition);
                $statements[] = $definition['default'] === null
                    ? "alter table {$table} alter column {$quoted} drop default"
                    : "alter table {$table} alter column {$quoted} set default {$definition['default']}";
            }

            if ($old['not_null'] !== $definition['not_null']) {
                $statements[] = "alter table {$table} alter column {$quoted} ".($definition['not_null'] ? 'set' : 'drop').' not null';
            }

            if ($statements !== []) {
                $changes[] = $this->change('column', 'alter', $name, $column, $old['type'] !== $definition['type'], $statements, 30, code: $code);
            }
        }

        foreach (array_keys(array_diff_key($before['columns'], $after['columns'])) as $column) {
            $changes[] = $this->change('column', 'drop', $name, $column, true, ["alter table {$table} drop column ".$this->quote($column)], 50);
        }

        return $changes;
    }

    /**
     * Constraints, indexes, row level security, policies and grants.
     *
     * @param  TableSnapshot  $before
     * @param  TableSnapshot  $after
     * @return list<Change>
     */
    private function parts(string $name, array $before, array $after, bool $created): array
    {
        $changes = [];
        $table = $this->table($name);

        foreach ($after['constraints'] as $constraint => $definition) {
            $old = $before['constraints'][$constraint] ?? null;

            if ($old === $definition) {
                continue;
            }

            if ($old !== null) {
                $changes[] = $this->change('constraint', 'drop', $name, $constraint, false, ["alter table {$table} drop constraint ".$this->quote($constraint)], 40);
            }

            $changes[] = $this->change('constraint', 'add', $name, $constraint, false, ["alter table {$table} add constraint ".$this->quote($constraint).' '.$definition['definition']], $definition['type'] === 'f' ? 65 : 60, code: in_array($definition['type'], ['c', 'x'], true));
        }

        foreach (array_keys(array_diff_key($before['constraints'], $after['constraints'])) as $constraint) {
            $changes[] = $this->change('constraint', 'drop', $name, $constraint, false, ["alter table {$table} drop constraint ".$this->quote($constraint)], 40);
        }

        foreach ($after['indexes'] as $index => $definition) {
            $old = $before['indexes'][$index] ?? null;

            if ($old === $definition) {
                continue;
            }

            if ($old !== null) {
                $changes[] = $this->change('index', 'drop', $name, $index, false, ['drop index public.'.$this->quote($index)], 40);
            }

            $changes[] = $this->change('index', 'add', $name, $index, false, [$definition], 70, code: in_array($index, $after['expression_indexes'], true));
        }

        foreach (array_keys(array_diff_key($before['indexes'], $after['indexes'])) as $index) {
            $changes[] = $this->change('index', 'drop', $name, $index, false, ['drop index public.'.$this->quote($index)], 40);
        }

        if ($before['rls'] !== $after['rls']) {
            $changes[] = $this->change('rls', $after['rls'] ? 'add' : 'drop', $name, $name, false, ["alter table {$table} ".($after['rls'] ? 'enable' : 'disable').' row level security'], 80, security: ! $after['rls']);
        }

        if ($before['force_rls'] !== $after['force_rls']) {
            $changes[] = $this->change('rls', 'alter', $name, $name, false, ["alter table {$table} ".($after['force_rls'] ? 'force' : 'no force').' row level security'], 80, security: ! $after['force_rls']);
        }

        foreach ($after['policies'] as $policy => $definition) {
            $old = $before['policies'][$policy] ?? null;

            if ($old === $definition) {
                continue;
            }

            if ($old !== null) {
                $changes[] = $this->change('policy', 'drop', $name, $policy, false, ['drop policy '.$this->quote($policy)." on {$table}"], 40, security: true);
            }

            $changes[] = $this->change('policy', 'add', $name, $policy, false, [$this->policy($name, $policy, $definition)], 85, code: true, security: $old !== null);
        }

        foreach (array_keys(array_diff_key($before['policies'], $after['policies'])) as $policy) {
            $changes[] = $this->change('policy', 'drop', $name, $policy, false, ['drop policy '.$this->quote($policy)." on {$table}"], 40, security: true);
        }

        foreach (array_diff($after['grants'], $before['grants']) as $grant) {
            $statement = $this->grant($name, $grant, true);

            if ($statement !== null) {
                $changes[] = $this->change('grant', 'add', $name, $grant, false, [$statement], 90, security: $this->open([$grant]));
            }
        }

        foreach ($created ? [] : array_diff($before['grants'], $after['grants']) as $grant) {
            $statement = $this->grant($name, $grant, false);

            if ($statement !== null) {
                $changes[] = $this->change('grant', 'drop', $name, $grant, false, [$statement], 90);
            }
        }

        return $changes;
    }

    /**
     * @param  array{type: string, not_null: bool, default: string|null, identity: string, generated: string}  $definition
     */
    private function column(string $name, array $definition): string
    {
        $sql = $this->quote($name).' '.$definition['type'];

        if ($definition['generated'] === 's' && $definition['default'] !== null) {
            $sql .= ' generated always as ('.$definition['default'].') stored';
        } elseif ($definition['identity'] === 'a' || $definition['identity'] === 'd') {
            $sql .= ' generated '.($definition['identity'] === 'a' ? 'always' : 'by default').' as identity';
        } elseif ($definition['default'] !== null) {
            $sql .= ' default '.$definition['default'];
        }

        return $sql.($definition['not_null'] ? ' not null' : '');
    }

    /**
     * The sequence a `nextval('...'::regclass)` default reads: created before
     * the column, tied to it afterwards (as `serial` does).
     *
     * @return list<array{0: int, 1: string}> phase, statement
     */
    private function sequenceStatements(string $table, string $column, ?string $default): array
    {
        if ($default === null || preg_match(self::SEQUENCE_DEFAULT, $default, $match) !== 1) {
            return [];
        }

        return [
            [15, 'create sequence if not exists '.$match[1]],
            [25, 'alter sequence '.$match[1].' owned by '.$this->table($table).'.'.$this->quote($column)],
        ];
    }

    /**
     * @param  array{permissive: string, command: string, roles: list<string>, using: string|null, check: string|null}  $definition
     */
    private function policy(string $table, string $name, array $definition): string
    {
        $command = in_array(strtoupper($definition['command']), self::COMMANDS, true) ? strtolower($definition['command']) : 'all';
        $roles = array_map(fn (string $role): string => $role === 'public' ? 'public' : $this->quote($role), $definition['roles']);

        return 'create policy '.$this->quote($name).' on '.$this->table($table)
            .' as '.(strtoupper($definition['permissive']) === 'RESTRICTIVE' ? 'restrictive' : 'permissive')
            .' for '.$command
            .' to '.($roles === [] ? 'public' : implode(', ', $roles))
            .($definition['using'] === null ? '' : ' using ('.$definition['using'].')')
            .($definition['check'] === null ? '' : ' with check ('.$definition['check'].')');
    }

    private function grant(string $table, string $grant, bool $give): ?string
    {
        [$role, $privilege] = array_pad(explode(':', $grant, 2), 2, '');

        if ($role === '' || ! in_array($privilege, self::PRIVILEGES, true)) {
            return null;
        }

        $grantee = $role === 'public' ? 'public' : $this->quote($role);

        return $give
            ? 'grant '.strtolower($privilege).' on table '.$this->table($table)." to {$grantee}"
            : 'revoke '.strtolower($privilege).' on table '.$this->table($table)." from {$grantee}";
    }

    private function execute(string $keyword, string $signature, string $grant, bool $give): string
    {
        $role = explode(':', $grant, 2)[0];
        $grantee = $role === 'public' ? 'public' : $this->quote($role);

        return $give
            ? "grant execute on {$keyword} {$signature} to {$grantee}"
            : "revoke execute on {$keyword} {$signature} from {$grantee}";
    }

    private function routineKeyword(string $definition): string
    {
        return preg_match('/^CREATE OR REPLACE PROCEDURE/i', $definition) === 1 ? 'procedure' : 'function';
    }

    /**
     * Does a grant of the list go to everybody (`public`, `anon`)?
     *
     * @param  list<string>  $grants
     */
    private function open(array $grants): bool
    {
        foreach ($grants as $grant) {
            if (in_array(explode(':', $grant, 2)[0], self::OPEN_ROLES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the column make the database evaluate something: a generated
     * expression, or a default that is neither a literal, the sequence of
     * the column nor a built in function without argument?
     *
     * @param  array{type: string, not_null: bool, default: string|null, identity: string, generated: string}  $definition
     */
    private function evaluates(array $definition): bool
    {
        if ($definition['generated'] !== '') {
            return true;
        }

        $default = $definition['default'];

        return $default !== null
            && preg_match(self::CONSTANT_DEFAULT, $default) !== 1
            && preg_match(self::SEQUENCE_DEFAULT, $default) !== 1
            && ! in_array($default, self::BUILT_IN_DEFAULTS, true);
    }

    /**
     * Every `using` and `with check` of the snapshot, end to end.
     *
     * @param  SchemaSnapshot  $snapshot
     */
    private function policyExpressions(array $snapshot): string
    {
        $expressions = '';

        foreach ($snapshot['tables'] as $table) {
            foreach ($table['policies'] as $policy) {
                $expressions .= ($policy['using'] ?? '')."\n".($policy['check'] ?? '')."\n";
            }
        }

        return $expressions;
    }

    /** Is the function named in a policy, of the branch or of what it started from? */
    private function calledByPolicies(string $signature, string $policies): bool
    {
        return preg_match('/^public\.("(?:[^"]|"")+"|[^(]+)\(/', $signature, $match) === 1
            && str_contains($policies, $match[1].'(');
    }

    /**
     * @param  list<string>  $statements
     * @return Change
     */
    private function change(string $kind, string $action, ?string $table, string $name, bool $destructive, array $statements, int $phase, bool $code = false, bool $security = false): array
    {
        return ['kind' => $kind, 'action' => $action, 'table' => $table, 'name' => $name, 'destructive' => $destructive, 'code' => $code, 'security' => $security, 'statements' => $statements, 'phase' => $phase];
    }

    private function table(string $name): string
    {
        return 'public.'.$this->quote($name);
    }

    private function quote(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }
}
