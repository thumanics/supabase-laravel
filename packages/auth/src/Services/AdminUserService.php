<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Exceptions\AdminUserException;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Models\RecoveryCode;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\BanDuration;
use SupabaseLaravel\Auth\Support\ServiceRole;
use SupabaseLaravel\Auth\Support\UserRepresentation;
use SupabaseLaravel\Auth\Support\Users;

/**
 * The accounts as an administrator manages them through the GoTrue admin
 * API (supabase-js `auth.admin.listUsers`, `createUser`, `getUserById`,
 * `updateUserById`, `deleteUser`).
 *
 * Bounds: a role is one of `supabase-auth.invite.allowed_roles` (the roles
 * an administrator may already give by invitation; GoTrue's `authenticated`
 * means "no change"); the computed `app_metadata` keys (`provider`,
 * `providers`, `roles`) are never stored; an administrator never bans nor
 * deletes their own account. The service (ServiceRole: Supabase's
 * service_role key) acts as no account and may take over any one, as in
 * GoTrue; the audit log records it as `service_role`. A new password, a
 * ban or a deletion cut every session of the account.
 */
class AdminUserService
{
    /** `app_metadata` keys that are always computed (UserRepresentation::appMetadata). */
    public const COMPUTED_APP_METADATA = ['provider', 'providers', 'roles'];

    /** GoTrue's JWT role: accepted, gives no role of the application. */
    public const DEFAULT_ROLE = 'authenticated';

    /** Domain of the address of a soft-deleted account (RFC 2606: never delivered). */
    public const DELETED_EMAIL_DOMAIN = 'deleted.invalid';

    /** Ban of a soft-deleted account: a hundred years. */
    private const DELETED_BAN_MINUTES = 52_560_000;

