<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property Media $resource
 * @property string $collection_name
 * @property string $file_name
 * @property int $size
 * @property string $mime_type
 * @property int $model_id
 * @property mixed $model_type
 */
class FileResource extends JsonResource
{
    /**
     * Get the full URL for the file
     */
    private function getUrlFile(): string
    {
        $disk = $this->resource->disk;

        // Si le disk est 'public' ou 'local', utiliser getUrl() au lieu de getTemporaryUrl()
        if (in_array($disk, ['public', 'local'])) {
            return $this->resource->getUrl();
        }

        // Pour S3, MinIO et autres drivers cloud, utiliser getTemporaryUrl()
        try {
            return $this->resource->getTemporaryUrl(
                now()->addMinutes(config('media-library.temporary_url_ttl', 5))
            );
        } catch (\Exception $e) {
            Log::warning('Temporary URL not supported, falling back to getUrl()', [
                'file' => $this->file_name,
                'disk' => $disk,
                'error' => $e->getMessage()
            ]);
            return $this->resource->getUrl();
        }
    }

    /**
     * Get the base attributes for all files
     */
    private function getBaseAttributes(): array
    {
        return [
            'id' => $this->id,
            'filename' => $this->file_name,
            'url' => $this->getUrlFile(),
            'hash' => $this->getCustomProperty('hash'),
            'collection' => $this->collection_name,
            'size' => $this->size,
            'formatted_size' => $this->getFormattedSize(),
            'mime_type' => $this->mime_type,
            'model_id' => $this->model_id,
            'last_modified' => $this->updated_at?->toIso8601String(),
            'custom_properties' => $this->resource->custom_properties,
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->getBaseAttributes();
    }

    /**
     * Get formatted file size
     */
    private function getFormattedSize(): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = $this->size;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return round($size, 2).' '.$units[$unit];
    }
}
