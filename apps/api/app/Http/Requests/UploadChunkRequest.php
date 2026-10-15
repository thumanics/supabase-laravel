<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

/**
 * Validation for POST /files/upload-chunk.
 */
class UploadChunkRequest extends TemporaryUploadRequest
{
    protected function allowedExtensions(): array
    {
        return array_map('strtolower', (array) config('uploads.allowed_extensions', []));
    }

    public function rules(): array
    {
        $maxChunks = max(1, (int) config('uploads.max_chunks', 2000));
        $chunkMaxKb = max(1, (int) ceil(((int) config('uploads.chunk_max_bytes', 5 * 1024 * 1024)) / 1024));

        return [
            'file' => ['required', 'file', 'max:'.$chunkMaxKb],
            'chunkIndex' => ['required', 'integer', 'min:0', 'max:'.($maxChunks - 1)],
            'totalChunks' => ['required', 'integer', 'min:1', 'max:'.$maxChunks],
            'fileIdentifier' => [
                'required',
                'string',
                'regex:'.config('uploads.identifier_pattern', '/^[A-Za-z0-9._-]{1,120}$/'),
            ],
            'originalName' => $this->originalNameRules(),
            'collection' => $this->collectionRules(),
            'hashField' => $this->hashFieldRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['chunkIndex', 'totalChunks'])) {
                return;
            }

            if ((int) $this->input('chunkIndex') >= (int) $this->input('totalChunks')) {
                $validator->errors()->add('chunkIndex', __("L'index du chunk doit être inférieur au nombre total de chunks."));
            }
        });
    }
}
