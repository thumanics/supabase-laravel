<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * What the application already does for an account and that the GoTrue
 * endpoints reuse instead of doing it a second time: POST /auth/v1/signup,
 * /recover, /resend, /verify (`signup`, `recovery`, POST and GET) and the
 * password of PUT /auth/v1/user. The application binds its implementation; without one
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
     * With a `code_challenge` in `$request` (PKCE, PkceService::challenge()),
     * the confirmation link opens GET /auth/v1/verify (`type=signup`, the
     * `redirect_to` of the request): the caller starts the flow it ends once
     * the account exists.
     *
     * @param  array<string, mixed>  $metadata  the `data` of the request, already validated
     */
    public function register(string $email, string $password, array $metadata, Request $request): Authenticatable;

    /**
     * Send the confirmation e-mail of an account whose address is not
     * confirmed yet, again. While a PKCE flow of the sign-up is pending
     * (PkceService::pending(), `email/signup`), its link opens GET
     * /auth/v1/verify (`type=signup`) and then `$redirectTo`.
     */
    public function sendConfirmation(Authenticatable $user, ?string $redirectTo = null): void;

    /**
     * E-mail the link (and its single-use token) that lets the person choose
     * a new password. While a PKCE flow of the recovery is pending, its link
     * opens GET /auth/v1/verify (`type=recovery`, with `email`) and then
     * `$redirectTo`.
     */
    public function sendRecovery(Authenticatable $user, ?string $redirectTo = null): void;

    /**
     * The account a confirmation token of the application belongs to (the
     * token of the GET /auth/v1/verify link of its confirmation e-mail),
     * when it is not expired and the address not confirmed yet. `$email`,
     * when given, must be the address of the account. Nothing is spent.
     */
    public function confirmationAccount(string $token, ?string $email): ?Authenticatable;

    /**
     * Spend the confirmation token and confirm the address, with what the
     * application does then: the account for the one request that did it.
     */
    public function confirmEmail(string $token, ?string $email): ?Authenticatable;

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
