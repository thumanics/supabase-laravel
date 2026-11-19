<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\LogDrain;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\Destinations\SentryDestination;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/log-drains and PUT /api/studio/log-drains/{drain}
 *
 * {name, type, enabled, sources[], min_level, settings{...}, secrets{...},
 *  clear_secrets[]}. On an update every field is optional (type cannot
 * change): `settings` are merged into the stored ones, a secret that is
 * absent or empty is kept, `clear_secrets` removes the named ones.
 *
 * Settings by type: http {url, header_name}; loki {url, auth, username,
 * tenant_id}; sentry {}; s3 {endpoint, region, bucket, path_style}.
 * Secrets by type: http header_value; loki password | token; sentry dsn;
 * s3 key + secret.
 */
class LogDrainRequest extends FormRequest
{
    public const SETTINGS = [
        'http' => ['url', 'header_name'],
        'loki' => ['url', 'auth', 'username', 'tenant_id'],
        'sentry' => [],
        's3' => ['endpoint', 'region', 'bucket', 'path_style'],
    ];

    public const SECRETS = [
        'http' => ['header_value'],
        'loki' => ['password', 'token'],
        'sentry' => ['dsn'],
        's3' => ['key', 'secret'],
    ];

    private const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public function authorize(): bool
    {
        return true;
    }

    private function drain(): ?LogDrain
    {
        $id = $this->route('drain');

        return $id instanceof LogDrain ? $id : ($id === null ? null : LogDrain::query()->find((int) $id));
    }

