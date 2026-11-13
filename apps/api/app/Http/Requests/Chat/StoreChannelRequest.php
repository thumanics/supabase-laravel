<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Models\Chat\Channel;
use Illuminate\Validation\Rule;

/**
 * POST /api/chat/channels {name, type?, topic?, members?}
 * PATCH /api/chat/channels/{channel} {name?, type?, topic?, avatar_path?}
 *
 * `avatar_path` is an image the caller uploaded to the folder of the channel
 * in the chat bucket (null removes it); it cannot point anywhere else.
 */
class StoreChannelRequest extends ChatRequest
{
    /** Letters, digits, spaces, dashes, underscores and dots; starts with a letter or a digit. */
    public const NAME_PATTERN = '/^[\pL\pN][\pL\pN _.\-]*$/u';

    /** One file name in the folder, with an image extension. */
    public const IMAGE_PATTERN = '#^[^/]+/[^/]+[.](png|jpe?g|webp|gif)$#i';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80', 'regex:'.self::NAME_PATTERN],
            'type' => ['sometimes', Rule::in([Channel::TYPE_PUBLIC, Channel::TYPE_PRIVATE])],
            'topic' => ['sometimes', 'nullable', 'string', 'max:255'],
            'avatar_path' => $creating
                ? ['prohibited']
                : ['sometimes', 'nullable', 'string', 'max:255', 'starts_with:'.$this->route('channel').'/', 'regex:'.self::IMAGE_PATTERN],
            'members' => [$creating ? 'sometimes' : 'prohibited', 'array', 'max:'.(int) config('chat.channels.max_invites', 50)],
            'members.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => __('chat.name_format'),
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
    }

    /**
     * @return list<int>
     */
    public function memberIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('members', [])));
    }
}
