<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\AlertChannel;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\AlertSilence;
use App\Models\AlertState;
use App\Services\Studio\Alerts\AlertEvaluator;
use App\Services\Studio\Alerts\AlertPresenter;
use App\Services\Studio\Alerts\MetricCatalogue;
use App\Services\Studio\Alerts\MetricReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Studio > Alerts, the read side.
 *
 * - GET /api/studio/alerts          rules with their state, channels, active silences, options
 * - GET /api/studio/alerts/metrics  the catalogue with the current value of each metric
 * - GET /api/studio/alerts/events   history (filters: type, severity, rule_id, from, to; page)
 *
 * The writes are in AlertRulesController, AlertChannelsController and
 * AlertSilencesController. No response carries a secret.
 */
class AlertsController extends Controller
{
    public const PER_PAGE = 25;

    public function index(): JsonResponse
    {
        $states = AlertState::query()->get()->keyBy('rule_id');
        $silences = AlertSilence::query()->active()->orderBy('until')->get();
        $everything = $silences->contains(fn (AlertSilence $s): bool => $s->rule_id === null);
        $rules = AlertRule::query()->orderBy('id')->get();
        $lastRun = Cache::get(AlertEvaluator::HEARTBEAT_KEY);

        return new JsonResponse(['data' => [
            'rules' => $rules->map(fn (AlertRule $rule): array => AlertPresenter::rule(
                $rule,
                $states->get($rule->id),
                $everything || $silences->contains(fn (AlertSilence $s): bool => $s->rule_id === $rule->id),
            ))->all(),
            'channels' => AlertChannel::query()->orderBy('name')->get()->map(fn (AlertChannel $c): array => AlertPresenter::channel($c))->all(),
            'silences' => $silences->map(fn (AlertSilence $s): array => AlertPresenter::silence($s))->all(),
            'meta' => [
                'enabled' => (bool) config('studio.alerts.enabled', true),
                'last_run_at' => is_numeric($lastRun) ? Carbon::createFromTimestamp((int) $lastRun)->toIso8601String() : null,
                'firing' => $rules->filter(fn (AlertRule $rule): bool => $rule->enabled && $states->get($rule->id)?->state === AlertState::FIRING)->count(),
                'metrics' => collect(MetricCatalogue::all())->map(fn (array $m, string $key): array => ['key' => $key] + $m)->values()->all(),
                'comparators' => AlertRule::COMPARATORS,
                'severities' => AlertRule::SEVERITIES,
                'channel_types' => AlertChannel::TYPES,
                'presets' => AlertChannel::PRESETS,
                'retention_days' => (int) config('studio.alerts.retention_days', 90),
            ],
        ]]);
    }

    public function metrics(Request $request, MetricReader $reader): JsonResponse
    {
        $window = max(1, min(1440, (int) $request->query('window', 5)));

        return new JsonResponse(['data' => collect(MetricCatalogue::all())->map(function (array $metric, string $key) use ($reader, $window): array {
            $reading = $reader->read($key, $window);

            return ['key' => $key, 'unit' => $metric['unit'], 'status' => $reading['status'], 'value' => $reading['value']];
        })->values()->all()]);
    }

    public function events(Request $request): JsonResponse
    {
        $query = AlertEvent::query()->orderByDesc('id');

        if (in_array($request->query('type'), AlertEvent::TYPES, true)) {
            $query->where('type', (string) $request->query('type'));
        }
        if (in_array($request->query('severity'), AlertRule::SEVERITIES, true)) {
            $query->where('severity', (string) $request->query('severity'));
        }
        if (is_numeric($request->query('rule_id'))) {
            $query->where('rule_id', (int) $request->query('rule_id'));
        }
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            $date = $request->query($name);
            if (is_string($date) && strtotime($date) !== false) {
                $query->where('created_at', $operator, Carbon::parse($date)->utc());
            }
        }

        $page = $query->paginate(self::PER_PAGE);

        return new JsonResponse(['data' => [
            'items' => $page->getCollection()->map(fn (AlertEvent $e): array => AlertPresenter::event($e))->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => self::PER_PAGE],
        ]]);
    }
}
