<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * What the application already does for an account and that the GoTrue
 * endpoints reuse instead of doing it a second time: POST /auth/v1/signup,
 * /recover, /resend, /verify (`recovery`) and the password of PUT
 * /auth/v1/user. The application binds its implementation; without one
 * those endpoints answer 404 `disabled`.
 *
 * No method may tell its caller more than its return type says, and none
 * logs a password or a token.
 */
interface AccountFlows
{
    /**
     * Create the account the way the application signs a person up (its
     * hooks, its default role, its limits) and send what it sends then (the
     * confirmation e-mail). The address is free: the caller checked.
     *
     * @param  array<string, mixed>  $metadata  the `data` of the request, already validated
     */
    public function register(string $email, string $password, array $metadata, Request $request): Authenticatable;

    /**
     * Send the confirmation e-mail of an account whose address is not
     * confirmed yet, again.
     */
    public function sendConfirmation(Authenticatable $user): void;

    /**
     * E-mail the link (and its single-use token) that lets the person choose
     * a new password.
     */
    public function sendRecovery(Authenticatable $user): void;

    /**
     * The account a recovery token belongs to, when the token of that
     * address is valid and not expired. Nothing is spent.
     */
    public function recoveryAccount(string $email, string $token): ?Authenticatable;

    /**
     * Spend the recovery token: true for the one request that did it.
     */
    public function consumeRecoveryToken(string $email, string $token): bool;

    /**
     * Set the new password and cut the other accesses of the account (the
     * session of `$request` is kept).
     */
    public function changePassword(Authenticatable $user, string $password, Request $request): void;
}
