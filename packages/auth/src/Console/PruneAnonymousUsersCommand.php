<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Console;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Command;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Deletes the anonymous users never converted to a permanent account
 * (Supabase leaves this to a scheduled SQL job): created more than
 * `--days` days ago (default `supabase-auth.anonymous.cleanup_after_days`).
 * Each account is deleted as a model, so the observers of the application
 * run and its sessions, tokens and flows go with it (cascades).
 */
class PruneAnonymousUsersCommand extends Command
{
    protected $signature = 'supabase-auth:prune-anonymous
        {--days= : Age, in days, of the anonymous users to delete}
        {--dry-run : Count them, delete nothing}';

    protected $description = 'Delete the anonymous users older than the given age';

    public function handle(): int
    {
        $days = $this->option('days') ?? config('supabase-auth.anonymous.cleanup_after_days', 30);

        if (! is_numeric($days) || (int) $days < 1) {
            $this->error('--days must be a positive number of days.');

            return self::INVALID;
        }

        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            $this->error('Anonymous users need an Eloquent user provider.');

            return self::FAILURE;
        }

        $query = $provider->createModel()->newQuery()
            ->where('is_anonymous', true)
            ->where('created_at', '<', now()->subDays((int) $days));

        if ($this->option('dry-run')) {
            $this->info($query->count().' anonymous users would be deleted.');

            return self::SUCCESS;
        }

        $deleted = 0;
        $query->chunkById(200, function ($users) use (&$deleted): void {
            foreach ($users as $user) {
                if ($user->delete()) {
                    $deleted++;
                }
            }
        });

        $this->info("Deleted {$deleted} anonymous users older than {$days} days.");

        return self::SUCCESS;
    }
}
