<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Test model of `gap_posts` (array, jsonb and range columns).
 */
class GapPost extends Model
{
    protected $table = GapTestCase::POSTS;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['author_id', 'reviewer_id', 'user_id', 'title', 'body', 'published'];

    /** @var array<string, string> */
    protected $casts = ['published' => 'boolean'];

    /**
     * @return BelongsTo<GapAuthor, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(GapAuthor::class, 'author_id');
    }

    /**
     * @return BelongsTo<GapAuthor, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(GapAuthor::class, 'reviewer_id');
    }
}
