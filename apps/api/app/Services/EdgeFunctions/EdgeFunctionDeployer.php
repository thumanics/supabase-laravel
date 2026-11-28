<?php

declare(strict_types=1);

namespace App\Services\EdgeFunctions;

use App\Models\EdgeFunction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What the Studio and the CLI do to a function: deploy (create or replace
 * its code), change its settings, delete it. Each change is written to the
 * activity log (`studio`), never with the code itself: its checksum, its
 * version and the number of files.
 */
class EdgeFunctionDeployer
{
    public function __construct(private readonly EdgeFunctionStore $store) {}

    /**
     * Writes the code and records the deployment: a new function, or the
     * next version of an existing one (the settings that are not given keep
     * their value).
     *
     * @param  array<string, string>  $files  relative path => content
     * @param  array{name?: ?string, verify_jwt?: ?bool, entrypoint?: ?string}  $settings
     * @return array{function: EdgeFunction, created: bool}
     */
    public function deploy(string $slug, array $files, array $settings, Request $request, string $via): array
    {
        return Cache::lock('edge-functions:'.$this->store->directoryKey($slug), 30)->block(10, function () use ($slug, $files, $settings, $request, $via): array {
            $function = EdgeFunction::query()->where('slug', $slug)->first();
            $created = $function === null;
            $function ??= new EdgeFunction(['slug' => $slug, 'version' => 0, 'status' => EdgeFunction::ACTIVE, 'verify_jwt' => true]);

            $this->store->write($slug, $files);

            $paths = array_keys($files);
            sort($paths, SORT_STRING);

            $function->name = trim((string) ($settings['name'] ?? '')) !== '' ? trim((string) $settings['name']) : ($function->name ?? $slug);
            if (array_key_exists('verify_jwt', $settings) && $settings['verify_jwt'] !== null) {
                $function->verify_jwt = (bool) $settings['verify_jwt'];
            }
            $entrypoint = (string) ($settings['entrypoint'] ?? '');
            $function->entrypoint = $entrypoint !== '' ? $entrypoint : ($function->entrypoint ?? 'index.ts');
            $function->files = $paths;
            $function->checksum = EdgeFunctionStore::checksum($files);
            $function->size = array_sum(array_map('strlen', $files));
            $function->version = (int) $function->version + 1;
            $function->updated_by = $this->userId($request->user());
            $function->save();

            $this->record($request, $created ? 'edge_function.created' : 'edge_function.deployed', $function, ['via' => $via]);

            return ['function' => $function, 'created' => $created];
        });
    }

    /**
     * @param  array{name?: ?string, verify_jwt?: ?bool, status?: ?string}  $settings
     */
    public function update(EdgeFunction $function, array $settings, Request $request): EdgeFunction
    {
        if (isset($settings['name']) && trim($settings['name']) !== '') {
            $function->name = trim($settings['name']);
        }
        if (isset($settings['verify_jwt'])) {
            $function->verify_jwt = (bool) $settings['verify_jwt'];
        }
        if (isset($settings['status'])) {
            $function->status = $settings['status'];
        }

        $changes = array_keys($function->getDirty());
        $function->updated_by = $this->userId($request->user());
        $function->save();

        $this->record($request, 'edge_function.updated', $function, ['changed' => $changes]);

        return $function;
    }

    public function delete(EdgeFunction $function, Request $request, string $via): void
    {
        $this->store->delete($function->slug);
        $this->record($request, 'edge_function.deleted', $function, ['via' => $via]);
        $function->delete();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function record(Request $request, string $event, EdgeFunction $function, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'function' => $function->id,
                'slug' => $function->slug,
                'version' => $function->version,
                'checksum' => $function->checksum,
                'files' => count($function->files ?? []),
                'size' => $function->size,
                'verify_jwt' => $function->verify_jwt,
                'status' => $function->status,
                'ip' => $request->ip(),
            ] + $extra)
            ->log('studio edge functions');
    }

    /**
     * What a response says of a function (never the code: see EdgeFunctionStore::read).
     *
     * @return array<string, mixed>
     */
    public static function present(EdgeFunction $function): array
    {
        return [
            'id' => $function->id,
            'slug' => $function->slug,
            'name' => $function->name,
            'status' => $function->status,
            'version' => $function->version,
            'verify_jwt' => $function->verify_jwt,
            'entrypoint' => $function->entrypoint,
            'checksum' => $function->checksum,
            'files' => $function->files,
            'size' => $function->size,
            'url' => '/functions/v1/'.$function->slug,
            'created_at' => $function->created_at?->toIso8601String(),
            'updated_at' => $function->updated_at?->toIso8601String(),
        ];
    }

    private function userId(?Authenticatable $user): ?int
    {
        $id = $user?->getAuthIdentifier();

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
