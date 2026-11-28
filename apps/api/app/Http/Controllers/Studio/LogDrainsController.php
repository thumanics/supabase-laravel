<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\LogDrainRequest;
use App\Models\LogDrain;
use App\Services\Studio\LogDrains\LogDrainBuffer;
use App\Services\Studio\LogDrains\LogDrainDelivery;
use App\Services\Studio\LogDrains\LogRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Studio > Log drains: the destinations the logs, the activity log and the
 * authentication audit trail are exported to.
 *
 * - GET    /api/studio/log-drains                  drains, status, options
 * - POST   /api/studio/log-drains                  create
 * - PUT    /api/studio/log-drains/{drain}          update (partial; secrets kept unless sent)
 * - DELETE /api/studio/log-drains/{drain}          delete
 * - POST   /api/studio/log-drains/{drain}/test     send one test event
 *
 * The writes need a recent authentication (auth.reauth) and are logged
 * without any secret (only the names of the secrets that were set or
 * cleared). No response ever carries a secret: a drain lists which ones are
 * `secrets_configured`.
 */
class LogDrainsController extends Controller
{
    public function __construct(private readonly LogDrainDelivery $delivery) {}

    public function index(): JsonResponse
    {
        $newest = (int) LogDrainBuffer::events()->max('id');

        return new JsonResponse(['data' => [
            'items' => LogDrain::query()->orderBy('name')->get()->map(fn (LogDrain $drain): array => $this->present($drain))->all(),
            'meta' => [
                'enabled' => (bool) config('studio.log_drains.enabled', true),
                'types' => LogDrain::TYPES,
                'sources' => LogDrain::SOURCES,
                'levels' => ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
                'allow_private_networks' => (bool) config('studio.log_drains.allow_private_networks', false),
                'buffer' => [
                    'events' => LogDrainBuffer::backlog(),
                    'max' => (int) config('studio.log_drains.buffer_max', 50000),
                    'newest_id' => $newest,
                ],
            ],
        ]]);
    }

    public function store(LogDrainRequest $request): JsonResponse
    {
        $drain = new LogDrain;
        $drain->name = trim((string) $request->input('name'));
        $drain->type = (string) $request->input('type');
        $drain->enabled = (bool) $request->boolean('enabled', true);
        $drain->sources = array_values((array) $request->input('sources'));
        $drain->min_level = $drain->type === 'sentry' ? 'error' : (string) $request->input('min_level');
        $drain->settings = $request->mergedSettings();
        $drain->setSecretValues($request->mergedSecrets());
        // A new drain starts from now: it does not replay what is buffered.
        $drain->cursor_id = (int) LogDrainBuffer::events()->max('id');
        $drain->updated_by = $request->user()?->getAuthIdentifier();
        $drain->save();

        $this->record($request, 'log_drain.created', $drain, ['secrets_set' => $drain->configuredSecrets()]);

        return new JsonResponse(['data' => $this->present($drain)], 201);
    }

    public function update(LogDrainRequest $request, LogDrain $drain): JsonResponse
    {
        $wasEnabled = $drain->enabled;
        $previousValues = $drain->secretValues();
        $previousSecrets = array_keys($previousValues);

        if ($request->has('name')) {
            $drain->name = trim((string) $request->input('name'));
        }
        if ($request->has('enabled')) {
            $drain->enabled = $request->boolean('enabled');
        }
        if ($request->has('sources')) {
            $drain->sources = array_values((array) $request->input('sources'));
        }
        if ($request->has('min_level')) {
            $drain->min_level = (string) $request->input('min_level');
        }

        $settings = $request->mergedSettings($drain);
        $secrets = $request->mergedSecrets($drain);

        $drain->settings = $settings;
        $drain->setSecretValues($secrets);

        // Back on after a pause (or a change of destination): from now, no replay.
        if (! $wasEnabled && $drain->enabled) {
            $drain->cursor_id = (int) LogDrainBuffer::events()->max('id');
            $drain->consecutive_failures = 0;
            $drain->next_attempt_at = null;
            $drain->last_error = null;
        }
        if ($drain->isDirty('settings') || $secrets !== $previousValues) {
            $drain->consecutive_failures = 0;
            $drain->next_attempt_at = null;
        }

        $drain->updated_by = $request->user()?->getAuthIdentifier();
        $drain->save();

        $this->record($request, 'log_drain.updated', $drain, [
            'secrets_set' => array_values(array_diff($drain->configuredSecrets(), $previousSecrets)),
            'secrets_removed' => array_values(array_diff($previousSecrets, $drain->configuredSecrets())),
        ]);

        return new JsonResponse(['data' => $this->present($drain)]);
    }

    public function destroy(Request $request, LogDrain $drain): Response
    {
        $this->record($request, 'log_drain.deleted', $drain);
        $drain->delete();

        return response()->noContent();
    }

    public function test(Request $request, LogDrain $drain): JsonResponse
    {
        $result = $this->delivery->test($drain);

        $this->record($request, 'log_drain.tested', $drain, ['ok' => $result['ok'], 'result' => $result['ok'] ? 'ok' : $result['message']]);

        return new JsonResponse(['data' => $result]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(LogDrain $drain): array
    {
        $state = match (true) {
            ! $drain->enabled => 'disabled',
            $drain->consecutive_failures > 0 => 'failing',
            $drain->last_success_at !== null => 'ok',
            default => 'idle',
        };

        return [
            'id' => $drain->id,
            'name' => $drain->name,
            'type' => $drain->type,
            'enabled' => $drain->enabled,
            'sources' => $drain->sources,
            'min_level' => $drain->min_level,
            'settings' => $drain->settings,
            'secrets_configured' => $drain->configuredSecrets(),
            'status' => [
                'state' => $state,
                'last_attempt_at' => $drain->last_attempt_at?->toIso8601String(),
                'last_success_at' => $drain->last_success_at?->toIso8601String(),
                'next_attempt_at' => $drain->next_attempt_at?->toIso8601String(),
                'last_error' => $drain->last_error,
                'consecutive_failures' => $drain->consecutive_failures,
                'delivered_total' => $drain->delivered_total,
                'dropped_total' => $drain->dropped_total,
                'backlog' => $drain->enabled ? LogDrainBuffer::backlog($drain->cursor_id) : 0,
            ],
            'created_at' => $drain->created_at?->toIso8601String(),
            'updated_at' => $drain->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The URLs of the settings without query string nor fragment (a stored
     * address from before that rule may still carry a key there).
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withoutQueries(array $settings): array
    {
        foreach (['url', 'endpoint'] as $key) {
            if (isset($settings[$key]) && is_string($settings[$key])) {
                $settings[$key] = preg_split('/[?#]/', $settings[$key], 2)[0];
            }
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(Request $request, string $event, LogDrain $drain, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'drain' => $drain->id,
                'name' => $drain->name,
                'type' => $drain->type,
                'enabled' => $drain->enabled,
                'sources' => $drain->sources,
                'min_level' => $drain->min_level,
                'settings' => LogRedactor::context($this->withoutQueries($drain->settings)),
                'ip' => $request->ip(),
            ] + $extra)
            ->log('studio log drains');
    }
}
