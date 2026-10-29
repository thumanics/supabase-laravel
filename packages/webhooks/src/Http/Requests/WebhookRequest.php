<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Webhooks\Data\WebhookData;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Rules\WebhookUrl;
use SupabaseLaravel\Webhooks\WebhooksServiceProvider;

/**
 * POST /api/webhooks and PUT /api/webhooks/{id}. The table must be one
 * published in config/realtime.php (the trigger that feeds the outbox only
 * exists there) and the events a subset of what its publication captures.
 */
class WebhookRequest extends FormRequest
{
    /** Header names the package sets itself: a custom header may not override them. */
    public const RESERVED_HEADERS = ['content-type', 'content-length', 'host', 'user-agent', 'x-webhook-id', 'x-webhook-attempt', 'x-webhook-event', 'x-webhook-table', 'x-webhook-signature'];

    public function authorize(): bool
    {
        return Gate::allows(WebhooksServiceProvider::ABILITY);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $required = $creating ? 'required' : 'sometimes';
        $registry = $this->container->make(PublicationRegistry::class);

        return [
            'name' => [$required, 'string', 'max:120'],
            'table' => [$required, 'string', 'max:63', Rule::in($registry->tables())],
            'events' => [$required, 'array', 'min:1', 'max:3'],
            'events.*' => ['string', 'distinct', Rule::in(Webhook::EVENTS)],
            'url' => [$required, 'string', 'max:2048', $this->container->make(WebhookUrl::class)],
            'secret' => ['sometimes', 'string', 'min:16', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
            'headers' => ['sometimes', 'nullable', 'array', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                foreach (array_keys((array) $value) as $name) {
                    if (! is_string($name) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) !== 1) {
                        $fail("Header name [{$name}] is invalid.");
                    } elseif (in_array(strtolower($name), self::RESERVED_HEADERS, true)) {
                        $fail("Header [{$name}] is set by the webhook itself.");
                    }
                }
            }],
            'headers.*' => ['string', 'max:1024', 'regex:/^[^\r\n]*$/'],
            'timeout_seconds' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
        ];
    }

    /**
     * The events must be captured by the publication of the table.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $table = $this->input('table', $this->route('webhook') instanceof Webhook ? $this->route('webhook')->table_name : null);
                $events = $this->input('events', $this->route('webhook') instanceof Webhook ? $this->route('webhook')->events : null);

                if (! is_string($table) || ! is_array($events) || $validator->errors()->hasAny(['table', 'events'])) {
                    return;
                }

                $publication = $this->container->make(PublicationRegistry::class)->find($table);

                if ($publication === null) {
                    return;
                }

                $missing = array_diff(array_map(static fn (mixed $event): string => strtolower((string) $event), $events), $publication->events);

                if ($missing !== []) {
                    $validator->errors()->add('events', sprintf('The publication of [%s] does not capture: %s.', $table, implode(', ', $missing)));
                }
            },
        ];
    }

    public function webhookData(): WebhookData
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return WebhookData::fromValidated($validated);
    }
}
