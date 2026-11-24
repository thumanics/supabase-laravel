<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cli;

use App\Branches\BranchException;
use App\Branches\BranchManager;
use App\Declarative\DeclarativeSchema;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\OpenApi\TypeScriptGenerator;
use SupabaseLaravel\Rest\Schema\ExposedSchema;

/**
 * Declarative schemas for the CLI (`supabase-laravel db dump | diff | push`,
 * `gen types`). Personal access tokens of an administrator only.
 *
 * - GET  /api/cli/v1/schema/dump    the schema as files                       (schema:read)
 * - GET  /api/cli/v1/schema/types   TypeScript types of the Data API          (schema:read)
 * - POST /api/cli/v1/schema/diff    what the database lacks to be the files   (schema:write, audited)
 * - POST /api/cli/v1/schema/push    apply that diff                           (schema:write)
 *
 * The files themselves only run in a disposable database, after
 * StatementGuard (which is why a diff wants the scope that writes: code of
 * the files runs there). What a push applies to the main database is the
 * SQL BranchDiff builds from the catalogs of that database: definitions
 * only, but the function bodies, the policies and the grants in it are the
 * ones the files wrote. A push is therefore the SQL of whoever holds the
 * token: off unless config declarative.allow_push (and nothing else); a
 * diff flagged `code` or `security` is refused unless
 * declarative.allow_code_push / declarative.allow_security_push, whatever
 * the client agreed to. It asks for the reference of the target again
 * (`confirm`), for the fingerprint of the diff that was read (`expected`)
 * and for an agreement to each kind of risk.
 */
class SchemaController extends Controller
{
    public function __construct(private readonly DeclarativeSchema $schema, private readonly BranchManager $branches) {}

    public function dump(): JsonResponse
    {
        $files = [];

        foreach ($this->schema->dump() as $path => $sql) {
            $files[] = ['path' => $path, 'sql' => $sql];
        }

        return new JsonResponse(['data' => ['files' => $files]]);
    }

    public function types(ExposedSchema $exposed, TypeScriptGenerator $typeScript): JsonResponse
    {
        return new JsonResponse(['data' => ['types' => $typeScript->generate($exposed->tables())]]);
    }

    public function diff(Request $request): JsonResponse
    {
        $input = $this->input($request);

        try {
            $diff = $this->schema->diff($this->files($input), (bool) ($input['prune'] ?? false));
        } catch (BranchException $e) {
            $this->audit($request, 'schema.cli_diff', ['files' => count((array) $input['files']), 'refused' => $e->reason]);

            return $this->refuse($e);
        }

        $this->audit($request, 'schema.cli_diff', [
            'files' => count((array) $input['files']),
            'prune' => $diff['prune'],
            'fingerprint' => $diff['fingerprint'],
            'changes' => count($diff['changes']),
            'destructive' => $diff['destructive'],
            'code' => $diff['code'],
            'security' => $diff['security'],
        ]);

        return new JsonResponse(['data' => [
            'target' => $diff['target'],
            'changes' => array_map(static fn (array $change): array => array_diff_key($change, ['phase' => true]), $diff['changes']),
            'migration' => $diff['migration'],
            'fingerprint' => $diff['fingerprint'],
            'destructive' => $diff['destructive'],
            'code' => $diff['code'],
            'security' => $diff['security'],
            'prune' => $diff['prune'],
            'pushable' => $this->pushable(),
        ]]);
    }

    public function push(Request $request): JsonResponse
    {
        if (! $this->pushable()) {
            return new JsonResponse(['message' => 'Pushing a schema is switched off (SCHEMA_PUSH): write a migration with `php artisan schema:diff --write` instead.', 'code' => 'push_disabled'], 403);
        }

        $input = $this->input($request, [
            'confirm' => ['required', 'string', 'max:100'],
            'expected' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'allow_destructive' => ['sometimes', 'boolean'],
            'allow_code' => ['sometimes', 'boolean'],
            'allow_security_changes' => ['sometimes', 'boolean'],
        ]);

        $target = $this->branches->projectRef();

        if (! hash_equals($target, (string) $input['confirm'])) {
            return new JsonResponse(['message' => 'Confirm with the reference of the target.', 'code' => 'confirmation_required'], 422);
        }

        try {
            $result = $this->schema->apply(
                $this->files($input),
                (string) $input['expected'],
                (bool) ($input['prune'] ?? false),
                allowDestructive: (bool) ($input['allow_destructive'] ?? false),
                allowCode: (bool) ($input['allow_code'] ?? false),
                allowSecurity: (bool) ($input['allow_security_changes'] ?? false),
                requestedBy: $this->actor($request),
                byToken: true,
            );
        } catch (BranchException $e) {
            $this->audit($request, 'schema.push_failed', ['error' => Str::limit($e->getMessage(), 300), 'refused' => $e->reason]);

            return $this->refuse($e);
        }

        $this->audit($request, 'schema.pushed', [
            'statement' => Str::limit(implode('; ', $result['statements']), 2000),
            'statements' => count($result['statements']),
            'backup' => $result['backup'],
        ]);

        if ($result['security'] !== []) {
            $this->audit($request, 'schema.push_security_changes', ['changes' => array_slice($result['security'], 0, 100), 'count' => count($result['security'])]);
        }

        return new JsonResponse(['data' => ['statements' => $result['statements'], 'backup' => $result['backup']]]);
    }

    private function pushable(): bool
    {
        return (bool) config('declarative.allow_push');
    }

    /**
     * @param  array<string, list<string>>  $more
     * @return array<string, mixed>
     */
    private function input(Request $request, array $more = []): array
    {
        return $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.(int) config('declarative.max_files', 2000)],
            'files.*.path' => ['required', 'string', 'max:200', 'distinct'],
            'files.*.sql' => ['present', 'string', 'nullable'],
            'prune' => ['sometimes', 'boolean'],
        ] + $more);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function files(array $input): array
    {
        $files = [];

        foreach ((array) $input['files'] as $file) {
            $files[(string) $file['path']] = (string) ($file['sql'] ?? '');
        }

        return $files;
    }

    private function refuse(BranchException $e): JsonResponse
    {
        return new JsonResponse(['message' => $e->getMessage(), 'code' => $e->reason], $e->status);
    }

    private function actor(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) ($user->email ?? $user->getAuthIdentifier());
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function audit(Request $request, string $event, array $properties = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['ip' => $request->ip(), 'via' => 'cli'] + $properties)
            ->log('declarative schema');
    }
}
