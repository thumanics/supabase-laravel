<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * Arguments of `match_{table}`, the signature of Supabase's semantic
 * search function (https://supabase.com/docs/guides/ai/semantic-search):
 * `query_embedding`, `match_threshold`, `match_count`, plus `query_text`
 * (embedded server side), `column` and `metric`.
 */
final class MatchArguments
{
    public const ARGUMENTS = ['query_embedding', 'query_text', 'match_threshold', 'match_count', 'column', 'metric'];

    /**
     * Upper bound of `query_text` (config rest.rpc.query_text_max_length):
     * the text goes to the embedding provider, which bills per token, and
     * the function of a public table is reachable without an account.
     */
    public const DEFAULT_QUERY_TEXT_MAX_LENGTH = 8000;

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * @param  list<float>|null  $queryEmbedding
     */
    public function __construct(
        public readonly ?array $queryEmbedding,
        public readonly ?string $queryText,
        public readonly ?float $matchThreshold,
        public readonly ?int $matchCount,
        public readonly ?string $column,
        public readonly Metric $metric,
    ) {}

    /**
     * @param  array<int|string, mixed>  $body
     * @param  int|null  $queryTextMaxLength  null: config rest.rpc.query_text_max_length
     */
    public static function fromBody(string $function, array $body, ?int $queryTextMaxLength = null): self
    {
        $queryTextMaxLength ??= max(1, (int) config('rest.rpc.query_text_max_length', self::DEFAULT_QUERY_TEXT_MAX_LENGTH));

        $unknown = array_diff(array_keys($body), self::ARGUMENTS);
        if ($unknown !== [] || ($body !== [] && array_is_list($body))) {
            throw RestException::functionNotFound(
                $function.'('.implode(', ', array_map('strval', array_keys($body))).')',
                'Arguments: '.implode(', ', self::ARGUMENTS).'.',
            );
        }

        $errors = [];

        $embedding = $body['query_embedding'] ?? null;
        if ($embedding !== null) {
            if (! is_array($embedding) || ! array_is_list($embedding) || $embedding === []) {
                $errors['query_embedding'][] = 'expected a non-empty array of numbers';
                $embedding = null;
            } else {
                $floats = [];
                foreach ($embedding as $value) {
                    if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
                        $errors['query_embedding'][] = 'invalid input syntax for type vector: every component must be a finite number';
                        $floats = null;
                        break;
                    }
                    $floats[] = (float) $value;
                }
                $embedding = $floats;
            }
        }

        $text = $body['query_text'] ?? null;
        if ($text !== null && (! is_string($text) || trim($text) === '')) {
            $errors['query_text'][] = 'expected a non-empty string';
            $text = null;
        } elseif ($text !== null && mb_strlen($text) > $queryTextMaxLength) {
            $errors['query_text'][] = "expected at most {$queryTextMaxLength} characters";
            $text = null;
        }

        if (($body['query_embedding'] ?? null) !== null && ($body['query_text'] ?? null) !== null) {
            $errors['query_text'][] = 'query_embedding and query_text are exclusive';
            $text = null;
        }

        if ($embedding === null && $text === null && $errors === []) {
            $errors['query_embedding'][] = 'query_embedding or query_text is required';
        }

        $threshold = $body['match_threshold'] ?? null;
        if ($threshold !== null && (! is_int($threshold) && ! is_float($threshold))) {
            $errors['match_threshold'][] = 'expected a number';
            $threshold = null;
        }

        $count = $body['match_count'] ?? null;
        if ($count !== null && (! is_int($count) || $count < 1)) {
            $errors['match_count'][] = 'expected a positive integer';
            $count = null;
        }

        $column = $body['column'] ?? null;
        if ($column !== null && (! is_string($column) || preg_match(self::IDENTIFIER, $column) !== 1)) {
            $errors['column'][] = 'expected a column name';
            $column = null;
        }

        $metric = $body['metric'] ?? Metric::Cosine->value;
        $resolved = is_string($metric) ? Metric::tryFrom($metric) : null;
        if ($resolved === null) {
            $errors['metric'][] = 'expected one of '.implode(', ', Metric::names());
        }

        if ($errors !== []) {
            throw RestException::invalidArguments($function, $errors);
        }

        return new self(
            queryEmbedding: $embedding,
            queryText: $text,
            matchThreshold: $threshold === null ? null : (float) $threshold,
            matchCount: $count,
            column: $column,
            metric: $resolved ?? Metric::Cosine,
        );
    }
}
