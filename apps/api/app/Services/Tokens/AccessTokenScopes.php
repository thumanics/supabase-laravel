<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use Illuminate\Http\Request;

/**
 * The catalogue of scopes of the personal access tokens and the map from a
 * request to the scope it needs. Deny by default: a route that is not mapped
 * here and needs authentication refuses every token (`insufficient_scope`),
 * which keeps tokens away from the account, the sessions and the token
 * management itself. A short list of sensitive studio routes (SQL, branches, vault,
 * restore, backup links, impersonation, token management, test e-mails and the
 * writes of the platform settings, maintenance and features) is refused to
 * every token whatever its scopes (neverWithToken).
 */
class AccessTokenScopes
{
    public const REST_READ = 'rest:read';

    public const REST_WRITE = 'rest:write';

    public const STORAGE_READ = 'storage:read';

    public const STORAGE_WRITE = 'storage:write';

    public const REALTIME = 'realtime';

    public const GRAPHQL = 'graphql';

    public const SYNC = 'sync';

    public const MCP = 'mcp';

    public const PAYMENTS_READ = 'payments:read';

    public const PAYMENTS_WRITE = 'payments:write';

    public const STUDIO_READ = 'studio:read';

    public const STUDIO_WRITE = 'studio:write';

    /** Declarative schemas of the CLI (/api/cli/v1/schema): dump and types. */
    public const SCHEMA_READ = 'schema:read';

    /**
     * Declarative schemas of the CLI: computing a diff (the files run in a
     * disposable database of the cluster) and applying it to the main database.
     */
    public const SCHEMA_WRITE = 'schema:write';

    /** Database branches of the CLI (/api/cli/v1/branches). */
    public const BRANCHES = 'branches';

    /** Edge functions of the CLI (/api/cli/v1/functions): list, deploy, delete. */
    public const FUNCTIONS = 'functions';

    /** The route answers any valid token, whatever its scopes (`whoami`). */
    public const ANY = '*';

    /** @var list<string> every scope of the catalogue */
    public const ALL = [
        self::REST_READ, self::REST_WRITE,
        self::STORAGE_READ, self::STORAGE_WRITE,
        self::REALTIME, self::GRAPHQL, self::SYNC, self::MCP,
        self::PAYMENTS_READ, self::PAYMENTS_WRITE,
        self::STUDIO_READ, self::STUDIO_WRITE,
    ];

    /** @var list<string> only an administrator holds these */
    public const ADMIN_ONLY = [self::STUDIO_READ, self::STUDIO_WRITE, self::SCHEMA_READ, self::SCHEMA_WRITE, self::BRANCHES, self::FUNCTIONS];

    /**
     * The scopes of the CLI: a personal access token of an administrator may
     * hold them, an OAuth client never (they are not in ALL, which is what
     * the OAuth server offers).
     *
     * @var list<string>
     */
    public const CLI = [self::SCHEMA_READ, self::SCHEMA_WRITE, self::BRANCHES, self::FUNCTIONS];

    /** @var list<string> the scopes that can be restricted to tables */
    public const TABLE_SCOPES = [self::REST_READ, self::REST_WRITE];

    /** @var list<string> the scopes that can be restricted to buckets */
    public const BUCKET_SCOPES = [self::STORAGE_READ, self::STORAGE_WRITE];

    /**
     * @return list<string> the scopes a user may give a token
     */
    public static function grantable(bool $isAdmin): array
    {
        return $isAdmin ? self::ALL : array_values(array_diff(self::ALL, self::ADMIN_ONLY));
    }

    /**
     * @return list<string> the scopes a user may give a personal access token (the CLI ones included)
     */
    public static function personal(bool $isAdmin): array
    {
        return $isAdmin ? [...self::ALL, ...self::CLI] : self::grantable(false);
    }

    /**
     * What a request needs: the scope, and the table / buckets it touches.
     * Null when the route is not open to tokens.
     *
     * @return array{scope: string, table: ?string, buckets: list<string>, unscoped: bool}|null
     *                                                                                          `unscoped`: the call cannot be tied to one table / bucket (a token restricted to tables / buckets is refused)
     */
    public static function required(Request $request): ?array
    {
        $route = $request->route();
        if ($route === null) {
            return null;
        }

        // The ROUTE that matched (its uri template), never the raw path: the router
        // matches the decoded path, so a percent-encoded variant must not be classified differently.
        $path = trim($route->uri(), '/');
        $read = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        $result = static fn (string $scope, ?string $table = null, array $buckets = [], bool $unscoped = false): array => ['scope' => $scope, 'table' => $table, 'buckets' => $buckets, 'unscoped' => $unscoped];

        if (($rest = self::under($path, (string) config('rest.prefix', 'rest/v1'))) !== null) {
            if (self::isUnder($rest, 'admin')) {
                return $result($read ? self::STUDIO_READ : self::STUDIO_WRITE);
            }
            if (self::isUnder($rest, 'rpc')) {
                $function = $request->route('function') ?? $request->route('publicFunction');
                $table = is_string($function) && preg_match('/^match_([A-Za-z_][A-Za-z0-9_]{0,62})$/', $function, $matches) === 1 ? $matches[1] : null;

                return $table !== null ? $result(self::REST_WRITE, $table) : $result(self::REST_WRITE, null, [], true);
            }
            if ($rest === '') {
                return $result(self::REST_READ, null, [], true);
            }

            $table = $request->route('table') ?? $request->route('publicTable');

            return is_string($table) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $table) === 1
                ? $result($read ? self::REST_READ : self::REST_WRITE, $table)
                : $result($read ? self::REST_READ : self::REST_WRITE, null, [], true);
        }

