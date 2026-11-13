<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;

/**
 * One emoji of one account on one message. The database copies the channel
 * from the message and rebuilds `chat_messages.reactions` after each change
 * (migration add_chat_reactions_and_attachments).
 *
 * @property int $id
 * @property string $message_id
 * @property string $channel_id
 * @property int $user_id
 * @property string $emoji
 */
class Reaction extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'chat_reactions';

    protected $fillable = ['message_id', 'channel_id', 'user_id', 'emoji'];
}
