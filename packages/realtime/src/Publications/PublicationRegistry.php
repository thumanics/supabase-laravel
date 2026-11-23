<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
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

    /** When the publications were last read (seconds, microtime). */
    private ?float $loadedAt = null;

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
            // A reserved or unpublishable table cannot be stored through
            // the API; a row written by hand is ignored rather than failing
            // every drain (or broadcasting tokens).
            if (isset($publications[$table]) || in_array($table, $reserved, true) || $this->unpublishable($table)) {
                continue;
            }

            $publications[$table] = Publication::fromConfig($table, $options);
            $sources[$table] = self::SOURCE_DATABASE;
        }

        $this->sources = $sources;
        $this->loadedAt = microtime(true);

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
            (string) $this->config->get('realtime.broadcast.table', 'realtime_broadcasts'),
        ]));
    }

    /**
     * A table the Studio may never publish (config('realtime.unpublishable'),
     * names or `*` patterns): tokens, sessions, queue and cache internals.
     */
    public function unpublishable(string $table): bool
    {
        $patterns = array_map('strval', (array) $this->config->get('realtime.unpublishable', []));

        return $patterns !== [] && Str::is($patterns, $table);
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
     * and the admin API publishes or unpublishes a table.
     */
    public function flush(): void
    {
        $this->publications = null;
        $this->sources = [];
        $this->loadedAt = null;
    }

    /**
     * What the listener calls at the start of every drain pass: the stored
     * publications are read again (one catalog query and one select) only
     * once they are older than config('realtime.publications_ttl') seconds,
     * not on every pass.
     */
    public function refresh(): void
    {
        $ttl = max(0, (int) $this->config->get('realtime.publications_ttl', 5));

        if ($this->loadedAt !== null && microtime(true) - $this->loadedAt >= $ttl) {
            $this->flush();
        }
    }
}
