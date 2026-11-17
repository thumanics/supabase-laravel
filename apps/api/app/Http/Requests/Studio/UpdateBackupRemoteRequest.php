<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\DatabaseBackups;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT /api/studio/database/remote
 * {enabled, s3_endpoint, s3_region, s3_bucket, s3_path?, s3_uri_style?,
 *  s3_key_id, s3_secret?, verify_tls?, retention_full?}
 *
 * The S3-compatible repository of the backups. The values end up in the
 * pgBackRest configuration of the companion: each one is held to the shape
 * it has there (no scheme, no space, no line break). Switched on, every S3
 * field is needed, and a secret: the one sent or the one already stored.
 */
class UpdateBackupRemoteRequest extends FormRequest
{
    public const URI_STYLES = ['host', 'path'];

    private const HOST = '/\A(?=.{1,253}(?::\d{1,5})?\z)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:\d{1,5})?\z/i';

    private const BUCKET = '/\A(?!\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\z)(?!.*\.\.)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/';

    private const REGION = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,62}\z/';

    private const PATH = '/\A(?!.*\.\.)(?!.*\/\/)\/[A-Za-z0-9._\/-]{0,254}\z/';

    private const KEY_ID = '/\A[\x21-\x7E]+\z/';

    private const SECRET = '/\A[^\x00-\x1F\x7F]+\z/';

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['s3_endpoint', 's3_region', 's3_bucket', 's3_path', 's3_key_id'] as $key) {
            if (is_string($this->input($key))) {
                $trimmed[$key] = trim($this->input($key));
            }
        }

        $this->merge($trimmed);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = Rule::requiredIf(fn (): bool => $this->boolean('enabled'));

        return [
            'enabled' => ['required', 'boolean'],
            's3_endpoint' => [$needed, 'nullable', 'string', 'max:260', 'regex:'.self::HOST, $this->validPort()],
            's3_region' => [$needed, 'nullable', 'string', 'regex:'.self::REGION],
            's3_bucket' => [$needed, 'nullable', 'string', 'regex:'.self::BUCKET],
            's3_path' => ['sometimes', 'required', 'string', 'regex:'.self::PATH],
            's3_uri_style' => ['sometimes', 'required', Rule::in(self::URI_STYLES)],
            's3_key_id' => [$needed, 'nullable', 'string', 'max:255', 'regex:'.self::KEY_ID],
            's3_secret' => [
                Rule::requiredIf(fn (): bool => $this->boolean('enabled') && ! app(DatabaseBackups::class)->hasStoredSecret()),
                'nullable', 'string', 'max:1024', 'regex:'.self::SECRET,
            ],
            'verify_tls' => ['sometimes', 'required', 'boolean'],
            'retention_full' => ['sometimes', 'required', 'integer', 'between:1,30'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            's3_endpoint.regex' => __('studio.backup_remote_endpoint'),
            's3_region.regex' => __('studio.backup_remote_region'),
            's3_bucket.regex' => __('studio.backup_remote_bucket'),
            's3_path.regex' => __('studio.backup_remote_path'),
            's3_key_id.regex' => __('studio.backup_remote_key_id'),
            's3_secret.regex' => __('studio.backup_remote_secret'),
            's3_secret.required' => __('studio.backup_remote_secret_required'),
        ];
    }

    /**
     * The columns to write, without the secret. A field left out keeps
     * what is stored.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $settings = ['enabled' => $this->boolean('enabled')];

        foreach (['s3_endpoint', 's3_region', 's3_bucket', 's3_key_id'] as $key) {
            if ($this->has($key)) {
                $settings[$key] = blank($this->validated($key)) ? null : (string) $this->validated($key);
            }
        }
        if ($this->has('s3_endpoint') && $settings['s3_endpoint'] !== null) {
            $settings['s3_endpoint'] = strtolower($settings['s3_endpoint']);
        }
        foreach (['s3_path', 's3_uri_style'] as $key) {
            if ($this->has($key)) {
                $settings[$key] = (string) $this->validated($key);
            }
        }
        if ($this->has('verify_tls')) {
            $settings['verify_tls'] = $this->boolean('verify_tls');
        }
        if ($this->has('retention_full')) {
            $settings['retention_full'] = (int) $this->validated('retention_full');
        }

        return $settings;
    }

    /** The new secret, or null to keep the stored one. */
    public function secret(): ?string
    {
        $secret = $this->validated('s3_secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private function validPort(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $port = str_contains((string) $value, ':') ? (int) substr((string) $value, strrpos((string) $value, ':') + 1) : null;

            if ($port !== null && ($port < 1 || $port > 65535)) {
                $fail(__('studio.backup_remote_endpoint'));
            }
        };
    }
}
