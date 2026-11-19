<?php

namespace App\Services\Modules;

use App\Models\Module;
use App\Models\ModuleRecord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Turns a module's stored schema into Laravel validation rules and applies them
 * to an incoming record payload.
 *
 * Only keys declared by the schema survive: anything else is dropped before the
 * document is written, so a caller can never smuggle extra attributes into
 * `module_records.data`.
 */
class ModuleRecordValidator
{
    private const FILE_BUCKET = 'module-files';

    /**
     * @param  array<string, mixed>  $payload  the raw field values sent by the client
     * @return array<string, mixed> the sanitised document to persist
     *
     * @throws ValidationException
     */
    public function validate(Module $module, array $payload, ?ModuleRecord $existing = null): array
    {
        $fields = $module->fieldMap();

        if ($fields === []) {
            return [];
        }

        // PATCH/PUT: validate the resulting document, not just the delta.
        $current = $existing !== null ? (array) ($existing->data ?? []) : [];
        $merged = array_merge($current, $this->onlyDeclared($payload, array_keys($fields)));

        $this->rejectUploadedFiles($merged);

        $validator = Validator::make(
            $merged,
            $this->rules($module),
            $this->messages($module),
            $this->attributes($module)
        );

        $validator->after(function ($validator) use ($module, $merged, $existing, $current) {
            $this->assertUniqueValues($validator, $module, $merged, $existing);
            $this->assertFileReferences($validator, $module, $merged, $current);
        });

        $validator->validate();

        return $this->cast($module, $merged);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(Module $module): array
    {
        $rules = [];

        foreach ($module->fieldDefinitions() as $field) {
            $key = $field['key'];
            $type = $field['type'] ?? 'text';
            $required = (bool) ($field['required'] ?? false);
            $min = $field['min'] ?? null;
            $max = $field['max'] ?? null;

            $rule = [$required && $type !== 'boolean' ? 'required' : 'nullable'];

            switch ($type) {
                case 'number':
                    $rule[] = 'numeric';
                    if (is_numeric($min)) {
                        $rule[] = 'min:'.($min + 0);
                    }
                    if (is_numeric($max)) {
                        $rule[] = 'max:'.($max + 0);
                    }
                    break;

                case 'boolean':
                    // A false boolean must not trip `required`.
                    $rule = ['present', 'boolean'];
                    if (! $required) {
                        $rule = ['nullable', 'boolean'];
                    }
                    break;

                case 'date':
                    $rule[] = 'date';
                    break;

                case 'datetime':
                    $rule[] = 'date';
                    break;

                case 'email':
                    $rule[] = 'string';
                    $rule[] = 'email';
                    $rule[] = 'max:255';
                    break;

                case 'url':
                    $rule[] = 'string';
                    $rule[] = 'url';
                    $rule[] = 'max:2048';
                    break;

                case 'phone':
                    $rule[] = 'string';
                    $rule[] = 'max:40';
                    break;

                case 'file':
                    // Uploads keep going through FileUploadController; here we
                    // only ever accept the resulting path or URL.
                    $rule[] = 'string';
                    $rule[] = 'max:2048';
                    break;

                case 'select':
                    $rule[] = Rule::in($this->optionValues($field));
                    break;

                case 'multiselect':
                    $rule[] = 'array';
                    $rules[$key.'.*'] = ['nullable', Rule::in($this->optionValues($field))];
                    break;

                case 'richtext':
                case 'textarea':
                case 'text':
                default:
                    $rule[] = 'string';
                    if (is_numeric($min)) {
                        $rule[] = 'min:'.(int) $min;
                    }
                    $rule[] = 'max:'.(is_numeric($max) ? (int) $max : 65535);
                    break;
            }

            $rules[$key] = $rule;
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(Module $module): array
    {
        $attributes = [];

        foreach ($module->fieldDefinitions() as $field) {
            $attributes[$field['key']] = $field['label'] ?? $field['key'];
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    public function messages(Module $module): array
    {
        $messages = [];

        foreach ($module->fieldDefinitions() as $field) {
            if (in_array($field['type'] ?? '', ['select', 'multiselect'], true)) {
                $messages[$field['key'].'.in'] = 'The selected :attribute is not one of the allowed options.';
                $messages[$field['key'].'.*.in'] = 'The selected :attribute is not one of the allowed options.';
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $declared
     * @return array<string, mixed>
     */
    private function onlyDeclared(array $payload, array $declared): array
    {
        return array_intersect_key($payload, array_flip($declared));
    }

    /**
     * Hard stop on binary uploads: a record document is json, and letting an
     * UploadedFile through would silently serialise to an unusable value.
     *
     * @param  array<string, mixed>  $payload
     */
    private function rejectUploadedFiles(array $payload): void
    {
        foreach ($payload as $key => $value) {
            $candidates = is_array($value) ? $value : [$value];

            foreach ($candidates as $candidate) {
                if ($candidate instanceof UploadedFile) {
                    throw ValidationException::withMessages([
                        $key => ['File uploads must be sent to the file upload endpoint first; send the resulting path here.'],
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<int, mixed>
     */
    private function optionValues(array $field): array
    {
        $values = [];

        foreach ((array) ($field['options'] ?? []) as $option) {
            if (is_array($option) && array_key_exists('value', $option)) {
                $values[] = $option['value'];
            }
        }

        return $values;
    }

    /**
     * A `file` field may name `module-files/<object>` only when the object is the caller's own, or one the caller
     * already reads through a record of a module open to them (copying a reference between records), or when the
     * caller is an administrator. An object that does not exist yet (an upload still queued on a device) is let
     * through: it is judged when it is read (public.module_file_readable_by()). A value the record already holds
     * is left alone.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $current
     */
    private function assertFileReferences($validator, Module $module, array $document, array $current): void
    {
        $user = request()->user();

        if ($user === null || DB::connection()->getDriverName() !== 'pgsql' || $user->hasRole('admin')) {
            return;
        }

        $prefix = self::FILE_BUCKET.'/';

        foreach ($module->fieldMap() as $key => $field) {
            $value = $document[$key] ?? null;

            if (($field['type'] ?? null) !== 'file' || ! is_string($value) || ! str_starts_with($value, $prefix) || strlen($value) === strlen($prefix)) {
                continue;
            }

            if (($current[$key] ?? null) === $value) {
                continue;
            }

            $name = substr($value, strlen($prefix));
            $owner = DB::table('storage_objects')->where('bucket_id', self::FILE_BUCKET)->where('name', $name)->value('owner_id');

            if ($owner === null || (string) $owner === (string) $user->getKey()) {
                continue;
            }

            $readable = DB::selectOne('select public.module_file_readable_by(?, ?, ?) as ok', [self::FILE_BUCKET, $name, (string) $user->getKey()]);

            if (! (bool) ($readable->ok ?? false)) {
                $validator->errors()->add($key, __('validation.module_file_not_readable'));
            }
        }
    }

    /**
     * Per-module uniqueness for fields flagged `unique`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertUniqueValues($validator, Module $module, array $payload, ?ModuleRecord $existing): void
    {
        foreach ($module->fieldDefinitions() as $field) {
            if (! ($field['unique'] ?? false)) {
                continue;
            }

            $key = $field['key'];
            $value = $payload[$key] ?? null;

            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            $query = ModuleRecord::query()
                ->where('module_id', $module->id)
                ->whereDataEquals($key, $value);

            if ($existing !== null) {
                $query->where('id', '!=', $existing->id);
            }

            if ($query->exists()) {
                $label = $field['label'] ?? $key;
                $validator->errors()->add($key, "The {$label} has already been taken.");
            }
        }
    }

    /**
     * Normalise the validated values to the json types the front expects back.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function cast(Module $module, array $payload): array
    {
        $document = [];

        foreach ($module->fieldDefinitions() as $field) {
            $key = $field['key'];

            if (! array_key_exists($key, $payload)) {
                if (($field['defaultValue'] ?? null) !== null) {
                    $document[$key] = $field['defaultValue'];
                }

                continue;
            }

            $value = $payload[$key];

            if ($value === null) {
                $document[$key] = null;

                continue;
            }

            switch ($field['type'] ?? 'text') {
                case 'number':
                    $document[$key] = $value + 0;
                    break;
                case 'boolean':
                    $document[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                    break;
                case 'multiselect':
                    $document[$key] = array_values((array) $value);
                    break;
                default:
                    $document[$key] = $value;
                    break;
            }
        }

        return $document;
    }
}
