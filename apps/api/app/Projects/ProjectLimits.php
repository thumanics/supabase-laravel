<?php

declare(strict_types=1);

namespace App\Projects;

use App\Models\User;
use Illuminate\Contracts\Config\Repository as Config;
use SupabaseLaravel\Rls\RlsManager;

/**
 * The limits of the platform as the project being served sees them
 * (`projects.current_limits`, written by ProjectContext). Nothing is set in
 * single mode, nor outside a project: every check passes.
 */
class ProjectLimits
{
    public function __construct(
        private readonly Config $config,
        private readonly RlsManager $rls,
    ) {}

    public function maxUsers(): ?int
    {
        $max = $this->config->get('projects.current_limits.max_users');

        return is_int($max) ? $max : null;
    }

    public function maxStorageBytes(): ?int
    {
        $max = $this->config->get('projects.current_limits.max_storage_bytes');

        return is_int($max) ? $max : null;
    }

    /**
     * @throws ProjectLimitReached
     */
    public function assertUserCanBeCreated(): void
    {
        $max = $this->maxUsers();

        if ($max === null) {
            return;
        }

        // Counted as the service role: a request under a switched role
        // (a visitor signing up) would only see the rows its policies show.
        // Under the lock the trigger of ProjectUserGuard takes: inside a
        // transaction of the caller, nobody else counts before it commits
        // (without one, the trigger alone decides between two inserts).
        $count = (int) $this->rls->asService(static function (): int {
            ProjectUserGuard::lock((new User)->getConnection());

            return User::query()->count();
        });

        if ($count >= $max) {
            throw new ProjectLimitReached('max_users');
        }
    }
}