        if (($storage = self::under($path, (string) config('supabase-storage.routes.prefix', 'storage/v1'))) !== null) {
            if (self::isUnder($storage, 'admin')) {
                return $result($read ? self::STUDIO_READ : self::STUDIO_WRITE);
            }

            $reads = $read || preg_match('#^object/(list|sign|info)(/|$)#', $storage) === 1;
            $scope = $reads && ! preg_match('#^object/upload/#', $storage) ? self::STORAGE_READ : self::STORAGE_WRITE;
            $bucket = $request->route('bucket');

            if (is_string($bucket) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $bucket) === 1) {
                return $result($scope, null, [$bucket]);
            }

            if (in_array($storage, ['object/copy', 'object/move'], true)) {
                $buckets = array_values(array_filter([$request->input('bucketId'), $request->input('destinationBucket', $request->input('bucketId'))], 'is_string'));

                return $result($scope, null, $buckets, $buckets === []);
            }

            return $result($scope, null, [], true);
        }

        if ($path === trim((string) config('graphql.path', 'graphql/v1'), '/')) {
            return $result(self::GRAPHQL, null, [], true);
        }

        if (self::under($path, (string) config('sync.prefix', 'sync/v1')) !== null) {
            return $result(self::SYNC, null, [], true);
        }

        if (($realtime = self::under($path, (string) config('realtime.routes.prefix', 'realtime/v1'))) !== null) {
            return self::isUnder($realtime, 'admin') ? $result($read ? self::STUDIO_READ : self::STUDIO_WRITE) : $result(self::REALTIME);
        }

        if (self::isUnder($path, 'broadcasting') || self::isUnder($path, 'api/broadcasting')) {
            return $result(self::REALTIME);
        }

        if (($vector = self::under($path, (string) config('vector.routes.prefix', 'vector/v1'))) !== null && self::isUnder($vector, 'admin')) {
            return $result($read ? self::STUDIO_READ : self::STUDIO_WRITE);
        }

        // The MCP endpoint: the scope opens the door, every tool then asks for its own scopes.
        if ($path === 'api/mcp') {
            return $result(self::MCP, null, [], true);
        }

        if (self::isUnder($path, 'api/payments')) {
            return $result($read ? self::PAYMENTS_READ : self::PAYMENTS_WRITE);
        }

        if (self::isUnder($path, 'api/files')) {
            return $result($read ? self::STORAGE_READ : self::STORAGE_WRITE, null, [], true);
        }

        if (($cli = self::under($path, 'api/cli/v1')) !== null) {
            return match (true) {
                $cli === 'whoami' => $result(self::ANY),
                $cli === 'schema/push', $cli === 'schema/diff' => $result(self::SCHEMA_WRITE),
                self::isUnder($cli, 'schema') => $result(self::SCHEMA_READ),
                self::isUnder($cli, 'branches') => $result(self::BRANCHES),
                self::isUnder($cli, 'functions') => $result(self::FUNCTIONS),
                default => null,
            };
        }

        if (self::isUnder($path, 'api/studio/impersonation')) {
            return null;
        }

        if (self::isUnder($path, 'api/studio') || self::isUnder($path, 'api/backup')) {
            return $result($read ? self::STUDIO_READ : self::STUDIO_WRITE);
        }

        return null;
    }

    /**
     * Routes no token ever reaches, whatever its scopes (even `studio:write`
     * of an administrator): they hand out data or powers that must stay behind
     * an interactive, freshly authenticated session. `studio:read` keeps the
     * read-only studio endpoints.
     */
    public static function neverWithToken(Request $request): bool
    {
        $route = $request->route();
        if ($route === null) {
            return false;
        }

        $path = trim($route->uri(), '/');
        $read = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);

        foreach (['api/studio/sql', 'api/studio/branches', 'api/studio/vault', 'api/studio/database/restore', 'api/studio/impersonation', 'api/access-tokens', 'api/studio/accounting/exports/link', 'api/accounting/exports/download', 'api/oauth', 'api/studio/oauth', 'api/studio/auth-hooks', 'api/studio/identity-providers', 'api/studio/storage/s3-keys', 'api/studio/api-keys', 'api/studio/ai', 'oauth', '.well-known'] as $prefix) {
            if (self::isUnder($path, $prefix)) {
                return true;
            }
        }

        if (preg_match('#^api/users/[^/]+/access-tokens(/|$)#', $path) === 1
            || preg_match('#^api/backup/archives/[^/]+/(link|download)$#', $path) === 1
            || preg_match('#^api/studio/email-templates/[^/]+/[^/]+/test$#', $path) === 1) {
            return true;
        }

        // Writes that are DDL in disguise (row policies, RLS switch) or that
        // point data at a new destination (backup remotes, log drains, alert
        // channels) or that deploy and run code (edge functions) stay as out of
        // reach as the SQL editor.
        return ! $read && (self::isUnder($path, 'api/studio/platform-settings')
            || self::isUnder($path, 'api/studio/maintenance')
            || self::isUnder($path, 'api/studio/features')
            || self::isUnder($path, 'api/studio/policies')
            || self::isUnder($path, 'api/studio/schema')
            || self::isUnder($path, 'api/studio/database/remotes')
            || self::isUnder($path, 'api/studio/log-drains')
            || self::isUnder($path, 'api/studio/edge-functions')
            || self::isUnder($path, 'api/studio/alerts/channels'));
    }

    private static function isUnder(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /**
     * The part of the path after the prefix ('' for the prefix itself), or null.
     */
    private static function under(string $path, string $prefix): ?string
    {
        $prefix = trim($prefix, '/');

        if ($path === $prefix) {
            return '';
        }

        return str_starts_with($path, $prefix.'/') ? substr($path, strlen($prefix) + 1) : null;
    }
}
