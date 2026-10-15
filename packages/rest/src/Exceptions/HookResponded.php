<?php

namespace SupabaseLaravel\Rest\Exceptions;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An Orion hook (beforeIndex, afterStore...) answered with its own error
 * response. Thrown so the surrounding transaction is rolled back; the
 * response is then rendered in the PostgREST error shape.
 */
class HookResponded extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('An Orion hook answered the request.');
    }

    public function report(): void {}
}
