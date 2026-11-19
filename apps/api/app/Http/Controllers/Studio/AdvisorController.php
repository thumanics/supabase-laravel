<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\Advisor\AdvisorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Advisor: findings computed from the catalogs (security and
 * performance), each with a suggested fix as SQL text that is never run.
 *
 * - GET    /api/studio/advisor                  the report (cached 60 s; ?refresh=1 recomputes)
 * - POST   /api/studio/advisor/dismissals       hide a finding (rule + object)
 * - DELETE /api/studio/advisor/dismissals       show it again
 *
 * The rules are listed in config studio.advisor.rules; each one is run on
 * its own and reports itself unavailable instead of failing the page.
 */
class AdvisorController extends Controller
{
    public function index(Request $request, AdvisorService $advisor): JsonResponse
    {
        return new JsonResponse(['data' => $advisor->report($request->boolean('refresh'))]);
    }

    public function dismiss(Request $request, AdvisorService $advisor): JsonResponse
    {
        [$rule, $object] = $this->target($request, $advisor);

        $advisor->dismiss($rule, $object, $request->user()?->getKey());

        activity('studio')
            ->causedBy($request->user())
            ->event('advisor.dismissed')
            ->withProperties(['rule' => $rule, 'object' => $object, 'ip' => $request->ip()])
            ->log('studio advisor');

        return new JsonResponse(['data' => ['rule' => $rule, 'object' => $object, 'dismissed' => true]], 201);
    }

    public function restore(Request $request, AdvisorService $advisor): JsonResponse
    {
        [$rule, $object] = $this->target($request, $advisor);

        $advisor->restore($rule, $object);

        activity('studio')
            ->causedBy($request->user())
            ->event('advisor.restored')
            ->withProperties(['rule' => $rule, 'object' => $object, 'ip' => $request->ip()])
            ->log('studio advisor');

        return new JsonResponse(['data' => ['rule' => $rule, 'object' => $object, 'dismissed' => false]]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function target(Request $request, AdvisorService $advisor): array
    {
        $data = $request->validate([
            'rule' => ['required', 'string', 'max:64'],
            'object' => ['required', 'string', 'max:500'],
        ]);

        abort_unless($advisor->knows($data['rule']), 422, 'Unknown rule.');

        return [$data['rule'], $data['object']];
    }
}
