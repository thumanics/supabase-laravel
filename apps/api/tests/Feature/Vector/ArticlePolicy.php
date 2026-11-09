<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use App\Models\User;

/**
 * Orion policy of the `vector_articles` table: everything is allowed, so
 * the PostgreSQL policies alone decide which rows a semantic search sees.
 */
class ArticlePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Article $article): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function update(?User $user, Article $article): bool
    {
        return true;
    }

    public function delete(?User $user, Article $article): bool
    {
        return true;
    }
}
