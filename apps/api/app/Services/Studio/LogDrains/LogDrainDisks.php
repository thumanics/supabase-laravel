<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the S3 filesystem of a drain (the Flysystem S3 adapter, through the
 * framework's storage manager). Bound in the container so that tests can
 * swap in a fake disk.
 */
class LogDrainDisks
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function s3(array $config): Filesystem
    {
        return Storage::build($config);
    }
}
