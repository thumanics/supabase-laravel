<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /realtime/v1/broadcast {room, event, payload?, socket_id?}
 */
class BroadcastRequest extends FormRequest
{
    /** Pusher refuses payloads above 10 KB. */
    public const MAX_PAYLOAD_BYTES = 10 * 1024;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'room' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-:]+$/'],
            // Event names are free but `pusher:`, `pusher_internal:` and `client-` are protocol prefixes.
            'event' => ['required', 'string', 'max:100', 'regex:/^(?!pusher:)(?!pusher_internal:)(?!client-)[A-Za-z0-9_.\-:]+$/'],
            'payload' => ['sometimes', 'array'],
            'socket_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^\d+\.\d+$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $encoded = json_encode($this->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($encoded !== false && strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                $validator->errors()->add('payload', 'The payload must not exceed 10 KB.');
            }
        });
    }

    public function room(): string
    {
        return (string) $this->string('room');
    }

    public function event(): string
    {
        return (string) $this->string('event');
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $payload = $this->input('payload', []);

        /** @var array<string, mixed> */
        return is_array($payload) ? $payload : [];
    }

    public function socketId(): ?string
    {
        $socketId = $this->input('socket_id');

        return is_string($socketId) && $socketId !== '' ? $socketId : null;
    }
}
