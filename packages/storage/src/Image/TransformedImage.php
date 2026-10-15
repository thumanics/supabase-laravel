<?php

namespace SupabaseLaravel\Storage\Image;

final class TransformedImage
{
    public function __construct(
        public readonly string $path,
        public readonly string $mimeType,
    ) {}
}
