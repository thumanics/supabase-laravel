<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Support;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\MfaFactor;
use Throwable;

/**
 * The user as every endpoint of /auth/v1 answers it: the GoTrue user object
 * supabase-js reads (`aud`, `role`, `email_confirmed_at`, `app_metadata`,
 * `user_metadata`, `identities`...), plus the keys this project always
 * gave (`uuid`, `first_name`, `last_name`, `email_verified_at`, `roles`).
 *
 * `id` keeps the type of the primary key (an integer here): the front end
 * and the Data API compare it with the rows they read.
 *
 * `app_metadata.provider`, `.providers` and `.roles` are always computed
 * (spatie roles, linked identities): a stored value never replaces them.
 * `user_metadata` is what the person wrote: never an authorization.
 */
class UserRepresentation
{
    public const USER_METADATA = 'raw_user_meta_data';

    public const APP_METADATA = 'raw_app_meta_data';

    /** Largest `user_metadata` kept, JSON encoded: it travels in every access token. */
    public const MAX_USER_METADATA_BYTES = 4096;

    /**
     * @return array<string, mixed>
     */
    public static function of(Authenticatable $user): array
    {
        $emailConfirmedAt = self::emailConfirmedAt($user);
        $phoneConfirmedAt = self::date($user->phone_verified_at ?? null);
        $identities = self::identities($user);

        $payload = [
            'id' => $user->getAuthIdentifier(),
            'aud' => (string) config('supabase-auth.jwt.audience', 'authenticated'),
            'role' => 'authenticated',
            'email' => $user->email ?? null,
            'email_confirmed_at' => $emailConfirmedAt,
            'phone' => (string) ($user->phone ?? ''),
            'phone_confirmed_at' => $phoneConfirmedAt,
            'confirmed_at' => $emailConfirmedAt ?? $phoneConfirmedAt,
            'last_sign_in_at' => self::lastSignInAt($user),
            'app_metadata' => self::appMetadata($user, $identities),
            'user_metadata' => (object) self::userMetadata($user),
            'identities' => $identities,
            'is_anonymous' => self::isAnonymous($user),
            'created_at' => self::date($user->created_at ?? null),
            'updated_at' => self::date($user->updated_at ?? null),
        ];

        if (! empty($user->banned_until)) {
            $payload['banned_until'] = self::date($user->banned_until);
        }

        // The keys of this project, read by its own front end.
        foreach (['uuid', 'first_name', 'last_name', 'email_verified_at'] as $attribute) {
            if (isset($user->{$attribute})) {
                $payload[$attribute] = $user->{$attribute} instanceof DateTimeInterface
                    ? $user->{$attribute}->format(DATE_ATOM)
                    : $user->{$attribute};
            }
        }

        if (method_exists($user, 'getRoleNames')) {
            $payload['roles'] = $user->getRoleNames()->values()->all();
        }

        return $payload;
    }

    /**
     * The user with its factors, as GET and PUT /auth/v1/user answer it
     * (supabase-js `mfa.listFactors()` reads `factors[].factor_type`).
     *
     * @param  iterable<MfaFactor>  $factors
     * @return array<string, mixed>
     */
    public static function withFactors(Authenticatable $user, iterable $factors): array
    {
        $list = [];
        foreach ($factors as $factor) {
            $public = $factor->toPublic();
            $list[] = $public + ['factor_type' => $public['type'], 'updated_at' => self::date($factor->getAttribute('updated_at'))];
        }

        return self::of($user) + ['factors' => $list];
    }

    /**
     * @param  list<array<string, mixed>>|null  $identities
     * @return array<string, mixed>
     */
    public static function appMetadata(Authenticatable $user, ?array $identities = null): array
    {
        $identities ??= self::identities($user);
        $providers = array_values(array_unique(array_map(static fn (array $identity): string => (string) $identity['provider'], $identities)));

        // An anonymous user has no provider yet, as in GoTrue.
        $computed = self::isAnonymous($user) && $providers === [] ? [] : [
            'provider' => $providers[0] ?? 'email',
            'providers' => $providers === [] ? ['email'] : $providers,
        ];

        if (method_exists($user, 'getRoleNames')) {
            $computed['roles'] = $user->getRoleNames()->values()->all();
        }

        // The computed keys win: a stored `roles` or `provider` is ignored.
        return $computed + self::stored($user, self::APP_METADATA);
    }

