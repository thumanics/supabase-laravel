<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Events\CreatingUser;
use SupabaseLaravel\Auth\Exceptions\AnonymousSignInRefused;
use SupabaseLaravel\Auth\Services\Sso\SsoService;
use SupabaseLaravel\Auth\Support\UserRepresentation;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Anonymous users (GoTrue SignupAnonymously): an account without an
 * address nor a password, `is_anonymous` true, whose only proof is the
 * session it opens. It becomes a permanent account once the person links
 * an address (PUT /auth/v1/user, then the e-mailed link).
 *
 * The application may refuse it like any other account it did not create
 * itself (CreatingUser, its "before user created" hook).
 */
class AnonymousUserService
{
    public const PROVIDER = 'anonymous';

    /**
     * @param  array<string, mixed>  $metadata  the `data` of the request, already validated
     *
     * @throws AnonymousSignInRefused the application refused the account (its message)
     */
    public function create(array $metadata): Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            throw new AnonymousSignInRefused('Anonymous sign-ins need an Eloquent user provider.');
        }

        $creating = new CreatingUser('', self::PROVIDER, ['is_anonymous' => true]);
        event($creating);

        if ($creating->refusal !== null) {
            throw new AnonymousSignInRefused(mb_substr($creating->refusal, 0, 300));
        }

        $model = $provider->createModel();

        $model->forceFill([
            'email' => null,
            'first_name' => '',
            'last_name' => '',
            'password' => null,
            'email_verified_at' => null,
            'is_anonymous' => true,
        ]);

        if (in_array('uuid', $model->getFillable(), true)) {
            $model->setAttribute('uuid', (string) Str::uuid());
        }

        $model->save();

        $role = (string) config('supabase-auth.anonymous.default_role');

        // Never an administrator role, whatever the configuration says.
        if ($role !== '' && ! in_array(Str::lower($role), SsoService::forbiddenDefaultRoles(), true) && method_exists($model, 'syncRoles')) {
            $model->syncRoles([$role]);
        }

        if ($metadata !== []) {
            UserRepresentation::mergeUserMetadata($model, $metadata);
        }

        /** @var Model&Authenticatable $model */
        return $model;
    }
}
