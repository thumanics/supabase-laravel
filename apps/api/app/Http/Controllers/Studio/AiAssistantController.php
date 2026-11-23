<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\AiAssistantRequest;
use App\Services\Studio\Ai\AiAssistant;
use App\Services\Studio\Ai\AiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Studio > AI assistant: a SQL query, a row policy or a module definition
 * written from a sentence.
 *
 * - POST /api/studio/ai/generate {action: sql|policy|module, prompt, table?}
 *
 * Administrators only, never with an access token, behind the `ai_assistant`
 * brick, a rate limit and a daily quota per administrator. The answer is a
 * proposal: nothing is run or stored here (see AiAssistant). Every call is
 * written to the activity log with the action, the table and the lengths;
 * the prompt and the answer only with studio.ai.audit_content.
 */
class AiAssistantController extends Controller
{
    public function __invoke(AiAssistantRequest $request, AiAssistant $assistant): JsonResponse
    {
        $action = $request->string('action')->toString();
        $prompt = $request->string('prompt')->toString();
        $table = $request->filled('table') ? $request->string('table')->toString() : null;
        $userId = $request->user()?->getAuthIdentifier();

        try {
            $result = $assistant->generate($action, $prompt, $table, is_scalar($userId) ? (string) $userId : 'unknown');
        } catch (AiException $exception) {
            $this->audit($request, 'ai_assistant.refused', $action, $table, $prompt, null, $exception->reason);

            return (new JsonResponse([
                'message' => __('studio.ai_'.$exception->reason),
                'code' => 'ai_'.$exception->reason,
                'errors' => $exception->details === [] ? null : $exception->details,
            ], $exception->status))->header('Cache-Control', 'no-store');
        }

        $this->audit($request, 'ai_assistant.generated', $action, $result['table'], $prompt, $result['text'], null);

        return (new JsonResponse(['data' => $result]))->header('Cache-Control', 'no-store');
    }

    private function audit(AiAssistantRequest $request, string $event, string $action, ?string $table, string $prompt, ?string $output, ?string $reason): void
    {
        $properties = [
            'action' => $action,
            'table' => $table,
            'prompt_length' => mb_strlen($prompt),
            'output_length' => $output === null ? null : mb_strlen($output),
            'reason' => $reason,
            'driver' => (string) config('studio.ai.driver', ''),
            'model' => (string) config('studio.ai.model', ''),
            'ip' => $request->ip(),
        ];

        if ((bool) config('studio.ai.audit_content', false)) {
            $properties['prompt'] = Str::limit($prompt, 2000);
            $properties['output'] = $output === null ? null : Str::limit($output, 2000);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties($properties)
            ->log('studio ai assistant');
    }
}
