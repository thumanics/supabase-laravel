<?php

namespace SupabaseLaravel\Auth\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Models\MfaChallenge;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Models\RefreshToken;

class PruneCommand extends Command
{
    protected $signature = 'supabase-auth:prune {--days=30 : Age of the revoked / expired rows to delete}';

    protected $description = 'Delete old revoked sessions, used refresh tokens, challenges, one-time tokens and PKCE flows';

    public function handle(): int
    {
        $before = now()->subDays((int) $this->option('days'));

        $sessions = AuthSession::query()
            ->where(fn ($q) => $q->where('revoked_at', '<', $before)->orWhere('expires_at', '<', $before))
            ->delete();
        $tokens = RefreshToken::query()->where('revoked', true)->where('updated_at', '<', $before)->delete();
        $challenges = MfaChallenge::query()->where('expires_at', '<', $before)->delete();
        $oneTime = OneTimeToken::query()->where('expires_at', '<', $before)->delete();
        $flows = FlowState::query()->where('expires_at', '<', $before)->delete();

        $this->info("Pruned {$sessions} sessions, {$tokens} refresh tokens, {$challenges} challenges, {$oneTime} one-time tokens, {$flows} PKCE flows.");

        return self::SUCCESS;
    }
}
