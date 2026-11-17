<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Replica;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Http\Preferences;

/**
 * What one HTTP request knows about where its reads go. Kept on the request
 * attributes as an object, so the copies of the request made for one table
 * operation (GraphQL runs every field on a duplicate) share it with the
 * request they were made from.
 */
final class ReadRouting
{
    private const ATTRIBUTE = 'rest.read_routing';

    /** A write went through the Data API during this request: its reads stay on the primary. */
    public bool $wrote = false;

    /** The caller's recent write was remembered in the cache (once per request). */
    public bool $remembered = false;

    /** Whether the cache lets this request read from the replica (asked once per request). */
    public ?bool $replicaAllowed = null;

    /** @var 'replica'|'primary'|null where the reads of the request ran: `replica` only when all of them did */
    public ?string $source = null;

    /**
     * @param  bool  $primaryOnly  the caller sent `Prefer: read=primary`
     */
    private function __construct(public readonly bool $primaryOnly) {}

    public static function of(Request $request): self
    {
        $routing = $request->attributes->get(self::ATTRIBUTE);

        if (! $routing instanceof self) {
            $routing = new self(Preferences::fromRequest($request)->readsFromPrimary());
            $request->attributes->set(self::ATTRIBUTE, $routing);
        }

        return $routing;
    }

    /**
     * @param  'replica'|'primary'  $source
     */
    public function ranOn(string $source): void
    {
        $this->source = $source === 'primary' ? 'primary' : ($this->source ?? 'replica');
    }
}
