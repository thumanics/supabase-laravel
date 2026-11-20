<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentProviders;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/payments/test: a payment of the signed-in administrator, in
 * a provider that is in test mode.
 */
class PaymentTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::in(PaymentProviders::ALL)],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'currency' => ['required', 'string', Rule::in(array_keys(PaymentMoney::EXPONENTS))],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ().-]{8,24}$/'],
        ];
    }
}
