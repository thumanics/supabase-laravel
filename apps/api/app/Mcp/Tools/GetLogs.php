<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Mcp\McpInvalidParams;
use App\Mcp\McpTool;
use App\Services\Tokens\AccessTokenScopes;
use Spatie\Activitylog\Models\Activity;

class GetLogs extends McpTool
{
    public function name(): string
    {
        return 'get_logs';
    }

    public function description(): string
    {
        return 'Recent activity and audit logs of the platform (Studio activity log), newest first. Administrators only.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'event' => ['type' => 'string'],
                'log_name' => ['type' => 'string'],
                'search' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => (int) config('mcp.max_logs', 200), 'default' => 50],
            ],
        ];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::STUDIO_READ];
    }

    public function adminOnly(): bool
    {
        return true;
    }

    public function call(array $arguments, McpContext $context): array
    {
        $limit = Arguments::integer($arguments, 'limit', 50, 1, (int) config('mcp.max_logs', 200));
        // The SQL editor's audit (query text), the vault, impersonations and
        // token management stay out of reach: no token reaches them over HTTP.
        $query = Activity::query()
            ->where(fn ($q) => $q->whereNull('event')->orWhere(fn ($q) => $q->where('event', 'not like', 'sql.%')
                ->where('event', 'not like', 'vault.%')->where('event', 'not like', 'impersonation.%')->where('event', 'not like', 'access_token%')))
            ->where(fn ($q) => $q->whereNull('log_name')->orWhereNotIn('log_name', ['vault', 'impersonation', 'access_tokens']));

        foreach (['event', 'log_name'] as $column) {
            if (isset($arguments[$column])) {
                if (! is_string($arguments[$column]) || strlen($arguments[$column]) > 100) {
                    throw new McpInvalidParams("\"{$column}\" must be a short string.");
                }
                $query->where($column, $arguments[$column]);
            }
        }

        if (isset($arguments['search'])) {
            if (! is_string($arguments['search']) || strlen($arguments['search']) > 100) {
                throw new McpInvalidParams('"search" must be a short string.');
            }
            $term = '%'.addcslashes($arguments['search'], '%_'.chr(92)).'%';
            $query->where(fn ($q) => $q->where('description', 'like', $term)->orWhere('event', 'like', $term)->orWhere('subject_type', 'like', $term));
        }

        $rows = $query->orderByDesc('id')->limit($limit)->get()->map(static fn (Activity $log): array => [
            'id' => $log->id,
            'log_name' => $log->log_name,
            'event' => $log->event,
            'description' => $log->description,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'causer_id' => $log->causer_id,
            'created_at' => $log->created_at?->toIso8601String(),
        ])->all();

        return ['rows' => $rows, 'count' => count($rows)];
    }
}
