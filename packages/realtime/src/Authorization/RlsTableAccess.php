<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Realtime\Contracts\TableAccessAuthorizer;
use SupabaseLaravel\Realtime\Contracts\Visibility;
use SupabaseLaravel\Realtime\Publications\Publication;

/**
 * Default rule for joining private-realtime.{table}: a verified, unblocked
 * account that passes the publication's Gate check when one is declared
 * (`'can' => ['viewAny', Model::class]`), or that may SELECT from the table
 * under the authenticated role otherwise (the GRANT of the rls package).
 */
class RlsTableAccess implements TableAccessAuthorizer
{
    public function __construct(
        protected Visibility $visibility,
        protected Gate $gate,
    ) {}

    public function canSubscribe(Authenticatable $user, Publication $publication): bool
    {
        if (! AccountState::isActive($user)) {
            return false;
        }

        if ($publication->can !== null) {
            [$ability, $subject] = [$publication->can[0], $publication->can[1] ?? null];

            return $this->gate->forUser($user)->allows($ability, $subject === null ? [] : [$subject]);
        }

        return $this->visibility->canReadTable($publication->table);
    }
}
