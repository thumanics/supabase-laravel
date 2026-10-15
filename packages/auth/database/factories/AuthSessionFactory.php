<?php

namespace SupabaseLaravel\Auth\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * @extends Factory<AuthSession>
 */
class AuthSessionFactory extends Factory
{
    protected $model = AuthSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => config('auth.providers.users.model')::factory(),
            'kind' => AuthSession::KIND_BROWSER,
            'aal' => AuthSession::AAL1,
            'ip' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'last_seen_at' => now(),
            'expires_at' => now()->addDays(30),
        ];
    }

    public function token(): static
    {
        return $this->state(fn () => ['kind' => AuthSession::KIND_TOKEN]);
    }

    public function aal2(string $factor = 'totp'): static
    {
        return $this->state(fn () => ['aal' => AuthSession::AAL2, 'aal_factor' => $factor, 'verified_at' => now()]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now(), 'revoked_reason' => 'test']);
    }
}
