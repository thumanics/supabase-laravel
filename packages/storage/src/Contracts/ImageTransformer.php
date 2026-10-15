<?php

namespace SupabaseLaravel\Storage\Contracts;

use SupabaseLaravel\Storage\Image\TransformedImage;
use SupabaseLaravel\Storage\Image\TransformOptions;

/**
 * Resizes images on download (?width=&height=&resize=&quality=).
 *
 * Implementations receive a local copy of the source and must return a new
 * local file (the caller deletes it once streamed). Bind your own (Intervention,
 * imgproxy sidecar...) through `supabase-storage.image_transformation.transformer`.
 */
interface ImageTransformer
{
    public function supports(string $mimeType): bool;

    public function transform(string $sourcePath, string $mimeType, TransformOptions $options): TransformedImage;
}
