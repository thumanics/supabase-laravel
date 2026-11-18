<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Source\Sources;
use SupabaseLaravel\Sync\Support\SyncTables;

/**
 * `GET /sync/v1/visible?table=module_records&keys=1,2,3`: which of THESE keys
 * the caller still sees, for a table served by a SyncSource (a table of the
 * Data API is checked through `GET /rest/v1/{table}` instead). Only keys the
 * caller names can be answered, so a key they do not see is never revealed;
 * the caller's own listing authorization is asked first.
 */
class VisibleController
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    private const KEY = '/^[A-Za-z0-9_\-]{1,64}$/';

    public function __construct(
        private readonly Sources $sources,
        private readonly SyncTables $tables,
        private readonly JournalSchema $schema,
        private readonly RlsManager $rls,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $request->headers->set('Prefer', 'read=primary');

        $table = $request->query('table');
        $keys = $request->query('keys');
        if (! is_string($table) || preg_match(self::NAME, $table) !== 1 || ! is_string($keys) || $keys === '' || strlen($keys) > 4096) {
            throw RestException::parse('Expected ?table=...&keys=a,b,c.');
        }

        // The same allow-list as pull, push and reserve: configured, not forbidden, trigger installed.
        /** @var array<string, string> $installed */
        $installed = $this->rls->asService(fn (): array => $this->schema->installed());
        $this->tables->resolve([$table], $installed);

        $source = $this->sources->for($table);
        if ($source === null) {
            // A table of the Data API is checked through GET /rest/v1/{table}.
            throw RestException::tableNotFound($table);
        }

        $list = array_values(array_unique(explode(',', $keys)));
        $max = max(1, (int) config('sync.visible.max_keys', 200));
        if (count($list) > $max) {
            throw new RestException(413, 'SYNC035', 'Too many keys.', "At most {$max} per request.");
        }
        foreach ($list as $key) {
            if (preg_match(self::KEY, $key) !== 1) {
                throw RestException::parse('A key is not valid.');
            }
        }

        $source->assertMayList($request);
        $found = array_map('strval', array_keys($source->byKeys($request, $list)));

        return new JsonResponse(['table' => $table, 'keys' => $found], 200, ['Cache-Control' => 'no-store, private']);
    }
}
