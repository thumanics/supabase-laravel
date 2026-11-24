<?php

declare(strict_types=1);

namespace App\Projects;

use App\Models\Platform\ProjectSecret;
use Closure;

/**
 * The secrets of a project (registry table `project_secrets`, encrypted with
 * the application key): its signing keyring, the secret of its realtime
 * tenant. Read lazily, never when a project is entered, and never cached
 * outside the process. A project that is not in the registry (single mode)
 * has none.
 */
class ProjectSecrets
{
    /** The ES256 keyring of the access tokens (JSON list). */
    public const JWT_KEYS = 'jwt_keys';

    /** HS256 secret of the realtime (Phoenix) tenant of the project. */
    public const REALTIME_JWT_SECRET = 'realtime_jwt_secret';

    /** @var array<string, array<string, string|null>> project id => key => value */
    private array $memo = [];

    public function get(Project $project, string $key): ?string
    {
        if ($project->id === null) {
            return null;
        }

        $id = (string) $project->id;

        if (! array_key_exists($id, $this->memo) || ! array_key_exists($key, $this->memo[$id])) {
            $value = ProjectSecret::query()->where('project_id', $project->id)->where('key', $key)->value('ciphertext');
            $this->memo[$id][$key] = is_string($value) && $value !== '' ? $value : null;
        }

        return $this->memo[$id][$key];
    }

    public function put(int|string $projectId, string $key, string $value): void
    {
        ProjectSecret::query()->updateOrCreate(['project_id' => $projectId, 'key' => $key], ['ciphertext' => $value]);
        $this->flush();
    }

    /** Keeps the secret the project already has, or stores the generated one. */
    public function ensure(int|string $projectId, string $key, Closure $generate): string
    {
        $existing = ProjectSecret::query()->where('project_id', $projectId)->where('key', $key)->value('ciphertext');

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $value = (string) $generate();
        $this->put($projectId, $key, $value);

        return $value;
    }

    /**
     * Read-modify-write of one secret under a row lock: two rotations at the
     * same time never lose a key. Returns what the callback returns next to
     * the new value.
     *
     * @template T
     *
     * @param  Closure(string): array{0: string, 1: T}  $change
     * @return T|null null when the project has no such secret
     */
    public function update(Project $project, string $key, Closure $change): mixed
    {
        if ($project->id === null) {
            return null;
        }

        try {
            return ProjectSecret::query()->getConnection()->transaction(function () use ($project, $key, $change) {
                $row = ProjectSecret::query()->where('project_id', $project->id)->where('key', $key)->lockForUpdate()->first();

                if ($row === null) {
                    return null;
                }

                [$value, $result] = $change((string) $row->ciphertext);
                $row->forceFill(['ciphertext' => $value])->save();

                return $result;
            });
        } finally {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->memo = [];
    }
}
