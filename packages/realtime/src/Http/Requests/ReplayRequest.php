<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * GET /realtime/v1/replay?topic=…&since=…&limit=…
 *
 * `since`: epoch milliseconds (as Supabase) or an ISO 8601 date.
 */
class ReplayRequest extends FormRequest
{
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
            'topic' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_.:\-]+$/'],
            'since' => ['required', 'string', 'max:40', 'regex:/^(\d{10,16}|\d{4}-\d{2}-\d{2}[T ][0-9:.]+(Z|[+\-]\d{2}:?\d{2})?)$/'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /**
     * The channel as the broadcaster names it: a bare topic is private.
     */
    public function channel(): string
    {
        $topic = (string) $this->query('topic');

        return preg_match('/^(private|presence)-/', $topic) === 1 ? $topic : 'private-'.$topic;
    }

    public function since(): Carbon
    {
        $since = (string) $this->query('since');

        try {
            return ctype_digit($since)
                ? Carbon::createFromTimestampMsUTC(strlen($since) <= 10 ? (int) $since * 1000 : (int) $since)
                : Carbon::parse($since);
        } catch (Throwable) {
            return Carbon::now();
        }
    }

    public function limit(int $default): int
    {
        $limit = $this->query('limit');

        return is_numeric($limit) ? (int) $limit : $default;
    }
}