    public function __construct(
        private readonly SessionManager $sessions,
        private readonly BanService $bans,
        private readonly PhoneOtpService $phones,
        private readonly InvitationService $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Roles an administrator may give (GoTrue `role`, besides `authenticated`).
     *
     * @return list<string>
     */
    public static function assignableRoles(): array
    {
        return array_values(array_map('strval', (array) config('supabase-auth.invite.allowed_roles', [])));
    }

    /**
     * What opens an account (its password, address or number, a sign-in
     * link) is never handed to an administrator for ANOTHER administrator
     * (`supabase-auth.admin_roles`): the same bound as the impersonation of
     * the application, which refuses an administrator as its target. The
     * service (ServiceRole) may, as GoTrue's service key does.
     */
    public function ensureMayTakeOver(Authenticatable $target, ?Authenticatable $by): void
    {
        if ($by !== null && $by->getAuthIdentifier() === $target->getAuthIdentifier()) {
            return;
        }

        if ($by === null && ServiceRole::current()) {
            return;
        }

        $adminRoles = array_values(array_map('strval', (array) config('supabase-auth.admin_roles', ['admin'])));

        if ($adminRoles !== [] && method_exists($target, 'hasAnyRole') && $target->hasAnyRole($adminRoles)) {
            throw new AdminUserException('The credentials of another administrator cannot be changed or generated.', 'admin_target', 403);
        }
    }

    /**
     * One page of the accounts, by id, with the number of accounts matching.
     * A soft-deleted account is no longer listed.
     *
     * @return array{users: list<Authenticatable>, total: int}
     */
    public function page(int $page, int $perPage, ?string $filter = null): array
    {
        $model = $this->model();
        $query = $model->newQuery()->whereNull(Users::DELETED_AT);

        if ($filter !== null && trim($filter) !== '') {
            $query->whereRaw('lower(email) like ?', ['%'.addcslashes(Str::lower(trim($filter)), '%_\\').'%']);
        }

        $total = (clone $query)->count();
        $users = $query->orderBy($model->getKeyName())->forPage($page, $perPage)->get();

        if (method_exists($model, 'roles')) {
            $users->load('roles');
        }

        return ['users' => array_values($users->all()), 'total' => $total];
    }

    /**
     * An account by id; a soft-deleted one is not found.
     */
    public function find(string $id): Authenticatable
    {
        return Users::findById($id) ?? throw AdminUserException::userNotFound();
    }

    /**
     * POST /auth/v1/admin/users. `$input` is validated (AdminCreateUserRequest).
     *
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, ?Authenticatable $by): Authenticatable
    {
        $email = Str::lower(trim((string) ($input['email'] ?? '')));

        if (Users::findByEmail($email) !== null) {
            throw AdminUserException::emailExists();
        }

        $phone = $this->phone($input);
        $phoneConfirmed = $phone !== null && ! empty($input['phone_confirm']);

        if ($phoneConfirmed && $this->verifiedPhoneTaken($phone, null)) {
            throw AdminUserException::phoneExists();
        }

        $user = DB::transaction(function () use ($input, $email, $phone, $phoneConfirmed): Authenticatable {
            $user = $this->newAccount(
                $email,
                isset($input['password']) ? (string) $input['password'] : null,
                is_array($input['user_metadata'] ?? null) ? $input['user_metadata'] : [],
                ! empty($input['email_confirm']),
            );

            if ($user instanceof Model) {
                $user->forceFill([
                    'phone' => $phone,
                    'phone_verified_at' => $phoneConfirmed ? now() : null,
                ]);
                $this->writeAppMetadata($user, is_array($input['app_metadata'] ?? null) ? $input['app_metadata'] : []);
                $user->save();
            }

            $this->assignRole($user, isset($input['role']) ? (string) $input['role'] : null, true);

            return $user;
        });

        $minutes = $this->banMinutes($input);
        if ($minutes !== null) {
            $this->bans->ban($user, $minutes, $by);
        }

        $this->audit->log(AuditLogger::ADMIN_USER_CREATED, $user, null, ['by' => ServiceRole::actor($by)]);

        return $this->fresh($user);
    }

    /**
     * PUT /auth/v1/admin/users/{id}, as GoTrue: the address and the number
     * are set as given (no confirmation link), `email_confirm` /
     * `phone_confirm` confirm them, the metadata objects are merged (a null
     * removes a key), `ban_duration` bans (`none` lifts the ban).
     *
     * @param  array<string, mixed>  $input
     */
    public function update(Authenticatable $user, array $input, Request $request, ?Authenticatable $by): Authenticatable
    {
        $isSelf = $by !== null && $by->getAuthIdentifier() === $user->getAuthIdentifier();
        $minutes = array_key_exists('ban_duration', $input) && $input['ban_duration'] !== null ? $this->banMinutes($input) : null;
        $unban = is_string($input['ban_duration'] ?? null) && Str::lower(trim($input['ban_duration'])) === 'none';

        if ($minutes !== null && $isSelf) {
            throw new AdminUserException('You cannot ban your own account.', 'self_ban', 422);
        }

        $email = isset($input['email']) ? Str::lower(trim((string) $input['email'])) : null;
        if ($email === '' || ($email !== null && strcasecmp($email, (string) ($user->email ?? '')) === 0)) {
            $email = null;
        }

        if ($email !== null && Users::findByEmail($email) !== null) {
            throw AdminUserException::emailExists();
        }

        $phoneGiven = array_key_exists('phone', $input);
        $phone = $phoneGiven ? $this->phone($input) : (($user->phone ?? null) !== null ? (string) $user->phone : null);
        $phoneConfirm = ! empty($input['phone_confirm']) && $phone !== null;

        if ($phoneConfirm && $this->verifiedPhoneTaken($phone, $user)) {
            throw AdminUserException::phoneExists();
        }

        $phoneChanges = $phoneGiven && (string) ($user->phone ?? '') !== (string) $phone;
        $password = isset($input['password']) && is_string($input['password']) && $input['password'] !== '';

        if ($email !== null || $phoneChanges || $phoneConfirm || $password) {
            $this->ensureMayTakeOver($user, $by);
        }

        $changed = [];

        DB::transaction(function () use ($user, $input, $email, $phoneGiven, $phone, $phoneConfirm, &$changed): void {
            if (! $user instanceof Model) {
                return;
            }

            if ($email !== null) {
                $user->forceFill(['email' => $email])->save();
                // A link sent to the former address (magic link, invitation,
                // change of address) can be followed without it: dead now.
                OneTimeToken::query()->where('user_id', $user->getAuthIdentifier())->whereNull('used_at')->delete();
                $changed[] = 'email';
            }

            if (! empty($input['email_confirm']) && $user->getAttribute('email_verified_at') === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
                $this->invitations->forgetPendingLinks($user);
                $changed[] = 'email_confirm';
            }

            if ($phoneGiven && (string) ($user->getAttribute('phone') ?? '') !== (string) $phone) {
                $user->forceFill(['phone' => $phone, 'phone_verified_at' => null])->save();
                $changed[] = 'phone';
            }

            if ($phoneConfirm && $user->getAttribute('phone_verified_at') === null) {
                $user->forceFill(['phone_verified_at' => now()])->save();
                $changed[] = 'phone_confirm';
            }

            if (is_array($input['user_metadata'] ?? null)) {
                if (UserRepresentation::mergeUserMetadata($user, $input['user_metadata']) === null) {
                    throw new AdminUserException('The user metadata is too large.', 'validation_failed', 422);
                }
                $changed[] = 'user_metadata';
            }

            if (is_array($input['app_metadata'] ?? null)) {
                $this->writeAppMetadata($user, $input['app_metadata'], merge: true);
                $user->save();
                $changed[] = 'app_metadata';
            }

            if (isset($input['role']) && $this->assignRole($user, (string) $input['role'], false)) {
                $changed[] = 'role';
            }
        });

        if ($password) {
            $this->changePassword($user, (string) $input['password'], $request);
            $changed[] = 'password';
        }

        if ($minutes !== null) {
            $this->bans->ban($user, $minutes, $by);
            $changed[] = 'ban';
        } elseif ($unban && AccountBan::bannedUntil($user) !== null) {
            $this->bans->unban($user, $by);
            $changed[] = 'unban';
        }

        if ($changed !== []) {
            $this->audit->log(AuditLogger::ADMIN_USER_UPDATED, $user, null, ['by' => ServiceRole::actor($by), 'fields' => $changed], $request);
        }

        return $this->fresh($user);
    }

    /**
     * DELETE /auth/v1/admin/users/{id}. `$soft` (`should_soft_delete`): the
     * row stays (softDelete), otherwise it goes.
     */
    public function delete(Authenticatable $user, bool $soft, ?Authenticatable $by): void
    {
        if ($by !== null && $by->getAuthIdentifier() === $user->getAuthIdentifier()) {
            throw new AdminUserException('You cannot delete your own account.', 'self_delete', 422);
        }

        if (! $user instanceof Model) {
            throw AdminUserException::unsupported('Deleting users needs an Eloquent user model.');
        }

        if ($soft) {
            $this->softDelete($user, $by);

            return;
        }

        $id = $user->getAuthIdentifier();

        try {
            DB::transaction(function () use ($user, $by, $id): void {
                $this->sessions->revokeAll($user, null, 'user_deleted');
                // Written first: a hard deletion empties `user_id` of its rows.
                $this->audit->log(AuditLogger::ADMIN_USER_DELETED, $user, null, [
                    'by' => ServiceRole::actor($by),
                    'user_id' => $id,
                    'soft' => false,
                ]);

                if (in_array(SoftDeletes::class, class_uses_recursive($user), true)) {
                    $user->forceDelete();
                } else {
                    $user->delete();
                }
            });
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === '23503') {
                throw new AdminUserException('The user is still referenced by other records and cannot be deleted.', 'user_referenced', 409);
            }

            throw $exception;
        }
    }

