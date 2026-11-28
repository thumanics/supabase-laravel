<?php

namespace SupabaseLaravel\Rest\Http;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * The `Prefer` request header (RFC 7240) as PostgREST reads it:
 * `return=minimal|headers-only|representation`,
 * `count=exact|planned|estimated`,
 * `resolution=merge-duplicates|ignore-duplicates`, `max-affected=N`,
 * `params=single-object` (RPC).
 */
final class Preferences
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(private readonly array $values = []) {}

    public static function fromRequest(Request $request): self
    {
        $values = [];
        foreach ($request->headers->all('prefer') as $header) {
            foreach (explode(',', (string) $header) as $preference) {
                [$name, $value] = array_pad(explode('=', trim($preference), 2), 2, '');
                if ($name !== '') {
                    $values[strtolower($name)] = trim($value);
                }
            }
        }

        return new self($values);
    }

    public function wantsRepresentation(): bool
    {
        return ($this->values['return'] ?? 'minimal') === 'representation';
    }

    /**
     * `return=headers-only`: no body, and the `Location` of an inserted row.
     */
    public function wantsHeadersOnly(): bool
    {
        return ($this->values['return'] ?? 'minimal') === 'headers-only';
    }

    public function wantsCount(): bool
    {
        return $this->count() !== null;
    }

    /**
     * @return 'exact'|'planned'|'estimated'|null
     */
    public function count(): ?string
    {
        $count = $this->values['count'] ?? null;

        return in_array($count, ['exact', 'planned', 'estimated'], true) ? $count : null;
    }

    /**
     * `params=single-object`: the whole JSON body is the one argument of
     * the function.
     */
    public function wantsSingleObjectParams(): bool
    {
        return ($this->values['params'] ?? null) === 'single-object';
    }

    /**
     * `read=primary` (not PostgREST's): the caller refuses the read replica
     * for this request, see `rest.read_connection`.
     */
    public function readsFromPrimary(): bool
    {
        return strtolower($this->values['read'] ?? '') === 'primary';
    }

    /**
     * @return 'merge-duplicates'|'ignore-duplicates'|null
     */
    public function resolution(): ?string
    {
        $resolution = $this->values['resolution'] ?? null;

        return in_array($resolution, ['merge-duplicates', 'ignore-duplicates'], true) ? $resolution : null;
    }

    public function maxAffected(): ?int
    {
        if (! isset($this->values['max-affected'])) {
            return null;
        }

        if (! preg_match('/^\d+$/', $this->values['max-affected'])) {
            throw RestException::parse('"failed to parse Prefer header (max-affected='.$this->values['max-affected'].')"');
        }

        return (int) $this->values['max-affected'];
    }

    /**
     * Value for the `Preference-Applied` response header.
     */
    public function applied(): ?string
    {
        $applied = [];
        foreach (['return', 'count', 'resolution', 'max-affected'] as $name) {
            if (isset($this->values[$name])) {
                $applied[] = $name.'='.$this->values[$name];
            }
        }

        return $applied === [] ? null : implode(', ', $applied);
    }
}
