<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Exceptions\AdminUserException;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Support\RedirectTarget;
use SupabaseLaravel\Auth\Support\ServiceRole;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/admin/generate_link (supabase-js `auth.admin.generateLink`):
 * the link of a flow is minted and ANSWERED, never e-mailed. It is the same
 * single-use token (stored hashed) the e-mail of that flow would carry, so
 * POST /auth/v1/verify accepts it unchanged:
 *
 *   type                   token row       `verification_type` of /verify
 *   signup                 magiclink       signup (confirms the address)
 *   magiclink              magiclink       magiclink
 *   invite                 invite          invite
 *   recovery               recovery        recovery
 *   email_change_current   email_change    email_change
 *   email_change_new       email_change    email_change
 *
 * This project has a single confirmation for a change of address (the new
 * one), so both `email_change_*` types mint that link. There is no short
 * e-mail code either: `email_otp` (with `email`, the new address for a
 * change) and `hashed_token` (alone, as `token_hash`) are both the token.
 *
 * `action_link` is GET /auth/v1/verify (as GoTrue): opened in a browser it
 * spends the link and sends the browser to `redirect_to`, kept when it is on
 * `supabase-auth.redirect_allow_list` (RedirectTarget), else to the page of
 * the e-mails of that flow (`generate_link.recovery_redirect` for a recovery).
 *
 * `signup` and `invite` create the account when the address is unknown;
 * `magiclink`, `recovery` and the changes need an existing account, never
 * another administrator (AdminUserService::ensureMayTakeOver).
 */
class AdminLinkService
{
    public const TYPES = ['signup', 'invite', 'magiclink', 'recovery', 'email_change_current', 'email_change_new'];

