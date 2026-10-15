<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared validation for the temporary upload endpoints (FileUploadController).
 *
 * Client-supplied names are never trusted for anything but the extension: the
 * file on disk is always renamed to a UUID by the controller.
 */
abstract class TemporaryUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Extensions accepted by this endpoint (lower-case, without the dot).
     *
     * @return list<string>
     */
    abstract protected function allowedExtensions(): array;

    /**
     * Lower-case extension taken from the validated `originalName`.
     */
    public function safeExtension(): string
    {
        return self::extensionOf((string) $this->input('originalName'));
    }

    public static function extensionOf(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * @return array<int, mixed>
     */
    protected function originalNameRules(): array
    {
        return [
            'required',
            'string',
            'regex:'.config('uploads.original_name_pattern', '/^[A-Za-z0-9._-]{1,120}$/'),
            function (string $attribute, mixed $value, Closure $fail): void {
                $extension = self::extensionOf((string) $value);

                if ($extension === '' || ! in_array($extension, $this->allowedExtensions(), true)) {
                    $fail(__("Le type de fichier n'est pas autorisé."));
                }
            },
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function collectionRules(): array
    {
        return [
            'required',
            'string',
            'regex:'.config('uploads.collection_pattern', '/^[A-Za-z0-9._-]{1,64}$/'),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function hashFieldRules(): array
    {
        return ['nullable', 'string', 'max:255'];
    }

    public function messages(): array
    {
        return [
            'fileIdentifier.regex' => __("L'identifiant du fichier contient des caractères non autorisés."),
            'originalName.regex' => __('Le nom du fichier contient des caractères non autorisés (lettres, chiffres, point, tiret et underscore uniquement).'),
            'collection.regex' => __('La collection contient des caractères non autorisés.'),
            'file.max' => __('Le fichier dépasse la taille maximale autorisée.'),
            'file.mimes' => __("Le type de fichier n'est pas autorisé."),
        ];
    }
}
