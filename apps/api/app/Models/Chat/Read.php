<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;

/**
 * Read marker of a member in a channel: the last message it has read. The
 * row is created with the membership and removed with it (triggers of the
 * migration create_chat_tables); the member only moves it.
 *
 * @property string $channel_id
 * @property int $user_id
 * @property string|null $last_read_message_id
 */
class Read extends Model
{
    protected $table = 'chat_reads';

    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['channel_id', 'user_id', 'last_read_message_id'];
}
