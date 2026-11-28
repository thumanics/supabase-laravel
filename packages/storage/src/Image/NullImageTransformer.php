<?php

namespace SupabaseLaravel\Storage\Image;

use SupabaseLaravel\Storage\Contracts\ImageTransformer;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Used when no image library is available: transformations are refused.
 */
class NullImageTransformer implements ImageTransformer
{
    public function supports(string $mimeType): bool
    {
        return false;
    }

    public function canEncode(string $mimeType): bool
    {
        return false;
    }

    public function transform(string $sourcePath, string $mimeType, TransformOptions $options): TransformedImage
    {
        throw new StorageException(501, 'not_implemented', 'Image transformation is not available');
    }
}
