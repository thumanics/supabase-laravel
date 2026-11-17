<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\DatabaseBackups;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PUT /api/studio/database/remotes/{remote}
 * {name?, enabled?, s3_endpoint?, s3_region?, s3_bucket?, s3_path?,
 *  s3_uri_style?, s3_key_id?, s3_secret?, verify_tls?, retention_full?}
 *
 * One remote (S3-compatible) storage of the backups. The values end up in
 * the pgBackRest configuration of the companion: each one is held to the
 * shape it has there (no scheme, no space, no line break). A field left out
 * keeps what is stored, an empty secret keeps the stored one. A name is
 * used once, and so is an endpoint + bucket + path.
 *
 * StoreBackupRemoteRequest (POST) holds the same rules for a new storage,
 * where the name, the S3 fields and the secret are needed.
 */
class UpdateBackupRemoteRequest extends FormRequest
{
    public const URI_STYLES = ['host', 'path'];

    private const NAME = '/\A[^\x00-\x1F\x7F]+\z/u';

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

    /** A new storage: the name, the S3 fields and the secret are needed. */
    protected function creating(): bool
    {
        return false;
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['name', 's3_endpoint', 's3_region', 's3_bucket', 's3_path', 's3_key_id'] as $key) {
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
        $needed = $this->creating() ? ['required'] : ['sometimes', 'required'];
        $optional = ['sometimes', 'required'];

        return [
            'name' => [...$needed, 'string', 'max:80', 'regex:'.self::NAME, Rule::unique('backup_remotes', 'name')->ignore($this->remoteId())],
            'enabled' => [...$optional, 'boolean'],
            's3_endpoint' => [...$needed, 'string', 'max:260', 'regex:'.self::HOST, $this->validPort()],
            's3_region' => [...$needed, 'string', 'regex:'.self::REGION],
            's3_bucket' => [...$needed, 'string', 'regex:'.self::BUCKET],
            's3_path' => [...$optional, 'string', 'regex:'.self::PATH],
            's3_uri_style' => [...$optional, Rule::in(self::URI_STYLES)],
            's3_key_id' => [...$needed, 'string', 'max:255', 'regex:'.self::KEY_ID],
            's3_secret' => [$this->creating() ? 'required' : 'nullable', 'string', 'max:1024', 'regex:'.self::SECRET],
            'verify_tls' => [...$optional, 'boolean'],
            'retention_full' => [...$optional, 'integer', 'between:1,30'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => __('studio.backup_remote_name'),
            'name.unique' => __('studio.backup_remote_name_taken'),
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
     * Two storages may not be the same place: the endpoint, the bucket and
     * the path as they will be stored are compared with the other rows.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['s3_endpoint', 's3_bucket', 's3_path'])) {
                    return;
                }

                $backups = app(DatabaseBackups::class);
                $id = $this->remoteId();
                $stored = $id === null ? ['s3_path' => '/pgbackrest'] : $backups->findRemote($id);

                if ($stored === null) {
                    return;
                }

                $target = [];

                foreach (['s3_endpoint', 's3_bucket', 's3_path'] as $key) {
                    $target[$key] = (string) ($this->has($key) ? $this->input($key) : ($stored[$key] ?? ''));
                }

                if ($backups->remoteTargetTaken($target['s3_endpoint'], $target['s3_bucket'], $target['s3_path'], $id)) {
                    $validator->errors()->add('s3_bucket', __('studio.backup_remote_duplicate'));
                }
            },
        ];
    }

    /**
     * The columns to write, without the secret. A field left out keeps
     * what is stored (or, for a new storage, takes its default).
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $settings = [];

        foreach (['name', 's3_endpoint', 's3_region', 's3_bucket', 's3_path', 's3_uri_style', 's3_key_id'] as $key) {
            if ($this->has($key)) {
                $settings[$key] = (string) $this->validated($key);
            }
        }
        if (isset($settings['s3_endpoint'])) {
            $settings['s3_endpoint'] = strtolower($settings['s3_endpoint']);
        }
        foreach (['enabled', 'verify_tls'] as $key) {
            if ($this->has($key)) {
                $settings[$key] = $this->boolean($key);
            }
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

    /** The storage being changed; null for a new one. */
    protected function remoteId(): ?int
    {
        $id = $this->route('remote');

        return $this->creating() || ! is_numeric($id) ? null : (int) $id;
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
