<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Chat\PhoenixRealtime;
use App\Services\Chat\PhoenixTenant;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * The tenant of the installation on the realtime (Phoenix) server
 * (`realtime-dev` of production/realtime-phoenix, CHAT_PHOENIX_TENANT): by
 * default, pushes it the JWKS of the API (its secret stays), so the server also
 * verifies the ES256 access tokens a stock @supabase/supabase-js client
 * sends. A project of the registry has its own: projects:realtime-tenant.
 *
 * - --jwks prints the key set instead, for REALTIME_JWT_JWKS (the compose
 *   seeds the tenant again at every start of the server, from that value);
 * - --anon-key prints the anon key of the tenant, what a stock client
 *   presents as `apikey` to the socket;
 * - --policies re-creates the realtime.messages policies of the
 *   application (after the first start of the server, which creates that
 *   table).
 */
class RealtimePhoenixTenant extends Command
{
    protected $signature = 'realtime:phoenix-tenant
        {--jwks : Print the JWKS to give the server (REALTIME_JWT_JWKS) instead of pushing it}
        {--anon-key : Print the anon key of the tenant (the apikey of a stock supabase-js client)}
        {--policies : Re-create the realtime.messages policies of the application}';

    protected $description = 'Push the JWKS of the API to the realtime (Phoenix) tenant of the installation';

    public function handle(PhoenixTenant $tenant, PhoenixRealtime $phoenix): int
    {
        if ((bool) $this->option('jwks')) {
            $this->line((string) json_encode($tenant->jwks(), JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ((bool) $this->option('anon-key')) {
            if ($phoenix->secret() === '') {
                $this->error('Set CHAT_PHOENIX_JWT_SECRET first.');

                return self::FAILURE;
            }

            $this->line($phoenix->anonKey());

            return self::SUCCESS;
        }

        if ((bool) $this->option('policies')) {
            $this->line($tenant->applyPolicies()
                ? 'Policies of realtime.messages re-created.'
                : 'No realtime.messages table yet: start the realtime server on this database first.');

            return self::SUCCESS;
        }

        try {
            $synced = $tenant->sync();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Tenant {$synced['tenant']} updated: JWKS (".count($synced['kids']).' key(s)) of the API.');

        return self::SUCCESS;
    }
}
