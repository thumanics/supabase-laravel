<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Test model of `gap_authors`: two relations lead to `gap_posts` (the posts
 * written and the posts reviewed), what a foreign key hint tells apart.
 */
class GapAuthor extends Model
{
    protected $table = GapTestCase::AUTHORS;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['name'];

    /**
     * @return HasMany<GapPost, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(GapPost::class, 'author_id');
    }

    /**
     * @return HasMany<GapPost, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(GapPost::class, 'reviewer_id');
    }
}
