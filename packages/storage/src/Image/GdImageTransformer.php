<?php

namespace SupabaseLaravel\Storage\Image;

use GdImage;
use RuntimeException;
use SupabaseLaravel\Storage\Contracts\ImageTransformer;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Built-in transformer on ext-gd (intervention/image is not a dependency of
 * the API). Keeps the source format unless `TransformOptions::$format` names
 * another one (webp, avif, jpeg, png, gif); an animated GIF that is neither
 * resized nor converted passes through, otherwise its first frame is used
 * (GD does not animate). Refuses sources whose pixel count
 * exceeds `max_source_pixels` before decoding them (decompression bombs).
 */
class GdImageTransformer implements ImageTransformer
{
    private const FORMATS = [
        'image/jpeg' => ['imagecreatefromjpeg', 'imagejpeg'],
        'image/png' => ['imagecreatefrompng', 'imagepng'],
        'image/gif' => ['imagecreatefromgif', 'imagegif'],
        'image/webp' => ['imagecreatefromwebp', 'imagewebp'],
    ];

    private const OUTPUTS = [
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
    ];

    /**
     * Whether this build of GD can encode `$mimeType`.
     */
    public function canEncode(string $mimeType): bool
    {
        return match ($mimeType) {
            'image/avif' => function_exists('imageavif'),
            default => isset(self::FORMATS[$mimeType]) && function_exists(self::FORMATS[$mimeType][1]),
        };
    }

    public function supports(string $mimeType): bool
    {
        $functions = self::FORMATS[$mimeType] ?? null;

        return $functions !== null && function_exists($functions[0]) && function_exists($functions[1]);
    }

    public function transform(string $sourcePath, string $mimeType, TransformOptions $options): TransformedImage
    {
        if (! $this->supports($mimeType)) {
            throw new StorageException(415, 'invalid_mime_type', "Cannot transform {$mimeType}");
        }

        $outputMime = isset(self::OUTPUTS[(string) $options->format]) ? self::OUTPUTS[(string) $options->format] : $mimeType;

        if (! $this->canEncode($outputMime)) {
            throw StorageException::badRequest("The {$options->format} format is not available", 'invalid_transformation');
        }

        $info = @getimagesize($sourcePath);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw StorageException::badRequest('The object is not a valid image', 'invalid_image');
        }

        [$sourceWidth, $sourceHeight] = $info;

        if ($sourceWidth * $sourceHeight > (int) config('supabase-storage.image_transformation.max_source_pixels', 25_000_000)) {
            throw new StorageException(422, 'image_too_large', 'The source image is too large to be transformed');
        }

        if ($mimeType === 'image/gif' && $outputMime === 'image/gif' && $options->width === null && $options->height === null) {
            return $this->passThrough($sourcePath, $outputMime);
        }

        [$create] = self::FORMATS[$mimeType];
        $source = @$create($sourcePath);

        if (! $source instanceof GdImage) {
            throw StorageException::badRequest('The object is not a valid image', 'invalid_image');
        }

        try {
            $target = $this->resize($source, $sourceWidth, $sourceHeight, $options);
        } finally {
            imagedestroy($source);
        }

        $path = tempnam(sys_get_temp_dir(), 'sl-storage-img-');

        if ($path === false) {
            imagedestroy($target);

            throw new RuntimeException('Unable to create a temporary file');
        }

        try {
            $written = match ($outputMime) {
                'image/jpeg' => imagejpeg($this->flatten($target), $path, $options->quality),
                'image/webp' => imagewebp($target, $path, $options->quality),
                'image/avif' => imageavif($target, $path, $options->quality),
                'image/png' => imagepng($target, $path, (int) round((100 - $options->quality) * 9 / 100)),
                default => imagegif($target, $path),
            };
        } finally {
            imagedestroy($target);
        }

        if ($written !== true) {
            @unlink($path);

            throw new RuntimeException('Unable to encode the transformed image');
        }

        return new TransformedImage($path, $outputMime);
    }

    private function passThrough(string $sourcePath, string $mimeType): TransformedImage
    {
        $path = tempnam(sys_get_temp_dir(), 'sl-storage-img-');

        if ($path === false || ! copy($sourcePath, $path)) {
            throw new RuntimeException('Unable to create a temporary file');
        }

        return new TransformedImage($path, $mimeType);
    }

    /**
     * JPEG has no alpha channel: composite the image over white (in place).
     */
    private function flatten(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);

        if ($canvas === false) {
            return $image;
        }

        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);
        imagealphablending($image, true);
        imagecopy($image, $canvas, 0, 0, 0, 0, $width, $height);
        imagedestroy($canvas);

        return $image;
    }

    private function resize(GdImage $source, int $sourceWidth, int $sourceHeight, TransformOptions $options): GdImage
    {
        $ratio = $sourceWidth / $sourceHeight;
        $width = $options->width ?? (int) max(1, round(($options->height ?? $sourceHeight) * $ratio));
        $height = $options->height ?? (int) max(1, round($width / $ratio));

        $srcX = 0;
        $srcY = 0;
        $srcW = $sourceWidth;
        $srcH = $sourceHeight;
        $dstW = $width;
        $dstH = $height;

        if ($options->resize === 'cover') {
            if ($sourceWidth / $width > $sourceHeight / $height) {
                $srcW = (int) round($sourceHeight * $width / $height);
                $srcX = (int) floor(($sourceWidth - $srcW) / 2);
            } else {
                $srcH = (int) round($sourceWidth * $height / $width);
                $srcY = (int) floor(($sourceHeight - $srcH) / 2);
            }
        } elseif ($options->resize === 'contain') {
            $scale = min($width / $sourceWidth, $height / $sourceHeight);
            $dstW = $width = max(1, (int) round($sourceWidth * $scale));
            $dstH = $height = max(1, (int) round($sourceHeight * $scale));
        }

        $target = imagecreatetruecolor($width, $height);

        if ($target === false) {
            throw new RuntimeException('Unable to allocate the target image');
        }

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 0, 0, 0, 127));

        imagecopyresampled($target, $source, 0, 0, $srcX, $srcY, $dstW, $dstH, max(1, $srcW), max(1, $srcH));

        return $target;
    }
}
