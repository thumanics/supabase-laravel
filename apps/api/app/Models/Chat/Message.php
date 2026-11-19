<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Database\Factories\Chat\MessageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A message of a channel. Its id is a UUID v7: ids sort like the time the
 * messages were written, which is what the history pages and the read
 * markers rely on. `reactions`, `reply_count` and `last_reply_at` are
 * written by the database (triggers), never by the application.
 *
 * @property string $id
 * @property string $channel_id
 * @property int|null $user_id
 * @property string|null $parent_id
 * @property string|null $body
 * @property list<array<string, mixed>> $attachments
 * @property list<int> $mentions
 * @property array<string, list<int>>|null $reactions
 * @property int $reply_count
 * @property Carbon|null $last_reply_at
 * @property string|null $client_id
 * @property Carbon|null $edited_at
 * @property Carbon|null $pinned_at
 * @property int|null $pinned_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 */
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory, HasUuids;

    protected $table = 'chat_messages';

    protected $fillable = ['channel_id', 'user_id', 'parent_id', 'reply_to_id', 'body', 'attachments', 'mentions'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'attachments' => '[]',
        'mentions' => '[]',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'attachments' => 'array',
            'mentions' => 'array',
            'reactions' => 'array',
            'reply_count' => 'integer',
            'pinned_by' => 'integer',
            'last_reply_at' => 'datetime',
            'edited_at' => 'datetime',
            'pinned_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    protected static function newFactory(): MessageFactory
    {
        return MessageFactory::new();
    }
}
