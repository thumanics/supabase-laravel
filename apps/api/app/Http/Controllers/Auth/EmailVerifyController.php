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
     * to an unsigned request told anyone which ids/uuids exist (VULN-023).
     */
    public function verify(Request $request, $id, $hash, $uuid)
    {
        if (! $request->hasValidSignature()) {
            return ResponseServer::unauthorizationsignatureRequest();
        }

        $user = User::where('uuid', $uuid)->first() ?: User::where('id', $id)->first();

        if (! $user) {
            return ResponseServer::UserNotFound();
        }

        if ($user->hasVerifiedEmail()) {
            return ResponseServer::emailVerifyExist(true);
        }

        $user->uuid = (string) Str::uuid();
        $user->markEmailAsVerified();
        $user->save();

        return ResponseServer::emailVerifySuccess(true);
    }
}
