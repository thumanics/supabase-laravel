<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One platform setting changed from the studio (table platform_settings).
 * `value` is JSON text for a plain setting and an encrypted string (APP_KEY)
 * for a secret; see App\Services\Studio\PlatformSettings.
 *
 * @property string $key
 * @property string|null $value
 * @property int|null $updated_by
 */
class PlatformSetting extends Model
{
    public const CREATED_AT = null;

    protected $table = 'platform_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value', 'updated_by'];

    /** @var list<string> */
    protected $hidden = ['value'];
}
