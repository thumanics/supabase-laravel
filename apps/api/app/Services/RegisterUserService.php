<?php

namespace App\Services;

use App\Http\Controllers\GenerateLinkController;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RegisterUserService
{
    /**
     * `$sendVerification` false: the caller sends the confirmation e-mail
     * itself (the GoTrue link of a sign-up asked with a PKCE challenge).
     */
    public function createUser(array $data, bool $sendVerification = true): User
    {
        $uuid = (string) Str::uuid();
        $user = User::create([
            'uuid' => $uuid,
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'],
            'email' => $data['email'],
            'confirmed' => (bool) ($data['confirmed'] ?? true),
            'password' => Hash::make($data['password']),
        ]);

        if ($sendVerification) {
            GenerateLinkController::sendEmailVerify($user, 'fr');
        }
        $this->setDefaultLanguages($user);
        $user->assignRole('user');

        return $user;
    }

    public function setDefaultLanguages($user): void
    {
        $getAppLanguage = app()->getLocale();
        $newLanguageId = DB::table('languages')->where('code', $getAppLanguage)->value('id');
        $user->languages()->attach($newLanguageId, [
            'is_preferred' => true, // Set the new language as preferred
        ]);
    }
}
