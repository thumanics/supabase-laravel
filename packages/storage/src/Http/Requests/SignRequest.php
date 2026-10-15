<?php

namespace SupabaseLaravel\Storage\Http\Requests;

/**
 * POST /object/sign/{bucket}/{path} {expiresIn, transform?}
 * and POST /object/sign/{bucket} {expiresIn, paths}.
 */
class SignRequest extends StorageRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'expiresIn' => ['required', 'integer', 'min:1', 'max:'.(int) config('supabase-storage.signed_url_max_ttl', 604800)],
            'transform' => ['sometimes', 'nullable', 'array'],
        ];

        if ($this->route('path') === null) {
            $rules['paths'] = ['required', 'array', 'min:1', 'max:1000'];
            $rules['paths.*'] = ['required', 'string', 'max:1024'];
        }

        return $rules;
    }
}
