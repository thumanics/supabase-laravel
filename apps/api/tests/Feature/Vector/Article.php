<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use Illuminate\Database\Eloquent\Model;

/**
 * Test model of the `vector_articles` example table: `title` + `content`
 * are embedded into `embedding vector(64)` (config `vector.tables`).
 */
class Article extends Model
{
    protected $table = VectorTestCase::ARTICLES;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['user_id', 'title', 'content', 'topic'];
}
