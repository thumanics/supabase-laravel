<?php

namespace SupabaseLaravel\Storage\Http\Requests;

/**
 * DELETE /object/{bucket} {prefixes: ["a.png", "folder/b.png"]} (exact names).
 */
class DeleteObjectsRequest extends StorageRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prefixes' => ['required', 'array', 'min:1', 'max:1000'],
            'prefixes.*' => ['required', 'string', 'max:1024'],
        ];
    }
}
