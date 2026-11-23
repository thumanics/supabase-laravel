<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

/**
 * Where the package keeps a secret an administrator typed (the client
 * secret of an OpenID Connect provider). What put() returns is what the
 * package stores in place of the value: the package default encrypts the
 * value with the application key and stores that; an application with a
 * secrets vault stores the value there and returns a reference to it.
 */
interface SecretStore
{
    /**
     * Stores the value under a name and returns what to keep in its place.
     */
    public function put(string $name, string $value): string;

    /**
     * The value behind what put() returned, or null when it cannot be read.
     */
    public function get(string $stored): ?string;

    /**
     * Drops the value: its owner was deleted.
     */
    public function forget(string $stored): void;
}
