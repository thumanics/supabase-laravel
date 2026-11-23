<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccessToken;
use App\Models\OAuthAuthCode;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use Illuminate\Console\Command;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Housekeeping of the OAuth server (scheduled hourly): codes and refresh
 * tokens past their life, and the dynamically registered clients that never
 * got anything, so the registration cap frees itself instead of locking new
 * MCP clients out.
 */
class OAuthPrune extends Command
{
    protected $signature = 'oauth:prune {--unused-hours=24 : Age after which a dynamic client that never got a token is removed}';

    protected $description = 'Remove expired OAuth codes and refresh tokens, and dynamic clients never used';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('unused-hours'));

        [$codes, $refresh, $clients] = Rls::asService(function () use ($hours): array {
            $codes = OAuthAuthCode::query()->where('expires_at', '<', now()->subHour())->toBase()->delete();

            $refresh = OAuthRefreshToken::query()
                ->where(fn ($query) => $query->where('expires_at', '<', now())->orWhere('revoked_at', '<', now()->subDays(30)))
                ->toBase()->delete();

            $clients = OAuthClient::query()
                ->whereNull('created_by')
                ->where('created_at', '<', now()->subHours($hours))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from((new AccessToken)->getTable())->whereColumn('oauth_client_id', 'oauth_clients.id'))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from((new OAuthRefreshToken)->getTable())->whereColumn('client_id', 'oauth_clients.id'))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from((new OAuthAuthCode)->getTable())->whereColumn('client_id', 'oauth_clients.id'))
                ->toBase()->delete();

            return [$codes, $refresh, $clients];
        });

        $this->info("Removed {$codes} code(s), {$refresh} refresh token(s), {$clients} unused dynamic client(s).");

        return self::SUCCESS;
    }
}
