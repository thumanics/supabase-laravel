<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use App\Models\Module;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How the records of a runtime module become entries (see
 * App\Services\Accounting\ModuleRulePoster for the shape of `config`).
 *
 * @property int $id
 * @property int $module_id
 * @property string $name
 * @property array<string, mixed> $config
 * @property bool $active
 */
class ModuleRule extends Model
{
    protected $table = 'accounting_module_rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['config' => 'array', 'active' => 'boolean'];
    }

    /**
     * @return BelongsTo<Module, $this>
     */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }
}
