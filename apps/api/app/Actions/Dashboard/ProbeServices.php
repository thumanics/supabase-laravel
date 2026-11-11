<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * State of the services the platform leans on, for the dashboard. Every
 * probe is bounded (a TCP connect with a short timeout, never an SDK call
 * with its own retries) and isolated: a probe that throws reports `down`,
 * it never fails the request.
 */
class ProbeServices
{
    public const STATUS_OK = 'ok';

    public const STATUS_DOWN = 'down';

    public const STATUS_DISABLED = 'disabled';

    /** Seconds a TCP probe may take. */
    protected const TIMEOUT = 1.0;

    /**
     * @return list<array{key: string, status: string, detail: string|null}>
     */
    public function handle(): array
    {
        $services = [];

        foreach ($this->probes() as $key => $probe) {
            try {
                [$status, $detail] = $probe();
            } catch (Throwable) {
                [$status, $detail] = [self::STATUS_DOWN, null];
            }

            $services[] = ['key' => $key, 'status' => $status, 'detail' => $detail];
        }

        return $services;
    }

    /**
     * @return array<string, callable(): array{0: string, 1: string|null}>
     */
    protected function probes(): array
    {
        return [
            'database' => fn (): array => $this->database(),
            'storage' => fn (): array => $this->storage(),
            'realtime' => fn (): array => $this->realtime(),
            'queue' => fn (): array => $this->queue(),
            'mail' => fn (): array => $this->mail(),
        ];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function database(): array
    {
        $connection = DB::connection();
        $version = (string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        $driver = $connection->getDriverName() === 'pgsql' ? 'PostgreSQL' : ucfirst($connection->getDriverName());

        return [self::STATUS_OK, trim($driver.' '.explode(' ', $version)[0])];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function storage(): array
    {
        $disk = (string) config('supabase-storage.disk', config('filesystems.default'));
        $config = (array) config("filesystems.disks.{$disk}", []);
        $driver = (string) ($config['driver'] ?? '');

        if ($driver === '') {
            return [self::STATUS_DISABLED, null];
        }

        if ($driver === 'local') {
            $root = (string) ($config['root'] ?? '');

            return [is_dir($root) || is_dir(dirname($root)) ? self::STATUS_OK : self::STATUS_DOWN, $driver];
        }

        $endpoint = (string) ($config['endpoint'] ?? '');
        if ($endpoint !== '') {
            $port = parse_url($endpoint, PHP_URL_PORT)
                ?: (parse_url($endpoint, PHP_URL_SCHEME) === 'https' ? 443 : 80);

            return [$this->status((string) parse_url($endpoint, PHP_URL_HOST), (int) $port), $driver];
        }

        // A hosted bucket without an endpoint of our own: nothing to reach
        // cheaply, the driver alone is reported.
        return [self::STATUS_OK, $driver];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function realtime(): array
    {
        $name = (string) config('broadcasting.default');
        $driver = (string) config("broadcasting.connections.{$name}.driver", $name);

        if (in_array($driver, ['null', 'log', ''], true)) {
            return [self::STATUS_DISABLED, $driver ?: null];
        }

        if ($driver !== 'pusher') {
            return [self::STATUS_OK, $driver];
        }

        $options = (array) config("broadcasting.connections.{$name}.options", []);

        return [$this->status((string) ($options['host'] ?? ''), (int) ($options['port'] ?? 443)), $driver];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function queue(): array
    {
        $name = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$name}.driver", $name);

        if ($driver === 'null') {
            return [self::STATUS_DISABLED, $driver];
        }

        if ($driver === 'redis') {
            $redis = (string) config("queue.connections.{$name}.connection", 'default');

            return [$this->status(
                (string) config("database.redis.{$redis}.host", '127.0.0.1'),
                (int) config("database.redis.{$redis}.port", 6379),
            ), $driver];
        }

        // sync and database run on what the request already uses.
        return [self::STATUS_OK, $driver];
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function mail(): array
    {
        $name = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$name}.transport", $name);

        if (in_array($transport, ['log', 'array', ''], true)) {
            return [self::STATUS_DISABLED, $transport ?: null];
        }

        if ($transport === 'smtp') {
            return [$this->status(
                (string) config("mail.mailers.{$name}.host", '127.0.0.1'),
                (int) config("mail.mailers.{$name}.port", 25),
            ), $transport];
        }

        return [self::STATUS_OK, $transport];
    }

    protected function status(string $host, int $port): string
    {
        return $this->reachable($host, $port) ? self::STATUS_OK : self::STATUS_DOWN;
    }

    protected function reachable(string $host, int $port): bool
    {
        if ($host === '' || $port <= 0) {
            return false;
        }

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $error, static::TIMEOUT);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
