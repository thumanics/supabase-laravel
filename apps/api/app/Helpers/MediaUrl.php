<?php

declare(strict_types=1);

namespace App\Helpers;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * The URL a browser opens for a file of the media library: signed for a week
 * where the disk can sign (S3, MinIO: a private bucket stays private), the
 * plain URL of the disk otherwise (a local disk). Computed when the file is
 * shown, never stored: a stored signed URL expires.
 */
final class MediaUrl
{
    public static function of(Media $media): string
    {
        try {
            return $media->getTemporaryUrl(now()->addDays(7));
        } catch (Throwable) {
            return $media->getUrl();
        }
    }
}
