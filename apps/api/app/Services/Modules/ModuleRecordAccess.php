<?php

namespace App\Services\Modules;

use App\Models\Module;
use App\Models\ModuleRecord;

/**
 * Who may do what with the records of a `managed` module. ONE place, used by
 * the record endpoints (ModuleRecordController) and by the offline push
 * (App\Sync\ModuleRecordsSource), so that a change made offline is judged by
 * exactly the rules of a change made online.
 */
class ModuleRecordAccess
{
    /**
     * Why the caller may not use the module (optionally for one action), or null.
     *
     * Order matters: a disabled module is closed to EVERYONE, administrators
     * included, so the 404 comes first.
     *
     * @return array{status: int, message: string}|null
     */
    public function denial(Module $module, mixed $user, ?string $action = null): ?array
    {
        if (! $module->is_enabled) {
            return ['status' => 404, 'message' => 'This module is disabled.'];
        }

        if (! $module->isVisibleTo($user)) {
            return ['status' => 403, 'message' => 'You are not allowed to access this module.'];
        }

        if (! $module->isManaged()) {
            return ['status' => 400, 'message' => "The module \"{$module->slug}\" is backed by the \"{$module->resource}\" API resource; use /api/{$module->resource} instead of the module record endpoints."];
        }

        if ($action !== null && ! $module->allowsAction($action)) {
            return ['status' => 403, 'message' => "The \"{$action}\" action is disabled on this module."];
        }

        return null;
    }

    /**
     * Changing or deleting a record is for the account that created it and for
     * administrators: seeing a module does not give a hand on the records of
     * the other accounts.
     */
    public function mayChange(mixed $user, ModuleRecord $record): bool
    {
        return $user !== null && ($user->hasRole('admin') || (int) $record->created_by === (int) $user->getKey());
    }
}