    /**
     * GoTrue's soft deletion: the row stays (what refers to it keeps its
     * key) with `users.deleted_at`; the address and the number become values
     * derived from the id (the address is free for a new account, the number
     * is no number), the password, the names and the metadata are wiped; the
     * identities, factors, recovery codes, passkeys, pending links, PKCE
     * flows and personal tokens go; every session ends and the account is
     * banned for good. AccountBan refuses an account with `deleted_at`
     * whatever its ban: lifting the ban never reopens it.
     */
    private function softDelete(Model&Authenticatable $user, ?Authenticatable $by): void
    {
        $id = $user->getAuthIdentifier();

        DB::transaction(function () use ($user, $by, $id): void {
            $this->audit->log(AuditLogger::ADMIN_USER_DELETED, $user, null, [
                'by' => ServiceRole::actor($by),
                'user_id' => $id,
                'soft' => true,
            ]);

            $this->sessions->revokeAll($user, null, 'user_deleted');

            $email = (string) ($user->getAttribute('email') ?? '');
            $phone = $user->getAttribute('phone');

            $user->forceFill([
                'email' => self::obfuscate($id, $email).'@'.self::DELETED_EMAIL_DOMAIN,
                'phone' => $phone === null || $phone === '' ? null : substr(self::obfuscate($id, (string) $phone), 0, 20),
                'phone_verified_at' => null,
                'password' => Hash::make(KeyManager::base64url(random_bytes(32))),
                'first_name' => '',
                'last_name' => '',
                'remember_token' => null,
                UserRepresentation::USER_METADATA => null,
                UserRepresentation::APP_METADATA => null,
                Users::DELETED_AT => now(),
            ])->save();

            Identity::query()->where('user_id', $id)->delete();
            MfaFactor::query()->where('user_id', $id)->delete();
            RecoveryCode::query()->where('user_id', $id)->delete();
            WebAuthnCredential::query()->where('user_id', $id)->delete();
            OneTimeToken::query()->where('user_id', $id)->delete();
            FlowState::query()->where('user_id', $id)->delete();

            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            if (method_exists($user, 'toggleOtp')) {
                $user->toggleOtp(false);
            }

            $this->bans->ban($user, self::DELETED_BAN_MINUTES, $by);
        });
    }

