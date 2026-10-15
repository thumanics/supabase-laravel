<?php

namespace SupabaseLaravel\Storage\Image;

use Illuminate\Http\Request;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Supabase transformation parameters: width, height, resize (cover | contain
 * | fill) and quality (20-100).
 */
final class TransformOptions
{
    public const RESIZE_MODES = ['cover', 'contain', 'fill'];

    public function __construct(
        public readonly ?int $width,
        public readonly ?int $height,
        public readonly string $resize,
        public readonly int $quality,
    ) {}

    /**
     * Options from the query string, or null when no transformation is asked.
     */
    public static function fromRequest(Request $request, bool $force = false): ?self
    {
        $keys = ['width', 'height', 'resize', 'quality'];

        if (! $force && ! $request->hasAny($keys)) {
            return null;
        }

        return self::fromArray($request->only($keys));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input): self
    {
        $max = (int) config('supabase-storage.image_transformation.max_dimension', 2500);

        $dimension = static function (mixed $value, string $field) use ($max): ?int {
            if ($value === null || $value === '') {
                return null;
            }

            if (! is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > $max) {
                throw StorageException::badRequest("{$field} must be an integer between 1 and {$max}", 'invalid_transformation');
            }

            return (int) $value;
        };

        $resize = strtolower((string) ($input['resize'] ?? 'cover'));

        if (! in_array($resize, self::RESIZE_MODES, true)) {
            throw StorageException::badRequest('resize must be one of cover, contain, fill', 'invalid_transformation');
        }

        $quality = $input['quality'] ?? config('supabase-storage.image_transformation.default_quality', 80);

        if (! is_numeric($quality) || (int) $quality < 20 || (int) $quality > 100) {
            throw StorageException::badRequest('quality must be an integer between 20 and 100', 'invalid_transformation');
        }

        return new self(
            $dimension($input['width'] ?? null, 'width'),
            $dimension($input['height'] ?? null, 'height'),
            $resize,
            (int) $quality,
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'width' => $this->width,
            'height' => $this->height,
            'resize' => $this->resize,
            'quality' => $this->quality,
        ];
    }

    public function fingerprint(): string
    {
        return substr(md5((string) json_encode($this->toArray())), 0, 8);
    }
}
