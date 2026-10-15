<?php

namespace SupabaseLaravel\Rls\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Fluent;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Blueprint macros so RLS lives next to the table definition:
 *
 *   Schema::create('notes', function (Blueprint $table) {
 *       $table->id();
 *       $table->foreignId('user_id');
 *       $table->enableRowLevelSecurity();
 *       $table->grantTo('authenticated');
 *       $table->policy('notes_owner')->for('all')->to('authenticated')
 *             ->usingAndCheck('(select auth.uid()) = user_id');
 *   });
 *
 * The commands are compiled by the PostgreSQL grammar; on other grammars they
 * are silently skipped (Blueprint ignores unknown compile methods).
 */
final class BlueprintMacros
{
    public static function register(): void
    {
        self::registerBlueprintMacros();
        self::registerGrammarMacros();
    }

    private static function registerBlueprintMacros(): void
    {
        Blueprint::macro('enableRowLevelSecurity', function (bool $force = false): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('enableRls', ['force' => $force]);
        });

        Blueprint::macro('disableRowLevelSecurity', function (): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('disableRls');
        });

        Blueprint::macro('policy', function (?string $name = null): PolicyBuilder {
            /** @var Blueprint $this */
            $policy = new PolicyBuilder($this->getTable(), $name, null, (string) $this->getPrefix());
            $this->addCommand('createPolicy', ['policy' => $policy]);

            return $policy;
        });

        Blueprint::macro('dropPolicy', function (string $name): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('dropPolicy', ['policy' => $name]);
        });

        Blueprint::macro('grantTo', function (string|array $roles, array $privileges = ['select', 'insert', 'update', 'delete']): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('grantRoles', ['roles' => array_values((array) $roles), 'privileges' => $privileges]);
        });

        Blueprint::macro('revokeFrom', function (string|array $roles): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('revokeRoles', ['roles' => array_values((array) $roles)]);
        });
    }

    private static function registerGrammarMacros(): void
    {
        PostgresGrammar::macro('compileEnableRls', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $table = $this->wrapTable($blueprint);
            $statements = ["alter table {$table} enable row level security"];

            if ($command->force) {
                $statements[] = "alter table {$table} force row level security";
            }

            return $statements;
        });

        PostgresGrammar::macro('compileDisableRls', function (Blueprint $blueprint, Fluent $command): array {
            /** @var PostgresGrammar $this */
            $table = $this->wrapTable($blueprint);

            return ["alter table {$table} no force row level security", "alter table {$table} disable row level security"];
        });

        PostgresGrammar::macro('compileCreatePolicy', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PolicyBuilder $policy */
            $policy = $command->policy;

            return $policy->toSql();
        });

        PostgresGrammar::macro('compileDropPolicy', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            return sprintf('drop policy if exists %s on %s', Sql::identifier($command->policy), $this->wrapTable($blueprint));
        });

        PostgresGrammar::macro('compileGrantRoles', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            return sprintf(
                'grant %s on table %s to %s',
                Sql::privileges($command->privileges),
                $this->wrapTable($blueprint),
                Sql::roles($command->roles),
            );
        });

        PostgresGrammar::macro('compileRevokeRoles', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            return sprintf('revoke all on table %s from %s', $this->wrapTable($blueprint), Sql::roles($command->roles));
        });
    }
}
