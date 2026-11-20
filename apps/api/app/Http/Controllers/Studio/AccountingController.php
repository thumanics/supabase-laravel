<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Accounting\Entry;
use App\Services\Accounting\AccountingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared by the Studio > Comptabilité controllers (administrators): the answer
 * to a refusal of the engine, the audit trail and the shape of an entry.
 */
abstract class AccountingController extends Controller
{
    protected function refuse(AccountingException $e): JsonResponse
    {
        return new JsonResponse(['message' => $e->getMessage(), 'code' => $e->reason], 422);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function audit(Request $request, string $event, array $properties = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event('accounting.'.$event)
            ->withProperties($properties + ['ip' => $request->ip()])
            ->log('studio accounting');
    }

    /**
     * @return array<string, mixed>
     */
    protected function entryRow(Entry $entry): array
    {
        $entry->loadMissing(['journal', 'fiscalYear']);

        return [
            'id' => $entry->id,
            'reference' => $entry->reference(),
            'number' => $entry->number,
            'journal' => ['code' => $entry->journal->code, 'label' => $entry->journal->label],
            'entry_date' => $entry->entry_date->toDateString(),
            'label' => $entry->label,
            'piece_ref' => $entry->piece_ref,
            'currency' => $entry->currency,
            'status' => $entry->status,
            'source_type' => $entry->source_type,
            'source_id' => $entry->source_id,
            'source_kind' => $entry->source_kind,
            'reverses_entry_id' => $entry->reverses_entry_id,
            'validated_at' => $entry->validated_at?->toIso8601String(),
            'total' => isset($entry->total_debit) ? (int) $entry->total_debit : null,
        ];
    }
}
