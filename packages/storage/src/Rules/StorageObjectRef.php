<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Rules;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Support\ObjectRef;
use SupabaseLaravel\Storage\Support\ObjectRefResolver;

/**
 * Validation rule for a storage object reference `{bucket, path, name?,
 * size?, type?}` sent by the Formly `file` field (mode `storage`): the value
 * has that shape, the object exists in that bucket and belongs to the
 * authenticated caller (read under their role, Support\ObjectRefResolver),
 * and optionally sits in one of the allowed buckets, has one of the allowed
 * MIME types (the real type sniffed at upload, `image/*` wildcards accepted)
 * and does not exceed a size. One message per failed check, on the field
 * that carries the reference, so both /api and /rest/v1 answer 422 with the
 * field in their details.
 *
 *   'photo' => ['nullable', StorageObjectRef::make()->mimeTypes(['image/*'])]
 */
class StorageObjectRef implements ValidationRule
{
    /** @var list<string> */
    private array $buckets = [];

    /** @var list<string> */
    private array $mimeTypes = [];

    private ?int $maxSize = null;

    private ?Authenticatable $user = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * Restrict the reference to the given bucket ids.
     */
    public function inBuckets(string ...$buckets): self
    {
        $this->buckets = array_values($buckets);

        return $this;
    }

    /**
     * Accept only objects whose stored MIME type matches one of the patterns
     * (`image/png`, `image/*`).
     *
     * @param  list<string>  $patterns
     */
    public function mimeTypes(array $patterns): self
    {
        $this->mimeTypes = array_map(static fn (string $pattern): string => strtolower($pattern), $patterns);

        return $this;
    }

    /**
     * Maximum stored size, in bytes.
     */
    public function maxSize(int $bytes): self
    {
        $this->maxSize = $bytes;

        return $this;
    }

    /**
     * Validate for this user instead of the authenticated one.
     */
    public function forUser(?Authenticatable $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $ref = ObjectRef::tryFrom($value);

        if ($ref === null) {
            $fail('The :attribute field must be a storage object reference (bucket and path).');

            return;
        }

        if ($this->buckets !== [] && ! in_array($ref->bucket, $this->buckets, true)) {
            $fail('The :attribute field must reference a file of the bucket(s): '.implode(', ', $this->buckets).'.');

            return;
        }

        $user = $this->user ?? Auth::user();

        if ($user === null) {
            $fail('The :attribute field requires an authenticated user.');

            return;
        }

        $object = app(ObjectRefResolver::class)->owned($ref, $user);

        if ($object === null) {
            $fail('The :attribute field references a file that does not exist or does not belong to you.');

            return;
        }

        if ($this->mimeTypes !== [] && ! $this->matchesMimeType($object)) {
            $fail('The :attribute field must reference a file of type: '.implode(', ', $this->mimeTypes).'.');

            return;
        }

        if ($this->maxSize !== null && $object->size() > $this->maxSize) {
            $fail("The :attribute field must reference a file of at most {$this->maxSize} bytes.");
        }
    }

    private function matchesMimeType(StorageObject $object): bool
    {
        $type = strtolower($object->mimeType());

        foreach ($this->mimeTypes as $pattern) {
            if (Str::is($pattern, $type)) {
                return true;
            }
        }

        return false;
    }
}
