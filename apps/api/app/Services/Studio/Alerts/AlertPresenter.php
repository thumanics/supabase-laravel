<?php

declare(strict_types=1);

namespace App\Services\Studio\Alerts;

use App\Models\AlertChannel;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\AlertSilence;
use App\Models\AlertState;
use App\Services\Studio\DatabaseProbe;

/**
 * The JSON of the alert screens. A channel never carries a secret, only the
 * names of those that are set; the text of an event is scrubbed (the
 * database may be SQL_ASCII).
 */
final class AlertPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function rule(AlertRule $rule, ?AlertState $state = null, bool $silenced = false): array
    {
        $state ??= $rule->state()->first();
        $display = match (true) {
            ! $rule->enabled => 'disabled',
            $state === null => 'ok',
            $state->state === AlertState::FIRING => 'firing',
            $state->reading !== 'value' => $state->reading,
            default => $state->state,
        };

        return [
            'id' => $rule->id,
            'name' => DatabaseProbe::clean($rule->name),
            'enabled' => $rule->enabled,
            'metric' => $rule->metric,
            'unit' => MetricCatalogue::all()[$rule->metric]['unit'] ?? '',
            'comparator' => $rule->comparator,
            'threshold' => $rule->threshold,
            'window_minutes' => $rule->window_minutes,
            'for_minutes' => $rule->for_minutes,
            'severity' => $rule->severity,
            'channels' => array_map('intval', $rule->channels),
            'repeat_minutes' => $rule->repeat_minutes,
            'notes' => DatabaseProbe::clean($rule->notes),
            'silenced' => $silenced,
            'status' => [
                'display' => $display,
                'state' => $state === null ? AlertState::OK : $state->state,
                'reading' => $state === null ? 'value' : $state->reading,
                'since' => $state?->since?->toIso8601String(),
                'last_value' => $state?->last_value,
                'last_evaluated_at' => $state?->last_evaluated_at?->toIso8601String(),
                'last_notified_at' => $state?->last_notified_at?->toIso8601String(),
            ],
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function channel(AlertChannel $channel): array
    {
        return [
            'id' => $channel->id,
            'name' => DatabaseProbe::clean($channel->name),
            'type' => $channel->type,
            'enabled' => $channel->enabled,
            'settings' => $channel->settings,
            'secrets_configured' => $channel->configuredSecrets(),
            'last_test_at' => $channel->last_test_at?->toIso8601String(),
            'last_test_ok' => $channel->last_test_ok,
            'last_error' => DatabaseProbe::clean($channel->last_error),
            'created_at' => $channel->created_at?->toIso8601String(),
            'updated_at' => $channel->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function silence(AlertSilence $silence): array
    {
        return [
            'id' => $silence->id,
            'rule_id' => $silence->rule_id,
            'until' => $silence->until->toIso8601String(),
            'reason' => DatabaseProbe::clean($silence->reason),
            'created_at' => $silence->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function event(AlertEvent $event): array
    {
        return [
            'id' => $event->id,
            'rule_id' => $event->rule_id,
            'rule_name' => DatabaseProbe::clean($event->rule_name),
            'type' => $event->type,
            'severity' => $event->severity,
            'metric' => $event->metric,
            'value' => $event->value,
            'threshold' => $event->threshold,
            'channel_id' => $event->channel_id,
            'channel_name' => DatabaseProbe::clean($event->channel_name),
            'detail' => DatabaseProbe::clean($event->detail),
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }
}
