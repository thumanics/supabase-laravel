<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Contracts;

use SupabaseLaravel\Vector\Exceptions\EmbeddingException;

/**
 * Turns texts into vectors. One vector per input text, in the same order.
 */
interface EmbeddingProvider
{
    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     *
     * @throws EmbeddingException when the provider cannot answer
     */
    public function embed(array $texts): array;
}
