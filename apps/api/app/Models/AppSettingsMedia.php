<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppSettingsMedia extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $table = 'app_settings_media';

    protected $fillable = ['setting_key'];

    public function getUrlFile(Media $media): string
    {
        $collection_name = $media->collection_name;
        $url_app = config('app.url');
        $url = $url_app.'/storage/'.$collection_name.'/'.$media->getPathRelativeToRoot();

        return $url;
    }

    public function registerMediaCollections(): void
    {
        $defaultDisk = config('filesystems.default');

        $this->addMediaCollection('logos')
            ->useDisk($defaultDisk)
            ->acceptsMimeTypes(['image/png', 'image/jpeg', 'image/gif', 'image/webp'])
            // One logo: a new upload replaces the former file.
            ->singleFile();
    }

    public static function getMediaForSetting(string $settingKey): ?Media
    {
        $mediaModel = self::where('setting_key', $settingKey)->first();

        return $mediaModel?->getFirstMedia('logos');
    }

    public static function setMediaForSetting(string $settingKey, $file): Media
    {
        $mediaModel = self::firstOrCreate(['setting_key' => $settingKey]);

        $mediaModel->clearMediaCollection('logos');

        return $mediaModel->addMedia($file)
            ->toMediaCollection('logos');
    }
}
