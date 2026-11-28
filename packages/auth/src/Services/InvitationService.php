<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use SupabaseLaravel\Auth\Events\InvitationAccepted;
use SupabaseLaravel\Auth\Events\UserInvited;
use SupabaseLaravel\Auth\Exceptions\InvitationException;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\InvitationNotification;
use SupabaseLaravel\Auth\Support\ServiceRole;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Invitations, after Supabase `auth.admin.inviteUserByEmail`
 * (https://supabase.com/docs/reference/javascript/auth-admin-inviteuserbyemail):
 * the account is created unconfirmed (no verified e-mail, random password)
 * and receives a single-use signed link, stored hashed like the magic link
 * and valid `invite.ttl_minutes`. Inviting the same address again replaces
 * the pending link; an address that already accepted cannot be invited.
 *
 * Accepting goes through POST /auth/v1/verify {type: invite}: the token is
 * consumed once (MagicLinkService::consume), the e-mail is marked verified,
 * the password the person chose is stored and the session opens.
 */
class InvitationService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{role?: string|null, first_name?: string|null, last_name?: string|null}  $attributes
     * @return array{user: Authenticatable, reinvited: bool}
     */
    public function invite(string $email, array $attributes, ?Authenticatable $by): array
    {
        $email = Str::lower(trim($email));
        $existing = $this->findByEmail($email);

        if ($existing !== null && ! $this->isPending($existing)) {
            throw InvitationException::alreadyRegistered();
        }

        $ttl = (int) config('supabase-auth.invite.ttl_minutes', 1440);
        $plain = KeyManager::base64url(random_bytes(32));
        $reinvited = $existing !== null;

        $user = DB::transaction(function () use ($existing, $email, $attributes, $by, $plain, $ttl): Authenticatable {
            $user = $existing ?? $this->create($email, $attributes);

            if ($user instanceof Model) {
                $user->forceFill([
                    'invited_by' => $by?->getAuthIdentifier(),
                    'invited_at' => now(),
                ])->save();
            }

            $this->assignRole($user, $attributes['role'] ?? null);

            OneTimeToken::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('type', OneTimeToken::INVITE)
                ->whereNull('used_at')
                ->delete();

            OneTimeToken::query()->create([
                'user_id' => $user->getAuthIdentifier(),
                'type' => OneTimeToken::INVITE,
                'token_hash' => hash('sha256', $plain),
                'relates_to' => $email,
                'expires_at' => now()->addMinutes($ttl),
            ]);

            return $user;
        });

        $url = (string) config('supabase-auth.invite.redirect').'?'.http_build_query([
            'token' => $plain,
            'type' => OneTimeToken::INVITE,
            'email' => $email,
        ]);

        UserInvited::dispatch($user, $url, $by, $reinvited);

        if (method_exists($user, 'notify')) {
            $user->notify(new InvitationNotification($url, $ttl));
        }

        $this->audit->log(AuditLogger::INVITE_SENT, $user, null, [
            'by' => ServiceRole::actor($by),
            'reinvited' => $reinvited,
        ]);

        return ['user' => $user, 'reinvited' => $reinvited];
    }

    /**
     * The invitation link was followed: the e-mail is proven, the link is
     * spent (consumed by the caller).
     */
    public function accept(Authenticatable $user, ?string $password = null): void
    {
        if ($user instanceof Model) {
            // An account confirmed another way keeps the password it has.
            if ($user->getAttribute('email_verified_at') === null) {
                $attributes = ['email_verified_at' => now()];

                if ($password !== null) {
                    $attributes['password'] = Hash::make($password);
                }

                $user->forceFill($attributes)->save();
            }
        }

        InvitationAccepted::dispatch($user);
        $this->audit->log(AuditLogger::INVITE_ACCEPTED, $user);
    }

    /**
     * Invited and not yet accepted: the e-mail was never verified.
     */
    public function isPending(Authenticatable $user): bool
    {
        if (! method_exists($user, 'getAttribute')) {
            return false;
        }

        return $user->getAttribute('invited_at') !== null && $user->getAttribute('email_verified_at') === null;
    }

    /**
     * The e-mail got verified (by the invitation or any other flow): the
     * invitation links still pending for the account are dead.
     */
    public function forgetPendingLinks(Authenticatable $user): void
    {
        OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', OneTimeToken::INVITE)
            ->whereNull('used_at')
            ->delete();
    }

    /**
     * Case-insensitive: PostgreSQL compares `users.email` (and its unique
     * index) with the case, an invitation must not.
     */
    private function findByEmail(string $email): ?Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            return $provider->retrieveByCredentials(['email' => $email]);
        }

        $user = $provider->createModel()->newQuery()->whereRaw('lower(email) = ?', [$email])->first();

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * @param  array{role?: string|null, first_name?: string|null, last_name?: string|null}  $attributes
     */
    private function create(string $email, array $attributes): Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException('Invitations need an Eloquent user provider.');
        }

        $model = $provider->createModel();
        $local = (string) Str::before($email, '@');

        $model->forceFill([
            'email' => $email,
            'first_name' => $attributes['first_name'] ?? $local,
            'last_name' => $attributes['last_name'] ?? '',
            // Never usable: the invited person sets their own once signed in.
            'password' => Hash::make(KeyManager::base64url(random_bytes(32))),
        ]);

        if (in_array('uuid', $model->getFillable(), true)) {
            $model->setAttribute('uuid', (string) Str::uuid());
        }

        $model->save();

        return $model;
    }

    private function assignRole(Authenticatable $user, ?string $role): void
    {
        $role ??= config('supabase-auth.invite.default_role');

        if (! is_string($role) || $role === '' || ! method_exists($user, 'syncRoles')) {
            return;
        }

        $user->syncRoles([$role]);
    }
}
