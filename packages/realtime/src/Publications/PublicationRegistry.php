<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Contracts\Config\Repository;

/**
 * The tables declared in config('realtime.publications'), opt-in only: an
 * undeclared table is never captured nor broadcast, like a table outside the
 * `supabase_realtime` publication
 * (https://supabase.com/docs/guides/realtime/postgres-changes).
 */
class PublicationRegistry
{
    /** @var array<string, Publication>|null */
    private ?array $publications = null;

    public function __construct(private readonly Repository $config) {}

    /**
     * @return array<string, Publication> keyed by table
     */
    public function all(): array
    {
        if ($this->publications !== null) {
            return $this->publications;
        }

        $publications = [];

        /** @var array<int|string, string|array<string, mixed>> $entries */
        $entries = (array) $this->config->get('realtime.publications', []);

        foreach ($entries as $key => $value) {
            $publication = is_int($key) && is_string($value)
                ? new Publication($value)
                : Publication::fromConfig((string) $key, $value);

            $publications[$publication->table] = $publication;
        }

        return $this->publications = $publications;
    }

    public function find(string $table): ?Publication
    {
        return $this->all()[$table] ?? null;
    }

    public function has(string $table): bool
    {
        return $this->find($table) !== null;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return array_keys($this->all());
    }

    /**
     * Forget the parsed config (tests change it at runtime).
     */
    public function flush(): void
    {
        $this->publications = null;
    }
}
