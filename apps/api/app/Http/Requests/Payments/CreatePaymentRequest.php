<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentProviders;
use App\Services\Payments\PaymentService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/payments. The `Idempotency-Key` header is required (8 to 128
 * characters among letters, digits and `._:-`); the metadata is an object of
 * at most payments.metadata_max_bytes bytes once encoded, 3 levels deep.
 */
class CreatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'provider' => ['required', 'string', Rule::in(PaymentProviders::ALL)],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'currency' => ['required', 'string', Rule::in(array_keys(PaymentMoney::EXPONENTS))],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ().-]{8,24}$/'],
            'description' => ['nullable', 'string', 'max:140'],
            'metadata' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
            'idempotency_key.min' => 'The Idempotency-Key header must have 8 to 128 characters.',
            'idempotency_key.max' => 'The Idempotency-Key header must have 8 to 128 characters.',
            'idempotency_key.regex' => 'The Idempotency-Key header may only hold letters, digits and ._:-',
            'phone.regex' => 'The phone number is not valid.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $metadata = $this->input('metadata');

            if (! is_array($metadata)) {
                return;
            }

            if ($metadata !== [] && array_is_list($metadata)) {
                $validator->errors()->add('metadata', 'The metadata must be an object.');

                return;
            }

            $max = (int) config('payments.metadata_max_bytes', 2048);

            if (strlen((string) json_encode($metadata)) > $max || $this->depth($metadata) > PaymentService::METADATA_MAX_DEPTH) {
                $validator->errors()->add('metadata', "The metadata must stay under {$max} bytes and 3 levels.");
            }
        }];
    }

    /**
     * @param  array<mixed>  $value
     */
    private function depth(array $value): int
    {
        $deepest = 0;

        foreach ($value as $item) {
            if (is_array($item)) {
                $deepest = max($deepest, $this->depth($item));
            } elseif (! is_scalar($item) && $item !== null) {
                return 99;
            }
        }

        return $deepest + 1;
    }

    /**
     * @return array{provider: string, amount: int, currency: string, phone: ?string, description: ?string, metadata: ?array<string, mixed>}
     */
    public function payload(): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->validated();

        return [
            'provider' => (string) $data['provider'],
            'amount' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'phone' => isset($data['phone']) ? (string) $data['phone'] : null,
            'description' => isset($data['description']) ? (string) $data['description'] : null,
            'metadata' => isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : null,
        ];
    }
}
