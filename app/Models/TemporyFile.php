<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TemporyFile extends Model
{
    use HasFactory;

    protected $table = 'temporyfiles'; // Nombre de la tabla asociada

    protected $fillable = [
        'user_id',
        'original_name',
        'path',
        'type',
        'collection',
        'hash_field',
        'uploaded_at',
        'confirmed',
    ];

    /**
     * Relación con el modelo User
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
