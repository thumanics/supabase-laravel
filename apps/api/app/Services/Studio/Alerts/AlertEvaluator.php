<?php

declare(strict_types=1);

namespace App\Services\Studio\Alerts;

use App\Models\AlertChannel;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\AlertSilence;
use App\Models\AlertState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The state machine of the rules, run every minute by `alerts:evaluate`.
 *
 * - ok -> pending when the condition is breached; -> firing once it held for
 *   `for_minutes` consecutive evaluations (at least one);
 * - firing -> ok (resolved) after the condition stayed clear for
 *   CLEAR_EVALUATIONS consecutive evaluations, or at once when the metric
 *   stops applying;
 * - a metric that cannot be computed (`unknown`) changes nothing and notifies
 *   nothing; the reading is shown in the screen;
 * - while firing, the channels are notified again every `repeat_minutes`
 *   (0: never again), and again after RETRY_MINUTES when none could be reached;
 * - a silence suppresses the notifications (events are still recorded).
 *
 * Nothing thrown by a rule or a channel leaves run().
 */
class AlertEvaluator
{
    public const CLEAR_EVALUATIONS = 2;

    public const RETRY_MINUTES = 5;

    public const HEARTBEAT_KEY = 'studio.alerts.last-run';

    public function __construct(
        private readonly MetricReader $metrics,
        private readonly AlertNotifier $notifier,
    ) {}

    /**
     * @return array{evaluated: int, firing: int, errors: int, purged: int}
     */
    public function run(): array
    {
        $now = now();
        $evaluated = 0;
        $errors = 0;

        foreach (AlertRule::query()->orderBy('id')->get() as $rule) {
            try {
                if ($rule->enabled) {
                    $this->evaluate($rule, $now);
                    $evaluated++;
                } else {
                    $this->reset($rule);
                }
            } catch (Throwable $e) {
                $errors++;
                Log::warning('Alert rule evaluation failed.', ['rule' => $rule->id, 'error' => $e->getMessage()]);
            }
        }

        Cache::forever(self::HEARTBEAT_KEY, $now->getTimestamp());

        return [
            'evaluated' => $evaluated,
            'firing' => AlertState::query()->where('state', AlertState::FIRING)->count(),
            'errors' => $errors,
            'purged' => $this->purge($now),
        ];
    }

    public function evaluate(AlertRule $rule, Carbon $now): void
    {
        $state = AlertState::forRule($rule);
        $reading = $this->metrics->read($rule->metric, $rule->window_minutes, true);
        $state->last_evaluated_at = $now;
        $state->reading = $reading['status'];

        if ($reading['status'] === MetricReader::UNKNOWN) {
            $state->save();

            return;
        }

        if ($reading['status'] === MetricReader::NOT_APPLICABLE) {
            $state->last_value = null;
            $this->clear($rule, $state, $now, true);
            $state->save();

            return;
        }

        $value = (float) $reading['value'];
        $state->last_value = $value;

        if ($rule->breached($value)) {
            $state->clear_count = 0;

            if ($state->state === AlertState::FIRING) {
                $this->renotify($rule, $state, $now, $value);
            } else {
                $state->breach_count++;
                if ($state->state === AlertState::OK) {
                    $state->state = AlertState::PENDING;
                    $state->since = $now;
                }
                if ($state->breach_count >= max(1, $rule->for_minutes)) {
                    $this->fire($rule, $state, $now, $value);
                }
            }
        } else {
            $this->clear($rule, $state, $now, false, $value);
        }

        $state->save();
    }

    private function fire(AlertRule $rule, AlertState $state, Carbon $now, float $value): void
    {
        $state->state = AlertState::FIRING;
        $state->since = $now;
        $state->clear_count = 0;
        $state->last_notified_at = null;
        $state->last_attempt_at = null;

        $silenced = AlertSilence::covers($rule, $now);
        $this->event($rule, 'fired', $value, $silenced ? 'silenced' : null);

        if (! $silenced) {
            $this->send($rule, $state, $now, 'fired', $value);
        }
    }

    private function clear(AlertRule $rule, AlertState $state, Carbon $now, bool $notApplicable, ?float $value = null): void
    {
        $state->breach_count = 0;

        if ($state->state === AlertState::FIRING) {
            $state->clear_count++;

            if ($notApplicable || $state->clear_count >= self::CLEAR_EVALUATIONS) {
                $silenced = AlertSilence::covers($rule, $now);
                $this->event($rule, 'resolved', $value, $silenced ? 'silenced' : null);

                if (! $silenced) {
                    $this->send($rule, $state, $now, 'resolved', $value);
                }

                $state->state = AlertState::OK;
                $state->since = $now;
                $state->clear_count = 0;
                $state->last_notified_at = null;
                $state->last_attempt_at = null;
            }

            return;
        }

        $state->clear_count = 0;
        if ($state->state !== AlertState::OK) {
            $state->state = AlertState::OK;
            $state->since = $now;
        }
    }

    private function renotify(AlertRule $rule, AlertState $state, Carbon $now, float $value): void
    {
        if (AlertSilence::covers($rule, $now)) {
            return;
        }

        if ($state->last_notified_at === null) {
            $due = $state->last_attempt_at === null || $state->last_attempt_at->diffInMinutes($now, false) >= self::RETRY_MINUTES;
        } else {
            $due = $rule->repeat_minutes > 0 && $state->last_notified_at->diffInMinutes($now, false) >= $rule->repeat_minutes;
        }

        if ($due) {
            $this->send($rule, $state, $now, 'fired', $value);
        }
    }

    private function send(AlertRule $rule, AlertState $state, Carbon $now, string $kind, ?float $value): void
    {
        $channels = AlertChannel::query()->where('enabled', true)->whereIn('id', $rule->channels)->orderBy('id')->get();

        if ($channels->isEmpty()) {
            return;
        }

        $result = $this->notifier->notify($rule, $channels, $this->notifier->message($rule, $kind, $value));
        $state->last_attempt_at = $now;

        if ($result['sent'] > 0) {
            $state->last_notified_at = $now;
        }
    }

    private function event(AlertRule $rule, string $type, ?float $value, ?string $detail = null): void
    {
        AlertEvent::query()->create([
            'rule_id' => $rule->id,
            'rule_name' => $rule->name,
            'type' => $type,
            'severity' => $rule->severity,
            'metric' => $rule->metric,
            'value' => $value,
            'threshold' => $rule->threshold,
            'detail' => $detail,
            'created_at' => now(),
        ]);
    }

    /**
     * A rule that was switched off starts again from ok when it is switched on.
     */
    private function reset(AlertRule $rule): void
    {
        AlertState::query()->where('rule_id', $rule->id)->where('state', '!=', AlertState::OK)->update([
            'state' => AlertState::OK,
            'breach_count' => 0,
            'clear_count' => 0,
            'since' => now(),
            'last_notified_at' => null,
            'last_attempt_at' => null,
        ]);
    }

    private function purge(Carbon $now): int
    {
        $days = max(1, (int) config('studio.alerts.retention_days', 90));
        $cut = $now->copy()->subDays($days);

        AlertSilence::query()->where('until', '<', $cut)->delete();

        return AlertEvent::query()->where('created_at', '<', $cut)->delete();
    }
}
