<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $code
 * @property string $label
 * @property string $type
 * @property bool $active
 */
class Journal extends Model
{
    public const TYPES = ['sales', 'purchases', 'bank', 'cash', 'mobile_money', 'misc'];

    protected $table = 'accounting_journals';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'label' => $this->label, 'type' => $this->type, 'active' => $this->active];
    }
}