    /**
     * GoTrue's obfuscation: a digest of the id and the value, the same for
     * the same account, useless to find the value back.
     */
    private static function obfuscate(mixed $id, string $value): string
    {
        return hash('sha256', (is_scalar($id) ? (string) $id : '').'|'.Str::lower($value));
    }

    /**
     * A new account, unconfirmed unless `$emailConfirmed`, no role yet. No
     * e-mail leaves: the caller decides what the person receives. Without a
     * password, a random one nobody knows (like an invitation).
     *
     * @param  array<array-key, mixed>  $userMetadata
     */
    public function newAccount(string $email, ?string $password, array $userMetadata, bool $emailConfirmed): Authenticatable
    {
        $model = $this->model();
        $local = (string) Str::before($email, '@');

        $model->forceFill([
            'email' => $email,
            'first_name' => $this->name($userMetadata['first_name'] ?? null) ?? Str::limit($local, 50, ''),
            'last_name' => $this->name($userMetadata['last_name'] ?? null) ?? '',
            'password' => Hash::make($password ?? KeyManager::base64url(random_bytes(32))),
            'email_verified_at' => $emailConfirmed ? now() : null,
        ]);

        if ($userMetadata !== []) {
            $model->forceFill([UserRepresentation::USER_METADATA => $model->hasCast(UserRepresentation::USER_METADATA) ? $userMetadata : json_encode($userMetadata)]);
        }

        if (in_array('uuid', $model->getFillable(), true)) {
            $model->setAttribute('uuid', (string) Str::uuid());
        }

        $model->save();

        return $model;
    }

