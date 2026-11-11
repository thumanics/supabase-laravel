<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Actions;

use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Publications\StoredPublications;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * Unpublish a table published from the Studio: its row and its trigger go
 * in one transaction. A publication of config('realtime.publications') is
 * read-only (false), an unknown one is null.
 */
final class DeletePublication
{
    public function __construct(
        private readonly StoredPublications $stored,
        private readonly PublicationRegistry $registry,
        private readonly PublicationSchema $schema,
    ) {}

    /**
     * @return bool|null true = removed, false = declared in the config, null = not published from the Studio
     */
    public function handle(string $table): ?bool
    {
        if ($this->registry->source($table) === PublicationRegistry::SOURCE_CONFIG) {
            return false;
        }

        if (! $this->stored->has($table)) {
            return null;
        }

        $this->stored->connection()->transaction(function () use ($table): void {
            $this->stored->delete($table);

            // The table may have been dropped since it was published.
            if ($this->schema->connection()->getSchemaBuilder()->hasTable($table)) {
                $this->schema->unpublish($table);
            }
        });

        $this->registry->flush();

        return true;
    }
}
