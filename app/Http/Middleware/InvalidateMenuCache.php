<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class InvalidateMenuCache
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Invalider le cache seulement pour les opérations de modification (POST, PUT, PATCH, DELETE)
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE']) && $response->getStatusCode() < 400) {
            $this->invalidateMenuCaches();
        }

        return $response;
    }

    /**
     * Invalide tous les caches liés aux menus
     */
    private function invalidateMenuCaches(): void
    {
        try {
            $cacheDriver = config('cache.default');

            // Pour le driver file ou database, on utilise une approche simple
            if (in_array($cacheDriver, ['file', 'database', 'array'])) {
                // Supprimer les caches connus
                $this->invalidateSimpleCachePatterns();
            } elseif ($cacheDriver === 'redis') {
                // Pour Redis uniquement
                $this->invalidateRedisCachePatterns();
            } else {
                // Fallback: flush tout le cache
                Cache::flush();
            }
        } catch (\Exception $e) {
            \Log::warning('Impossible d\'invalider le cache des menus: '.$e->getMessage());
        }

        \Log::info('Cache des menus invalidé après opération CRUD');
    }

    /**
     * Invalide les caches pour les drivers simples (file, database, array)
     * Ces drivers ne supportent pas les patterns, donc on supprime les clés connues
     */
    private function invalidateSimpleCachePatterns(): void
    {
        // Liste des clés de cache connues à invalider
        $knownCacheKeys = [
            'menus_index',
            'user_menus',
            'all_menus',
        ];

        foreach ($knownCacheKeys as $key) {
            Cache::forget($key);
        }

        \Log::info('Cache des menus invalidé (driver simple)');
    }

    /**
     * Invalide les caches avec Redis
     */
    private function invalidateRedisCachePatterns(): void
    {
        $patterns = [
            'cache_*_menus*',  // Cache du middleware CacheResponse pour les routes menus
            'menus_index_*',   // Cache de la méthode index du controller
            'user_menus_*',     // Cache des menus utilisateur
        ];

        foreach ($patterns as $pattern) {
            $cacheKeys = Cache::getRedis()->keys($pattern);

            if ($cacheKeys && count($cacheKeys) > 0) {
                foreach ($cacheKeys as $key) {
                    // Enlever le préfixe Redis si nécessaire
                    $cleanKey = str_replace(config('database.redis.options.prefix', ''), '', $key);
                    Cache::forget($cleanKey);
                }
            }
        }
    }
}
