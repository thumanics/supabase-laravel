<?php

declare(strict_types=1);

namespace Database\Factories\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A message written by the owner of its channel unless told otherwise.
 *
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    protected $model = Message::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel_id' => Channel::factory(),
            'user_id' => fn (array $attributes) => Channel::query()->whereKey($attributes['channel_id'])->value('created_by'),
            'body' => fake()->sentence(),
        ];
    }
}
