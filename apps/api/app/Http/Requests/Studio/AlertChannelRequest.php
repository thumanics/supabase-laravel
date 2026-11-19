<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\AlertChannel;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/alerts/channels and PUT /api/studio/alerts/channels/{channel}
 *
 * {name, type, enabled, settings{...}, secrets{...}, clear_secrets[]}. On an
 * update every field is optional (type cannot change): `settings` are merged
 * into the stored ones, a secret that is absent or empty is kept.
 *
 * Settings by type: email {recipients[]}; sms {phones[]}; webhook {preset,
 * header_name}; in_app {}. Secrets: webhook url (required: the address is
 * where a token usually sits, so it is encrypted and never returned) and
 * header_value. The URL is checked by DestinationGuard (scheme, credentials,
 * every resolved address).
 */
class AlertChannelRequest extends FormRequest
{
    public const SETTINGS = [
        'email' => ['recipients'],
        'sms' => ['phones'],
        'webhook' => ['preset', 'header_name'],
        'in_app' => [],
    ];

    public const SECRETS = [
        'email' => [],
        'sms' => [],
        'webhook' => ['url', 'header_value'],
        'in_app' => [],
    ];

    public function authorize(): bool
    {
        return true;
    }

    private function channel(): ?AlertChannel
    {
        $channel = $this->route('channel');

        return $channel instanceof AlertChannel ? $channel : ($channel === null ? null : AlertChannel::query()->find((int) $channel));
    }

    private function typeOf(?AlertChannel $channel): string
    {
        return $channel === null ? (string) $this->input('type') : $channel->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $existing = $this->channel();
        $presence = $existing === null ? 'required' : 'sometimes';
        $secret = ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n]/'];

        return [
            'name' => [$presence, 'string', 'min:1', 'max:80', 'not_regex:/[\r\n]/', Rule::unique('alert_channels', 'name')->ignore($existing?->id)],
            'type' => [$existing === null ? 'required' : 'prohibited', Rule::in(AlertChannel::TYPES)],
            'enabled' => ['sometimes', 'boolean'],
            'settings' => ['sometimes', 'array'],
            'settings.recipients' => ['nullable', 'array', 'max:20'],
            'settings.recipients.*' => ['string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
            'settings.phones' => ['nullable', 'array', 'max:10'],
            'settings.phones.*' => ['string', 'regex:/^\+[1-9][0-9]{6,14}$/', 'distinct'],
            'settings.preset' => ['nullable', Rule::in(AlertChannel::PRESETS)],
            'settings.header_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'secrets' => ['sometimes', 'array'],
            'secrets.url' => ['nullable', 'string', 'max:2048', 'not_regex:/\s/'],
            'secrets.header_value' => $secret,
            'clear_secrets' => ['sometimes', 'array'],
            'clear_secrets.*' => ['string', Rule::in(['header_value'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => __('alerts.channel_name_taken'),
            'name.not_regex' => __('alerts.no_line_break'),
            'type.prohibited' => __('alerts.channel_type_fixed'),
            'settings.phones.*.regex' => __('alerts.phone_invalid'),
            'settings.header_name.regex' => __('alerts.header_name'),
            'settings.recipients.*.email' => __('alerts.recipient_invalid'),
        ];
    }

    public function after(): array
    {
        return [fn (ValidatorContract $validator) => $this->checkType($validator)];
    }

    private function checkType(ValidatorContract $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $existing = $this->channel();
        $settings = $this->mergedSettings($existing);
        $secrets = $this->mergedSecrets($existing);
        $problems = [];

        switch ($this->typeOf($existing)) {
            case 'email':
                if (($settings['recipients'] ?? []) === []) {
                    $problems['settings.recipients'] = __('alerts.recipients_required');
                }
                break;
            case 'sms':
                if (($settings['phones'] ?? []) === []) {
                    $problems['settings.phones'] = __('alerts.phones_required');
                }
                break;
            case 'webhook':
                $problems = $this->webhookProblems($settings, $secrets);
                break;
        }

        foreach ($problems as $key => $message) {
            $validator->errors()->add($key, $message);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function webhookProblems(array $settings, array $secrets): array
    {
        $problems = [];
        $url = $secrets['url'] ?? '';

        if ($url === '') {
            $problems['secrets.url'] = __('alerts.url_required');
        } else {
            try {
                app(DestinationGuard::class)->check($url);
            } catch (UnsafeDestination $e) {
                $problems['secrets.url'] = __('alerts.url_'.$e->reason);
            }
        }

        if (($settings['header_name'] ?? '') !== '' && ($secrets['header_value'] ?? '') === '') {
            $problems['secrets.header_value'] = __('alerts.secret_required');
        }

        return $problems;
    }

    /**
     * The host of the webhook, the only part of its address that may be shown.
     */
    public static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function mergedSettings(?AlertChannel $existing = null): array
    {
        $existing ??= $this->channel();
        $type = $this->typeOf($existing);
        $allowed = self::SETTINGS[$type] ?? [];
        $merged = array_merge($existing === null ? [] : $existing->settings, (array) $this->input('settings', []));
        $merged = array_intersect_key($merged, array_flip($allowed));

        foreach (['recipients', 'phones'] as $list) {
            if (isset($merged[$list])) {
                $merged[$list] = array_values(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), (array) $merged[$list]), static fn (string $v): bool => $v !== ''));
            }
        }

        if ($type === 'webhook') {
            $merged['preset'] = (string) ($merged['preset'] ?? '') === '' ? 'generic' : $merged['preset'];
        }

        return array_filter($merged, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, string>
     */
    public function mergedSecrets(?AlertChannel $existing = null): array
    {
        $existing ??= $this->channel();
        $type = $this->typeOf($existing);
        $secrets = $existing?->secretValues() ?? [];

        // A webhook moved to another URL never inherits the stored header
        // value: it must be typed again (webhookProblems() requires it as long
        // as a header name is set), like the log drains.
        $newUrl = $this->input('secrets.url');
        if ($existing !== null && is_string($newUrl) && trim($newUrl) !== ''
            && rtrim(trim($newUrl), '/') !== rtrim((string) ($secrets['url'] ?? ''), '/')) {
            unset($secrets['header_value']);
        }

        foreach ((array) $this->input('clear_secrets', []) as $name) {
            unset($secrets[(string) $name]);
        }

        foreach ((array) $this->input('secrets', []) as $name => $value) {
            if (is_string($value) && $value !== '') {
                $secrets[(string) $name] = trim($value);
            }
        }

        $secrets = array_intersect_key($secrets, array_flip(self::SECRETS[$type] ?? []));

        if (($this->mergedSettings($existing)['header_name'] ?? '') === '') {
            unset($secrets['header_value']);
        }

        return $secrets;
    }
}
