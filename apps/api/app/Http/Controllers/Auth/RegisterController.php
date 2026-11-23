<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterUserRequest;
use App\Services\AuthHooks\AuthHookListeners;
use App\Services\RegisterUserService;

class RegisterController extends Controller
{
    protected $registerUserService;

    public function __construct(RegisterUserService $registerUserService)
    {
        $this->registerUserService = $registerUserService;
    }

    public function store(RegisterUserRequest $request)
    {
        $data = $request->validated();

        // The "before user created" auth hook may refuse the sign-up (AuthHookRefused).
        app(AuthHookListeners::class)->beforeUserCreated([
            'email' => $data['email'],
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
        ], 'email', $request);

        $user = $this->registerUserService->createUser($data);

        return ResponseServer::registerUserResponse($user);
    }
}