    /**
     * @return array<string, mixed>
     */
    public static function userMetadata(Authenticatable $user): array
    {
        return self::stored($user, self::USER_METADATA);
    }

    /**
     * Merge `data` into the stored user metadata, as GoTrue does: a key
     * given replaces the stored one, a null removes it. Null when the result
     * is larger than MAX_USER_METADATA_BYTES (nothing is written).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function mergeUserMetadata(Authenticatable $user, array $data): ?array
    {
        $merged = self::userMetadata($user);

        foreach ($data as $key => $value) {
            $key = (string) $key;
            if ($value === null) {
                unset($merged[$key]);
            } else {
                $merged[$key] = $value;
            }
        }

        $encoded = json_encode($merged);
        if ($encoded === false || strlen($encoded) > self::MAX_USER_METADATA_BYTES) {
            return null;
        }

        if ($user instanceof Model) {
            // Never mass assigned: the column is not fillable on purpose.
            $user->forceFill([self::USER_METADATA => $user->hasCast(self::USER_METADATA) ? $merged : $encoded])->save();
        }

        return $merged;
    }

    /**
     * How the sessions of the user were opened, for the `amr` claim.
     *
     * @return list<array{method: string, timestamp: int}>
     */
    public static function amr(AuthSession $session): array
    {
        $amr = [[
            'method' => (string) ($session->getAttribute('auth_method') ?: 'password'),
            'timestamp' => ($session->created_at ?? now())->getTimestamp(),
        ]];

        if ($session->aal === AuthSession::AAL2) {
            array_unshift($amr, [
                'method' => (string) ($session->aal_factor ?: 'mfa'),
                'timestamp' => ($session->verified_at ?? $session->created_at ?? now())->getTimestamp(),
            ]);
        }

        return $amr;
    }

    /**
     * An account created by an anonymous sign-in and not converted yet
     * (`users.is_anonymous`, claim `is_anonymous` of its tokens).
     */
    public static function isAnonymous(Authenticatable $user): bool
    {
        $value = $user instanceof Model ? $user->getAttribute('is_anonymous') : ($user->is_anonymous ?? null);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The e-mail identity every account has (none for an anonymous one),
     * then the single sign-on ones.
     *
     * @return list<array<string, mixed>>
     */
    public static function identities(Authenticatable $user): array
    {
        $id = $user->getAuthIdentifier();
        $created = self::date($user->created_at ?? null);

        $identities = self::isAnonymous($user) ? [] : [[
            'identity_id' => (string) ($user->uuid ?? $id),
            'id' => (string) $id,
            'user_id' => $id,
            'provider' => 'email',
            'identity_data' => [
                'sub' => (string) $id,
                'email' => $user->email ?? null,
                'email_verified' => self::emailConfirmedAt($user) !== null,
            ],
            'last_sign_in_at' => null,
            'created_at' => $created,
            'updated_at' => self::date($user->updated_at ?? null),
        ]];

        try {
            $linked = Identity::query()->where('user_id', $id)->orderBy('created_at')->get();
        } catch (Throwable) {
            // The single sign-on tables are not migrated: no linked identity.
            return $identities;
        }

        foreach ($linked as $identity) {
            $identities[] = [
                'identity_id' => $identity->id,
                'id' => $identity->subject,
                'user_id' => $id,
                'provider' => 'sso:'.$identity->provider_id,
                'identity_data' => ['sub' => $identity->subject],
                'last_sign_in_at' => $identity->last_sign_in_at?->toIso8601String(),
                'created_at' => self::date($identity->getAttribute('created_at')),
                'updated_at' => self::date($identity->getAttribute('updated_at')),
            ];
        }

        return $identities;
    }

    private static function emailConfirmedAt(Authenticatable $user): ?string
    {
        if (($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) || empty($user->email)) {
            return null;
        }

        return self::date($user->email_verified_at ?? null) ?? self::date($user->created_at ?? null);
    }

    private static function lastSignInAt(Authenticatable $user): ?string
    {
        return self::date(AuthSession::query()->where('user_id', $user->getAuthIdentifier())->max('created_at'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function stored(Authenticatable $user, string $column): array
    {
        $value = $user instanceof Model ? $user->getAttribute($column) : ($user->{$column} ?? null);

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return [];
        }

        $stored = [];
        foreach ($value as $key => $item) {
            $stored[(string) $key] = $item;
        }

        return $stored;
    }

    private static function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value)->format(DATE_ATOM);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
