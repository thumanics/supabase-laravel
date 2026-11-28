<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Replica;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PDOException;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Rest\Support\StatementTimeout;
use SupabaseLaravel\Rls\RlsManager;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Sends the safe reads of the Data API to the read replica named by
 * `rest.read_connection`, the way Supabase's API load balancer does.
 *
 * A read goes to the replica when all of this holds, in this order (the
 * cheapest checks first, the cache last and once per request):
 *
 *  - a read connection is configured, and it is not the model's own;
 *  - the request is a GET or a HEAD on a table of the default connection;
 *  - no write went through the Data API earlier in the same request;
 *  - the caller did not send `Prefer: read=primary`;
 *  - the Row Level Security context of the request can be mirrored there;
 *  - the replica was not seen down in the last 30 seconds;
 *  - the caller did not write in the last
 *    `rest.read_primary_after_write_seconds` (a replica is a few
 *    milliseconds late: one reads one's own writes on the primary).
 *
 * Anything else runs on the primary, exactly as without a replica.
 */
class ReadReplica
{
    public const HEADER = 'X-Read-From';

    public const DOWN_KEY = 'rest:read-replica:down';

    /** How long a replica that failed is left alone. */
    public const DOWN_SECONDS = 30;

    private const WROTE_PREFIX = 'rest:read-primary:';

    public function __construct(
        private readonly Container $container,
        private readonly DatabaseManager $db,
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Sends every read to the primary for a while. A restore to a point in
     * time rewinds the primary: until the replica has been rebuilt from it,
     * it would answer with rows that no longer exist.
     */
    public function pause(int $seconds): void
    {
        try {
            $this->cache->put(self::DOWN_KEY, true, max(1, $seconds));
        } catch (Throwable) {
            // Without a cache the reads cannot be steered: nothing to do.
        }
    }

    /**
     * Name of the read connection, null when reads stay on the primary.
     */
    public function name(): ?string
    {
        $name = $this->config->get('rest.read_connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The connection this request reads `$model` from, null for the
     * primary. A request that is not a read is remembered as a write of the
     * caller when `$writes` says so.
     */
    public function connectionFor(Request $request, Model $model, bool $writes = true): ?Connection
    {
        $name = $this->name();
        if ($name === null) {
            return null;
        }

        $routing = ReadRouting::of($request);

        if (! $request->isMethodSafe()) {
            if ($writes) {
                $this->rememberWrite($request, $routing);
            }

            return null;
        }

        $primary = $model->getConnectionName() ?? $this->db->getDefaultConnection();

        if ($routing->wrote
            || $routing->primaryOnly
            || $primary !== $this->db->getDefaultConnection()
            || $primary === $name
            || ! $this->canMirrorSecurity()
            || ! $this->cacheAllows($request, $routing)) {
            return null;
        }

        try {
            return $this->db->connection($name);
        } catch (Throwable $exception) {
            // A name that is not configured, a driver that is not installed.
            $this->markDown($name, $exception);

            return null;
        }
    }

    /**
     * Runs a read on the replica: one transaction carrying the role and the
     * claims the request has on the primary, so that Row Level Security
     * decides there exactly what it decides here.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Connection $replica, Closure $callback): mixed
    {
        $rls = $this->rls();
        $limited = static function () use ($replica, $callback): mixed {
            StatementTimeout::apply($replica);

            return $callback();
        };

        return $rls !== null ? $rls->mirror($replica, $limited) : $replica->transaction($limited);
    }

    /**
     * Whether a read that failed on the replica must be played again on the
     * primary: the replica is unreachable, lost, starting, or refused the
     * statement because it is a standby (read-only transaction, conflict
     * with recovery). The replica is then left alone for 30 seconds. Any
     * other error (a missing privilege, a bad filter) is the answer.
     */
    public function failsOver(Connection $replica, Throwable $exception): bool
    {
        if (! $this->isReplicaFailure((string) $replica->getName(), $exception)) {
            return false;
        }

        $this->markDown((string) $replica->getName(), $exception);

        return true;
    }

    public function isReplicaFailure(string $name, Throwable $exception): bool
    {
        for ($error = $exception; $error !== null; $error = $error->getPrevious()) {
            if (! $error instanceof PDOException) {
                continue;
            }

            // A statement of the primary that failed during the read.
            if ($error instanceof QueryException && $error->getConnectionName() !== $name) {
                return false;
            }

            $message = $error->getMessage();
            $state = is_array($error->errorInfo) && is_string($error->errorInfo[0] ?? null) ? $error->errorInfo[0] : '';
            if ($state === '' && preg_match('/SQLSTATE\[(\w{5})\]/', $message, $matches) === 1) {
                $state = $matches[1];
            }

            if (str_starts_with($state, '08')
                || in_array($state, ['25006', '57P01', '57P02', '57P03'], true)
                || str_contains($message, 'read-only transaction')
                || str_contains($message, 'conflict with recovery')
                || $this->container->make(LostConnectionDetector::class)->causedByLostConnection($error)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records where a table operation ran, for the debug header.
     *
     * @param  'replica'|'primary'  $source
     */
    public function ranOn(Request $request, string $source): void
    {
        if ($this->config->get('app.debug') === true) {
            ReadRouting::of($request)->ranOn($source);
        }
    }

    /**
     * `X-Read-From: replica|primary` when `app.debug` is on, never in
     * production: `replica` when every read of the request ran there.
     */
    public function describe(Request $request, Response $response): Response
    {
        if ($this->config->get('app.debug') === true) {
            $response->headers->set(self::HEADER, ReadRouting::of($request)->source ?? 'primary');
        }

        return $response;
    }

    /**
     * One cache write per writing request: the caller reads from the
     * primary for the next seconds.
     */
    private function rememberWrite(Request $request, ReadRouting $routing): void
    {
        $routing->wrote = true;

        $seconds = (int) $this->config->get('rest.read_primary_after_write_seconds', 5);
        if ($routing->remembered || $seconds <= 0) {
            return;
        }
        $routing->remembered = true;

        try {
            $this->cache->put($this->wroteKey($request), true, $seconds);
        } catch (Throwable $exception) {
            $this->log->warning('Data API: the write of a caller could not be remembered, its next reads may come from the replica.', [
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * One cache read per reading request: is the replica down, did the
     * caller just write. A cache that does not answer keeps the primary.
     */
    private function cacheAllows(Request $request, ReadRouting $routing): bool
    {
        if ($routing->replicaAllowed !== null) {
            return $routing->replicaAllowed;
        }

        $wrote = $this->wroteKey($request);

        try {
            $found = $this->cache->many([self::DOWN_KEY, $wrote]);
            $allowed = ($found[self::DOWN_KEY] ?? null) === null && ($found[$wrote] ?? null) === null;
        } catch (Throwable) {
            $allowed = false;
        }

        return $routing->replicaAllowed = $allowed;
    }

    /**
     * The account when there is one, else the token or API key the caller
     * presented, else its address.
     */
    private function wroteKey(Request $request): string
    {
        $user = $request->user();
        $token = $request->bearerToken() ?? $request->headers->get('apikey');

        $caller = match (true) {
            $user !== null => 'user:'.$user->getAuthIdentifier(),
            is_string($token) && $token !== '' => 'token:'.$token,
            default => 'ip:'.$request->ip(),
        };

        return self::WROTE_PREFIX.hash('sha256', $caller);
    }

    /**
     * The request's security context is set by `rest.rls_middleware`. The
     * replica is only used when that context can be carried over: by the
     * RLS manager of supabase-laravel/rls, or when there is none to carry.
     */
    private function canMirrorSecurity(): bool
    {
        return (array) $this->config->get('rest.rls_middleware', []) === [] || $this->rls() !== null;
    }

    private function rls(): ?RlsManager
    {
        return class_exists(RlsManager::class) && $this->container->bound(RlsManager::class)
            ? $this->container->make(RlsManager::class)
            : null;
    }

    /**
     * Next reads skip the replica for 30 seconds; warned once per period.
     */
    private function markDown(string $name, Throwable $exception): void
    {
        try {
            // Drops the broken connection and whatever transaction it believed open.
            $this->db->purge($name);
        } catch (Throwable) {
            // Nothing to drop.
        }

        try {
            $first = $this->cache->add(self::DOWN_KEY, true, self::DOWN_SECONDS);
        } catch (Throwable) {
            $first = true;
        }

        if ($first) {
            $this->log->warning("Data API: read connection [{$name}] failed, reads go to the primary for ".self::DOWN_SECONDS.' seconds.', [
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
