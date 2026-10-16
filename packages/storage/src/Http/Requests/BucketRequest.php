<?php

namespace SupabaseLaravel\Storage\Http\Requests;

use Closure;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * POST /bucket and PUT /bucket/{id}.
 */
class BucketRequest extends StorageRequest
{
    /**
     * Bucket ids that would collide with the fixed /object/<word>/ routes.
     */
    public const RESERVED_IDS = ['public', 'sign', 'authenticated', 'info', 'list', 'move', 'copy', 'upload', 'render'];

    /**
     * Bucket administration is checked before validation.
     */
    public function authorize(): bool
    {
        return app(StorageAuthorizer::class)->canManageBuckets($this->user());
    }

    protected function failedAuthorization(): void
    {
        throw StorageException::forbidden('Only storage administrators can manage buckets');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'id' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9._-]{0,62}$/', 'not_in:'.implode(',', self::RESERVED_IDS)],
            'name' => [$creating ? 'required_without:id' : 'prohibited', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9._-]{0,62}$/', 'not_in:'.implode(',', self::RESERVED_IDS)],
            'public' => ['sometimes', 'boolean'],
            'allow_member_uploads' => ['sometimes', 'boolean'],
            'file_size_limit' => ['sometimes', 'nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && self::parseSize($value) === null) {
                    $fail('file_size_limit must be a number of bytes or a size such as "5MB"');
                }
            }],
            'allowed_mime_types' => ['sometimes', 'nullable', 'array', 'max:100'],
            'allowed_mime_types.*' => ['string', 'max:255', 'regex:#^([a-z0-9!\#$&^_.+-]+|\*)/([a-z0-9!\#$&^_.+-]+|\*)$#i'],
        ];
    }

    /**
     * Validated attributes ready for the Bucket model.
     *
     * @return array<string, mixed>
     */
    public function bucketAttributes(): array
    {
        $data = $this->validated();
        $attributes = [];

        if (array_key_exists('public', $data)) {
            $attributes['public'] = (bool) $data['public'];
        }

        if (array_key_exists('allow_member_uploads', $data)) {
            $attributes['allow_member_uploads'] = (bool) $data['allow_member_uploads'];
        }

        if (array_key_exists('file_size_limit', $data)) {
            $attributes['file_size_limit'] = $data['file_size_limit'] === null ? null : self::parseSize($data['file_size_limit']);
        }

        if (array_key_exists('allowed_mime_types', $data)) {
            $types = array_values(array_unique(array_map('strtolower', (array) $data['allowed_mime_types'])));
            $attributes['allowed_mime_types'] = $types === [] ? null : $types;
        }

        return $attributes;
    }

    public function bucketId(): string
    {
        return (string) ($this->validated('id') ?: $this->validated('name'));
    }

    public function bucketName(): string
    {
        return (string) ($this->validated('name') ?: $this->validated('id'));
    }

    /**
     * Bytes from 1048576, "1048576", "5MB", "1.5 GB"... null when invalid.
     */
    public static function parseSize(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/^\s*(\d+(?:\.\d+)?)\s*(b|kb|mb|gb)?\s*$/i', $value, $matches) !== 1) {
            return null;
        }

        $multipliers = ['b' => 1, 'kb' => 1024, 'mb' => 1024 ** 2, 'gb' => 1024 ** 3];
        $unit = strtolower($matches[2] ?? 'b');

        return (int) round((float) $matches[1] * $multipliers[$unit === '' ? 'b' : $unit]);
    }
}
