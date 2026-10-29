<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who may manage the scheduled jobs. Default: Authorization\RoleAdminResolver
 * (roles of `cron.admin_roles`).
 */
interface AdminResolver
{
    public function isAdmin(?Authenticatable $user): bool;
}
