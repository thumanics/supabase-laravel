<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use SupabaseLaravel\Rest\OpenApi\OpenApiGenerator;
use SupabaseLaravel\Rest\OpenApi\TypeScriptGenerator;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Schema\ExposedSchema;
use SupabaseLaravel\Rest\Schema\ExposedTable;

/**
 * Describes /rest/v1 from config/rest.php and the database schema: the
 * OpenAPI 3.1 document and, with --types, the TypeScript types of the
 * Angular DataClient (`supabase gen types` equivalent). Every exposed table
 * is described, whatever the policies (PostgREST's ignore-privileges): run
 * it against a migrated development or CI database.
 */
class OpenApiCommand extends Command
{
    protected $signature = 'rest:openapi
        {--output= : Write the OpenAPI document to this file instead of the standard output}
        {--types= : Also write the TypeScript types to this file}';

    protected $description = 'Generate the OpenAPI document of /rest/v1 and, with --types, its TypeScript types';

    public function handle(ExposedSchema $schema, ResourceRegistry $registry, OpenApiGenerator $openApi, TypeScriptGenerator $typeScript, Filesystem $files): int
    {
        $tables = $schema->tables();
        $this->warnAboutMissingTables($registry, $tables);

        $output = $this->option('output');
        $typesPath = $this->option('types');
        $prefix = trim((string) config('rest.prefix', 'rest/v1'), '/');

        if (is_string($typesPath) && $typesPath !== '') {
            $this->write($files, $typesPath, $typeScript->generate($tables));
        }

        if (is_string($output) && $output !== '') {
            $this->write($files, $output, $this->encode($openApi->generate($tables, url($prefix), $this->title())));
        } elseif (! is_string($typesPath) || $typesPath === '') {
            $this->output->write($this->encode($openApi->generate($tables, url($prefix), $this->title())));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<ExposedTable>  $tables
     */
    private function warnAboutMissingTables(ResourceRegistry $registry, array $tables): void
    {
        $described = array_map(fn (ExposedTable $table): string => $table->name, $tables);
        foreach ($registry->all() as $definition) {
            if (! in_array($definition->table, $described, true)) {
                $this->components->warn("rest.resources.{$definition->table}: its table was not found in the database (not migrated?); left out.");
            }
        }
    }

    private function write(Filesystem $files, string $path, string $contents): void
    {
        $absolute = preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) === 1 ? $path : base_path($path);
        $files->ensureDirectoryExists(dirname($absolute));
        $files->put($absolute, $contents);

        $this->components->info("Written: {$path}");
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function encode(array $document): string
    {
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    private function title(): string
    {
        return config('app.name', 'Laravel').' Data API';
    }
}
