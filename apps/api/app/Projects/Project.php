<?php

declare(strict_types=1);

namespace App\Projects;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\ConfigurationUrlParser;
use Throwable;

/**
 * A project: what ProjectContext needs to serve one customer of the
 * installation (value object, immutable).
 *
 * In single mode there is exactly one, built from the configuration of the
 * process (fromConfig()); in registry mode it is read from the platform
 * registry (ProjectRegistry).
 */
final class Project
{
    public const STATUS_PROVISIONING = 'provisioning';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_DELETING = 'deleting';

    public const STATUS_DELETED = 'deleted';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PROVISIONING,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_DELETING,
        self::STATUS_DELETED,
        self::STATUS_FAILED,
    ];

    /**
     * @param  int|string|null  $id  registry key (null: not registered)
     * @param  string  $ref  20 characters a-z0-9, immutable, the sub-domain
     * @param  string|null  $dbPassword  clear text, never logged nor cached unencrypted
     * @param  string|null  $storageRoot  directory the local disks live under
     * @param  list<string>  $corsOrigins  complete origins (scheme://host[:port])
     * @param  list<string>  $statefulDomains  host[:port] of the Sanctum stateful SPA
     * @param  list<string>  $domains  hosts that select this project
     * @param  array<string, mixed>  $limits  what the platform caps for this project (App\Platform\PlatformLimits); empty: nothing
     */
    public function __construct(
        public readonly int|string|null $id,
        public readonly string $ref,
        public readonly string $name,
        public readonly string $status,
        public readonly string $dbHost,
        public readonly string $dbPort,
        public readonly string $dbName,
        public readonly string $dbUsername,
        public readonly ?string $dbPassword,
        public readonly ?string $dbReadHost = null,
        public readonly ?string $storageRoot = null,
        public readonly ?string $cachePrefix = null,
        public readonly ?string $issuer = null,
        public readonly array $corsOrigins = [],
        public readonly array $statefulDomains = [],
        public readonly ?string $realtimeTenant = null,
        public readonly array $domains = [],
        public readonly array $limits = [],
    ) {}

    /**
     * The project the configuration of this process describes (the current
     * installation). Its reference is derived from the database it uses, so
     * it is the same on every process and every replay.
     */
    public static function fromConfig(Config $config): self
    {
        return self::fromConfigArray($config->all());
    }

    /**
     * @param  array<string, mixed>  $all  a snapshot of config()->all()
     */
    public static function fromConfigArray(array $all): self
    {
        $default = (string) data_get($all, 'database.default', 'pgsql');
        $connection = (array) data_get($all, "database.connections.{$default}", []);

        try {
            $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
        } catch (Throwable) {
            // Keep the raw entry.
        }

        $host = (string) ($connection['host'] ?? '');
        $port = (string) ($connection['port'] ?? '');
        $database = (string) ($connection['database'] ?? '');
        $read = data_get($all, 'database.connections.pgsql_read.host');

        $appUrl = (string) data_get($all, 'app.url', '');
        $domains = [];
        $appHost = parse_url($appUrl, PHP_URL_HOST);
        if (is_string($appHost) && $appHost !== '') {
            $domains[] = strtolower($appHost);
        }

        return new self(
            id: null,
            ref: self::deriveRef($host, $port, $database),
            name: (string) (data_get($all, 'app.name') ?: data_get($all, 'projects.fallback_name', 'Project')),
            status: self::STATUS_ACTIVE,
            dbHost: $host,
            dbPort: $port,
            dbName: $database,
            dbUsername: (string) ($connection['username'] ?? ''),
            dbPassword: isset($connection['password']) ? (string) $connection['password'] : null,
            dbReadHost: is_string($read) && $read !== '' && $read !== $host ? $read : null,
            storageRoot: self::stringOrNull(data_get($all, 'projects.storage_base_root')),
            cachePrefix: self::stringOrNull(data_get($all, 'cache.prefix')),
            issuer: self::stringOrNull(data_get($all, 'supabase-auth.jwt.issuer')),
            corsOrigins: self::strings(data_get($all, 'cors.allowed_origins')),
            statefulDomains: self::strings(data_get($all, 'sanctum.stateful')),
            realtimeTenant: null,
            domains: $domains,
        );
    }

    /**
     * Stable 20 characters (a-z0-9) reference of the installation whose
     * database is host:port/database.
     */
    public static function deriveRef(string $host, string $port, string $database): string
    {
        return substr(hash('sha256', 'project|'.strtolower($host).'|'.$port.'|'.$database), 0, 20);
    }

    /**
     * Token issuer of a project served at $host: the issuer of the
     * installation with the host replaced (null when that one is not a URL).
     */
    public static function issuerFor(string $host, string $installationIssuer): ?string
    {
        $parts = parse_url($installationIssuer);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $host === '') {
            return null;
        }

        return $parts['scheme'].'://'.strtolower($host).(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }

    public static function isValidRef(string $ref): bool
    {
        return preg_match('/^[a-z0-9]{20}$/', $ref) === 1;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Same project, other status.
     */
    public function withStatus(string $status): self
    {
        return new self(
            $this->id, $this->ref, $this->name, $status, $this->dbHost, $this->dbPort, $this->dbName,
            $this->dbUsername, $this->dbPassword, $this->dbReadHost, $this->storageRoot, $this->cachePrefix,
            $this->issuer, $this->corsOrigins, $this->statefulDomains, $this->realtimeTenant, $this->domains, $this->limits,
        );
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $item): string => trim((string) $item), $value),
            static fn (string $item): bool => $item !== '',
        )));
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
