<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;
use App\Declarative\DeclarativeSchema;
use Illuminate\Console\Command;

/**
 * What the main database lacks to be what the schema files describe. The
 * files are loaded in a disposable database, dropped whatever happens;
 * nothing is changed here. `--write` turns the diff into a migration.
 */
class SchemaDiff extends BranchCommand
{
    protected $signature = 'schema:diff
        {--path= : Directory of the schema files (default: config declarative.path)}
        {--prune : Also drop the tables and the functions no file declares}
        {--write : Write the diff as a migration}
        {--name= : Name of the migration (schema_<name>)}
        {--migrations-path= : Directory of the migration (default: database/migrations)}
        {--json : Print the diff as JSON}
        {--project= : Reference of the project (registry mode)}';

    protected $description = 'Compare the declarative schema files with the database, and write the migration';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $schema = $this->laravel->make(DeclarativeSchema::class);
            $diff = $schema->diff($schema->read(self::directory($this->option('path'))), (bool) $this->option('prune'));

            if ((bool) $this->option('json')) {
                $this->line((string) json_encode([
                    'changes' => array_map(static fn (array $change): array => array_diff_key($change, ['phase' => true]), $diff['changes']),
                    'migration' => $diff['migration'],
                    'fingerprint' => $diff['fingerprint'],
                    'destructive' => $diff['destructive'],
                    'code' => $diff['code'],
                    'security' => $diff['security'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                self::describe($this, $diff);
            }

            if ((bool) $this->option('write') && $diff['statements'] !== []) {
                $migrations = $this->option('migrations-path');
                $path = $schema->writeMigration(
                    $diff,
                    is_string($migrations) && $migrations !== '' ? $migrations : $this->laravel->databasePath('migrations'),
                    (string) $this->option('name'),
                );

                $this->info("Migration written: {$path}");
            }

            return self::SUCCESS;
        });
    }

    public static function directory(mixed $option): string
    {
        $path = is_string($option) && $option !== '' ? $option : (string) config('declarative.path', 'database/schema');

        return preg_match('#^([A-Za-z]:|/|\\\\)#', $path) === 1 ? $path : base_path($path);
    }

    /**
     * @param  array{changes: list<array{kind: string, action: string, table: string|null, name: string, destructive: bool, code: bool, security: bool, statements: list<string>, phase: int}>, statements: list<string>, fingerprint: string, destructive: int, code: int, security: int, ...}  $diff
     */
    public static function describe(Command $command, array $diff): void
    {
        if ($diff['statements'] === []) {
            $command->info('No difference: the database is what the files describe (views, triggers and custom types are not compared).');

            return;
        }

        foreach ($diff['changes'] as $change) {
            $flags = array_keys(array_filter(['destructive' => $change['destructive'], 'code' => $change['code'], 'security' => $change['security']]));
            $command->line(sprintf(
                '%-5s %-10s %s%s',
                $change['action'],
                $change['kind'],
                self::visible(($change['table'] !== null && $change['table'] !== $change['name'] ? $change['table'].'.' : '').$change['name']),
                $flags === [] ? '' : '  ['.implode(', ', $flags).']',
            ));
        }

        $command->newLine();

        foreach ($diff['statements'] as $statement) {
            $command->line(self::visible($statement).';');
        }

        foreach (['code' => 'make the main database evaluate code of the files (--allow-code)', 'security' => 'open something (--allow-security)', 'destructive' => 'may lose data (--allow-destructive)'] as $flag => $meaning) {
            if ($diff[$flag] > 0) {
                $command->warn($diff[$flag].' change(s) '.$meaning.'.');
            }
        }

        $command->line('Fingerprint: '.$diff['fingerprint']);
    }

    /**
     * Text meant for a terminal: a control character (an escape sequence in
     * the name of a table, in a comment, in a function body) is shown as
     * `\x1b`, never sent. Tabs and new lines stay.
     */
    public static function visible(string $text): string
    {
        $shown = static fn (array $match): string => '\\x'.bin2hex((string) mb_convert_encoding($match[0], 'ISO-8859-1', 'UTF-8'));

        return preg_replace_callback('/[\x{00}-\x{08}\x{0b}-\x{1f}\x{7f}-\x{9f}]/u', $shown, $text)
            // Not UTF-8: every byte that is not printable ASCII is shown.
            ?? (string) preg_replace_callback('/[^\x09\x0a\x20-\x7e]/', static fn (array $match): string => '\\x'.bin2hex($match[0]), $text);
    }
}
