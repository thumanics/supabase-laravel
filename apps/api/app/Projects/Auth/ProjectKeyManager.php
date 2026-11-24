<?php

declare(strict_types=1);

namespace App\Projects\Auth;

use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectSecrets;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Auth\Models\SigningKey;
use SupabaseLaravel\Auth\Services\KeyManager;

/**
 * The signing keys of the project being served. A project of the registry
 * that owns a keyring (secret `jwt_keys`, created with the project) signs and
 * verifies with it: its JWKS is its own and the private keys never sit in a
 * table its administrators can read. Everything else (single mode, the
 * installation registered as project 1, a project without a keyring) keeps
 * the keys of the table `auth_signing_keys`, unchanged.
 *
 * The keys of a keyring are SigningKey instances that are never saved.
 */
class ProjectKeyManager extends KeyManager
{
    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectSecrets $secrets,
    ) {}

    /**
     * A keyring with its first current key, ready to be stored as the secret
     * `jwt_keys` of a new project.
     */
    public function newKeyring(): string
    {
        return $this->encode([$this->entry(SigningKey::CURRENT)]);
    }

    public function current(): SigningKey
    {
        $keys = $this->keyring();

        if ($keys === null) {
            return parent::current();
        }

        foreach ($keys as $key) {
            if ($key['status'] === SigningKey::CURRENT) {
                return $this->model($key);
            }
        }

        return $this->rotate();
    }

    public function generateStandby(): SigningKey
    {
        if ($this->keyring() === null) {
            return parent::generateStandby();
        }

        return $this->change(function (array $keys): array {
            $entry = $this->entry(SigningKey::STANDBY);
            $keys[] = $entry;

            return [$keys, $entry];
        });
    }

    public function rotate(): SigningKey
    {
        if ($this->keyring() === null) {
            return parent::rotate();
        }

        return $this->change(function (array $keys): array {
            $now = now()->toIso8601String();
            $standby = null;

            foreach ($keys as $index => $key) {
                if ($key['status'] === SigningKey::STANDBY && $standby === null) {
                    $standby = $index;
                } elseif ($key['status'] === SigningKey::PREVIOUS) {
                    $keys[$index]['status'] = SigningKey::RETIRED;
                    $keys[$index]['retired_at'] = $now;
                } elseif ($key['status'] === SigningKey::CURRENT) {
                    $keys[$index]['status'] = SigningKey::PREVIOUS;
                }
            }

            if ($standby === null) {
                $keys[] = $this->entry(SigningKey::STANDBY);
                $standby = array_key_last($keys);
            }

            $keys[$standby]['status'] = SigningKey::CURRENT;
            $keys[$standby]['activated_at'] = $now;

            return [$keys, $keys[$standby]];
        });
    }

    public function verifying(string $kid): ?SigningKey
    {
        $keys = $this->keyring();

        if ($keys === null) {
            return parent::verifying($kid);
        }

        foreach ($keys as $key) {
            if (hash_equals($key['id'], $kid) && in_array($key['status'], [SigningKey::CURRENT, SigningKey::PREVIOUS], true)) {
                return $this->model($key);
            }
        }

        return null;
    }

    public function published(): Collection
    {
        $keys = $this->keyring();

        if ($keys === null) {
            return parent::published();
        }

        $order = [SigningKey::CURRENT => 0, SigningKey::PREVIOUS => 1, SigningKey::STANDBY => 2];
        $published = array_values(array_filter($keys, static fn (array $key): bool => isset($order[$key['status']])));
        usort($published, static fn (array $a, array $b): int => $order[$a['status']] <=> $order[$b['status']]);

        return new Collection(array_map(fn (array $key): SigningKey => $this->model($key), $published));
    }

    public function all(): Collection
    {
        $keys = $this->keyring();

        if ($keys === null) {
            return parent::all();
        }

        return new Collection(array_map(fn (array $key): SigningKey => $this->model($key), array_reverse($keys)));
    }

    public function jwks(): array
    {
        if ($this->keyring() === null) {
            return parent::jwks();
        }

        $this->current();

        return ['keys' => $this->published()->map(fn (SigningKey $key) => $key->toJwk())->values()->all()];
    }

    /**
     * The keyring of the project being served; null when its keys are the
     * ones of its database.
     *
     * @return list<array<string, mixed>>|null
     */
    private function keyring(): ?array
    {
        $project = $this->project();
        $stored = $project === null ? null : $this->secrets->get($project, ProjectSecrets::JWT_KEYS);

        return $stored === null ? null : $this->decode($stored);
    }

    private function project(): ?Project
    {
        if (! $this->context->isRegistry() || $this->context->depth() === 0) {
            return null;
        }

        return $this->context->current();
    }

    /**
     * @param  callable(list<array<string, mixed>>): array{0: list<array<string, mixed>>, 1: array<string, mixed>}  $callback
     */
    private function change(callable $callback): SigningKey
    {
        $project = $this->project();

        $entry = $project === null ? null : $this->secrets->update($project, ProjectSecrets::JWT_KEYS, function (string $stored) use ($callback): array {
            [$keys, $entry] = $callback($this->decode($stored));

            return [$this->encode($keys), $entry];
        });

        if (! is_array($entry)) {
            throw new RuntimeException('The project has no signing keyring.');
        }

        return $this->model($entry);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $status): array
    {
        $now = now()->toIso8601String();

        return array_merge($this->material(), [
            'id' => (string) Str::uuid(),
            'status' => $status,
            'created_at' => $now,
            'activated_at' => $status === SigningKey::CURRENT ? $now : null,
            'retired_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function model(array $entry): SigningKey
    {
        return (new SigningKey)->forceFill([
            'id' => $entry['id'],
            'status' => $entry['status'],
            'algorithm' => $entry['algorithm'],
            'private_key' => $entry['private_key'],
            'public_jwk' => $entry['public_jwk'],
            'activated_at' => $entry['activated_at'] ?? null,
            'retired_at' => $entry['retired_at'] ?? null,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decode(string $stored): array
    {
        $keys = json_decode($stored, true);

        if (! is_array($keys)) {
            throw new RuntimeException('The signing keyring of the project cannot be read.');
        }

        return array_values(array_filter($keys, 'is_array'));
    }

    /**
     * @param  list<array<string, mixed>>  $keys
     */
    private function encode(array $keys): string
    {
        return (string) json_encode($keys, JSON_UNESCAPED_SLASHES);
    }
}
