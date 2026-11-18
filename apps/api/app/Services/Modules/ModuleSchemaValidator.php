<?php

namespace App\Services\Modules;

use Illuminate\Validation\ValidationException;

/**
 * Strict, self-contained validation of the `modules.fields` contract.
 *
 * Kept out of the FormRequest on purpose: the definition is the security
 * boundary of the whole runtime-module feature (field keys end up in JSON paths
 * and in generated validation rules), so it has to be unit-testable in
 * isolation. App\Http\Requests\ModuleRequest simply delegates here.
 *
 * Every message is keyed by its field path (`fields.2.options`), which is what
 * the composer UI highlights.
 */
class ModuleSchemaValidator
{
    /**
     * snake_case, starting with a letter. Anything else is refused: the key is
     * used as a JSON path segment (`data->{key}`) and as a form control name.
     */
    public const KEY_PATTERN = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/';

    /**
     * The longest field key: a record travels offline as one `data__<key>` column and a column name is at most 63
     * characters (the sync push). A longer key is refused HERE, at definition time, rather than never synchronised.
     */
    public const KEY_MAX_LENGTH = 57;

    /**
     * Validate a whole `fields` payload.
     *
     * @param  mixed  $fields
     * @return array<int, array<string, mixed>> the normalised definitions
     *
     * @throws ValidationException
     */
    public function validate($fields): array
    {
        $errors = [];

        if (! is_array($fields)) {
            throw ValidationException::withMessages([
                'fields' => ['The module fields must be provided as a list of field definitions.'],
            ]);
        }

        // A json object ({"0": {...}}) is accepted, an arbitrary map is not.
        $fields = array_values($fields);

        $maxFields = (int) config('modules.max_fields', 100);
        if (count($fields) > $maxFields) {
            throw ValidationException::withMessages([
                'fields' => ["A module cannot declare more than {$maxFields} fields."],
            ]);
        }

        $normalised = [];
        $seenKeys = [];

        foreach ($fields as $index => $field) {
            $path = "fields.{$index}";

            if (! is_array($field)) {
                $errors["{$path}"][] = 'Each field definition must be an object.';

                continue;
            }

            $normalised[] = $this->validateField($field, $path, $seenKeys, $errors);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalised;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, int>  $seenKeys
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function validateField(array $field, string $path, array &$seenKeys, array &$errors): array
    {
        $key = $this->validateKey($field, $path, $seenKeys, $errors);
        $type = $this->validateType($field, $path, $errors);

        $label = $field['label'] ?? null;
        if (! is_string($label) || trim($label) === '') {
            $errors["{$path}.label"][] = 'The field label is required.';
            $label = is_string($label) ? $label : '';
        } elseif (mb_strlen($label) > 120) {
            $errors["{$path}.label"][] = 'The field label must not exceed 120 characters.';
        }

        $required = $this->validateRequiredBoolean($field, 'required', $path, $errors);
        $showInTable = $this->validateRequiredBoolean($field, 'showInTable', $path, $errors);

        $unique = false;
        if (array_key_exists('unique', $field) && $field['unique'] !== null) {
            if (! $this->isBoolish($field['unique'])) {
                $errors["{$path}.unique"][] = 'The unique flag must be a boolean.';
            } else {
                $unique = $this->toBool($field['unique']);
            }
        }

        $order = 0;
        if (! array_key_exists('order', $field) || $field['order'] === null || $field['order'] === '') {
            $errors["{$path}.order"][] = 'The field order is required.';
        } elseif (! is_numeric($field['order']) || (int) $field['order'] != $field['order']) {
            $errors["{$path}.order"][] = 'The field order must be an integer.';
        } elseif ((int) $field['order'] < 0) {
            $errors["{$path}.order"][] = 'The field order must be greater than or equal to 0.';
        } else {
            $order = (int) $field['order'];
        }

        $options = $this->validateOptions($field, $type, $path, $errors);
        [$min, $max] = $this->validateBounds($field, $path, $errors);

        $helpText = $this->validateOptionalString($field, 'helpText', 255, $path, $errors);
        $placeholder = $this->validateOptionalString($field, 'placeholder', 120, $path, $errors);

        $defaultValue = $field['defaultValue'] ?? null;
        $this->validateDefaultValue($defaultValue, $type, $options, $path, $errors);

        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'required' => $required,
            'unique' => $unique,
            'defaultValue' => $defaultValue,
            'options' => $options,
            'min' => $min,
            'max' => $max,
            'helpText' => $helpText,
            'placeholder' => $placeholder,
            'showInTable' => $showInTable,
            'order' => $order,
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, int>  $seenKeys
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateKey(array $field, string $path, array &$seenKeys, array &$errors): string
    {
        $key = $field['key'] ?? null;

        if (! is_string($key) || $key === '') {
            $errors["{$path}.key"][] = 'The field key is required.';

            return '';
        }

        if (! preg_match(self::KEY_PATTERN, $key)) {
            $errors["{$path}.key"][] = "The field key \"{$key}\" must be lower snake_case (letters, digits and single underscores, starting with a letter).";

            return $key;
        }

        if (strlen($key) > self::KEY_MAX_LENGTH) {
            $errors["{$path}.key"][] = "The field key \"{$key}\" is too long: at most ".self::KEY_MAX_LENGTH.' characters (records are synchronised offline under that name).';

            return $key;
        }

        if (in_array($key, (array) config('modules.reserved_field_keys', []), true)) {
            $errors["{$path}.key"][] = "The field key \"{$key}\" is reserved and cannot be used.";

            return $key;
        }

        if (array_key_exists($key, $seenKeys)) {
            $errors["{$path}.key"][] = "The field key \"{$key}\" is already used by another field of this module.";

            return $key;
        }

        $seenKeys[$key] = 1;

        return $key;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateType(array $field, string $path, array &$errors): string
    {
        $types = (array) config('modules.field_types', []);
        $type = $field['type'] ?? null;

        if (! is_string($type) || $type === '') {
            $errors["{$path}.type"][] = 'The field type is required.';

            return '';
        }

        if (! in_array($type, $types, true)) {
            $errors["{$path}.type"][] = "The field type \"{$type}\" is not supported. Allowed types: ".implode(', ', $types).'.';

            return '';
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateRequiredBoolean(array $field, string $attribute, string $path, array &$errors): bool
    {
        if (! array_key_exists($attribute, $field) || $field[$attribute] === null) {
            $errors["{$path}.{$attribute}"][] = "The {$attribute} flag is required.";

            return false;
        }

        if (! $this->isBoolish($field[$attribute])) {
            $errors["{$path}.{$attribute}"][] = "The {$attribute} flag must be a boolean.";

            return false;
        }

        return $this->toBool($field[$attribute]);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, string>>  $errors
     * @return array<int, array{value: mixed, label: string}>|null
     */
    private function validateOptions(array $field, string $type, string $path, array &$errors): ?array
    {
        $needsOptions = in_array($type, (array) config('modules.option_types', []), true);
        $raw = $field['options'] ?? null;
        $provided = array_key_exists('options', $field) && $raw !== null && $raw !== [];

        if (! $needsOptions) {
            if ($provided) {
                $errors["{$path}.options"][] = 'Options are only allowed on fields of type '.implode(' or ', (array) config('modules.option_types', [])).'.';
            }

            return null;
        }

        if (! $provided) {
            $errors["{$path}.options"][] = "A field of type \"{$type}\" must declare at least one option.";

            return [];
        }

        if (! is_array($raw)) {
            $errors["{$path}.options"][] = 'Options must be a list of {value, label} objects.';

            return [];
        }

        $raw = array_values($raw);
        $maxOptions = (int) config('modules.max_options_per_field', 200);

        if (count($raw) > $maxOptions) {
            $errors["{$path}.options"][] = "A field cannot declare more than {$maxOptions} options.";

            return [];
        }

        $options = [];
        $seenValues = [];

        foreach ($raw as $index => $option) {
            $optionPath = "{$path}.options.{$index}";

            if (! is_array($option)) {
                $errors[$optionPath][] = 'Each option must be an object with a value and a label.';

                continue;
            }

            $value = $option['value'] ?? null;
            if ($value === null || $value === '' || (! is_string($value) && ! is_numeric($value) && ! is_bool($value))) {
                $errors["{$optionPath}.value"][] = 'The option value is required and must be a scalar.';

                continue;
            }

            $label = $option['label'] ?? null;
            if (! is_string($label) || trim($label) === '') {
                $errors["{$optionPath}.label"][] = 'The option label is required.';

                continue;
            }

            $stringValue = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            if (in_array($stringValue, $seenValues, true)) {
                $errors["{$optionPath}.value"][] = "The option value \"{$stringValue}\" is duplicated.";

                continue;
            }

            $seenValues[] = $stringValue;
            $options[] = ['value' => $value, 'label' => $label];
        }

        if ($options === [] && ! isset($errors["{$path}.options"])) {
            $errors["{$path}.options"][] = "A field of type \"{$type}\" must declare at least one valid option.";
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, string>>  $errors
     * @return array{0: float|int|null, 1: float|int|null}
     */
    private function validateBounds(array $field, string $path, array &$errors): array
    {
        $bounds = [];

        foreach (['min', 'max'] as $attribute) {
            $value = $field[$attribute] ?? null;

            if ($value === null || $value === '') {
                $bounds[$attribute] = null;

                continue;
            }

            if (! is_numeric($value)) {
                $errors["{$path}.{$attribute}"][] = "The {$attribute} bound must be numeric.";
                $bounds[$attribute] = null;

                continue;
            }

            $bounds[$attribute] = $value + 0;
        }

        if ($bounds['min'] !== null && $bounds['max'] !== null && $bounds['min'] > $bounds['max']) {
            $errors["{$path}.min"][] = 'The min bound cannot be greater than the max bound.';
        }

        return [$bounds['min'], $bounds['max']];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateOptionalString(array $field, string $attribute, int $maxLength, string $path, array &$errors): ?string
    {
        $value = $field[$attribute] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            $errors["{$path}.{$attribute}"][] = "The {$attribute} must be a string.";

            return null;
        }

        if (mb_strlen($value) > $maxLength) {
            $errors["{$path}.{$attribute}"][] = "The {$attribute} must not exceed {$maxLength} characters.";
        }

        return $value;
    }

    /**
     * @param  array<int, array{value: mixed, label: string}>|null  $options
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateDefaultValue($defaultValue, string $type, ?array $options, string $path, array &$errors): void
    {
        if ($defaultValue === null || $defaultValue === '' || $options === null || $options === []) {
            return;
        }

        $allowed = array_map(
            static fn ($option) => is_bool($option['value']) ? ($option['value'] ? '1' : '0') : (string) $option['value'],
            $options
        );

        $candidates = $type === 'multiselect'
            ? (is_array($defaultValue) ? $defaultValue : [$defaultValue])
            : [$defaultValue];

        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                $errors["{$path}.defaultValue"][] = 'The default value must be one of the declared options.';

                return;
            }

            $stringValue = is_bool($candidate) ? ($candidate ? '1' : '0') : (string) $candidate;

            if (! in_array($stringValue, $allowed, true)) {
                $errors["{$path}.defaultValue"][] = "The default value \"{$stringValue}\" is not one of the declared options.";

                return;
            }
        }
    }

    private function isBoolish($value): bool
    {
        return is_bool($value)
            || $value === 0
            || $value === 1
            || $value === '0'
            || $value === '1'
            || $value === 'true'
            || $value === 'false';
    }

    private function toBool($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
