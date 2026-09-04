<?php

namespace App\Http\Requests;

/**
 * Validation for POST /files/upload-complete (single-request upload).
 */
class UploadCompleteRequest extends TemporaryUploadRequest
{
    protected function allowedExtensions(): array
    {
        return array_map('strtolower', (array) config('uploads.complete_extensions', ['pdf']));
    }

    public function rules(): array
    {
        $maxKb = max(1, (int) ceil(((int) config('uploads.max_total_bytes', 50 * 1024 * 1024)) / 1024));

        return [
            'file' => [
                'required',
                'file',
                'mimes:'.implode(',', $this->allowedExtensions()),
                'max:'.$maxKb,
            ],
            'originalName' => $this->originalNameRules(),
            'collection' => $this->collectionRules(),
            'hashField' => $this->hashFieldRules(),
        ];
    }
}
