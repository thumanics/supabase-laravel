<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An edge function of the project. The code lives in the directory shared
 * with the runtime (App\Services\EdgeFunctions\EdgeFunctionStore); the row
 * lists its files, their checksum and the settings the relay applies.
 *
 * `status`: ACTIVE (served) or INACTIVE (/functions/v1 answers 404, the code
 * stays). `verify_jwt`: the relay asks for a user or a key of the project.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property bool $verify_jwt
 * @property string $entrypoint
 * @property int $version
 * @property string $status
 * @property string $checksum
 * @property list<string> $files
 * @property int $size
 * @property ?int $updated_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class EdgeFunction extends Model
{
    public const ACTIVE = 'ACTIVE';

    public const INACTIVE = 'INACTIVE';

    public const STATUSES = [self::ACTIVE, self::INACTIVE];

    /** Slugs no function may take: the router of the runtime. */
    public const RESERVED = ['main'];

    /** Same as the routes; a leading `_` is a shared folder (Supabase CLI), never a function. */
    public const SLUG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/';

    protected $table = 'edge_functions';

    protected $fillable = ['slug', 'name', 'verify_jwt', 'entrypoint', 'version', 'status', 'checksum', 'files', 'size', 'updated_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verify_jwt' => 'boolean',
            'version' => 'integer',
            'files' => 'array',
            'size' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /**
     * Whether a name may be a function: the pattern, and not reserved.
     */
    public static function acceptsSlug(string $slug): bool
    {
        return preg_match(self::SLUG_PATTERN, $slug) === 1 && ! in_array(strtolower($slug), self::RESERVED, true);
    }
}
