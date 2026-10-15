<?php

namespace SupabaseLaravel\Storage\Support;

use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Validation of client-supplied bucket ids and object names.
 *
 * Object bytes are stored under keys derived from a server-generated UUID, so
 * a crafted name can never reach another file on the disk. Names are still
 * checked strictly so that `..`, absolute paths, empty segments, control
 * characters or backslashes never end up in the database or in signed URLs.
 */
final class PathGuard
{
    private const BUCKET_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,62}$/';

    public static function bucketId(string $bucketId): string
    {
        if (preg_match(self::BUCKET_PATTERN, $bucketId) !== 1 || str_contains($bucketId, '..')) {
            throw StorageException::badRequest('Bucket name invalid', 'invalid_bucket_name');
        }

        return $bucketId;
    }

    /**
     * Validate a full object name ("folder/sub/file.png").
     */
    public static function objectName(string $name): string
    {
        $maxLength = (int) config('supabase-storage.max_name_length', 1024);

        if ($name === '' || strlen($name) > $maxLength || ! mb_check_encoding($name, 'UTF-8')) {
            throw StorageException::invalidKey();
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $name) === 1) {
            throw StorageException::invalidKey();
        }

        if (str_starts_with($name, '/') || str_ends_with($name, '/')) {
            throw StorageException::invalidKey();
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || trim($segment) === '') {
                throw StorageException::invalidKey();
            }
        }

        return $name;
    }

    /**
     * Validate a listing prefix and normalise it to "folder/" (or "").
     */
    public static function prefix(?string $prefix): string
    {
        $prefix = trim((string) $prefix);

        if ($prefix === '' || $prefix === '/') {
            return '';
        }

        return self::objectName(rtrim($prefix, '/')).'/';
    }
}
