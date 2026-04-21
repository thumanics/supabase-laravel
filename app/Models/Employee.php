<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'employees';

    protected $primaryKey = 'id';

    protected $fillable = [
        'employee_code',
        'contact_number',
        'date_of_birth',
        'father_name',
        'mother_name',
        'date_of_joining',
        'date_of_leaving',
        'alternate_contact_number',
        'alternate_email',
        'present_address',
        'permanent_address',
        'photo',
        'facebook_link',
        'twitter_link',
        'blogger_link',
        'linkedin_link',
        'googleplus_link',
        'user_id',
        'confirmed',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'date_of_joining' => 'date',
            'date_of_leaving' => 'date',
            'confirmed' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function setEmployeeCode(): void
    {
        $this->employee_code = 'EMP'.uniqid();
    }
}
