<?php

declare(strict_types=1);

namespace App\Actions\Chat;

use App\Models\Chat\Channel;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use SupabaseLaravel\Storage\Support\ObjectRef;
use SupabaseLaravel\Storage\Support\ObjectRefResolver;

/**
 * Turns the attachment references of a new message into what the message
 * stores: bucket, path, display name, and the size and type read from the
 * stored object (never from the request).
 *
 * The object must sit in the folder of the channel (`{channel id}/…`):
 * that folder is what the storage policies open to the members of the
 * channel, so a file posted in a channel is readable there and only there.
 */
class ResolveAttachments
{
    public function __construct(private readonly ObjectRefResolver $objects) {}

    /**
     * @param  list<array<string, mixed>>  $references
     * @return list<array{bucket: string, path: string, name: string, size: int, type: string}>
     */
    public function handle(Channel $channel, User $sender, array $references): array
    {
        $attachments = [];

        foreach ($references as $index => $reference) {
            $ref = ObjectRef::tryFrom($reference);
            $object = $ref === null ? null : $this->objects->owned($ref, $sender);

            if ($ref === null || $object === null || ! str_starts_with($ref->path, $channel->id.'/')) {
                throw ValidationException::withMessages([
                    "attachments.{$index}" => __('chat.attachment_elsewhere'),
                ]);
            }

            $attachments[] = [
                'bucket' => $ref->bucket,
                'path' => $ref->path,
                'name' => mb_substr($ref->name !== null && $ref->name !== '' ? $ref->name : basename($ref->path), 0, 255),
                'size' => $object->size(),
                'type' => $object->mimeType(),
            ];
        }

        return $attachments;
    }
}
