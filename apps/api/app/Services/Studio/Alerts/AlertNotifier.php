<?php

declare(strict_types=1);

namespace App\Services\Studio\Alerts;

use App\Mail\AlertMail;
use App\Models\AlertChannel;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\PurposeAwareSmsSender;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use Throwable;

/**
 * Delivers an alert message to the channels of a rule and records the
 * outcome of each one in the history. A channel that fails never stops the
 * others and nothing is thrown out of notify().
 *
 * - email: queued on the `mail` queue (sent at once for a test);
 * - webhook: JSON shaped by the preset (generic, Slack, Teams, Discord); the
 *   URL is a secret (kept encrypted), checked by DestinationGuard at every
 *   call, the validated address is pinned, redirects are never followed;
 * - sms: through the SmsSender of the application (SmsDispatcher: logged,
 *   queued, retried, in the provider order; purpose `alert`);
 * - in_app: a database + broadcast notification for each administrator.
 *
 * @phpstan-type Message array{kind: string, rule: string, rule_id: int|null, severity: string, metric: string, metric_label: string, value: float|null, threshold: float|null, comparator: string, unit: string, window: int, at: string, title: string, text: string}
 */
class AlertNotifier
{
    public function __construct(private readonly DestinationGuard $guard) {}

    /**
     * @return Message
     */
    public function message(AlertRule $rule, string $kind, ?float $value): array
    {
        $unit = MetricCatalogue::all()[$rule->metric]['unit'] ?? '';
        $label = $this->metricLabel($rule->metric);
        $params = [
            'rule' => $rule->name,
            'severity' => Str::upper($rule->severity),
            'metric' => $label,
            'value' => $this->number($value).$this->suffix($unit),
            'comparator' => $rule->comparator,
            'threshold' => $this->number($rule->threshold).$this->suffix($unit),
            'window' => $rule->window_minutes,
        ];

        return [
            'kind' => $kind,
            'rule' => $rule->name,
            'rule_id' => $rule->id,
            'severity' => $rule->severity,
            'metric' => $rule->metric,
            'metric_label' => $label,
            'value' => $value,
            'threshold' => $rule->threshold,
            'comparator' => $rule->comparator,
            'unit' => $unit,
            'window' => $rule->window_minutes,
            'at' => now()->toIso8601String(),
            'title' => (string) __('alerts.title_'.$kind, $params),
            'text' => (string) __('alerts.text_'.$kind, $params),
        ];
    }

    /**
     * @return Message
     */
    public function testMessage(): array
    {
        return [
            'kind' => 'test',
            'rule' => (string) __('alerts.test_rule'),
            'rule_id' => null,
            'severity' => 'info',
            'metric' => 'test',
            'metric_label' => (string) __('alerts.test_rule'),
            'value' => null,
            'threshold' => null,
            'comparator' => '>',
            'unit' => '',
            'window' => 0,
            'at' => now()->toIso8601String(),
            'title' => (string) __('alerts.title_test'),
            'text' => (string) __('alerts.text_test'),
        ];
    }

