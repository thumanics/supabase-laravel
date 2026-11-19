<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\AlertSilenceRequest;
use App\Models\AlertSilence;
use App\Services\Studio\Alerts\AlertPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Studio > Alerts, the silences (POST, DELETE /api/studio/alerts/silences):
 * the notifications of a rule, or of every rule, are suppressed until a date;
 * the events are still recorded. Deleting one ends it at once.
 */
class AlertSilencesController extends Controller
{
    public function store(AlertSilenceRequest $request): JsonResponse
    {
        $silence = AlertSilence::query()->create([
            'rule_id' => $request->filled('rule_id') ? (int) $request->input('rule_id') : null,
            'until' => Carbon::parse((string) $request->input('until'))->utc(),
            'reason' => trim((string) $request->input('reason')),
            'created_by' => $request->user()?->getAuthIdentifier(),
        ]);

        $this->record($request, 'alert_silence.created', $silence);

        return new JsonResponse(['data' => AlertPresenter::silence($silence)], 201);
    }

    public function destroy(Request $request, AlertSilence $silence): Response
    {
        $this->record($request, 'alert_silence.deleted', $silence);
        $silence->delete();

        return response()->noContent();
    }

    private function record(Request $request, string $event, AlertSilence $silence): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'silence' => $silence->id,
                'rule' => $silence->rule_id,
                'until' => $silence->until->toIso8601String(),
                'reason' => $silence->reason,
                'ip' => $request->ip(),
            ])
            ->log('studio alerts');
    }
}
