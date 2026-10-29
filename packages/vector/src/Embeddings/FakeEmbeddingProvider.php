<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;

/**
 * Deterministic embeddings without any model: a hashed bag of words. Every
 * word is hashed to a dimension (and a sign), counts are accumulated and
 * the vector is L2-normalised. Two texts sharing words are close, the same
 * text always gives the same vector, an empty text gives the zero vector.
 */
final class FakeEmbeddingProvider implements EmbeddingProvider
{
    public function __construct(private readonly int $dimensions = 64) {}

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array
    {
        return array_map(fn (string $text): array => $this->vector($text), $texts);
    }

    /**
     * @return list<float>
     */
    private function vector(string $text): array
    {
        $vector = array_fill(0, $this->dimensions, 0.0);
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $word) {
            $hash = crc32($word);
            $index = $hash % $this->dimensions;
            $vector[$index] += (($hash >> 16) & 1) === 1 ? 1.0 : -1.0;
        }

        $norm = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $vector)));
        if ($norm > 0.0) {
            $vector = array_map(fn (float $value): float => $value / $norm, $vector);
        }

        return array_values($vector);
    }
}
