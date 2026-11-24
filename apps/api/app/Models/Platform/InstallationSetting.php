<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * A setting of the installation (registry, connection `platform`): what the
 * platform decides for every project. The settings of a project are the
 * `platform_settings` rows of its own database.
 *
 * @property string $key
 * @property string|null $value JSON
 * @property string|null $updated_by
 */
class InstallationSetting extends Model
{
    protected $connection = 'platform';

    protected $table = 'installation_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}
