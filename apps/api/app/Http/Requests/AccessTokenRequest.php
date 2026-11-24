<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * POST /api/access-tokens: name, expiry (required, at most a year), scopes of
 * the catalogue (the administrator scopes only for an administrator), optional
 * restriction to tables / buckets and an optional list of addresses or CIDR
 * ranges.
 */
class AccessTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = now()->addDays((int) config('access-tokens.max_days', 365))->endOfDay();

        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'expires_at' => ['required', 'date', 'after:now', 'before_or_equal:'.$max->toDateTimeString()],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string', 'distinct', 'in:'.implode(',', AccessTokenScopes::personal(true))],
            'tables' => ['nullable', 'array', 'max:100'],
            'tables.*' => ['string', 'regex:/^[A-Za-z_][A-Za-z0-9_]{0,62}$/'],
            'buckets' => ['nullable', 'array', 'max:100'],
            'buckets.*' => ['string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'ip_allowlist' => ['nullable', 'array', 'max:50'],
            'ip_allowlist.*' => ['string', function (string $attribute, mixed $value, \Closure $fail): void {
                $range = explode('/', (string) $value, 2);
                $isIp = filter_var($range[0], FILTER_VALIDATE_IP) !== false;
                $bits = $range[1] ?? null;
                $isV6 = str_contains($range[0], ':');
                $validBits = $bits === null || (ctype_digit($bits) && (int) $bits <= ($isV6 ? 128 : 32));

                if (! $isIp || ! $validBits || ! IpUtils::checkIp($range[0], (string) $value)) {
                    $fail(__('validation.ip'));
                }
            }],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $scopes = (array) $this->input('scopes', []);
                $isAdmin = (bool) $this->user()?->hasRole('admin');

                if (! $isAdmin && array_intersect($scopes, AccessTokenScopes::ADMIN_ONLY) !== []) {
                    $validator->errors()->add('scopes', __('validation.in', ['attribute' => 'scopes']));
                }

                if ($this->filled('tables') && array_intersect($scopes, [...AccessTokenScopes::TABLE_SCOPES, AccessTokenScopes::GRAPHQL, AccessTokenScopes::SYNC]) === []) {
                    $validator->errors()->add('tables', __('validation.prohibited', ['attribute' => 'tables']));
                }

                if ($this->filled('buckets') && array_intersect($scopes, AccessTokenScopes::BUCKET_SCOPES) === []) {
                    $validator->errors()->add('buckets', __('validation.prohibited', ['attribute' => 'buckets']));
                }
            },
        ];
    }
}
