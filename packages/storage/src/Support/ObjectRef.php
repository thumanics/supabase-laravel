<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

/**
 * Reference to a storage object as the Formly `file` field of apps/web sends
 * it in its `storage` mode: `{bucket, path, name?, size?, type?}`. Only
 * `bucket` and `path` identify the object; the rest is display data copied
 * from the upload and never trusted by the API (the object's own metadata
 * wins).
 */
final class ObjectRef
{
    public function __construct(
        public readonly string $bucket,
        public readonly string $path,
        public readonly ?string $name = null,
        public readonly ?int $size = null,
        public readonly ?string $type = null,
    ) {}

    /**
     * Builds a reference from client input; null when the shape is wrong.
     */
    public static function tryFrom(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (! is_array($value)) {
            return null;
        }

        $bucket = $value['bucket'] ?? null;
        $path = $value['path'] ?? null;

        if (! is_string($bucket) || $bucket === '' || ! is_string($path) || $path === '') {
            return null;
        }

        $name = $value['name'] ?? null;
        $size = $value['size'] ?? null;
        $type = $value['type'] ?? null;

        if (($name !== null && ! is_string($name)) || ($type !== null && ! is_string($type))) {
            return null;
        }

        if ($size !== null && ! is_int($size) && ! (is_string($size) && ctype_digit($size))) {
            return null;
        }

        return new self($bucket, $path, $name, $size === null ? null : (int) $size, $type);
    }

    /**
     * Whether the value looks like a reference (an array with a `bucket` and
     * a `path`), used to tell a reference from an uploaded file.
     */
    public static function looksLike(mixed $value): bool
    {
        return is_array($value) && array_key_exists('bucket', $value) && array_key_exists('path', $value);
    }

    /**
     * `bucket/path`: the string stored in a plain column next to the link.
     */
    public function key(): string
    {
        return $this->bucket.'/'.$this->path;
    }

    /**
     * @return array{bucket: string, path: string, name: string|null, size: int|null, type: string|null}
     */
    public function toArray(): array
    {
        return [
            'bucket' => $this->bucket,
            'path' => $this->path,
            'name' => $this->name,
            'size' => $this->size,
            'type' => $this->type,
        ];
    }
}
