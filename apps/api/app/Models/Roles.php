<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Permission\Models\Role;

class Roles extends Role
{
    use HasFactory;

    protected $table = 'roles';

    protected $primaryKey = 'id';

    public $guard_name = 'api';

    protected $fillable = [
        'name',
        'display_name',
        'description',
        'status',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user', 'role_id', 'user_id');
    }
}
