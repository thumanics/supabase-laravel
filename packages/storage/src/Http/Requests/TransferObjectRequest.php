<?php

namespace SupabaseLaravel\Storage\Http\Requests;

/**
 * POST /object/move and POST /object/copy.
 */
class TransferObjectRequest extends StorageRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bucketId' => ['required', 'string', 'max:63'],
            'sourceKey' => ['required', 'string', 'max:1024'],
            'destinationKey' => ['required', 'string', 'max:1024'],
            'destinationBucket' => ['sometimes', 'nullable', 'string', 'max:63'],
        ];
    }
}
