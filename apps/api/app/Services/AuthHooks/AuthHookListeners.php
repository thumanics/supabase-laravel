<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use SupabaseLaravel\Auth\Events\CreatingUser;
use SupabaseLaravel\Auth\Events\CustomizingAccessToken;
use SupabaseLaravel\Auth\Events\SessionStarted;
use SupabaseLaravel\Auth\Services\SessionManager;
use Symfony\Component\Mime\Address;

/**
 * Where the hook points meet the application: the events of the auth
 * package (access token, session, just-in-time account), the sign-up of the
 * application and the mailer. The text messages go through HookedSmsSender.
 */
class AuthHookListeners
{
    public function __construct(
        private readonly AuthHooks $hooks,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * before_user_created: called before an account is created by a
     * sign-up. The hook refuses with `{"decision": "reject", "message": "…"}`
     * or, like Supabase, `{"error": {"message": "…", "http_code": 4xx}}`;
     * anything else lets the account be created.
     *
     * @param  array<string, mixed>  $user  what is known of the account, never a password
     *
     * @throws AuthHookRefused
     */
    public function beforeUserCreated(array $user, string $provider, ?Request $request = null): void
    {
        $answer = $this->hooks->dispatch(AuthHooks::BEFORE_USER_CREATED, [
            'metadata' => AuthHooks::metadata(AuthHooks::BEFORE_USER_CREATED),
            'user' => $user + ['provider' => $provider],
            'ip_address' => $request?->ip(),
        ]);

        if ($answer === null) {
            return;
        }

        $error = is_array($answer['error'] ?? null) ? $answer['error'] : null;

        if ($error === null && ($answer['decision'] ?? null) !== 'reject') {
            return;
        }

        $message = $error['message'] ?? $answer['message'] ?? null;
        $status = $error['http_code'] ?? null;

        throw AuthHookRefused::rejected(AuthHooks::BEFORE_USER_CREATED, is_string($message) ? $message : null, is_int($status) ? $status : null);
    }

    /** Just-in-time account of a single sign-on (packages/auth). */
    public function creatingUser(CreatingUser $event): void
    {
        try {
            $this->beforeUserCreated(['email' => $event->email] + $event->attributes, $event->provider, request());
        } catch (AuthHookRefused $refused) {
            $event->refuse($refused->getMessage());
        }
    }

    /**
     * custom_access_token: the hook answers `{"claims": {…}}`. Its claims
     * are added to the token; the protected ones (AuthHooks::PROTECTED_CLAIMS)
     * keep the value the server gave them and no claim is ever removed.
     */
    public function customizingAccessToken(CustomizingAccessToken $event): void
    {
        $original = $event->claims;

        $answer = $this->hooks->dispatch(AuthHooks::CUSTOM_ACCESS_TOKEN, [
            'metadata' => AuthHooks::metadata(AuthHooks::CUSTOM_ACCESS_TOKEN),
            'user_id' => (string) $event->user->getAuthIdentifier(),
            'claims' => $original,
        ]);

        if ($answer === null) {
            return;
        }

        $claims = $answer['claims'] ?? null;

        if (! is_array($claims) || ($claims !== [] && array_is_list($claims))) {
            $this->hooks->failed(AuthHooks::CUSTOM_ACCESS_TOKEN, new HookError('invalid_response', 'The answer has no `claims` object.'));

            return;
        }

        $merged = $original;

        foreach ($claims as $name => $value) {
            if (is_string($name) && $name !== '' && ! in_array($name, AuthHooks::PROTECTED_CLAIMS, true)) {
                $merged[$name] = $value;
            }
        }

        $encoded = json_encode($merged);

        if ($encoded === false || strlen($encoded) > (int) config('auth-hooks.max_claims_bytes', 8192)) {
            $this->hooks->failed(AuthHooks::CUSTOM_ACCESS_TOKEN, new HookError('invalid_response', 'The claims are not JSON or are too large.'));

            return;
        }

        $event->claims = $merged;
    }

    /**
     * post_login: told about every new session; the answer is ignored. When
     * the hook fails and is configured to refuse, the session that was just
     * opened is revoked before the request is refused.
     */
    public function sessionStarted(SessionStarted $event): void
    {
        if (! $this->hooks->enabled(AuthHooks::POST_LOGIN)) {
            return;
        }

        $request = request();

        try {
            $this->hooks->dispatch(AuthHooks::POST_LOGIN, [
                'metadata' => AuthHooks::metadata(AuthHooks::POST_LOGIN),
                'user' => ['id' => (string) $event->user->getAuthIdentifier(), 'email' => $event->user->email ?? null],
                'session' => ['id' => $event->session->id, 'aal' => $event->session->aal, 'kind' => $event->session->kind ?? null],
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            ]);
        } catch (AuthHookRefused $refused) {
            $this->sessions->revoke($event->session, 'auth_hook');

            throw $refused;
        }
    }

    /**
     * send_email: the hook sends the message instead of the mailer (false
     * cancels the sending). When it fails and is configured to let through,
     * the mailer sends as usual.
     */
    public function messageSending(MessageSending $event): ?bool
    {
        if (! $this->hooks->enabled(AuthHooks::SEND_EMAIL)) {
            return null;
        }

        $message = $event->message;
        $addresses = fn (array $list): array => array_values(array_map(fn (Address $address): string => $address->getAddress(), $list));

        $answer = $this->hooks->dispatch(AuthHooks::SEND_EMAIL, [
            'metadata' => AuthHooks::metadata(AuthHooks::SEND_EMAIL),
            'email' => [
                'to' => $addresses($message->getTo()),
                'cc' => $addresses($message->getCc()),
                'bcc' => $addresses($message->getBcc()),
                'from' => $addresses($message->getFrom()),
                'subject' => (string) $message->getSubject(),
                'html' => is_string($message->getHtmlBody()) ? $message->getHtmlBody() : null,
                'text' => is_string($message->getTextBody()) ? $message->getTextBody() : null,
            ],
        ]);

        return $answer === null ? null : false;
    }
}
