<?php

namespace App\Http\Requests;

use App\Models\User;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Orion\Http\Requests\Request;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Storage\Rules\StorageObjectRef;
use SupabaseLaravel\Storage\Support\ObjectRef;

class UsersRequest extends Request
{
    public $maxFileSize;

    public function __construct()
    {
        $this->maxFileSize = config('media-library.max_file_size', 10240); // Default to 10MB if not set
    }

    /**
     * Validation rules for storing a user.
     *
     * The password is optional (UsersController::afterStore generates one and
     * mails it) but, when given, follows the rules of every new password:
     * Password::defaults() (AppServiceProvider, 12 characters) and the HIBP
     * leak check, like /api/register and /api/reset-password.
     */
    public function storeRules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'roles' => 'sometimes|array_or_string',
            'roles.*' => 'sometimes|string|exists:roles,name',
            'permissions' => 'sometimes|array_or_string',
            'permissions.*' => 'sometimes|string',
            'birthday' => 'nullable|date|before:today',
            'email' => ['required', 'string', 'email', 'max:255', $this->uniqueEmail()],
            // nullable: null or '' still means "generate one", as before.
            'password' => ['nullable', 'string', Password::defaults(), new NotPwnedPassword],
            'photo' => $this->photoRules(),
        ];
    }

    // Transformez la valeur avant validation
    public function prepareForValidation()
    {
        if ($this->has('permissions') && is_string($this->permissions)) {
            $this->merge([
                'permissions' => json_decode($this->permissions, true),
            ]);
        }
    }

    /**
     * Validation rules for updating a user.
     *
     * The password never changes through a profile update: it goes through
     * /api/reset-password, which checks the current password (or a reset
     * token), the minimum length and the leak check.
     *
     * uuid, slug and confirmed are fillable for the trusted paths only: a
     * profile update that sends them gets a 422 on the field, on /api (which
     * used to write them silently) as on /rest/v1 (where the column grants of
     * the RLS migration would refuse them with a bare 42501).
     */
    public function updateRules(): array
    {
        $userSlug = $this->route('user'); // ou la clé appropriée pour votre route

        return [
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'roles' => 'sometimes|array_or_string',
            'roles.*' => 'sometimes|string|exists:roles,name',
            'permissions' => 'sometimes|array_or_string',
            'permissions.*' => 'sometimes|string',
            'birthday' => 'nullable|date|before:today',
            // Administrators only (UsersController::performUpdate).
            'is_blocked' => ['sometimes', 'boolean'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                $this->uniqueEmail(is_string($userSlug) ? $userSlug : null),
            ],
            'password' => ['prohibited'],
            'uuid' => ['prohibited'],
            'slug' => ['prohibited'],
            'confirmed' => ['prohibited'],
            'photo' => $this->photoRules(),
        ];
    }

    /**
     * The profile photo is either an uploaded image (multipart, legacy path:
     * spatie/laravel-medialibrary through ProcessUserFiles) or a storage
     * object reference `{bucket, path, name, size, type}` sent by the Formly
     * `file` field in its `storage` mode (packages/storage README,
     * "Références d'objets"): the object must exist, belong to the caller
     * (read under their role) and be an image. A foreign or unknown
     * reference answers 422 on `photo`, on /api as on /rest/v1.
     *
     * @return list<mixed>
     */
    private function photoRules(): array
    {
        return [
            'nullable',
            Rule::when(
                ObjectRef::looksLike($this->input('photo')),
                [StorageObjectRef::make()->mimeTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])->maxSize($this->maxFileSize * 1024)],
                ['file', 'mimes:jpg,jpeg,png,gif,webp', 'max:'.$this->maxFileSize],
            ),
        ];
    }

    /**
     * `unique:users,email` evaluated outside the caller's row-level security
     * context. Under the `rls` middleware (/rest/v1) a member only sees their
     * own row, so the standard rule would miss another account's email and
     * the database would answer with a unique violation (409) instead of a
     * validation error (422) with the field, as /api does.
     *
     * @param  string|null  $ignoredSlug  the account being updated
     */
    private function uniqueEmail(?string $ignoredSlug = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoredSlug): void {
            if (! is_string($value) || $value === '') {
                return;
            }

            $taken = Rls::asService(fn (): bool => User::query()
                ->where('email', $value)
                ->when($ignoredSlug !== null, fn ($query) => $query->where('slug', '!=', $ignoredSlug))
                ->exists());

            if ($taken) {
                $fail($this->commonMessages()['unique']);
            }
        };
    }

    public function withValidator($validator)
    {
        $validator->addExtension('array_or_string', function ($attribute, $value, $parameters, $validator) {
            if (is_array($value)) {
                return true;
            }

            if (is_string($value)) {
                try {
                    $array = json_decode($value, true);

                    return is_array($array);
                } catch (\Exception $e) {
                    return false;
                }
            }

            return false;
        });
    }

    /**
     * Common validation messages for the request.
     */
    public function commonMessages(): array
    {
        return [
            'required' => 'The :attribute field is required.',
            'array' => 'The :attribute field must be an array.',
            // 'exists' => 'The selected :attribute is invalid.',
            'string' => 'The :attribute field must be a string.',
            'max' => 'The :attribute field must not exceed :max characters.',
            'email' => 'The :attribute field must be a valid email address.',
            'unique' => 'The :attribute has already been taken.',
            'file' => 'The :attribute must be a file.',
            'mimes' => 'The :attribute must be a file of type: :values.',
            'birthday.date' => 'La date de naissance doit être une date valide.',
            'birthday.before' => 'La date de naissance doit être dans le passé.',
            'max' => [
                'numeric' => 'The :attribute may not be greater than :max.',
                'file' => 'The :attribute may not be greater than :max kilobytes.',
            ],
        ];
    }
}
