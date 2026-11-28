<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The schema a request addresses, PostgREST's profile headers
 * (https://docs.postgrest.org/en/stable/references/api/schemas.html):
 * `Accept-Profile` on GET and HEAD, `Content-Profile` on the other verbs,
 * the first schema of `rest.schemas` without a header.
 *
 * The header only chooses among the schemas of `rest.schemas` (plain
 * identifiers) and the tables and functions declared in them: a value that
 * is not listed answers 406 (PGRST106) and reaches no SQL, and the
 * search_path is never changed.
 */
final class Profile
{
    private function __construct(
        public readonly string $schema,
        private readonly string $default,
        private readonly bool $explicit,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $schemas = self::schemas();
        $header = $request->isMethodSafe() ? 'Accept-Profile' : 'Content-Profile';
        $value = trim((string) $request->headers->get($header, ''));

        if ($value === '') {
            return new self($schemas[0], $schemas[0], false);
        }

        if (! in_array($value, $schemas, true)) {
            throw RestException::schemaNotExposed($value, $schemas);
        }

        return new self($value, $schemas[0], true);
    }

    /**
     * The exposed schemas, the default one first.
     *
     * @return non-empty-list<string>
     */
    public static function schemas(): array
    {
        $schemas = array_values(array_filter(
            (array) config('rest.schemas', ['public']),
            // A schema name qualifies the functions of an RPC call.
            static fn (mixed $schema): bool => is_string($schema) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) === 1,
        ));

        return $schemas === [] ? ['public'] : $schemas;
    }

    /**
     * Whether a table or a function declared in `$schema` (null: the
     * default schema) belongs to the addressed schema.
     */
    public function serves(?string $schema): bool
    {
        return ($schema ?? $this->default) === $this->schema;
    }

    /**
     * `Content-Profile` tells which schema answered, when the caller chose one.
     */
    public function describe(Response $response): Response
    {
        if ($this->explicit) {
            $response->headers->set('Content-Profile', $this->schema);
        }

        return $response;
    }
}