    private function typeOf(?LogDrain $drain): string
    {
        return $drain === null ? (string) $this->input('type') : $drain->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $existing = $this->drain();
        $presence = $existing === null ? 'required' : 'sometimes';
        $type = $this->typeOf($existing);
        $secret = ['nullable', 'string', 'max:4096', 'not_regex:/[\r\n]/'];

        return [
            'name' => [$presence, 'string', 'min:1', 'max:80', 'not_regex:/[\r\n]/', Rule::unique('log_drains', 'name')->ignore($existing?->id)],
            'type' => [$existing === null ? 'required' : 'prohibited', Rule::in(LogDrain::TYPES)],
            'enabled' => ['sometimes', 'boolean'],
            'sources' => [$presence, 'array', 'min:1'],
            'sources.*' => ['string', Rule::in($type === 'sentry' ? ['application'] : LogDrain::SOURCES), 'distinct'],
            'min_level' => [$presence, 'string', Rule::in($type === 'sentry' ? ['error', 'critical', 'alert', 'emergency'] : self::LEVELS)],
            'settings' => ['sometimes', 'array'],
            'settings.url' => ['nullable', 'string', 'max:2048', 'not_regex:/\s/'],
            'settings.header_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'settings.auth' => ['nullable', Rule::in(['none', 'basic', 'bearer'])],
            'settings.username' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'settings.tenant_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._|-]+$/'],
            'settings.endpoint' => ['nullable', 'string', 'max:2048', 'not_regex:/\s/'],
            'settings.region' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'settings.bucket' => ['nullable', 'string', 'max:63', 'regex:/^(?!\d+\.\d+\.\d+\.\d+$)(?!xn--)(?!sthree-)(?!.*\.\.)(?!.*-s3alias$)(?!.*--ol-s3$)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'],
            'settings.path_style' => ['nullable', 'boolean'],
            'secrets' => ['sometimes', 'array'],
            'secrets.header_value' => $secret,
            'secrets.password' => $secret,
            'secrets.token' => $secret,
            'secrets.dsn' => $secret,
            'secrets.key' => $secret,
            'secrets.secret' => $secret,
            'clear_secrets' => ['sometimes', 'array'],
            'clear_secrets.*' => ['string', Rule::in(array_merge(...array_values(self::SECRETS)))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => __('studio.log_drain_name_taken'),
            'name.not_regex' => __('studio.log_drain_no_line_break'),
            'sources.min' => __('studio.log_drain_sources_required'),
            'sources.*.in' => __('studio.log_drain_source_invalid'),
            'min_level.in' => __('studio.log_drain_level_invalid'),
            'settings.header_name.regex' => __('studio.log_drain_header_name'),
            'settings.tenant_id.regex' => __('studio.log_drain_tenant'),
            'settings.region.regex' => __('studio.log_drain_region'),
            'settings.bucket.regex' => __('studio.log_drain_bucket'),
            'type.prohibited' => __('studio.log_drain_type_fixed'),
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

        $existing = $this->drain();
        $type = $this->typeOf($existing);
        $settings = $this->mergedSettings($existing);
        $secrets = $this->mergedSecrets($existing);

        $problems = match ($type) {
            'http' => $this->httpProblems($settings, $secrets),
            'loki' => $this->lokiProblems($settings, $secrets),
            'sentry' => $this->sentryProblems($secrets),
            default => $this->s3Problems($settings, $secrets),
        };

        foreach ($problems as $key => $message) {
            $validator->errors()->add($key, $message);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function httpProblems(array $settings, array $secrets): array
    {
        $problems = $this->urlProblem('settings.url', (string) ($settings['url'] ?? ''), true);

        if (($settings['header_name'] ?? '') !== '' && ($secrets['header_value'] ?? '') === '') {
            $problems['secrets.header_value'] = __('studio.log_drain_secret_required');
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function lokiProblems(array $settings, array $secrets): array
    {
        $problems = $this->urlProblem('settings.url', (string) ($settings['url'] ?? ''), true);
        $auth = (string) ($settings['auth'] ?? 'none');

        if ($auth === 'basic' && ($settings['username'] ?? '') === '') {
            $problems['settings.username'] = __('studio.log_drain_username_required');
        }
        if ($auth === 'basic' && ($secrets['password'] ?? '') === '') {
            $problems['secrets.password'] = __('studio.log_drain_secret_required');
        }
        if ($auth === 'bearer' && ($secrets['token'] ?? '') === '') {
            $problems['secrets.token'] = __('studio.log_drain_secret_required');
        }

        return $problems;
    }

    /**
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function sentryProblems(array $secrets): array
    {
        $parsed = SentryDestination::parseDsn($secrets['dsn'] ?? '');

        if ($parsed === null) {
            return ['secrets.dsn' => __('studio.log_drain_dsn_invalid')];
        }

        return $this->urlProblem('secrets.dsn', $parsed['url'], true);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private function s3Problems(array $settings, array $secrets): array
    {
        $problems = [];

        foreach (['bucket' => 'log_drain_bucket_required', 'region' => 'log_drain_region_required'] as $key => $message) {
            if (($settings[$key] ?? '') === '') {
                $problems['settings.'.$key] = __('studio.'.$message);
            }
        }
        foreach (['key', 'secret'] as $key) {
            if (($secrets[$key] ?? '') === '') {
                $problems['secrets.'.$key] = __('studio.log_drain_secret_required');
            }
        }

        return $problems + $this->urlProblem('settings.endpoint', (string) ($settings['endpoint'] ?? ''), false);
    }

    /**
     * @return array<string, string>
     */
    private function urlProblem(string $key, string $url, bool $required): array
    {
        if ($url === '') {
            return $required ? [$key => __('studio.log_drain_url_scheme')] : [];
        }

        $parts = parse_url($url);

        if (is_array($parts) && (isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '?') || str_contains($url, '#'))) {
            return [$key => __('studio.log_drain_url_query')];
        }

        try {
            app(DestinationGuard::class)->check($url);
        } catch (UnsafeDestination $e) {
            return [$key => __('studio.log_drain_url_'.$e->reason)];
        }

        return [];
    }

    /**
     * The settings after this request: the stored ones, then the given ones,
     * limited to the keys of the type, empty values removed.
     *
     * @return array<string, mixed>
     */
    public function mergedSettings(?LogDrain $existing = null): array
    {
        $existing ??= $this->drain();
        $type = $this->typeOf($existing);
        $allowed = self::SETTINGS[$type] ?? [];
        $merged = array_merge($existing === null ? [] : $existing->settings, (array) $this->input('settings', []));
        $merged = array_intersect_key($merged, array_flip($allowed));

        if (isset($merged['path_style'])) {
            $merged['path_style'] = filter_var($merged['path_style'], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['url', 'endpoint'] as $key) {
            if (isset($merged[$key]) && is_string($merged[$key])) {
                $merged[$key] = trim($merged[$key]);
            }
        }

        return array_filter($merged, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The secrets after this request (stored ones kept unless cleared or
     * replaced), limited to the names of the type.
     *
     * @return array<string, string>
     */
    public function mergedSecrets(?LogDrain $existing = null): array
    {
        $existing ??= $this->drain();
        $type = $this->typeOf($existing);
        $allowed = self::SECRETS[$type] ?? [];
        $secrets = $existing?->secretValues() ?? [];

        // A new destination never inherits the stored credentials: pointing
        // the drain somewhere else would otherwise send them there. They must
        // be typed again along with the new URL / endpoint.
        if ($existing !== null && $this->destinationChanged($existing)) {
            $secrets = [];
        }

        foreach ((array) $this->input('clear_secrets', []) as $name) {
            unset($secrets[(string) $name]);
        }

        foreach ((array) $this->input('secrets', []) as $name => $value) {
            if (is_string($value) && $value !== '') {
                $secrets[(string) $name] = trim($value);
            }
        }

        $secrets = array_intersect_key($secrets, array_flip($allowed));

        // Only the credentials of the chosen authentication are kept.
        if ($type === 'loki') {
            $auth = (string) ($this->mergedSettings($existing)['auth'] ?? 'none');
            $keep = match ($auth) {
                'basic' => ['password'],
                'bearer' => ['token'],
                default => [],
            };
            $secrets = array_intersect_key($secrets, array_flip($keep));
        }

        return $secrets;
    }

    /**
     * Whether this request moves the drain to another URL or S3 endpoint.
     */
    private function destinationChanged(LogDrain $existing): bool
    {
        $before = $existing->settings;
        $after = $this->mergedSettings($existing);

        foreach (['url', 'endpoint'] as $key) {
            if (rtrim((string) ($before[$key] ?? ''), '/') !== rtrim((string) ($after[$key] ?? ''), '/')) {
                return true;
            }
        }

        return false;
    }
}
