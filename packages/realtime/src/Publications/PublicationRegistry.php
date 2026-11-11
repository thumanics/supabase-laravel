<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * The tables declared in config('realtime.publications') and the ones an
 * administrator published from the Studio (`realtime_publications`, see
 * StoredPublications; the config wins on a table declared twice), opt-in only: an
 * undeclared table is never captured nor broadcast, like a table outside the
 * `supabase_realtime` publication
 * (https://supabase.com/docs/guides/realtime/postgres-changes).
 *
 * The package's own tables (outbox, subscriptions) are refused: a capture
 * trigger on the outbox would fire on its own insert, without end.
 */
class PublicationRegistry
{
    /** @var array<string, Publication>|null */
    private ?array $publications = null;

    public const SOURCE_CONFIG = 'config';

    public const SOURCE_DATABASE = 'database';

    /** @var array<string, self::SOURCE_*> */
    private array $sources = [];

    public function __construct(
        private readonly Repository $config,
        private readonly ?StoredPublications $stored = null,
    ) {}

    /**
     * @return array<string, Publication> keyed by table
     *
     * @throws InvalidArgumentException when a reserved table is declared
     */
    public function all(): array
    {
        if ($this->publications !== null) {
            return $this->publications;
        }

        $publications = [];
        $sources = [];
        $reserved = $this->reservedTables();

        /** @var array<int|string, string|array<string, mixed>> $entries */
        $entries = (array) $this->config->get('realtime.publications', []);

        foreach ($entries as $key => $value) {
            $publication = is_int($key) && is_string($value)
                ? new Publication($value)
                : Publication::fromConfig((string) $key, $value);

            if (in_array($publication->table, $reserved, true)) {
                throw new InvalidArgumentException("Realtime: [{$publication->table}] belongs to the realtime package and cannot be published.");
            }

            $publications[$publication->table] = $publication;
            $sources[$publication->table] = self::SOURCE_CONFIG;
        }

        foreach ($this->stored?->all() ?? [] as $table => $options) {
            // A reserved table cannot be stored through the API; a row
            // written by hand is ignored rather than failing every drain.
            if (isset($publications[$table]) || in_array($table, $reserved, true)) {
                continue;
            }

            $publications[$table] = Publication::fromConfig($table, $options);
            $sources[$table] = self::SOURCE_DATABASE;
        }

        $this->sources = $sources;

        return $this->publications = $publications;
    }

    /**
     * Tables of the package itself, never publishable.
     *
     * @return list<string>
     */
    public function reservedTables(): array
    {
        return array_values(array_unique([
            (string) $this->config->get('realtime.outbox.table', 'realtime_outbox'),
            (string) $this->config->get('realtime.subscriptions.table', 'realtime_subscriptions'),
            StoredPublications::TABLE,
        ]));
    }

    public function find(string $table): ?Publication
    {
        return $this->all()[$table] ?? null;
    }

    /**
     * Where a publication comes from: the config (read-only) or the
     * `realtime_publications` table (created from the Studio).
     *
     * @return self::SOURCE_*|null
     */
    public function source(string $table): ?string
    {
        $this->all();

        return $this->sources[$table] ?? null;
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
     * Forget the parsed publications: tests change the config at runtime,
     * and the listener re-reads the stored ones on every drain pass.
     */
    public function flush(): void
    {
        $this->publications = null;
        $this->sources = [];
    }
}
