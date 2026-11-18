<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * The body of `POST /sync/v1/push`, checked before anything is looked up or
 * applied: its size, its shape and the form of every name in it. A batch that
 * is not well formed is refused whole (400 / 413), nothing of it is applied.
 *
 *     {"user": "<id of the account the outbox belongs to>",
 *      "mutations": [
 *        {"id": "<uuid>", "table": "categories", "key": 5,
 *         "changes": {"name": "New"}, "base": {"name": "Old"}},            update (kind may be left out)
 *        {"id": "<uuid>", "kind": "insert", "table": "categories", "key": 77,
 *         "values": {"name": "New"}},
 *        {"id": "<uuid>", "kind": "delete", "table": "categories", "key": 5,
 *         "base": {"name": "Old"}}]}
 */
class PushPayload
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const MUTATION_FIELDS = ['id', 'kind', 'table', 'key', 'changes', 'base', 'values', 'scope'];

    private const SCOPE = '/^[a-z0-9][a-z0-9_\-]{0,99}$/';

    private const LIST_MAX = 100;

    public function __construct(private readonly Repository $config) {}

    /**
     * @return array{user: string, mutations: list<Mutation>}
     *
     * @throws RestException
     */
    public function parse(Request $request): array
    {
        $maxBytes = max(1024, (int) $this->config->get('sync.push.max_bytes', 262144));
        $declared = $request->headers->get('Content-Length');
        if (($declared !== null && ctype_digit($declared) && (int) $declared > $maxBytes) || strlen($request->getContent()) > $maxBytes) {
            throw new RestException(413, 'SYNC031', 'The batch is too large.', "At most {$maxBytes} bytes.");
        }

        $body = json_decode($request->getContent(), true);
        if (! is_array($body) || count($body) !== 2 || ! isset($body['mutations'], $body['user']) || ! is_array($body['mutations']) || ! array_is_list($body['mutations'])) {
            throw RestException::invalidBody('Expected {"user": ..., "mutations": [...]}.');
        }
        $user = $body['user'];
        if (is_int($user) && $user >= 0) {
            $user = (string) $user;
        }
        if (! is_string($user) || preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $user) !== 1) {
            throw RestException::invalidBody('user must be the id of the account the changes were made by.');
        }

        $max = max(1, (int) $this->config->get('sync.push.max_mutations', 50));
        $count = count($body['mutations']);
        if ($count === 0) {
            throw RestException::invalidBody('The batch holds no mutation.');
        }
        if ($count > $max) {
            throw new RestException(413, 'SYNC032', 'Too many mutations in the batch.', "At most {$max} per request.");
        }

        $mutations = [];
        foreach ($body['mutations'] as $index => $raw) {
            $mutations[] = $this->mutation($raw, (int) $index);
        }

        return ['user' => $user, 'mutations' => $mutations];
    }

    /**
     * One mutation. A mutation that is malformed or too large, but whose `id` can be read, is refused ALONE
     * (`rejected`, see PushService): it carries its refusal and the rest of the batch is applied. Only a batch that
     * cannot be parsed at all (not JSON, no `mutations`, a mutation with no readable id) is refused whole.
     */
    private function mutation(mixed $raw, int $index): Mutation
    {
        try {
            return $this->parseMutation($raw, $index);
        } catch (RestException $exception) {
            $id = is_array($raw) ? ($raw['id'] ?? null) : null;
            if (! is_string($id) || preg_match(self::UUID, $id) !== 1) {
                throw $exception;
            }
            $table = $raw['table'] ?? null;
            $key = $raw['key'] ?? null;
            $kind = $raw['kind'] ?? null;

            return new Mutation(
                strtolower($id),
                is_string($table) && preg_match(self::NAME, $table) === 1 ? $table : '',
                is_string($key) && strlen($key) <= 64 && preg_match('/^[A-Za-z0-9_\-]+$/', $key) === 1 ? $key : '',
                [],
                [],
                is_string($kind) && in_array($kind, Mutation::KINDS, true) ? $kind : Mutation::UPDATE,
                [],
                null,
                $exception,
            );
        }
    }

    private function parseMutation(mixed $raw, int $index): Mutation
    {
        $at = "mutations[{$index}]";
        if (! is_array($raw) || array_is_list($raw)) {
            throw RestException::invalidBody("{$at} must be an object.");
        }
        if (array_diff(array_keys($raw), self::MUTATION_FIELDS) !== []) {
            throw RestException::invalidBody("{$at} has a field that is not part of a mutation.");
        }

        $id = $raw['id'] ?? null;
        if (! is_string($id) || preg_match(self::UUID, $id) !== 1) {
            throw RestException::invalidBody("{$at}.id must be a UUID.");
        }

        $table = $raw['table'] ?? null;
        if (! is_string($table) || preg_match(self::NAME, $table) !== 1) {
            throw RestException::invalidBody("{$at}.table is not a table name.");
        }

        $key = $raw['key'] ?? null;
        if (is_int($key) && $key >= 0) {
            $key = (string) $key;
        }
        if (! is_string($key) || $key === '' || strlen($key) > 64 || preg_match('/^[A-Za-z0-9_\-]+$/', $key) !== 1) {
            throw RestException::invalidBody("{$at}.key must be the primary key of a row.");
        }

        // A UUID is one key whatever case the device spells it in.
        if (preg_match(self::UUID, $key) === 1) {
            $key = strtolower($key);
        }

        $kind = $raw['kind'] ?? Mutation::UPDATE;
        if (! is_string($kind) || ! in_array($kind, Mutation::KINDS, true)) {
            throw RestException::invalidBody("{$at}.kind must be update, insert or delete.");
        }

        // Each kind has its own fields: a field of another kind is a malformed
        // batch, not something to ignore.
        $allowed = match ($kind) {
            Mutation::INSERT => ['values'],
            Mutation::DELETE => ['base'],
            default => ['changes', 'base'],
        };
        foreach (['changes', 'base', 'values'] as $field) {
            if (array_key_exists($field, $raw) && ! in_array($field, $allowed, true)) {
                throw RestException::invalidBody("{$at}.{$field} is not part of a {$kind} mutation.");
            }
        }

        // A table the application serves itself (a runtime module's records) says which module a row
        // belongs to; the value of a column may then be a short list of plain values (a multiselect).
        $sourced = is_string($this->config->get("sync.sources.{$table}"));
        $scope = $raw['scope'] ?? null;
        if ($scope !== null && (! $sourced || ! is_string($scope) || preg_match(self::SCOPE, $scope) !== 1)) {
            throw RestException::invalidBody("{$at}.scope is not valid for this table.");
        }

        // A table may carry more columns per mutation than the default (a module record: every field of its module).
        $max = max(1, (int) $this->config->get("sync.push.tables.{$table}.max_changes", $this->config->get('sync.push.max_changes', 30)));
        $changes = $kind === Mutation::UPDATE ? $this->columns($raw['changes'] ?? null, "{$at}.changes", $max, false, false, $sourced) : [];
        $values = $kind === Mutation::INSERT ? $this->columns($raw['values'] ?? null, "{$at}.values", $max, false, false, $sourced) : [];
        $base = match ($kind) {
            Mutation::INSERT => [],
            // The base of a delete is the row as the API showed it: keys of any size and shape, only the plain ones are kept.
            Mutation::DELETE => $this->columns($raw['base'] ?? [], "{$at}.base", max($max, (int) $this->config->get('sync.push.max_base', 100)), true, true, $sourced),
            default => $this->columns($raw['base'] ?? [], "{$at}.base", $max, true, false, $sourced),
        };

        return new Mutation(strtolower($id), $table, $key, $changes, $base, $kind, $values, $scope);
    }

    /**
     * @return array<string, scalar|list<scalar|null>|null>
     */
    private function columns(mixed $value, string $at, int $max, bool $mayBeEmpty, bool $plainOnly = false, bool $lists = false): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value)) || (! $mayBeEmpty && $value === [])) {
            throw RestException::invalidBody("{$at} must be an object of column => value.");
        }
        if (count($value) > $max) {
            throw new RestException(413, 'SYNC033', "Too many columns in {$at}.", "At most {$max}.");
        }

        $columns = [];
        foreach ($value as $column => $item) {
            if (! is_string($column) || preg_match(self::NAME, $column) !== 1) {
                throw RestException::invalidBody("{$at} names something that is not a column.");
            }
            if ($lists && is_array($item) && array_is_list($item) && count($item) <= self::LIST_MAX && array_filter($item, static fn (mixed $entry): bool => ! is_scalar($entry) && $entry !== null) === []) {
                $columns[$column] = $item;

                continue;
            }
            if ($plainOnly && ! is_scalar($item) && $item !== null) {
                continue;
            }
            if (! is_scalar($item) && $item !== null) {
                throw RestException::invalidBody("{$at}.{$column} must be a plain value.");
            }
            $columns[$column] = $item;
        }

        return $columns;
    }
}
