<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Actions;

use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationGuard;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Publications\StoredPublications;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * Publish a table from the Studio: the row of `realtime_publications` and
 * the capture trigger (what `realtime:sync` does for the config) in one
 * transaction, so a table is never declared without its trigger. The
 * sensitive columns of the table (PublicationGuard) always join the hidden
 * ones: the trigger never copies them to the outbox.
 */
final class CreatePublication
{
    public function __construct(
        private readonly StoredPublications $stored,
        private readonly PublicationRegistry $registry,
        private readonly PublicationSchema $schema,
        private readonly PublicationGuard $guard,
    ) {}

    /**
     * @param  list<string>  $events
     * @param  list<string>  $hidden
     */
    public function handle(string $table, array $events, string $visibility, array $hidden, int|string|null $createdBy = null): Publication
    {
        $publication = new Publication($table, $events, $visibility, $this->guard->hidden($table, $hidden));

        $this->stored->connection()->transaction(function () use ($publication, $createdBy): void {
            $this->stored->store($publication->table, $publication->events, $publication->visibility, $publication->hidden, $createdBy);
            $this->schema->publish($publication->table, $publication->events, $publication->hidden);
        });

        $this->registry->flush();

        return $publication;
    }
}
