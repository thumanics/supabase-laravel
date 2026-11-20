<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;

/**
 * An account of the chart (SYSCOHADA). The number never changes once created.
 *
 * @property int $id
 * @property string $number
 * @property string $label
 * @property ?string $label_en
 * @property ?string $label_pt
 * @property int $class
 * @property string $type
 * @property bool $active
 */
class Account extends Model
{
    public const TYPES = ['heading', 'general', 'third_party', 'treasury', 'expense', 'revenue'];

    /** Digits only, first digit 1 to 9 (the class), at most 12 digits. */
    public const NUMBER_PATTERN = '/^[1-9][0-9]{0,11}$/';

    protected $table = 'accounting_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['class' => 'integer', 'active' => 'boolean'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'label' => $this->label,
            'label_en' => $this->label_en,
            'label_pt' => $this->label_pt,
            'class' => $this->class,
            'type' => $this->type,
            'active' => $this->active,
        ];
    }
}
