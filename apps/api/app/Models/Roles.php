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

    /**
     * The guard is an attribute of the row (NOT NULL in `roles`): the
     * property above is the guard Spatie reads, never written to the table,
     * so without this default a role created through the API had none.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'guard_name' => 'api',
    ];

    protected $fillable = [
        'name',
        'display_name',
        'description',
        'status',
        'guard_name',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user', 'role_id', 'user_id');
    }
}
