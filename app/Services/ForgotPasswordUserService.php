<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ForgotPasswordUserService
{
    public function validateEmail($email): bool
    {
        return User::where('email', $email)->exists();
    }

    public function getUser($email): ?User
    {
        return User::where('email', $email)->first();
    }

    /**
     * Issue a fresh single-use token. Only its hash is stored, and any previous
     * token for the address is invalidated: the former implementation kept the
     * plain token in the table and handed the same one back on every request
     * (security audit, VULN-012).
     */
    public function createToken($email): string
    {
        $token = Str::random(64);

        DB::table('password_reset_tokens')->where('email', $email)->delete();
        DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($token),
            'created_at' => Carbon::now(),
        ]);

        return $token;
    }
}
