<?php

declare(strict_types=1);

namespace App\Services\Impersonation;

use Illuminate\Http\Request;

/**
 * What is refused while an administrator views the application as an account.
 *
 * An explicit list, not a heuristic: a path pattern (Request::is) and the
 * methods it applies to (`*` = every method, `write` = anything but
 * GET / HEAD / OPTIONS). Two exceptions win over the list: the reads that
 * travel by POST (users search) and the DELETE that ends the session.
 */
final class ImpersonationDenyList
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    public const DENIED = [
        // The whole Studio (settings, payments creation and refund, accounting, SQL...).
        ['*', 'api/studio'],
        ['*', 'api/studio/*'],
        ['*', 'api/admin/*'],
        ['*', 'api/backup/*'],
        // Password, e-mail, 2FA, passkeys, recovery codes, sessions, tokens, grants: every write of the auth package (see refuses()), and:
        ['*', 'api/toggle-otp'],
        ['*', 'api/send-otp'],
        ['*', 'api/verify-otp'],
        ['*', 'api/forgot-password'],
        ['*', 'api/reset-password'],
        ['*', 'api/email/*'],
        ['*', 'api/login'],
        ['*', 'api/register'],
        ['write', 'api/tokens'],
        ['write', 'api/tokens/*'],
        ['write', 'api/user/tokens'],
        ['write', 'api/user/tokens/*'],
        // Profile (password, e-mail, photo), deletion of the account, batch writes.
        ['write', 'api/users'],
        ['write', 'api/users/*'],
        // Personal access tokens: a token minted now would outlive the session (create, update, revoke).
        ['write', 'api/access-tokens'],
        ['write', 'api/access-tokens/*'],
        ['write', 'api/users/*/access-tokens'],
        ['write', 'api/users/*/access-tokens/*'],
        // Payments (creation) and accounting.
        ['write', 'api/payments'],
        ['write', 'api/payments/*'],
        ['write', 'api/accounting/*'],
    ];

    /**
     * Route-name prefixes (more robust than a path that moves): refused for writes.
     *
     * @var list<string>
     */
    public const DENIED_NAMES = ['access-tokens.', 'users.access-tokens.', 'passkeys.', 'factors.', 'recovery-codes.'];

    /**
     * GET routes of the auth package that open a session or link an identity.
     *
     * @var list<string>
     */
    public const DENIED_AUTH_READS = ['authorize', 'callback/*', 'sso/*'];

    public static function refuses(Request $request): bool
    {
        $read = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        $auth = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/');

        if (! $read && ($request->is($auth.'/*') || $request->is('api/'.$auth.'/*'))) {
            return true;
        }
        foreach (self::DENIED_AUTH_READS as $pattern) {
            if ($request->is($auth.'/'.$pattern) || $request->is('api/'.$auth.'/'.$pattern)) {
                return true;
            }
        }
        $name = (string) $request->route()?->getName();
        if ($name !== '' && $name !== 'studio.impersonation.destroy') {
            if (str_starts_with($name, 'studio.') || (! $read && collect(self::DENIED_NAMES)->contains(fn (string $prefix): bool => str_starts_with($name, $prefix)))) {
                return true;
            }
        }
        if ($request->is('api/users/search') || ($request->is('api/studio/impersonation') && $request->isMethod('DELETE'))) {
            return false;
        }

        foreach (self::DENIED as [$methods, $pattern]) {
            if ($request->is($pattern) && ($methods === '*' || ! $read)) {
                return true;
            }
        }

        return false;
    }
}
