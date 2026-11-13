<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Database\Factories\Chat\ChannelFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A place where accounts talk: a public or private channel, or the direct
 * conversation of two accounts. Who sees it is decided by the row policies
 * of chat_channels (migration create_chat_tables).
 *
 * @property string $id
 * @property string $type
 * @property string|null $name
 * @property string|null $topic
 * @property int|null $created_by
 * @property Carbon|null $last_message_at
 * @property Carbon|null $created_at
 */
class Channel extends Model
{
    /** @use HasFactory<ChannelFactory> */
    use HasFactory, HasUuids;

    public const TYPE_PUBLIC = 'public';

    public const TYPE_PRIVATE = 'private';

    public const TYPE_DIRECT = 'direct';

    protected $table = 'chat_channels';

    protected $fillable = ['type', 'name', 'topic', 'avatar_path', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_by' => 'integer', 'last_message_at' => 'datetime'];
    }

    /**
     * @return HasMany<Member, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'channel_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'channel_id');
    }

    public function isDirect(): bool
    {
        return $this->type === self::TYPE_DIRECT;
    }

    public function isPublic(): bool
    {
        return $this->type === self::TYPE_PUBLIC;
    }

    protected static function newFactory(): ChannelFactory
    {
        return ChannelFactory::new();
    }
}
