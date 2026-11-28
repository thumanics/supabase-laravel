<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * The confirmation token of the GoTrue link (GET /auth/v1/verify
 * `type=signup`) mailed after a sign-up asked with a PKCE challenge: the
 * same proof as the link of the front (EmailVerifyController), carried in
 * one value instead of a signed URL.
 *
 * `{id}.{expires}.{nonce}.{signature}`: the account, the end of its validity
 * (`auth.verification.expire` minutes, as the signed link), the nonce of
 * the account (`users.email_verification_nonce`) and an HMAC of the four
 * with the sha1 of the address under the application key. The nonce is
 * replaced when the token is spent and when the address changes, so a
 * token works once and only for the address it was sent to.
 */
class EmailConfirmationTokens
{
    public function issue(User $user): string
    {
        if (! is_string($user->email_verification_nonce) || $user->email_verification_nonce === '') {
            $user->forceFill(['email_verification_nonce' => Str::random(40)])->saveQuietly();
        }

        $expires = now()->addMinutes((int) config('auth.verification.expire', 180))->getTimestamp();
        $nonce = (string) $user->email_verification_nonce;

        return implode('.', [$user->getKey(), $expires, $nonce, $this->signature($user, $nonce, $expires)]);
    }

    /**
     * The account of a token still valid, its address not confirmed yet;
     * every refusal looks the same. Nothing is spent.
     */
    public function account(string $token, ?string $email): ?User
    {
        $parts = explode('.', $token);

        if (count($parts) !== 4 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || $parts[2] === '') {
            return null;
        }

        [$id, $expires, $nonce, $signature] = $parts;

        if (now()->getTimestamp() > (int) $expires) {
            return null;
        }

        $user = User::query()->whereKey((int) $id)->where('email_verification_nonce', $nonce)->first();

        if ($user === null || $user->hasVerifiedEmail() || ! hash_equals($this->signature($user, $nonce, (int) $expires), $signature)) {
            return null;
        }

        if ($email !== null && strcasecmp($email, $user->getEmailForVerification()) !== 0) {
            return null;
        }

        return $user;
    }

    /**
     * Spends the token and confirms the address, as EmailVerifyController
     * does: the account for the one request that did it. Atomic: of two
     * requests with the same token, one replaces the nonce.
     */
    public function consume(string $token, ?string $email): ?User
    {
        $user = $this->account($token, $email);

        if ($user === null) {
            return null;
        }

        $claimed = User::query()
            ->whereKey($user->getKey())
            ->where('email_verification_nonce', $user->email_verification_nonce)
            ->whereNull('email_verified_at')
            ->update(['email_verification_nonce' => Str::random(40)]);

        if ($claimed !== 1) {
            return null;
        }

        $user->refresh();
        $user->markEmailAsVerified();

        return $user;
    }

    private function signature(User $user, string $nonce, int $expires): string
    {
        return hash_hmac('sha256', implode('|', [
            'email-confirmation',
            $user->getKey(),
            sha1($user->getEmailForVerification()),
            $nonce,
            $expires,
        ]), (string) config('app.key'));
    }
}
