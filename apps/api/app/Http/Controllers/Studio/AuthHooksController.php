<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\AuthHook;
use App\Services\AuthHooks\AuthHooks;
use App\Services\AuthHooks\HookError;
use App\Services\AuthHooks\HttpHookRunner;
use App\Services\AuthHooks\PostgresHookRunner;
use App\Services\Vault\Vault;
use App\Services\Vault\VaultException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Studio > Hooks d'authentification (administrators, never with a token).
 *
 * - GET  /api/studio/auth-hooks                 the hook points and their configuration
 * - PUT  /api/studio/auth-hooks/{hook}          {enabled, type, target, failure_mode, timeout_ms}
 * - POST /api/studio/auth-hooks/{hook}/secret   new signing secret of a webhook
 * - POST /api/studio/auth-hooks/{hook}/test     calls the hook with a sample event
 *
 * The signing secret of a webhook is made here, kept in the vault and
 * returned once: when the webhook is first saved, when its address changes
 * (a new destination never inherits the secret of the previous one) and on
 * request. Every write and the test need a recent authentication and are
 * logged without the secret.
 */
class AuthHooksController extends Controller
{
    public function __construct(
        private readonly AuthHooks $hooks,
        private readonly PostgresHookRunner $postgres,
        private readonly HttpHookRunner $http,
        private readonly Vault $vault,
    ) {}

    public function index(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'hooks' => array_map(fn (string $hook): array => $this->present($hook), array_keys(AuthHooks::HOOKS)),
            'meta' => [
                'types' => AuthHook::TYPES,
                'failure_modes' => AuthHook::FAILURE_MODES,
                'timeout_ms' => [
                    'min' => (int) config('auth-hooks.timeout_ms.min', 100),
                    'max' => (int) config('auth-hooks.timeout_ms.max', 10000),
                    'default' => (int) config('auth-hooks.timeout_ms.default', 2000),
                ],
                'postgres_role' => (string) config('auth-hooks.postgres.role', 'supabase_auth_admin'),
                'protected_claims' => AuthHooks::PROTECTED_CLAIMS,
            ],
        ]]);
    }

    public function update(Request $request, string $hook): JsonResponse
    {
        $this->assertHook($hook);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'type' => ['required', Rule::in(AuthHook::TYPES)],
            'target' => ['nullable', 'string', 'max:2048', 'required_if:enabled,true'],
            'failure_mode' => ['required', Rule::in(AuthHook::FAILURE_MODES)],
            'timeout_ms' => ['required', 'integer', 'min:'.(int) config('auth-hooks.timeout_ms.min', 100), 'max:'.(int) config('auth-hooks.timeout_ms.max', 10000)],
        ]);

        $type = (string) $data['type'];
        $target = trim((string) ($data['target'] ?? ''));

        if ($target !== '') {
            $this->assertTarget($type, $target);
        }

        $row = AuthHook::query()->firstOrNew(['hook' => $hook]);
        $previousTarget = $row->exists && $row->type === AuthHook::TYPE_HTTP ? (string) $row->target : null;

        $row->fill([
            'enabled' => (bool) $data['enabled'],
            'type' => $type,
            'target' => $target !== '' ? $target : null,
            'failure_mode' => (string) $data['failure_mode'],
            'timeout_ms' => (int) $data['timeout_ms'],
            'updated_by' => $request->user()?->getAuthIdentifier(),
        ]);

        // A webhook is signed: a secret is made for a new destination.
        $secret = null;

        if ($type === AuthHook::TYPE_HTTP && $target !== '' && ($previousTarget !== $target || ! $this->vault->exists(AuthHooks::secretName($hook)))) {
            $secret = $this->newSecret($request, $hook);
        }

        $row->save();
        $this->hooks->forgetCache();

        $this->record($request, 'auth_hook.updated', $hook, ['secret_generated' => $secret !== null]);

        return new JsonResponse(['data' => $this->present($hook) + ($secret !== null ? ['secret' => $secret] : [])]);
    }

    public function rotateSecret(Request $request, string $hook): JsonResponse
    {
        $this->assertHook($hook);

        if ($this->hooks->config($hook)['type'] !== AuthHook::TYPE_HTTP) {
            throw ValidationException::withMessages(['hook' => __('validation.in', ['attribute' => 'type'])]);
        }

        $secret = $this->newSecret($request, $hook);
        $this->record($request, 'auth_hook.secret_rotated', $hook);

        return new JsonResponse(['data' => $this->present($hook) + ['secret' => $secret]]);
    }

    public function test(Request $request, string $hook): JsonResponse
    {
        $this->assertHook($hook);

        $result = $this->hooks->test($hook);

        $this->record($request, 'auth_hook.tested', $hook, ['ok' => $result['ok'], 'reason' => $result['reason']]);

        return new JsonResponse(['data' => $result + ['event' => $this->hooks->sampleEvent($hook)]]);
    }

    private function assertHook(string $hook): void
    {
        abort_unless(AuthHooks::exists($hook), 404);
    }

    /**
     * A function that exists with the agreed signature, or a URL the server
     * may call.
     */
    private function assertTarget(string $type, string $target): void
    {
        if ($type === AuthHook::TYPE_POSTGRES) {
            if (PostgresHookRunner::parse($target) === null) {
                throw ValidationException::withMessages(['target' => __('studio.auth_hook_function_format')]);
            }

            if (! $this->postgres->exists($target)) {
                throw ValidationException::withMessages(['target' => __('studio.auth_hook_function_missing')]);
            }

            return;
        }

        try {
            $this->http->vet($target);
        } catch (HookError $error) {
            throw ValidationException::withMessages(['target' => __('studio.auth_hook_url_refused', ['reason' => $error->getMessage()])]);
        }
    }

    private function newSecret(Request $request, string $hook): string
    {
        $secret = HttpHookRunner::generateSecret();
        $user = $request->user()?->getAuthIdentifier();

        try {
            $this->vault->put(AuthHooks::secretName($hook), $secret, "Signing secret of the {$hook} auth hook (webhook).", is_numeric($user) ? (int) $user : null, is_numeric($user) ? (string) $user : 'system');
        } catch (VaultException $exception) {
            throw ValidationException::withMessages(['target' => __('studio.auth_hook_vault_unavailable')]);
        }

        return $secret;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(string $hook): array
    {
        $config = $this->hooks->config($hook);
        $row = AuthHook::query()->where('hook', $hook)->first();

        return [
            'hook' => $hook,
            'enabled' => $config['enabled'],
            'type' => $config['type'],
            'target' => $config['target'],
            'failure_mode' => $config['failure_mode'],
            'default_failure_mode' => AuthHooks::HOOKS[$hook],
            'timeout_ms' => $config['timeout_ms'],
            'secret_configured' => $this->vault->exists(AuthHooks::secretName($hook)),
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(Request $request, string $event, string $hook, array $extra = []): void
    {
        $config = $this->hooks->config($hook);

        activity('security')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'hook' => $hook,
                'enabled' => $config['enabled'],
                'type' => $config['type'],
                // A webhook address without its query string: it may carry a key.
                'target' => $config['target'] !== null ? preg_split('/[?#]/', $config['target'], 2)[0] : null,
                'failure_mode' => $config['failure_mode'],
                'timeout_ms' => $config['timeout_ms'],
                'ip' => $request->ip(),
            ] + $extra)
            ->log('studio auth hooks');
    }
}
