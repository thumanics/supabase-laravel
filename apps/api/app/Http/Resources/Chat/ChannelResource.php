<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A channel as the conversation list shows it (App\Actions\Chat\SummarizeChannels).
 *
 * @mixin Channel
 */
class ChannelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Channel $channel */
        $channel = $this->resource;
        $role = $channel->getAttribute('my_role');
        $last = $channel->relationLoaded('lastMessage') ? $channel->getRelation('lastMessage') : null;

        return [
            'id' => $channel->id,
            'type' => $channel->type,
            'name' => $channel->name,
            'topic' => $channel->topic,
            'avatar_path' => $channel->avatar_path,
            'created_by' => $channel->created_by,
            'role' => $role,
            'is_member' => $role !== null,
            'member_count' => (int) ($channel->getAttribute('member_count') ?? 0),
            'unread_count' => (int) ($channel->getAttribute('unread_count') ?? 0),
            'peer' => $channel->relationLoaded('peer') ? $channel->getRelation('peer') : null,
            'last_message' => $last instanceof Message ? [
                'id' => $last->id,
                'user_id' => $last->user_id,
                'body' => $last->isDeleted() ? null : Str::limit((string) $last->body, 120),
                'has_attachments' => $last->attachments !== [],
                'deleted' => $last->isDeleted(),
                'created_at' => $last->created_at?->toIso8601String(),
            ] : null,
            'last_message_at' => $channel->last_message_at?->toIso8601String(),
            'created_at' => $channel->created_at?->toIso8601String(),
        ];
    }
}
