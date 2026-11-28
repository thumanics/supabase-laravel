<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\EnableExtensionRequest;
use App\Services\Studio\Database\StatementRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Database > Extensions: the extensions the server offers
 * (`pg_available_extensions`) and the ones this database has.
 *
 * - GET    /api/studio/extensions            available extensions, installed version and schema
 * - POST   /api/studio/extensions            CREATE EXTENSION ... SCHEMA
 * - DELETE /api/studio/extensions/{name}     DROP EXTENSION (never CASCADE)
 *
 * Reading is always allowed to an administrator. Writing needs config
 * studio.database_objects.extensions.allow_writes (STUDIO_EXTENSION_WRITES)
 * and a recent authentication. The extension must be one the server
 * offers, the schema one of the database that is not a system schema;
 * both are quoted. With a branch selected (`X-Branch`) the branch is the
 * database that changes.
 */
class ExtensionsController extends Controller
{
    public function __construct(private readonly StatementRunner $runner) {}

    public function index(): JsonResponse
    {
        $rows = $this->runner->connection()->select(<<<'SQL'
            select a.name, a.default_version, a.installed_version, a.comment,
                   n.nspname as schema, e.extrelocatable as relocatable
            from pg_available_extensions a
            left join pg_extension e on e.extname = a.name
            left join pg_namespace n on n.oid = e.extnamespace
            order by a.name
            SQL);

        $protected = (array) config('studio.database_objects.extensions.protected_extensions', []);

        return new JsonResponse([
            'data' => array_map(static fn (object $row): array => [
                'name' => $row->name,
                'default_version' => $row->default_version,
                'installed_version' => $row->installed_version,
                'installed' => $row->installed_version !== null,
                'schema' => $row->schema,
                'relocatable' => $row->relocatable === null ? null : (bool) $row->relocatable,
                'comment' => $row->comment,
                'protected' => in_array($row->name, $protected, true),
            ], $rows),
            'meta' => [
                'writable' => $this->writable(),
                'schemas' => $this->schemas(),
                'default_schema' => (string) config('studio.database_objects.extensions.default_schema', 'public'),
            ],
        ]);
    }

    public function store(EnableExtensionRequest $request): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $name = $request->string('name')->toString();
        $schema = $request->filled('schema') ? $request->string('schema')->toString() : (string) config('studio.database_objects.extensions.default_schema', 'public');

        $available = $this->runner->connection()->selectOne('select 1 as found from pg_available_extensions where name = ?', [$name]);

        if ($available === null) {
            return new JsonResponse(['message' => __('studio.extension_unknown')], 404);
        }

        if (! in_array($schema, $this->schemas(), true)) {
            return new JsonResponse(['message' => __('studio.extension_schema_unknown')], 422);
        }

        $sql = 'create extension if not exists '.StatementRunner::quote($name).' schema '.StatementRunner::quote($schema);

        return $this->runner->run($request, $sql, 'extension.enabled', 'studio extensions', 201);
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $installed = $this->runner->connection()->selectOne('select 1 as found from pg_extension where extname = ?', [$name]);

        if ($installed === null) {
            return new JsonResponse(['message' => __('studio.extension_not_installed')], 404);
        }

        if (in_array($name, (array) config('studio.database_objects.extensions.protected_extensions', []), true)) {
            return new JsonResponse(['message' => __('studio.extension_protected')], 403);
        }

        return $this->runner->run($request, 'drop extension '.StatementRunner::quote($name), 'extension.disabled', 'studio extensions');
    }

    private function writable(): bool
    {
        return (bool) config('studio.database_objects.extensions.allow_writes');
    }

    private function disabled(): JsonResponse
    {
        return new JsonResponse(['message' => __('studio.extension_writes_disabled')], 403);
    }

    /**
     * The schemas an extension may be installed in: those of the database that the platform does not own.
     *
     * @return list<string>
     */
    private function schemas(): array
    {
        $system = $this->runner->systemSchemas();
        $rows = $this->runner->connection()->select("select nspname from pg_namespace where nspname not like 'pg\_%' and nspname <> 'information_schema' order by nspname");

        return array_values(array_filter(
            array_map(static fn (object $row): string => (string) $row->nspname, $rows),
            static fn (string $name): bool => $name === 'extensions' || ! in_array($name, $system, true),
        ));
    }
}
