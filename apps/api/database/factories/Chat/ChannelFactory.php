<?php

declare(strict_types=1);

namespace Database\Factories\Chat;

use App\Models\Chat\Channel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A public channel; its creator becomes its owner (database trigger).
 *
 * @extends Factory<Channel>
 */
class ChannelFactory extends Factory
{
    protected $model = Channel::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => Channel::TYPE_PUBLIC,
            'name' => 'channel-'.fake()->unique()->numerify('######'),
            'topic' => fake()->sentence(4),
            'created_by' => User::factory(),
        ];
    }

    public function private(): static
    {
        return $this->state(['type' => Channel::TYPE_PRIVATE]);
    }

    public function ownedBy(User $user): static
    {
        return $this->state(['created_by' => $user->id]);
    }
}
