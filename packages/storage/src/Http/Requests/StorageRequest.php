<?php

namespace SupabaseLaravel\Storage\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Base request: validation errors use the Supabase error shape (400).
 * Authorization is decided by the StorageAuthorizer in the controllers.
 */
abstract class StorageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedAuthorization(): void
    {
        throw StorageException::forbidden();
    }

    protected function failedValidation(Validator $validator): void
    {
        throw StorageException::badRequest((string) $validator->errors()->first(), 'invalid_request');
    }
}
