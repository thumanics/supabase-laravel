<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Auth\Support\BanDuration;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * `{duration}`: Supabase `ban_duration` ("30m", "1h", "24h", "7d", minutes
 * as a number); "none" is refused here, POST .../unban lifts a ban.
 */
class BanUserRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('supabase-auth.ban.max_duration_minutes', 525600);

        return [
            'duration' => [
                'required',
                'string',
                'max:16',
                function (string $attribute, mixed $value, \Closure $fail) use ($max): void {
                    $minutes = BanDuration::isValid((string) $value) ? BanDuration::toMinutes((string) $value) : null;

                    if ($minutes === null) {
                        $fail('The ban duration is invalid (expected 30m, 1h, 24h, 7d or a number of minutes).');
                    } elseif ($minutes > $max) {
                        $fail("The ban duration cannot exceed {$max} minutes.");
                    }
                },
            ],
        ];
    }

    public function minutes(): int
    {
        return (int) BanDuration::toMinutes((string) $this->input('duration'));
    }
}
