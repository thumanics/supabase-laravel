<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\EmailChangedNotification;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Support\UserRepresentation;
use SupabaseLaravel\Auth\Support\Users;
use Throwable;

/**
 * Change of the e-mail address of an account (supabase-js
 * `updateUser({ email })`): a single-use link goes to the NEW address and
 * the account keeps its address until that link is followed.
 *
 * An address that already belongs to another account is handled exactly
 * like a free one, except that no e-mail leaves: the person asking never
 * learns which addresses have an account.
 *
 * The link proves that somebody reads the new address, not who follows it:
 * it changes the address and opens NO session. Every session of the account
 * ends with the change and the former address is told, so that a change
 * made from a stolen session is seen and gives nothing.
 */
class EmailChangeService
{
    /** Links of one pending change that may live together (the first and its resends). */
    public const MAX_PENDING_LINKS = 5;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * Start (or restart) the change. False when the address is the one the
     * account already has: there is nothing to confirm.
     *
     * `$afterResponse`: the e-mail leaves once the answer is gone, so a free
     * address does not answer later than a taken one (which gets no e-mail).
     */
    public function request(Authenticatable $user, string $newEmail, bool $afterResponse = false): bool
    {
        $newEmail = Str::lower(trim($newEmail));

        if ($newEmail === '' || strcasecmp($newEmail, (string) ($user->email ?? '')) === 0) {
            return false;
        }

        $ttl = (int) config('supabase-auth.email_change.ttl_minutes', 60);
        $expiresAt = now()->addMinutes($ttl);

        $plain = DB::transaction(function () use ($user, $newEmail, $expiresAt): string {
            $this->forget($user);

            return $this->issue($user, $newEmail, $expiresAt);
        });

        $this->mail($newEmail, $plain, $ttl, $afterResponse);
        $this->audit->log(AuditLogger::EMAIL_CHANGE_REQUESTED, $user);

        return true;
    }

    /**
     * Send a link for the pending change again. False when no change is
     * pending, or when it already has MAX_PENDING_LINKS links.
     *
     * POST /auth/v1/resend is public: whoever knows the address of an
     * account can ask for it. The link already mailed therefore KEEPS
     * working (a stranger must not be able to cancel it); the new one goes
     * to the same new address and expires with the first (a stranger must
     * not be able to keep a change pending either).
     */
    public function resend(Authenticatable $user): bool
    {
        $pending = $this->pending($user);

        if ($pending === null) {
            return false;
        }

        $expiresAt = $pending->expires_at;

        $links = OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', OneTimeToken::EMAIL_CHANGE)
            ->whereNull('used_at')
            ->count();

        if ($links >= self::MAX_PENDING_LINKS) {
            return false;
        }

        $newEmail = (string) $pending->relates_to;
        $plain = $this->issue($user, $newEmail, $expiresAt);
        $minutes = max(1, (int) ceil(($expiresAt->getTimestamp() - now()->getTimestamp()) / 60));

        $this->mail($newEmail, $plain, $minutes, false);

        return true;
    }

    /**
     * The change waiting for its confirmation, if any.
     */
    public function pending(Authenticatable $user): ?OneTimeToken
    {
        $token = OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', OneTimeToken::EMAIL_CHANGE)
            ->whereNull('used_at')
            ->latest('created_at')
            ->first();

        return $token !== null && $token->isUsable() ? $token : null;
    }

    /**
     * The account a still usable link belongs to, without spending it.
     */
    public function peek(string $plain, ?string $email): ?Authenticatable
    {
        $token = $this->usableToken($plain, $email);

        return $token === null ? null : Users::provider()->retrieveById($token->user_id);
    }

