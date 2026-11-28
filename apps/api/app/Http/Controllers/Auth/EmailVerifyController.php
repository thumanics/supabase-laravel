<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmailVerifyController extends Controller
{
    /**
     * The signature is checked BEFORE any lookup: answering "already verified"
     * to an unsigned request told anyone which ids exist (VULN-023).
     *
     * A link belongs to one account AND one address: the account is the one
     * that has both this id and this nonce (no lookup by id alone), and
     * `hash` must be the sha1 of the address it has now. A link sent to a
     * previous address therefore never verifies the next one, and the nonce
     * is replaced once the link is used (and when the address changes,
     * App\Models\User). Every refusal answers like an expired link.
     *
     * The nonce is `users.email_verification_nonce`, a column of its own:
     * `users.uuid` is the identity of the account (the `sub` of its tokens
     * with AUTH_JWT_SUBJECT=uuid) and never changes. The route parameter
     * kept its name, `uuid`, for the links of the front.
     */
    public function verify(Request $request, $id, $hash, $uuid)
    {
        if (! $request->hasValidSignature()) {
            return ResponseServer::unauthorizationsignatureRequest();
        }

        $user = ctype_digit((string) $id) && is_string($uuid) && $uuid !== ''
            ? User::where('id', (int) $id)->where('email_verification_nonce', $uuid)->first()
            : null;

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), (string) $hash)) {
            return ResponseServer::unauthorizationsignatureRequest();
        }

        if ($user->hasVerifiedEmail()) {
            return ResponseServer::emailVerifyExist(true);
        }

        $user->email_verification_nonce = Str::random(40);
        $user->markEmailAsVerified();
        $user->save();

        return ResponseServer::emailVerifySuccess(true);
    }
}