    /**
     * Sends `$message` to the channels and records `notified` / `notify_failed`.
     *
     * @param  iterable<AlertChannel>  $channels
     * @param  Message  $message
     * @return array{sent: int, failed: int}
     */
    public function notify(AlertRule $rule, iterable $channels, array $message): array
    {
        $sent = 0;
        $failed = 0;

        foreach ($channels as $channel) {
            try {
                $this->deliver($channel, $message, false);
                $sent++;
                $this->record($rule, $channel, 'notified', $message, $message['kind']);
            } catch (Throwable $e) {
                $failed++;
                $this->record($rule, $channel, 'notify_failed', $message, $this->failure($channel, $e));
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * "Send a test": at once (an e-mail is not queued), returns the outcome.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(AlertChannel $channel): array
    {
        try {
            $this->deliver($channel, $this->testMessage(), true);

            return ['ok' => true, 'message' => 'ok'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $this->failure($channel, $e)];
        }
    }

    /**
     * @param  Message  $message
     *
     * @throws Throwable
     */
    private function deliver(AlertChannel $channel, array $message, bool $now): void
    {
        match ($channel->type) {
            'email' => $this->email($channel, $message, $now),
            'webhook' => $this->webhook($channel, $message),
            'sms' => $this->sms($channel, $message),
            default => $this->inApp($message),
        };
    }

    /**
     * @param  Message  $message
     */
    private function email(AlertChannel $channel, array $message, bool $now): void
    {
        $recipients = array_values(array_filter((array) ($channel->settings['recipients'] ?? []), 'is_string'));

        if ($recipients === []) {
            throw new RuntimeException('No recipient.');
        }

        $mail = new AlertMail($message);

        if ($now) {
            Mail::to($recipients)->send($mail);
        } else {
            Mail::to($recipients)->queue($mail);
        }
    }

    /**
     * @param  Message  $message
     */
    private function sms(AlertChannel $channel, array $message): void
    {
        $phones = array_values(array_filter((array) ($channel->settings['phones'] ?? []), 'is_string'));

        if ($phones === []) {
            throw new RuntimeException('No phone number.');
        }

        $text = Str::limit('['.Str::upper($message['kind'] === 'test' ? 'test' : $message['severity']).'] '.$message['text'], 300, '…');
        $sender = $this->smsSender();
        $failures = 0;

        foreach ($phones as $phone) {
            try {
                if ($sender instanceof PurposeAwareSmsSender) {
                    $sender->sendFor('alert', $phone, $text);
                } else {
                    $sender->send($phone, $text);
                }
            } catch (Throwable) {
                $failures++;
            }
        }

        if ($failures > 0) {
            throw new RuntimeException("SMS failed for {$failures} of ".count($phones).' number(s).');
        }
    }

    private function smsSender(): SmsSender
    {
        return app(SmsSender::class);
    }

    /**
     * @param  Message  $message
     */
    private function inApp(array $message): void
    {
        $admins = User::query()->role('admin')->where('is_blocked', false)->get();

        foreach ($admins as $admin) {
            $admin->notify(new UserSpecificNotification($admin, [
                'notification_type' => 'alert',
                'message' => $message['title'].' - '.$message['text'],
                'rule' => $message['rule_id'],
                'severity' => $message['severity'],
            ]));
        }
    }

    /**
     * @param  Message  $message
     */
    private function webhook(AlertChannel $channel, array $message): void
    {
        $secrets = $channel->secretValues();
        $url = $secrets['url'] ?? '';

        try {
            $checked = $this->guard->check($url);
        } catch (UnsafeDestination $e) {
            throw new RuntimeException('The destination is refused ('.$e->reason.').');
        }

        $timeout = max(1, (int) config('studio.alerts.timeout', 5));
        $options = ['allow_redirects' => false];

        if (($pin = $this->guard->pinnedAddress($checked)) !== null && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => $pin];
        }

        $request = Http::timeout($timeout)->connectTimeout($timeout)->withoutRedirecting()->withOptions($options)->asJson();

        $header = (string) ($channel->settings['header_name'] ?? '');
        if ($header !== '' && ($secrets['header_value'] ?? '') !== '') {
            $request = $request->withHeaders([$header => $secrets['header_value']]);
        }

        try {
            $response = $request->post($url, $this->payload((string) ($channel->settings['preset'] ?? 'generic'), $message));
        } catch (ConnectionException) {
            throw new RuntimeException('Connection failed.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('HTTP '.$response->status().'.');
        }
    }

    /**
     * @param  Message  $m
     * @return array<string, mixed>
     */
    public function payload(string $preset, array $m): array
    {
        $line = $m['title']."\n".$m['text'];

        return match ($preset) {
            'slack' => [
                'text' => $m['title'],
                'attachments' => [['color' => $this->color($m), 'text' => $m['text'], 'ts' => time()]],
            ],
            'discord' => [
                'content' => $m['title'],
                'embeds' => [['title' => Str::limit($m['rule'], 250, ''), 'description' => Str::limit($m['text'], 2000, ''), 'color' => hexdec(ltrim($this->color($m), '#')), 'timestamp' => $m['at']]],
            ],
            'teams' => [
                'type' => 'message',
                'attachments' => [[
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => [
                        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                        'type' => 'AdaptiveCard',
                        'version' => '1.4',
                        'body' => [
                            ['type' => 'TextBlock', 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true, 'text' => $m['title']],
                            ['type' => 'TextBlock', 'wrap' => true, 'text' => $m['text']],
                        ],
                    ],
                ]],
            ],
            default => [
                'event' => $m['kind'],
                'severity' => $m['severity'],
                'rule' => $m['rule'],
                'metric' => $m['metric'],
                'value' => $m['value'],
                'threshold' => $m['threshold'],
                'comparator' => $m['comparator'],
                'unit' => $m['unit'],
                'window_minutes' => $m['window'],
                'title' => $m['title'],
                'text' => $m['text'],
                'summary' => $line,
                'at' => $m['at'],
            ],
        };
    }

    /**
     * @param  Message  $m
     */
    private function color(array $m): string
    {
        return match (true) {
            $m['kind'] === 'resolved' => '#16a34a',
            $m['severity'] === 'critical' => '#dc2626',
            $m['severity'] === 'warning' => '#f59e0b',
            default => '#2563eb',
        };
    }

    /**
     * What is kept of a failure: a short text with every secret of the
     * channel masked (the URL of a webhook is a secret).
     */
    private function failure(AlertChannel $channel, Throwable $e): string
    {
        $text = $e->getMessage();

        foreach ($channel->secretValues() as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        $text = trim((string) preg_replace('/\s+/', ' ', mb_scrub($text, 'UTF-8')));

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200).'…' : $text;
    }

    /**
     * @param  Message  $message
     */
    private function record(AlertRule $rule, AlertChannel $channel, string $type, array $message, string $detail): void
    {
        AlertEvent::query()->create([
            'rule_id' => $rule->id,
            'rule_name' => $rule->name,
            'type' => $type,
            'severity' => $rule->severity,
            'metric' => $rule->metric,
            'value' => $message['value'],
            'threshold' => $rule->threshold,
            'channel_id' => $channel->id,
            'channel_name' => $channel->name,
            'detail' => $detail,
            'created_at' => now(),
        ]);
    }

    private function metricLabel(string $metric): string
    {
        $key = 'alerts.metrics.'.$metric;
        $label = (string) __($key);

        return $label === $key ? $metric : $label;
    }

    private function number(?float $value): string
    {
        return $value === null ? '-' : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function suffix(string $unit): string
    {
        return $unit === '' ? '' : ($unit === '%' ? '%' : ' '.$unit);
    }
}