    /**
     * Follow the link: it is spent and the account takes the new address,
     * confirmed, or nothing happens (unknown, expired or used link, address
     * taken by another account since).
     */
    public function confirm(string $plain, ?string $email): ?Authenticatable
    {
        return DB::transaction(function () use ($plain, $email): ?Authenticatable {
            $token = $this->usableToken($plain, $email);

            if ($token === null) {
                return null;
            }

            // Atomic: of two simultaneous requests with the same link, one wins.
            $spent = OneTimeToken::query()->whereKey($token->getKey())->whereNull('used_at')->update(['used_at' => now()]);
            $user = $spent === 1 ? Users::provider()->retrieveById($token->user_id) : null;
            $newEmail = (string) $token->relates_to;

            if (! $user instanceof Model || $newEmail === '' || Users::findByEmail($newEmail) !== null) {
                return null;
            }

            $previous = (string) $user->getAttribute('email');
            $anonymous = UserRepresentation::isAnonymous($user);

            // An anonymous user becomes a permanent one (GoTrue emailChangeVerify).
            $user->forceFill(['email' => $newEmail, 'email_verified_at' => now()] + ($anonymous ? ['is_anonymous' => false] : []))->save();

            // The links mailed to the former address (magic link, invitation)
            // stop working with it, and so do the other links of this change.
            OneTimeToken::query()->where('user_id', $user->getAuthIdentifier())->whereNull('used_at')->delete();

            // Every session and refresh token of the account: whoever asked
            // for the change from a session that was not theirs loses it. An
            // anonymous account has no other proof than its session (no
            // address, maybe no password): converting it keeps the session.
            if (! $anonymous) {
                $this->sessions->revokeAll($user, null, 'email_changed');
            }

            $this->audit->log(AuditLogger::EMAIL_CHANGED, $user, null, ['previous_domain' => Str::after($previous, '@')]);

            if ($previous !== '') {
                DB::afterCommit(fn () => $this->tellPreviousAddress($previous, $newEmail));
            }

            return $user;
        });
    }

    /**
     * One more link for the change of this account, stored by its hash.
     */
    private function issue(Authenticatable $user, string $newEmail, DateTimeInterface $expiresAt): string
    {
        $plain = KeyManager::base64url(random_bytes(32));

        OneTimeToken::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'type' => OneTimeToken::EMAIL_CHANGE,
            'token_hash' => hash('sha256', $plain),
            'relates_to' => $newEmail,
            'expires_at' => $expiresAt,
        ]);

        return $plain;
    }

    /**
     * The link goes to the new address, unless another account has it.
     */
    private function mail(string $newEmail, string $plain, int $ttl, bool $afterResponse): void
    {
        if (Users::findByEmail($newEmail) !== null) {
            return;
        }

        $url = (string) config('supabase-auth.email_change.redirect').'?'.http_build_query([
            'token' => $plain,
            'type' => OneTimeToken::EMAIL_CHANGE,
            'email' => $newEmail,
        ]);

        $send = static function () use ($newEmail, $url, $ttl): void {
            Notification::route('mail', $newEmail)->notify(new EmailChangeNotification($url, $ttl));
        };

        if ($afterResponse) {
            $this->afterResponse($send);
        } else {
            $send();
        }
    }

    /**
     * The former address learns that the account left it. A mail that
     * cannot leave never undoes the change.
     */
    private function tellPreviousAddress(string $previous, string $newEmail): void
    {
        try {
            Notification::route('mail', $previous)->notify(new EmailChangedNotification($newEmail));
        } catch (Throwable $exception) {
            Log::error('supabase-auth: the e-mail could not be sent', ['error' => $exception->getMessage()]);
        }
    }

    private function afterResponse(Closure $send): void
    {
        $done = false;

        app()->terminating(static function () use ($send, &$done): void {
            // A terminating callback stays registered where the application
            // outlives the request (tests, a long-running server).
            if ($done) {
                return;
            }
            $done = true;

            try {
                $send();
            } catch (Throwable $exception) {
                Log::error('supabase-auth: the e-mail could not be sent', ['error' => $exception->getMessage()]);
            }
        });
    }

    public function forget(Authenticatable $user): void
    {
        OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', OneTimeToken::EMAIL_CHANGE)
            ->whereNull('used_at')
            ->delete();
    }

    private function usableToken(string $plain, ?string $email): ?OneTimeToken
    {
        $token = OneTimeToken::query()
            ->where('token_hash', hash('sha256', $plain))
            ->where('type', OneTimeToken::EMAIL_CHANGE)
            ->first();

        if ($token === null || ! $token->isUsable()) {
            return null;
        }

        if ($email !== null && strcasecmp((string) $token->relates_to, $email) !== 0) {
            return null;
        }

        return $token;
    }
}
