<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\AlertChannelRequest;
use App\Models\AlertChannel;
use App\Models\AlertRule;
use App\Services\Studio\Alerts\AlertNotifier;
use App\Services\Studio\Alerts\AlertPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Studio > Alerts, the channels (/api/studio/alerts/channels).
 *
 * Secrets (the webhook URL and its header value) are encrypted with the
 * application key, never returned, and never written to the activity log:
 * only the names of the secrets that were set or removed are. The webhook
 * URL is kept whole and encrypted (instead of refusing a query string as the
 * log drains do) because the addresses of Teams and Power Automate carry a
 * signature there; only its host is shown.
 */
class AlertChannelsController extends Controller
{
    public function __construct(private readonly AlertNotifier $notifier) {}

    public function store(AlertChannelRequest $request): JsonResponse
    {
        $channel = new AlertChannel;
        $channel->name = trim((string) $request->input('name'));
        $channel->type = (string) $request->input('type');
        $channel->enabled = $request->boolean('enabled', true);
        $this->storeValues($channel, $request);
        $channel->save();

        $this->record($request, 'alert_channel.created', $channel, ['secrets_set' => $channel->configuredSecrets()]);

        return new JsonResponse(['data' => AlertPresenter::channel($channel)], 201);
    }

    public function update(AlertChannelRequest $request, AlertChannel $channel): JsonResponse
    {
        $previous = array_keys($channel->secretValues());

        if ($request->has('name')) {
            $channel->name = trim((string) $request->input('name'));
        }
        if ($request->has('enabled')) {
            $channel->enabled = $request->boolean('enabled');
        }
        $this->storeValues($channel, $request);
        $channel->save();

        $this->record($request, 'alert_channel.updated', $channel, [
            'secrets_set' => array_values(array_diff($channel->configuredSecrets(), $previous)),
            'secrets_removed' => array_values(array_diff($previous, $channel->configuredSecrets())),
        ]);

        return new JsonResponse(['data' => AlertPresenter::channel($channel)]);
    }

    public function destroy(Request $request, AlertChannel $channel): Response
    {
        $this->record($request, 'alert_channel.deleted', $channel);

        foreach (AlertRule::query()->get() as $rule) {
            if (in_array($channel->id, array_map('intval', $rule->channels), true)) {
                $rule->channels = array_values(array_diff(array_map('intval', $rule->channels), [$channel->id]));
                $rule->save();
            }
        }

        $channel->delete();

        return response()->noContent();
    }

    public function test(Request $request, AlertChannel $channel): JsonResponse
    {
        $result = $this->notifier->test($channel);

        $channel->forceFill([
            'last_test_at' => now(),
            'last_test_ok' => $result['ok'],
            'last_error' => $result['ok'] ? null : $result['message'],
        ])->save();

        $this->record($request, 'alert_channel.tested', $channel, ['ok' => $result['ok'], 'result' => $result['ok'] ? 'ok' : $result['message']]);

        return new JsonResponse(['data' => $result]);
    }

    private function storeValues(AlertChannel $channel, AlertChannelRequest $request): void
    {
        $settings = $request->mergedSettings($channel->exists ? $channel : null);
        $secrets = $request->mergedSecrets($channel->exists ? $channel : null);

        if ($channel->type === 'webhook' && isset($secrets['url'])) {
            $settings['host'] = AlertChannelRequest::hostOf($secrets['url']);
        }

        $channel->settings = $settings;
        $channel->setSecretValues($secrets);
        $channel->updated_by = $request->user()?->getAuthIdentifier();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(Request $request, string $event, AlertChannel $channel, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'channel' => $channel->id,
                'name' => $channel->name,
                'type' => $channel->type,
                'enabled' => $channel->enabled,
                'recipients' => count((array) ($channel->settings['recipients'] ?? [])),
                'phones' => count((array) ($channel->settings['phones'] ?? [])),
                'host' => $channel->settings['host'] ?? null,
                'ip' => $request->ip(),
            ] + $extra)
            ->log('studio alerts');
    }
}
