<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\StartImpersonationRequest;
use App\Models\Impersonation;
use App\Models\User;
use App\Services\Impersonation\ImpersonationException;
use App\Services\Impersonation\ImpersonationManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Voir en tant que.
 *
 * - POST   /api/studio/impersonation   start (administrator, recent authentication)
 * - GET    /api/studio/impersonation   history (?user_id=), administrators
 * - DELETE /api/studio/impersonation   end: reachable while the request runs as the
 *   account (ApplyImpersonation lets this call through), outside the admin group
 */
class ImpersonationController extends Controller
{
    public function __construct(private readonly ImpersonationManager $manager) {}

    public function store(StartImpersonationRequest $request): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $target = User::query()->findOrFail((int) $request->validated('user_id'));

        try {
            $record = $this->manager->start(
                $request,
                $admin,
                $target,
                trim((string) $request->validated('reason')),
                $request->validated('minutes') === null ? null : (int) $request->validated('minutes'),
            );
        } catch (ImpersonationException $exception) {
            return new JsonResponse(['message' => $exception->getMessage(), $exception->codeName => true], $exception->status);
        }

        return new JsonResponse(['data' => $this->row($record->setRelation('user', $target))], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $record = $this->manager->current() ?? $this->manager->recordOfSession($request);

        if ($record === null || $record->ended_at !== null) {
            $this->manager->end($request);

            return new JsonResponse(['message' => __('impersonation.none')], 404);
        }

        $this->manager->end($request, 'ended', $record);

        return new JsonResponse(['data' => ['ended' => true]]);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['user_id' => ['nullable', 'integer']]);

        $rows = Impersonation::query()
            ->with(['admin:id,first_name,last_name,email', 'user:id,first_name,last_name,email'])
            ->when($request->filled('user_id'), fn ($query) => $query->where('user_id', (int) $request->input('user_id')))
            ->orderByDesc('started_at')
            ->limit(50)
            ->get();

        return new JsonResponse(['data' => $rows->map(fn (Impersonation $row): array => $this->row($row, true))->all()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Impersonation $record, bool $withAdmin = false): array
    {
        $person = static fn (?User $user): ?array => $user === null ? null : [
            'id' => $user->getKey(),
            'name' => trim((string) $user->name),
            'email' => $user->email,
        ];

        return [
            'id' => $record->getKey(),
            'user' => $person($record->user),
            'admin' => $withAdmin ? $person($record->admin) : null,
            'reason' => $record->reason,
            'started_at' => $record->started_at->toIso8601String(),
            'expires_at' => $record->expires_at->toIso8601String(),
            'ended_at' => $record->ended_at?->toIso8601String(),
            'end_reason' => $record->end_reason,
            'ip' => $withAdmin ? $record->ip : null,
        ];
    }
}