    /**
     * Give the role `$role` (null or `authenticated`: the default role of a
     * new account, nothing for an existing one). True when roles changed.
     */
    public function assignRole(Authenticatable $user, ?string $role, bool $isNew): bool
    {
        if ($role === null || $role === '' || $role === self::DEFAULT_ROLE) {
            $role = $isNew ? config('supabase-auth.invite.default_role') : null;
        }

        if (! is_string($role) || $role === '' || ! method_exists($user, 'syncRoles')) {
            return false;
        }

        if (! in_array($role, self::assignableRoles(), true) && $role !== config('supabase-auth.invite.default_role')) {
            throw new AdminUserException('This role cannot be given.', 'validation_failed', 422);
        }

        $user->syncRoles([$role]);

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function writeAppMetadata(Model&Authenticatable $user, array $data, bool $merge = false): void
    {
        $stored = $merge ? UserRepresentation::appMetadata($user) : [];
        foreach (self::COMPUTED_APP_METADATA as $key) {
            unset($stored[$key]);
        }

        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::COMPUTED_APP_METADATA, true)) {
                continue;
            }
            if ($value === null) {
                unset($stored[$key]);
            } else {
                $stored[$key] = $value;
            }
        }

        $encoded = json_encode($stored);
        if ($encoded === false || strlen($encoded) > UserRepresentation::MAX_USER_METADATA_BYTES) {
            throw new AdminUserException('The app metadata is too large.', 'validation_failed', 422);
        }

        if ($stored === [] && ! $merge) {
            return;
        }

        $user->forceFill([UserRepresentation::APP_METADATA => $user->hasCast(UserRepresentation::APP_METADATA) ? $stored : $encoded]);
    }

    /**
     * Same consequences as a change by the person: through the application
     * (its API tokens and the device sessions are cut) when it binds
     * AccountFlows.
     */
    private function changePassword(Authenticatable $user, string $password, Request $request): void
    {
        if (app()->bound(AccountFlows::class)) {
            app(AccountFlows::class)->changePassword($user, $password, $request);
        } elseif ($user instanceof Model) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $this->sessions->revokeAll($user, null, 'password_changed');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function banMinutes(array $input): ?int
    {
        $duration = $input['ban_duration'] ?? null;

        if (! is_string($duration) && ! is_int($duration)) {
            return null;
        }

        return BanDuration::toMinutes((string) $duration);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function phone(array $input): ?string
    {
        $phone = trim((string) ($input['phone'] ?? ''));

        if ($phone === '') {
            return null;
        }

        return $this->phones->normalize($phone)
            ?? throw new AdminUserException('The phone number must be in the international format (+33612345678).', 'invalid_phone', 422);
    }

    /**
     * A verified number signs in by text message: two accounts may not share one.
     */
    private function verifiedPhoneTaken(string $phone, ?Authenticatable $except): bool
    {
        $query = $this->model()->newQuery()->where('phone', $phone)->whereNotNull('phone_verified_at');

        if ($except !== null) {
            $query->whereKeyNot($except->getAuthIdentifier());
        }

        return $query->exists();
    }

    private function name(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), 50, '') : null;
    }

    private function fresh(Authenticatable $user): Authenticatable
    {
        if ($user instanceof Model) {
            $user->refresh();
        }

        return $user;
    }

    private function model(): Model&Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            throw AdminUserException::unsupported('The administration of the users needs an Eloquent user provider.');
        }

        return $provider->createModel();
    }

    /**
     * Whether the address of the account is confirmed.
     */
    public static function emailConfirmed(Authenticatable $user): bool
    {
        if ($user instanceof MustVerifyEmail) {
            return $user->hasVerifiedEmail();
        }

        return method_exists($user, 'getAttribute') && $user->getAttribute('email_verified_at') !== null;
    }
}
