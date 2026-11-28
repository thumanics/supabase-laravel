<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Chat\PhoenixRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/studio/realtime-key (administrators): what a
 * stock @supabase/supabase-js client needs to reach the realtime (Phoenix)
 * server of this project through the front (APP_REALTIME_UPSTREAM): the
 * anon key of its tenant, to give as `realtime.params.apikey` or as the key
 * of the client, and the tenant the server must know.
 *
 * The anon key is public like a publishable key (role `anon`); it is not
 * shown while the project has no tenant or the server is not configured
 * (`enabled` false).
 */
class RealtimeKeyController extends Controller
{
    public function __invoke(Request $request, PhoenixRealtime $phoenix): JsonResponse
    {
        $tenant = $phoenix->tenantName();
        $enabled = $tenant !== '' && $phoenix->secret() !== '';
        $base = $request->getSchemeAndHttpHost();

        return new JsonResponse(['data' => [
            'enabled' => $enabled,
            'tenant' => $tenant !== '' ? $tenant : null,
            'anon_key' => $enabled ? $phoenix->anonKey() : null,
            'api_url' => $base,
            'websocket_url' => preg_replace('/^http/', 'ws', $base).'/realtime/v1/websocket',
        ]]);
    }
}