    public function __construct(
        private readonly AdminUserService $users,
        private readonly InvitationService $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{email: string, password?: string|null, data?: array<array-key, mixed>|null, new_email?: string|null, redirect_to?: string|null}  $input
     * @return array{user: Authenticatable, token: string, verification_type: string, action_link: string, redirect_to: string}
     */
    public function generate(string $type, array $input, ?Authenticatable $by): array
    {
        $email = Str::lower(trim($input['email']));
        $data = is_array($input['data'] ?? null) ? $input['data'] : [];

        $result = DB::transaction(fn (): array => match ($type) {
            'signup' => $this->signup($email, $input['password'] ?? null, $data, $by),
            'invite' => $this->invite($email, $data, $by),
            'magiclink' => $this->link($this->existing($email, $by), OneTimeToken::MAGIC_LINK, 'magiclink', (int) config('supabase-auth.magic_link.ttl_minutes', 15), (string) config('supabase-auth.magic_link.redirect')),
            'recovery' => $this->link($this->existing($email, $by), OneTimeToken::RECOVERY, 'recovery', (int) config('supabase-auth.generate_link.recovery_ttl_minutes', 60), (string) config('supabase-auth.generate_link.recovery_redirect')),
            'email_change_current', 'email_change_new' => $this->emailChange($this->existing($email, $by), (string) ($input['new_email'] ?? '')),
            default => throw new AdminUserException('Unsupported link type.', 'validation_failed', 422),
        });

        $redirectTo = RedirectTarget::resolve($input['redirect_to'] ?? null, $result['page']);

        $actionLink = route('supabase-auth.verify.redirect', [
            'token' => $result['token'],
            'type' => $result['verification_type'],
            'email' => $result['relates_to'],
            'redirect_to' => $redirectTo,
        ]);

        // The type and who asked: never the token.
        $this->audit->log(AuditLogger::ADMIN_LINK_GENERATED, $result['user'], null, ['by' => ServiceRole::actor($by), 'type' => $type]);

        return [
            'user' => $result['user'],
            'token' => $result['token'],
            'verification_type' => $result['verification_type'],
            'action_link' => $actionLink,
            'redirect_to' => $redirectTo,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array{user: Authenticatable, token: string, verification_type: string, relates_to: string, page: string}
     */
    private function signup(string $email, ?string $password, array $data, ?Authenticatable $by): array
    {
        $user = Users::findByEmail($email);

        if ($user !== null && AdminUserService::emailConfirmed($user)) {
            throw AdminUserException::emailExists();
        }

        if ($user !== null) {
            $this->users->ensureMayTakeOver($user, $by);
        }

        if ($user === null) {
            if ($password === null || $password === '') {
                throw new AdminUserException('A password is required for a signup link.', 'validation_failed', 422);
            }
            $user = $this->users->newAccount($email, $password, $data, false);
            $this->users->assignRole($user, null, true);
        }

        return $this->link($user, OneTimeToken::MAGIC_LINK, 'signup', (int) config('supabase-auth.magic_link.ttl_minutes', 15), (string) config('supabase-auth.magic_link.redirect'));
    }

    /**
     * The account is invited exactly as POST /auth/v1/admin/invite does it
     * (`invited_by`, `invited_at`, default role), without the e-mail.
     *
     * @param  array<array-key, mixed>  $data
     * @return array{user: Authenticatable, token: string, verification_type: string, relates_to: string, page: string}
     */
    private function invite(string $email, array $data, ?Authenticatable $by): array
    {
        $user = Users::findByEmail($email);

        if ($user !== null && ! $this->invitations->isPending($user)) {
            throw AdminUserException::emailExists();
        }

        if ($user !== null) {
            $this->users->ensureMayTakeOver($user, $by);
        }

        if ($user === null) {
            $user = $this->users->newAccount($email, null, $data, false);
            $this->users->assignRole($user, null, true);
        }

        if ($user instanceof Model) {
            $user->forceFill(['invited_by' => $by?->getAuthIdentifier(), 'invited_at' => now()])->save();
        }

        return $this->link($user, OneTimeToken::INVITE, 'invite', (int) config('supabase-auth.invite.ttl_minutes', 1440), (string) config('supabase-auth.invite.redirect'));
    }

    /**
     * @return array{user: Authenticatable, token: string, verification_type: string, relates_to: string, page: string}
     */
    private function emailChange(Authenticatable $user, string $newEmail): array
    {
        $newEmail = Str::lower(trim($newEmail));

        if ($newEmail === '' || strcasecmp($newEmail, (string) ($user->email ?? '')) === 0) {
            throw new AdminUserException('The new email address must differ from the current one.', 'validation_failed', 422);
        }

        if (Users::findByEmail($newEmail) !== null) {
            throw AdminUserException::emailExists();
        }

        return $this->link($user, OneTimeToken::EMAIL_CHANGE, 'email_change', (int) config('supabase-auth.email_change.ttl_minutes', 60), (string) config('supabase-auth.email_change.redirect'), $newEmail);
    }

    /**
     * A new single-use token of `$type`; the pending ones of that type die.
     *
     * @return array{user: Authenticatable, token: string, verification_type: string, relates_to: string, page: string}
     */
    private function link(Authenticatable $user, string $type, string $verificationType, int $ttl, string $page, ?string $relatesTo = null): array
    {
        $relatesTo ??= Str::lower((string) ($user->email ?? ''));
        $plain = KeyManager::base64url(random_bytes(32));

        OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', $type)
            ->whereNull('used_at')
            ->delete();

        OneTimeToken::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'type' => $type,
            'token_hash' => hash('sha256', $plain),
            'relates_to' => $relatesTo,
            'expires_at' => now()->addMinutes(max(1, $ttl)),
        ]);

        return ['user' => $user, 'token' => $plain, 'verification_type' => $verificationType, 'relates_to' => $relatesTo, 'page' => $page];
    }

    /**
     * An existing account whose sign-in link the administrator may hold.
     */
    private function existing(string $email, ?Authenticatable $by): Authenticatable
    {
        $user = Users::findByEmail($email) ?? throw AdminUserException::userNotFound();
        $this->users->ensureMayTakeOver($user, $by);

        return $user;
    }
}
