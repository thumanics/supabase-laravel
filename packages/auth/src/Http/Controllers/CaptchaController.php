<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;

/**
 * GET /auth/v1/captcha/challenge: a proof-of-work challenge for the `pow`
 * provider. 404 while the CAPTCHA is off or another provider is selected.
 */
class CaptchaController extends Controller
{
    public function challenge(CaptchaManager $captcha): JsonResponse
    {
        if (! $captcha->enabled() || $captcha->provider() !== 'pow') {
            return $this->error('The proof of work is not in use.', 'captcha_disabled', 404);
        }

        return response()->json($captcha->pow()->issue())->header('Cache-Control', 'no-store');
    }
}
