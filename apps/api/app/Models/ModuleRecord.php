<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A single row of a `managed` module. Everything the user typed lives in the
 * `data` json document; the shape is enforced against the owning module's
 * schema by App\Services\Modules\ModuleRecordValidator.
 */
class ModuleRecord extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'module_id',
        'data',
        'created_by',
    ];

    protected $attributes = [
        'data' => '{}',
    ];

    protected $casts = [
        'data' => 'array',
        'module_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /**
     * The envelope every record endpoint returns.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'module_id' => $this->module_id,
            'data' => (array) ($this->data ?? []),
            'created_by' => $this->created_by,
            'created_at' => optional($this->created_at)->toJSON(),
            'updated_at' => optional($this->updated_at)->toJSON(),
        ];
    }
}
