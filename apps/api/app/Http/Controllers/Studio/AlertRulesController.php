<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\AlertRuleRequest;
use App\Models\AlertRule;
use App\Models\AlertState;
use App\Services\Studio\Alerts\AlertPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Studio > Alerts, the rules (POST, PUT, DELETE /api/studio/alerts/rules).
 * Every write needs a recent authentication and is logged.
 */
class AlertRulesController extends Controller
{
    public function store(AlertRuleRequest $request): JsonResponse
    {
        $rule = new AlertRule;
        $this->fill($rule, $request);
        $rule->enabled = $request->boolean('enabled', true);
        $rule->channels ??= [];
        $rule->save();

        $this->record($request, 'alert_rule.created', $rule);

        return new JsonResponse(['data' => AlertPresenter::rule($rule)], 201);
    }

    public function update(AlertRuleRequest $request, AlertRule $rule): JsonResponse
    {
        $before = $rule->only(['enabled', 'metric', 'comparator', 'threshold', 'window_minutes', 'for_minutes', 'severity']);
        $this->fill($rule, $request);

        if ($request->has('enabled')) {
            $rule->enabled = $request->boolean('enabled');
        }

        $conditionChanged = $rule->isDirty(['metric', 'comparator', 'threshold', 'window_minutes', 'for_minutes']);
        $rule->save();

        if ($conditionChanged) {
            AlertState::query()->where('rule_id', $rule->id)->where('state', AlertState::PENDING)->update(['state' => AlertState::OK, 'breach_count' => 0]);
        }

        $this->record($request, 'alert_rule.updated', $rule, ['changed' => array_keys($rule->getChanges()), 'before' => $before]);

        return new JsonResponse(['data' => AlertPresenter::rule($rule->refresh())]);
    }

    public function destroy(Request $request, AlertRule $rule): Response
    {
        $this->record($request, 'alert_rule.deleted', $rule);
        $rule->delete();

        return response()->noContent();
    }

    private function fill(AlertRule $rule, AlertRuleRequest $request): void
    {
        foreach (['name', 'metric', 'comparator', 'severity'] as $field) {
            if ($request->has($field)) {
                $rule->{$field} = trim((string) $request->input($field));
            }
        }
        foreach (['window_minutes', 'for_minutes', 'repeat_minutes'] as $field) {
            if ($request->has($field)) {
                $rule->{$field} = (int) $request->input($field);
            }
        }
        if ($request->has('threshold')) {
            $rule->threshold = (float) $request->input('threshold');
        }
        if ($request->has('channels')) {
            $rule->channels = array_values(array_unique(array_map('intval', (array) $request->input('channels'))));
        }
        if ($request->has('notes')) {
            $notes = $request->input('notes');
            $rule->notes = is_string($notes) && trim($notes) !== '' ? trim($notes) : null;
        }

        $rule->updated_by = $request->user()?->getAuthIdentifier();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(Request $request, string $event, AlertRule $rule, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'rule' => $rule->id,
                'name' => $rule->name,
                'enabled' => $rule->enabled,
                'metric' => $rule->metric,
                'comparator' => $rule->comparator,
                'threshold' => $rule->threshold,
                'window_minutes' => $rule->window_minutes,
                'for_minutes' => $rule->for_minutes,
                'severity' => $rule->severity,
                'channels' => $rule->channels,
                'ip' => $request->ip(),
            ] + $extra)
            ->log('studio alerts');
    }
}
