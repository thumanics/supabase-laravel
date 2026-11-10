<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One auth setting overridden in the database (table auth_settings).
 *
 * @property string $key
 * @property mixed $value
 * @property int|null $updated_by
 */
class AuthSetting extends Model
{
    protected $table = 'auth_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value', 'updated_by'];

    protected $casts = ['value' => 'json'];
}
