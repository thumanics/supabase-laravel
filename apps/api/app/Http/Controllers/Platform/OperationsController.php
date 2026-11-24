<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Models\Platform\ProjectOperation;
use Illuminate\Http\JsonResponse;

class OperationsController extends PlatformController
{
    /**
     * State of an operation (type, status, last step done, clean error).
     */
    public function show(string $id): JsonResponse
    {
        $operation = ctype_digit($id) && strlen($id) <= 18 ? ProjectOperation::query()->find((int) $id) : null;

        if ($operation === null) {
            return $this->error(404, 'operation_not_found', 'No such operation.');
        }

        return response()->json(['data' => $this->presentOperation($operation)]);
    }
}
