<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One archive of the backup disk: its file name, size in bytes and date.
 */
class BackupArchiveResource extends JsonResource
{
    /**
     * @return array{name: string, size: int, last_modified: string}
     */
    public function toArray(Request $request): array
    {
        /** @var array{name: string, size: int, last_modified: int} $archive */
        $archive = $this->resource;

        return [
            'name' => $archive['name'],
            'size' => $archive['size'],
            'last_modified' => Carbon::createFromTimestamp($archive['last_modified'])->toIso8601String(),
        ];
    }
}
