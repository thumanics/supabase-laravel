<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;

/**
 * What the tests of Studio > Database (roles, extensions, functions,
 * triggers) share: an administrator signed in on a browser, the switch of
 * the screen, and one call to its URL.
 */
abstract class DatabaseObjectsTestCase extends AuthTestCase
{
    /** @var array<string, mixed> */
    protected array $device = [];

    /** The key of config studio.database_objects the screen is switched by. */
    abstract protected function switch(): string;

    abstract protected function url(): string;

    protected function signIn(bool $writes = false, string $role = 'admin'): User
    {
        config(['studio.database_objects.'.$this->switch().'.allow_writes' => $writes]);
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function req(string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->send($this->device, $method, $this->url().$path, $data);
    }
}
