<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\DatabaseBackups;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * POST /api/studio/database/restore {target, confirm}
 *
 * `target` is an ISO 8601 instant with its offset (`2026-11-17T10:00:00Z`),
 * in the past and not older than the oldest full backup the companion
 * reported. `confirm` is the word RESTORE, typed by the administrator.
 * Refused as a whole (403) unless config studio.database.restore_enabled.
 */
class RestoreDatabaseRequest extends FormRequest
{
    public const CONFIRMATION = 'RESTORE';

    private const ISO_8601 = '/\A\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d(\.\d{1,6})?)?(Z|[+-]\d\d:?\d\d)\z/';

    public function authorize(): bool
    {
        if (! (bool) $this->user()?->hasRole('admin')) {
            return false;
        }

        if (! app(DatabaseBackups::class)->restoreEnabled()) {
            throw new HttpResponseException(new JsonResponse(['message' => __('studio.database_restore_disabled')], 403));
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target' => ['bail', 'required', 'string', 'regex:'.self::ISO_8601, 'date'],
            'confirm' => ['required', 'string', Rule::in([self::CONFIRMATION])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target.regex' => __('studio.database_restore_target_format'),
            'target.date' => __('studio.database_restore_target_format'),
            'confirm.in' => __('studio.database_restore_confirm', ['word' => self::CONFIRMATION]),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('target')) {
                    return;
                }

                $target = $this->target();

                if ($target->gte(now())) {
                    $validator->errors()->add('target', __('studio.database_restore_target_future'));

                    return;
                }

                try {
                    $oldest = app(DatabaseBackups::class)->oldestRestorable();
                } catch (Throwable) {
                    $oldest = null;
                }

                if ($oldest === null) {
                    $validator->errors()->add('target', __('studio.database_restore_no_backup'));
                } elseif ($target->lt($oldest)) {
                    $validator->errors()->add('target', __('studio.database_restore_target_too_old', ['date' => $oldest->format('Y-m-d H:i:s').' UTC']));
                }
            },
        ];
    }

    public function target(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->input('target'))->utc();
    }
}
