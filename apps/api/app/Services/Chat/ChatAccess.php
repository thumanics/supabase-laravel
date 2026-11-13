<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reads the channel, membership or message a request is about, under the
 * caller's database role: what the row policies hide answers 404, exactly
 * like something that does not exist.
 *
 * The models are looked up here, inside the `rls` middleware, and not by
 * route model binding: bindings are resolved before that middleware, as the
 * connection role, which sees every row.
 */
class ChatAccess
{
    public function channel(string $id): Channel
    {
        $channel = Str::isUuid($id) ? Channel::query()->find($id) : null;

        if (! $channel instanceof Channel) {
            throw new NotFoundHttpException('Channel not found.');
        }

        return $channel;
    }

    public function membership(Channel $channel, int $userId): ?Member
    {
        return Member::query()->where('channel_id', $channel->id)->where('user_id', $userId)->first();
    }

    /**
     * The caller's membership; a visible channel it has not joined (a
     * public one) answers 403.
     */
    public function member(Channel $channel, int $userId): Member
    {
        $member = $this->membership($channel, $userId);

        if ($member === null) {
            throw new AccessDeniedHttpException('Join this channel first.');
        }

        return $member;
    }

    public function message(string $id): Message
    {
        $message = Str::isUuid($id) ? Message::query()->find($id) : null;

        if (! $message instanceof Message) {
            throw new NotFoundHttpException('Message not found.');
        }

        return $message;
    }
}
